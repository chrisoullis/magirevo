<?php

namespace App\Filament\Resources\Editorial;

use App\Filament\Resources\Editorial\Pages\ListNewsletterCampaigns;
use App\Mail\NewsletterEdition;
use App\Models\NewsletterCampaign;
use App\Models\RecipeTip;
use App\Services\NewsletterCampaigns;
use App\Services\NewsletterConfiguration;
use App\Support\AppPermissions;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Throwable;

class NewsletterCampaignResource extends Resource
{
    protected static ?string $model = NewsletterCampaign::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Editorial';

    public static function canViewAny(): bool
    {
        return (bool) (auth()->user()?->isStaff() && auth()->user()->can(AppPermissions::NEWSLETTER_COMPOSE));
    }

    public static function table(Table $table): Table
    {
        $transitions = ['review' => ['draft'], 'approved' => ['review'], 'draft' => ['review'], 'paused' => ['scheduled', 'sending'], 'cancelled' => ['review', 'approved', 'scheduled', 'paused']];

        return $table->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('scheduled_at')->dateTime(),
                TextColumn::make('release_key')->state(fn (NewsletterCampaign $record): ?string => auth()->user()->can(AppPermissions::NEWSLETTER_RELEASE) ? $record->send_key : null),
                TextColumn::make('estimated_recipients')->label(__('newsletter.estimated_recipients'))->state(fn (NewsletterCampaign $record): int => app(NewsletterCampaigns::class)->eligibleSubscribers($record)->count()),
                TextColumn::make('deliveries_count')->counts('deliveries'),
            ])->headerActions([
                Action::make('compose')->label(__('newsletter.compose'))->schema(static::fields())
                    ->action(fn (array $data) => app(NewsletterCampaigns::class)->save(auth()->user(), new NewsletterCampaign, $data)),
            ])->recordActions([
                Action::make('editDraft')->label(__('editorial.edit_draft'))->visible(fn (NewsletterCampaign $record): bool => $record->status === 'draft' && (int) $record->author_id === (int) auth()->id())
                    ->fillForm(fn (NewsletterCampaign $record): array => static::formState($record))->schema(static::fields())
                    ->action(fn (NewsletterCampaign $record, array $data) => app(NewsletterCampaigns::class)->save(auth()->user(), $record, $data)),
                ...collect(config('translatable.locales'))->map(fn (string $locale): Action => Action::make('preview_'.$locale)
                    ->label(__('editorial.preview').' '.strtoupper($locale))->openUrlInNewTab()
                    ->url(fn (NewsletterCampaign $record): string => URL::temporarySignedRoute('newsletter.campaign-preview', now()->addMinutes(15), ['locale' => $locale, 'campaign' => $record->id])))->all(),
                ...collect($transitions)->map(fn (array $from, string $next): Action => Action::make($next)
                    ->label(__('newsletter.campaign_transition.'.$next))->requiresConfirmation()
                    ->visible(fn (NewsletterCampaign $record): bool => in_array($record->status, $from, true) && static::mayTransition($record, $next))
                    ->action(fn (NewsletterCampaign $record) => app(NewsletterCampaigns::class)->transition(auth()->user(), $record, $next)))->values()->all(),
                Action::make('sandbox')->label(__('newsletter.test_send'))->requiresConfirmation()
                    ->visible(fn (): bool => app(NewsletterConfiguration::class)->sandboxRecipient() !== null)
                    ->schema([Select::make('locale')->options(['en' => 'English', 'el' => 'Ελληνικά'])->required()])
                    ->action(fn (NewsletterCampaign $record, array $data) => static::sendSandbox($record, $data['locale'])),
                Action::make('release')->label(__('newsletter.authorize_live'))->color('danger')->requiresConfirmation()
                    ->visible(fn (NewsletterCampaign $record): bool => auth()->user()->can(AppPermissions::NEWSLETTER_RELEASE)
                        && app(NewsletterConfiguration::class)->canSendLive() && in_array($record->status, ['approved', 'paused'], true))
                    ->schema([TextInput::make('send_key')->label(__('newsletter.release_key'))->required()->maxLength(36)])
                    ->action(fn (NewsletterCampaign $record, array $data) => app(NewsletterCampaigns::class)->authorizeRelease(auth()->user(), $record, $data['send_key'])),
            ]);
    }

    private static function fields(): array
    {
        return [
            TextInput::make('name')->required()->maxLength(150),
            DateTimePicker::make('scheduled_at'),
            Tabs::make('copy')->tabs(collect(config('translatable.locales'))->map(fn (string $locale): Tabs\Tab => Tabs\Tab::make(strtoupper($locale))->schema([
                TextInput::make("copy.{$locale}.subject")->maxLength(150),
                TextInput::make("copy.{$locale}.preheader")->maxLength(200),
                Textarea::make("copy.{$locale}.intro")->maxLength(1500),
                Textarea::make("copy.{$locale}.outro")->maxLength(1500),
            ]))->all())->columnSpanFull(),
            Repeater::make('items')->defaultItems(0)->maxItems(30)->schema([
                Select::make('type')->options(['recipe_id' => __('editorial.recipes'), 'editorial_article_id' => __('editorial.articles'), 'recipe_tip_id' => __('editorial.tips')])->required()->live()
                    ->afterStateUpdated(fn (Set $set) => $set('id', null)),
                Select::make('id')->label(__('newsletter.content'))->required()->searchable()
                    ->getSearchResultsUsing(fn (string $search, Get $get): array => static::contentOptions($get('type'), $search))
                    ->getOptionLabelUsing(fn ($value, Get $get): ?string => static::contentOptions($get('type'), id: (int) $value)[$value] ?? null),
            ]),
        ];
    }

    private static function contentOptions(?string $type, ?string $search = null, ?int $id = null): array
    {
        $model = NewsletterCampaigns::ITEM_TYPES[$type] ?? null;
        if (! $model) {
            return [];
        }

        $label = $model === RecipeTip::class ? 'heading' : 'title';
        $locale = app()->getLocale();

        return $model::published()->when($model === RecipeTip::class, fn (Builder $query) => $query->withCurrentPublicRecipe())
            ->when($id, fn (Builder $query) => $query->whereKey($id))
            ->when($search, fn (Builder $query) => $query->whereHas('translations', fn (Builder $translations) => $translations
                ->where('locale', $locale)->where($label, 'ilike', '%'.addcslashes($search, '%_\\').'%')))
            ->with('translations')->limit(30)->get()->mapWithKeys(fn ($record): array => [
                $record->id => $record->translate($locale, false)?->{$label} ?? __('editorial.untitled'),
            ])->all();
    }

    private static function formState(NewsletterCampaign $campaign): array
    {
        $items = $campaign->items()->orderBy('sort_order')->get()->map(function ($item): array {
            foreach (array_keys(NewsletterCampaigns::ITEM_TYPES) as $type) {
                if ($item->{$type}) {
                    return ['type' => $type, 'id' => $item->{$type}];
                }
            }

            return [];
        })->all();

        return [...$campaign->only('name', 'scheduled_at', 'copy'), 'items' => $items];
    }

    private static function mayTransition(NewsletterCampaign $record, string $next): bool
    {
        $user = auth()->user();

        return match ($next) {
            'review' => (int) $record->author_id === (int) $user->id,
            'approved' => (int) $record->author_id !== (int) $user->id && $user->can(AppPermissions::NEWSLETTER_APPROVE),
            'draft' => $user->can(AppPermissions::NEWSLETTER_APPROVE),
            default => $user->can(AppPermissions::NEWSLETTER_RELEASE),
        };
    }

    private static function sendSandbox(NewsletterCampaign $record, string $locale): void
    {
        $recipient = app(NewsletterConfiguration::class)->sandboxRecipient();
        abort_unless(static::canViewAny() && $recipient && in_array($locale, config('translatable.locales'), true), 403);
        $campaigns = app(NewsletterCampaigns::class);
        $snapshot = $record->approved_snapshot ?? $campaigns->snapshot($record);
        if ($record->approved_snapshot && ! $campaigns->approvedReferencesAreCurrent($record)) {
            throw ValidationException::withMessages(['locale' => __('newsletter.unavailable_item')]);
        }

        try {
            Mail::to($recipient)->send(new NewsletterEdition($snapshot[$locale], $locale, sandbox: true));
        } catch (Throwable) {
            throw ValidationException::withMessages(['locale' => __('newsletter.sandbox_failed')]);
        }
    }

    public static function getPages(): array
    {
        return ['index' => ListNewsletterCampaigns::route('/')];
    }
}
