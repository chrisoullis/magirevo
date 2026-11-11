<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class MealPlanShareLink extends Notification implements ShouldQueue
{
    use Queueable;

    public ?string $analyticsInteraction = null;

    public function __construct(public string $url, string $locale)
    {
        $this->analyticsInteraction = (string) Str::uuid();
        $this->afterCommit();
        $this->locale(in_array($locale, config('translatable.locales'), true) ? $locale : 'en');
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('sharing.week.mail_subject'))
            ->line(__('sharing.week.mail_line'))
            ->action(__('sharing.week.open_link'), $this->url)
            ->line(__('sharing.week.copy_warning'));
    }
}
