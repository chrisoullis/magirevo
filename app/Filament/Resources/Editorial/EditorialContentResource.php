<?php

namespace App\Filament\Resources\Editorial;

use App\Models\Category;
use App\Models\EditorialArticle;
use App\Models\Ingredient;
use App\Models\Media;
use App\Models\Recipe;
use App\Models\RecipeTip;
use App\Services\EditorialPublishingService;
use App\Support\AppPermissions;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Tabs;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\URL;

abstract class EditorialContentResource extends Resource
{
    protected static string|\UnitEnum|null $navigationGroup = 'Editorial';

    public static function canViewAny(): bool
    {
        return (bool) (auth()->user()?->isStaff() && auth()->user()->can(AppPermissions::EDITORIAL_EDIT));
    }

    public static function table(Table $table): Table
    {
        $transitions = ['review' => ['draft'], 'published' => ['review'], 'archived' => ['published'], 'draft' => ['review', 'archived']];

        return $table->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('label')->state(fn (Model $record): string => (string) ($record->translate(app()->getLocale(), false)?->{static::article() ? 'title' : 'heading'} ?: __('editorial.untitled'))),
                TextColumn::make('status')->badge(),
                TextColumn::make('author.name'),
                TextColumn::make('published_at')->dateTime()->sortable(),
            ])
            ->headerActions([
                Action::make('newDraft')->label(__('editorial.new_draft'))->schema(static::fields())
                    ->action(fn (array $data) => app(EditorialPublishingService::class)->save(auth()->user(), new (static::getModel()), static::flatten($data))),
            ])
            ->recordActions([
                Action::make('editDraft')->label(__('editorial.edit_draft'))->visible(fn (Model $record): bool => $record->status === 'draft' && (int) $record->author_id === (int) auth()->id())
                    ->fillForm(fn (Model $record): array => static::formState($record))->schema(static::fields())
                    ->action(fn (Model $record, array $data) => app(EditorialPublishingService::class)->save(auth()->user(), $record, static::flatten($data), (int) $data['edit_version'])),
                Action::make('preview')->label(__('editorial.preview'))->url(fn (Model $record): string => URL::temporarySignedRoute('editorial.preview', now()->addMinutes(15), ['locale' => app()->getLocale(), 'kind' => static::article() ? 'article' : 'tip', 'id' => $record->id]))->openUrlInNewTab(),
                ...collect($transitions)->map(fn (array $from, string $next): Action => Action::make($next)
                    ->label(__('editorial.transition.'.$next))->requiresConfirmation()
                    ->visible(fn (Model $record): bool => in_array($record->status, $from, true)
                        && ($next === 'review' ? (int) $record->author_id === (int) auth()->id() : auth()->user()->can(AppPermissions::EDITORIAL_REVIEW))
                        && ($next !== 'published' || (int) $record->author_id !== (int) auth()->id()))
                    ->action(fn (Model $record) => app(EditorialPublishingService::class)->transition(auth()->user(), $record, $next)))->values()->all(),
            ]);
    }

    protected static function article(): bool
    {
        return static::getModel() === EditorialArticle::class;
    }

    private static function fields(): array
    {
        $article = static::article();
        $title = $article ? 'title' : 'heading';

        return [
            Hidden::make('edit_version'),
            Tabs::make('copy')->tabs(collect(config('translatable.locales'))->map(fn (string $locale): Tabs\Tab => Tabs\Tab::make(strtoupper($locale))->schema([
                TextInput::make("copy.{$locale}.{$title}")->label(__('editorial.title'))->maxLength(255),
                ...($article ? [
                    TextInput::make("copy.{$locale}.slug")->maxLength(255),
                    Textarea::make("copy.{$locale}.excerpt")->maxLength(1500),
                    TextInput::make("copy.{$locale}.seo_title")->maxLength(255),
                    TextInput::make("copy.{$locale}.seo_description")->maxLength(255),
                    TextInput::make("copy.{$locale}.hero_alt")->maxLength(255),
                    TextInput::make("copy.{$locale}.hero_caption")->maxLength(255),
                ] : []),
                Textarea::make("copy.{$locale}.body")->label(__('editorial.body'))->rows(8)->maxLength($article ? 40000 : 1800),
            ]))->all())->columnSpanFull(),
            static::orderedPicker('recipes', fn (): Builder => Recipe::published(), 'title'),
            ...($article ? [
                static::orderedPicker('ingredients', fn (): Builder => Ingredient::publiclyVisible(app()->getLocale()), 'name'),
                static::orderedPicker('tips', fn (): Builder => RecipeTip::query()->where('status', 'published'), 'heading'),
                Select::make('category_id')->options(fn (): array => Category::query()->with('translations')->get()->mapWithKeys(fn ($category): array => [$category->id => $category->name])->all())->searchable(),
                Select::make('hero_media_id')->options(fn (): array => Media::query()->where('disk', 'public')->where('media_type', 'image')->whereHas('categories')->limit(100)->pluck('file_path', 'id')->all())->searchable(),
                DateTimePicker::make('publish_at'),
                Toggle::make('featured'),
            ] : [
                Select::make('type')->required()->options(collect(EditorialPublishingService::TIP_TYPES)->mapWithKeys(fn (string $type): array => [$type => __('editorial.types.'.$type)])->all()),
                Toggle::make('printable'),
            ]),
        ];
    }

    private static function orderedPicker(string $field, \Closure $query, string $label): Repeater
    {
        $results = static function (?string $search = null, ?int $id = null) use ($query, $label): array {
            $locale = app()->getLocale();

            return $query()->when($id, fn (Builder $builder) => $builder->whereKey($id))
                ->when($search, fn (Builder $builder) => $builder->whereHas('translations', fn (Builder $translations) => $translations
                    ->where('locale', $locale)->where($label, 'ilike', '%'.addcslashes($search, '%_\\').'%')))
                ->with('translations')->limit(30)->get()
                ->mapWithKeys(fn (Model $model): array => [$model->id => $model->translate($locale, false)?->{$label} ?? __('editorial.untitled')])->all();
        };

        return Repeater::make($field)->maxItems(30)->defaultItems(0)->schema([
            Select::make('id')->label(__('editorial.'.$field))->required()->searchable()
                ->getSearchResultsUsing(fn (string $search): array => $results($search))
                ->getOptionLabelUsing(fn ($value): ?string => $results(id: (int) $value)[$value] ?? null),
        ]);
    }

    private static function formState(Model $record): array
    {
        $record->load('translations');
        $state = Arr::only($record->getAttributes(), ['category_id', 'hero_media_id', 'featured', 'publish_at', 'printable', 'type', 'edit_version']);
        $state['copy'] = $record->translations->keyBy('locale')->map(fn ($translation): array => Arr::only($translation->getAttributes(), $record->translatedAttributes))->all();
        foreach (static::article() ? ['recipes', 'ingredients', 'tips'] : ['recipes'] as $field) {
            $state[$field] = $record->{$field}->map(fn (Model $model): array => ['id' => $model->id])->all();
        }

        return $state;
    }

    private static function flatten(array $data): array
    {
        foreach (static::article() ? ['recipes', 'ingredients', 'tips'] : ['recipes'] as $field) {
            $data[$field] = array_column($data[$field] ?? [], 'id');
        }

        return $data;
    }
}
