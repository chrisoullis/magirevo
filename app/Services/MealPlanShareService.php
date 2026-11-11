<?php

namespace App\Services;

use App\Models\MealPlan;
use App\Models\MealPlanShare;
use App\Models\User;
use App\Notifications\MealPlanShareLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MealPlanShareService
{
    public function __construct(private MealPlanService $plans, private AuditLogger $audit) {}

    /** @return array{share: MealPlanShare, token: string} */
    public function create(User $actor, MealPlan $plan, string $locale, bool $includeServings = false, ?string $expectedPreviewHash = null): array
    {
        Gate::forUser($actor)->authorize('update', $plan);
        $key = 'meal-plan-share:create:'.$actor->getKey();
        if (RateLimiter::tooManyAttempts($key, 8)) {
            throw ValidationException::withMessages(['share' => __('sharing.week.too_many')]);
        }
        RateLimiter::hit($key, 3600);

        [$share, $plain] = DB::transaction(function () use ($actor, $plan, $locale, $includeServings, $expectedPreviewHash): array {
            $lockedPlan = MealPlan::query()->lockForUpdate()->findOrFail($plan->getKey());
            // Planner additions serialize on the plan row; this share lock also blocks concurrent
            // edits/deletes to the currently pinned entries until the immutable snapshot is saved.
            $lockedPlan->entries()->orderBy('id')->sharedLock()->get(['id']);
            $payload = $this->preview($actor, $lockedPlan, $locale, $includeServings);
            $currentHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
            if ($expectedPreviewHash === null || ! hash_equals($expectedPreviewHash, $currentHash)) {
                throw ValidationException::withMessages(['share' => __('sharing.week.changed')]);
            }
            $plain = Str::random(64);
            $share = MealPlanShare::query()->create([
                'meal_plan_id' => $lockedPlan->getKey(), 'created_by' => $actor->getKey(),
                'week_start' => $lockedPlan->week_start->toDateString(), 'locale' => $locale,
                'timezone' => config('app.timezone', 'UTC'), 'snapshot_payload' => $payload,
                'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addDays(config('sharing.week_expiry_days', 7)),
            ]);

            return [$share, $plain];
        });
        app(AnalyticsTracker::class)->operational('weekly_plan_share_link_created', 'share_link');
        $this->audit->record('meal_plan_snapshot_shared', ['share_id' => $share->getKey(), 'meal_plan_id' => $plan->getKey()]);

        return ['share' => $share, 'token' => $plain];
    }

    public function preview(User $actor, MealPlan $plan, string $locale, bool $includeServings = false): array
    {
        Gate::forUser($actor)->authorize('update', $plan);
        $days = [];
        foreach ($this->plans->weekView($actor, $plan, $locale) as $date => $meals) {
            foreach ($meals as $meal => $entries) {
                foreach ($entries as $entry) {
                    $public = ($entry['public'] ?? false) && $entry['available'] && filled($entry['url']) && filled($entry['title']);
                    $days[$date][] = array_filter([
                        'meal' => (string) $meal,
                        'name' => $public ? (string) $entry['title'] : __('sharing.week.private_meal'),
                        'url' => $public ? url($entry['url']) : null,
                        'servings' => $includeServings ? (int) $entry['servings'] : null,
                    ], fn ($value) => $value !== null);
                }
            }
        }

        if ($days === []) {
            throw ValidationException::withMessages(['share' => __('sharing.week.empty')]);
        }

        return [
            'week_start' => $plan->week_start->toDateString(),
            'week_end' => $plan->week_start->addDays(6)->toDateString(),
            'days' => $days,
        ];
    }

    public function redeem(string $token): ?MealPlanShare
    {
        if (strlen($token) !== 64 || RateLimiter::tooManyAttempts('meal-plan-share:view:'.request()->ip(), 60)) {
            return null;
        }
        RateLimiter::hit('meal-plan-share:view:'.request()->ip(), 60);
        $share = MealPlanShare::query()->where('token_hash', hash('sha256', $token))->first();
        if ($share === null || $share->revoked_at !== null || $share->expires_at->isPast()) {
            return null;
        }
        $tracker = app(AnalyticsTracker::class);
        $openKey = 'analytics:week-open:'.hash_hmac('sha256', $share->token_hash.'|'.(request()->hasSession() ? session()->getId() : ''), config('app.key'));
        if ($tracker->humanRequest() && ! RateLimiter::tooManyAttempts($openKey, 1)) {
            RateLimiter::hit($openKey, 1800);
            $tracker->operational('weekly_plan_share_link_opened_authorized', 'share_link');
        }
        $share->increment('access_count', 1, ['last_accessed_at' => now()]);
        $this->audit->record('meal_plan_snapshot_viewed', ['share_id' => $share->getKey()]);

        return $share;
    }

    public function revoke(User $actor, MealPlanShare $share): void
    {
        $plan = $share->plan;
        $createdByActor = (int) $share->created_by === (int) $actor->getKey();
        abort_unless($createdByActor || $plan !== null, 404);
        if (! $createdByActor && $plan !== null) {
            Gate::forUser($actor)->authorize('update', $plan);
        }
        $changed = MealPlanShare::query()->whereKey($share->getKey())->whereNull('revoked_at')->update(['revoked_at' => now()]);
        if ($changed) {
            app(AnalyticsTracker::class)->operational('weekly_plan_share_link_revoked', 'share_link');
        }
        $this->audit->record('meal_plan_snapshot_revoked', ['share_id' => $share->getKey()]);
    }

    public function emailLink(User $actor, MealPlanShare $share, string $token, string $email, string $locale): void
    {
        abort_unless((int) $share->created_by === (int) $actor->getKey()
            && hash_equals($share->token_hash, hash('sha256', $token))
            && $share->revoked_at === null && $share->expires_at->isFuture(), 404);
        $email = mb_strtolower(trim($email));
        validator(['email' => $email], ['email' => ['required', 'email:rfc', 'max:254']])->validate();
        $key = 'meal-plan-share:email:'.$actor->getKey();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw ValidationException::withMessages(['shareEmail' => __('sharing.week.too_many')]);
        }
        RateLimiter::hit($key, 3600);
        $url = route('sharing.week.show', ['locale' => $share->locale]).'#'.$token;
        Notification::route('mail', $email)->notify(new MealPlanShareLink($url, $locale));
        app(AnalyticsTracker::class)->operational('weekly_plan_share_email_requested', 'email');
        $this->audit->record('meal_plan_snapshot_emailed', ['share_id' => $share->getKey()]);
    }
}
