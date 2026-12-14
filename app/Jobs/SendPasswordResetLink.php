<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use RuntimeException;
use Throwable;

class SendPasswordResetLink implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 15;

    public function __construct(private string $email, private string $locale) {}

    public function handle(): void
    {
        $previousLocale = app()->getLocale();
        app()->setLocale($this->locale);

        try {
            // Serialize issuance and consumption on the same user row.
            DB::transaction(fn () => Password::sendResetLink([
                'email' => $this->email,
                fn ($query) => $query->lockForUpdate(),
            ]));
        } catch (Throwable) {
            // Transport diagnostics may contain the message body or SMTP credentials.
            throw new RuntimeException('Password reset email delivery failed.');
        } finally {
            app()->setLocale($previousLocale);
        }
    }
}
