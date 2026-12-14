<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ConfirmNewsletterSubscription extends Notification
{
    public function __construct(#[\SensitiveParameter] private string $url) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('newsletter.confirm_subject'))
            ->line(__('newsletter.confirm_intro'))
            ->action(__('newsletter.confirm'), $this->url)
            ->line(__('newsletter.confirm_ignore', ['minutes' => config('newsletter.confirmation_minutes')]));
    }
}
