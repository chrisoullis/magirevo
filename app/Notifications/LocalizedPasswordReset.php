<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\ConfigurationUrlParser;
use LogicException;

class LocalizedPasswordReset extends ResetPassword
{
    protected function resetUrl($notifiable): string
    {
        $baseUrl = rtrim((string) config('app.url'), '/');
        $url = parse_url($baseUrl);

        if (empty($url['host']) || ! in_array($url['scheme'] ?? null, ['http', 'https'], true)
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
            || (app()->isProduction() && $url['scheme'] !== 'https')) {
            throw new LogicException('Password reset requires a valid application URL.');
        }

        return $baseUrl.route('password.reset', [
            'locale' => app()->getLocale(),
            'token' => $this->token,
        ], false);
    }

    protected function buildMailMessage(#[\SensitiveParameter] $url): MailMessage
    {
        if (! $this->isPrivateMailer(config('mail.default'))) {
            throw new LogicException('Password reset requires a mail transport that does not log messages.');
        }

        return (new MailMessage)
            ->subject(__('passwords.mail_subject'))
            ->greeting(__('passwords.mail_greeting'))
            ->line(__('passwords.mail_intro'))
            ->action(__('passwords.reset_button'), $url)
            ->line(trans_choice('passwords.mail_expiration', (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire')))
            ->line(__('passwords.mail_ignore'));
    }

    private function isPrivateMailer(string $name, array $visited = []): bool
    {
        $mailer = config('mail.driver') ? config('mail') : config("mail.mailers.{$name}", []);
        if (isset($mailer['url'])) {
            $mailer = (new ConfigurationUrlParser)->parseConfiguration($mailer);
            $mailer['transport'] = $mailer['driver'] ?? null;
        }
        $transport = $mailer['transport'] ?? null;

        if (in_array($name, $visited, true) || $transport === null || $transport === 'log') {
            return false;
        }

        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            return ! empty($mailer['mailers']) && collect($mailer['mailers'])
                ->every(fn (string $child): bool => $this->isPrivateMailer($child, [...$visited, $name]));
        }

        return $transport !== 'array' || ! app()->isProduction();
    }
}
