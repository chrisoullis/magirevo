<?php

namespace App\Filament\Resources\Editorial;

use App\Filament\Resources\Editorial\Pages\ListNewsletterSubscribers;
use App\Models\NewsletterSubscriber;
use App\Services\NewsletterSubscriptions;
use App\Support\AppPermissions;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class NewsletterSubscriberResource extends Resource
{
    protected static ?string $model = NewsletterSubscriber::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Editorial';

    public static function canViewAny(): bool
    {
        return (bool) (auth()->user()?->isStaff() && auth()->user()->can(AppPermissions::NEWSLETTER_SUBSCRIBERS));
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')->columns([
            TextColumn::make('id'),
            TextColumn::make('status')->badge(),
            TextColumn::make('locale'),
            TextColumn::make('confirmed_at')->dateTime(),
            TextColumn::make('created_at')->dateTime(),
        ])->headerActions([
            Action::make('findByEmail')->label(__('newsletter.find_subscriber'))
                ->visible(fn (): bool => strlen((string) config('newsletter.fingerprint_key')) >= 32)
                ->schema([TextInput::make('email')->email()->required()->maxLength(255)])
                ->action(function (array $data): void {
                    abort_unless(static::canViewAny(), 403);
                    $fingerprint = app(NewsletterSubscriptions::class)->fingerprint($data['email']);
                    $subscriber = NewsletterSubscriber::query()->where('email_fingerprint', $fingerprint)->first();
                    Notification::make()->title(__('newsletter.find_subscriber'))
                        ->body($subscriber ? '#'.$subscriber->id.' · '.$subscriber->status : __('newsletter.subscriber_not_found'))->send();
                }),
        ])->recordActions([
            Action::make('suppress')->requiresConfirmation()
                ->visible(fn (NewsletterSubscriber $record): bool => $record->status !== 'suppressed')
                ->action(function (NewsletterSubscriber $record): void {
                    abort_unless(static::canViewAny(), 403);
                    app(NewsletterSubscriptions::class)->suppress($record);
                }),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListNewsletterSubscribers::route('/')];
    }
}
