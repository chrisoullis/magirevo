<?php

namespace App\Services;

use Illuminate\Support\ConfigurationUrlParser;
use InvalidArgumentException;
use LogicException;

class NewsletterConfiguration
{
    public function canAcquire(): bool
    {
        $privacy = config('newsletter.privacy_url');
        $version = config('newsletter.notice_version');

        return config('newsletter.acquisition_enabled')
            && is_string($version) && strlen($version) <= 32 && filled($version)
            && is_string($privacy) && filter_var($privacy, FILTER_VALIDATE_URL) && parse_url($privacy, PHP_URL_SCHEME) === 'https'
            && strlen((string) config('newsletter.fingerprint_key')) >= 32
            && $this->baseUrl() !== null && $this->mailIsPrivate()
            && (! app()->isProduction() || ! $this->usesSandbox($this->mailConfiguration()));
    }

    public function canSendLive(): bool
    {
        $configuration = $this->mailConfiguration();

        $acceptableEnvironment = app()->isProduction()
            || (app()->environment('testing') && ($configuration['transport'] ?? null) === 'array');

        return config('newsletter.live_enabled') && $acceptableEnvironment
            && filled(config('newsletter.sender_details')) && $this->baseUrl() && $this->mailIsPrivate()
            && ! $this->usesSandbox($configuration)
            && in_array(config('queue.connections.'.config('queue.default').'.driver'), ['database', 'redis', 'sqs', 'beanstalkd'], true);
    }

    public function sandboxRecipient(): ?string
    {
        $configuration = $this->mailConfiguration();
        $email = config('newsletter.sandbox_recipient');

        return $this->baseUrl() && ($configuration['transport'] ?? null) === 'smtp'
            && ($configuration['host'] ?? null) === 'sandbox.smtp.mailtrap.io'
            && is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    private function usesSandbox(array $configuration): bool
    {
        return in_array($configuration['host'] ?? null, ['sandbox.smtp.mailtrap.io', 'smtp.mailtrap.io'], true);
    }

    public function link(string $name, string $locale, #[\SensitiveParameter] string $token): string
    {
        $base = $this->baseUrl() ?? throw new LogicException('Newsletter requires a valid application URL.');

        return $base.route($name, ['locale' => $locale, 'token' => $token], false);
    }

    public function baseUrl(): ?string
    {
        $value = rtrim((string) config('app.url'), '/');
        $parts = parse_url($value);
        if (! filter_var($value, FILTER_VALIDATE_URL) || empty($parts['host']) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        return in_array($parts['scheme'] ?? null, app()->isProduction() ? ['https'] : ['https', 'http'], true) ? $value : null;
    }

    public function mailIsPrivate(): bool
    {
        $config = $this->mailConfiguration();

        return in_array($config['transport'] ?? null, app()->isProduction() ? ['smtp', 'ses', 'postmark', 'resend'] : ['smtp', 'ses', 'postmark', 'resend', 'array'], true);
    }

    public function mailConfiguration(): array
    {
        $config = config('mail.mailers.'.config('mail.default'), []);
        if (isset($config['url'])) {
            try {
                $config = (new ConfigurationUrlParser)->parseConfiguration($config);
            } catch (InvalidArgumentException) {
                return [];
            }
            $config['transport'] = $config['driver'] ?? null;
        }

        return $config;
    }
}
