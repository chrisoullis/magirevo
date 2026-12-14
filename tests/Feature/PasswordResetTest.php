<?php

namespace Tests\Feature;

use App\Jobs\SendPasswordResetLink;
use App\Models\Household;
use App\Models\Recipe;
use App\Models\User;
use App\Notifications\LocalizedPasswordReset;
use App\Support\AppPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_languages_offer_password_recovery_from_login(): void
    {
        $this->get('/login')->assertOk()->assertSee('Forgot password?')->assertSee('/en/forgot-password');
        $this->get('/el/login')->assertOk()->assertSee('Ξεχάσατε τον κωδικό σας;')->assertSee('/el/forgot-password');
        $this->get('/en/forgot-password')->assertOk()->assertSee('Reset your password')->assertSee('/en/login');
        $this->get('/el/forgot-password')->assertOk()->assertSee('Επαναφορά κωδικού πρόσβασης')->assertSee('/el/login');
        $this->get('/fr/forgot-password')->assertNotFound();

        $token = str_repeat('a', 64);
        $this->get("/en/reset-password/{$token}")->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Confirm new password')->assertSee('/el/reset-password/'.$token);
        $this->get("/el/reset-password/{$token}")->assertOk()->assertSee('Επιβεβαίωση νέου κωδικού πρόσβασης');
    }

    public function test_registered_and_unknown_addresses_get_the_same_response_and_only_the_registered_user_gets_mail(): void
    {
        Notification::fake();
        config(['app.url' => 'https://kitchen.example', 'auth.passwords.users.expire' => 37]);
        $user = User::factory()->create();
        $expected = __('passwords.sent', [], 'el');

        $this->withHeaders(['Host' => 'other.example', 'X-Forwarded-Host' => 'another.example'])
            ->post('/el/forgot-password', ['email' => $user->email])
            ->assertRedirect('/el/forgot-password')->assertSessionHas('status', $expected);
        $this->post('/el/forgot-password', ['email' => 'unknown@example.test'])
            ->assertRedirect('/el/forgot-password')->assertSessionHas('status', $expected);

        Notification::assertSentTimes(LocalizedPasswordReset::class, 1);
        $notification = Notification::sent($user, LocalizedPasswordReset::class)->sole();
        $this->assertSame('el', $notification->locale);
        $this->assertTrue(Password::tokenExists($user, $notification->token));
        $mail = app()->getLocale();
        app()->setLocale('el');
        try {
            $message = $notification->toMail($user);
        } finally {
            app()->setLocale($mail);
        }

        $this->assertSame('https://kitchen.example/el/reset-password/'.$notification->token, $message->actionUrl);
        $this->assertSame('Επαναφορά κωδικού My Kitchen', $message->subject);
        $this->assertContains('Ο σύνδεσμος λήγει σε 37 λεπτά.', $message->outroLines);
        $this->assertDatabaseMissing('password_reset_tokens', ['token' => $notification->token]);
    }

    public function test_a_logging_mail_transport_cannot_expose_a_reset_link_or_the_account(): void
    {
        Exceptions::fake();
        config(['mail.default' => 'failover']);
        $user = User::factory()->create();

        $this->post('/en/forgot-password', ['email' => $user->email])
            ->assertRedirect('/en/forgot-password')->assertSessionHas('status', __('passwords.sent'));

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'Password reset queue submission failed.');
    }

    public function test_requests_are_validated_and_throttled_across_locales_and_address_casing(): void
    {
        Queue::fake();
        $this->post('/el/forgot-password', ['email' => 'invalid'])->assertSessionHasErrors([
            'email' => 'Εισαγάγετε μια έγκυρη διεύθυνση email.',
        ]);
        Queue::assertNothingPushed();

        foreach (['en', 'el', 'en'] as $locale) {
            $this->post("/{$locale}/forgot-password", ['email' => 'someone@example.test'])->assertRedirect();
        }

        $this->post('/el/forgot-password', ['email' => 'SOMEONE@example.test'])
            ->assertTooManyRequests()->assertHeader('Retry-After')->assertSee(__('passwords.throttled', [], 'el'));
        Queue::assertPushed(SendPasswordResetLink::class, 3);

        for ($i = 0; $i < 10; $i++) {
            $this->post('/en/reset-password', ['token' => 'invalid'])->assertRedirect();
        }

        $this->post('/el/reset-password', ['token' => 'invalid'])->assertTooManyRequests();
    }

    public function test_reset_hashes_the_password_preserves_the_account_and_revokes_sessions(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create();
        $role = Role::findOrCreate(AppPermissions::MEMBER, 'web');
        $user->assignRole($role);
        $recipe = Recipe::factory()->create();
        $user->favoriteRecipes()->attach($recipe);
        $household = Household::factory()->ownedBy($user)->create();
        $entitlement = $user->entitlement->id;
        $oldRememberToken = $user->getRememberToken();

        $otherUser = User::factory()->create();
        DB::table('sessions')->insert([
            ['id' => 'member-device', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
            ['id' => 'other-device', 'user_id' => $otherUser->id, 'payload' => '', 'last_activity' => time()],
        ]);

        $token = Password::createToken($user);
        $this->post('/el/reset-password', $this->credentials($user, $token))
            ->assertRedirect('/el/login')->assertSessionHas('status', __('passwords.reset', [], 'el'));
        $this->assertGuest();

        $updated = $user->fresh();
        $this->assertTrue(Hash::check('new password', $updated->password));
        $this->assertNotSame('new password', $updated->password);
        $this->assertNotSame($oldRememberToken, $updated->getRememberToken());
        $this->assertEquals($user->email_verified_at, $updated->email_verified_at);
        $this->assertTrue($updated->hasRole($role));
        $this->assertTrue($updated->favoriteRecipes()->whereKey($recipe->id)->exists());
        $this->assertTrue($updated->households()->whereKey($household->id)->exists());
        $this->assertSame($entitlement, $updated->entitlement->id);
        $this->assertDatabaseMissing('sessions', ['id' => 'member-device']);
        $this->assertDatabaseHas('sessions', ['id' => 'other-device']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

        $this->post('/en/reset-password', $this->credentials($user, $token))->assertSessionHasErrors('email');
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/el/login', ['email' => $user->email, 'password' => 'new password'])->assertRedirect('/el');
        $this->assertAuthenticatedAs($updated);
    }

    public function test_passwords_that_look_like_hashes_are_treated_as_plaintext(): void
    {
        $user = User::factory()->create();
        $newPassword = Hash::make('another password');
        $token = Password::createToken($user);

        $this->post('/en/reset-password', [
            ...$this->credentials($user, $token),
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])->assertRedirect('/en/login');

        $this->assertTrue(Hash::check($newPassword, $user->fresh()->password));
    }

    public function test_invalid_expired_and_unconfirmed_resets_do_not_change_the_password(): void
    {
        $user = User::factory()->unverified()->create();
        $other = User::factory()->create();
        $token = Password::createToken($user);

        $this->post('/en/reset-password', $this->credentials($user, str_repeat('a', 64)))->assertSessionHasErrors('email');
        $this->post('/en/reset-password', $this->credentials($other, $token))->assertSessionHasErrors('email');
        $this->post('/el/reset-password', [...$this->credentials($user, $token), 'password_confirmation' => 'different'])
            ->assertSessionHasErrors('password')->assertSessionMissing('_old_input.token')
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
        $this->post('/en/reset-password', [...$this->credentials($user, $token), 'password' => ['invalid']])
            ->assertSessionHasErrors('password');
        $this->assertTrue(Password::tokenExists($user, $token));

        $this->travel((int) config('auth.passwords.users.expire') + 1)->minutes();
        $this->post('/en/reset-password', $this->credentials($user, $token))->assertSessionHasErrors('email');
        $this->assertSame($user->password, $user->fresh()->password);
    }

    public function test_recovery_is_guest_only_and_posts_use_csrf_protection(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $token = Password::createToken($user);
        $this->actingAs($user)->get('/en/forgot-password')->assertRedirect();
        $this->post('/en/forgot-password', ['email' => $user->email])->assertRedirect();
        $this->post('/en/reset-password', $this->credentials($user, $token))->assertRedirect();
        Queue::assertNothingPushed();
        $this->assertTrue(Password::tokenExists($user, $token));

        Auth::forgetGuards();
        // Laravel skips CSRF checks in the testing environment. Exercise the real middleware.
        $this->app->instance('env', 'local');
        $this->post('/en/forgot-password', ['email' => $user->email])->assertStatus(419);
        $this->post('/en/reset-password', $this->credentials($user, $token))->assertStatus(419);
        $this->withSession(['_token' => 'valid-csrf-token'])->post('/en/forgot-password', [
            'email' => $user->email,
            '_token' => 'valid-csrf-token',
        ])->assertRedirect('/en/forgot-password');
        Queue::assertPushed(SendPasswordResetLink::class);
    }

    private function credentials(User $user, string $token): array
    {
        return [
            'email' => $user->email,
            'token' => $token,
            'password' => 'new password',
            'password_confirmation' => 'new password',
        ];
    }
}
