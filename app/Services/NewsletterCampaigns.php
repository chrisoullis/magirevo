<?php

namespace App\Services;

use App\Models\EditorialArticle;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterCampaignItem;
use App\Models\NewsletterSubscriber;
use App\Models\Recipe;
use App\Models\RecipeTip;
use App\Models\User;
use App\Support\AppPermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class NewsletterCampaigns
{
    public const ITEM_TYPES = ['recipe_id' => Recipe::class, 'editorial_article_id' => EditorialArticle::class, 'recipe_tip_id' => RecipeTip::class];

    public function __construct(private NewsletterConfiguration $configuration, private AuditLogger $audit, private EditorialPublishingService $editorial) {}

    public function save(User $actor, NewsletterCampaign $campaign, array $data): NewsletterCampaign
    {
        $this->authorize($actor, AppPermissions::NEWSLETTER_COMPOSE);

        $rules = [
            'name' => ['required', 'string', 'max:150'],
            'scheduled_at' => ['nullable', 'date'],
            'copy' => ['array:en,el'],
            'copy.*' => ['array:subject,preheader,intro,outro'],
            'copy.*.subject' => ['nullable', 'string', 'max:150', 'not_regex:/[\r\n]/'],
            'copy.*.preheader' => ['nullable', 'string', 'max:200'],
            'copy.*.intro' => ['nullable', 'string', 'max:1500'],
            'copy.*.outro' => ['nullable', 'string', 'max:1500'],
            'items' => ['array', 'max:30'],
            'items.*.type' => ['required', 'in:'.implode(',', array_keys(self::ITEM_TYPES))],
            'items.*.id' => ['required', 'integer'],
        ];
        $validated = Validator::make($data, $rules)->validate();

        return DB::transaction(function () use ($actor, $campaign, $validated): NewsletterCampaign {
            if ($campaign->exists) {
                $campaign = NewsletterCampaign::query()->lockForUpdate()->findOrFail($campaign->id);
                abort_unless($campaign->status === 'draft', 409);
                abort_unless((int) $campaign->author_id === (int) $actor->id, 403);
            } else {
                $campaign->author_id = $actor->id;
            }

            $campaign->fill(Arr::only($validated, ['name', 'scheduled_at']));
            $campaign->copy = $validated['copy'] ?? [];
            $campaign->save();

            $campaign->items()->delete();
            $seen = [];
            foreach ($validated['items'] ?? [] as $position => $item) {
                $identity = $item['type'].':'.$item['id'];
                if (isset($seen[$identity])) {
                    throw ValidationException::withMessages(['items' => __('newsletter.duplicate_item')]);
                }
                $seen[$identity] = true;
                $reference = new NewsletterCampaignItem([$item['type'] => $item['id'], 'sort_order' => $position]);
                if (! $this->referenceSnapshot($reference, 'en') || ! $this->referenceSnapshot($reference, 'el')) {
                    throw ValidationException::withMessages(['items' => __('newsletter.unavailable_item')]);
                }
                $campaign->items()->save($reference);
            }

            return $campaign;
        });
    }

    public function transition(User $actor, NewsletterCampaign $campaign, string $next): void
    {
        $permission = match ($next) {
            'review' => AppPermissions::NEWSLETTER_COMPOSE,
            'approved', 'draft' => AppPermissions::NEWSLETTER_APPROVE,
            'paused', 'cancelled' => AppPermissions::NEWSLETTER_RELEASE,
            default => abort(422),
        };
        $this->authorize($actor, $permission);

        DB::transaction(function () use ($actor, $campaign, $next): void {
            $campaign = NewsletterCampaign::query()->lockForUpdate()->findOrFail($campaign->id);

            $sources = match ($next) {
                'review' => ['draft'],
                'approved', 'draft' => ['review'],
                'paused' => ['scheduled', 'sending'],
                'cancelled' => ['review', 'approved', 'scheduled', 'paused'],
            };
            abort_unless(in_array($campaign->status, $sources, true), 409);

            if ($next === 'review') {
                abort_unless((int) $campaign->author_id === (int) $actor->id, 403);
                $this->snapshot($campaign, true);
            }

            if ($next === 'approved') {
                abort_if((int) $campaign->author_id === (int) $actor->id, 403);
                $campaign->approved_snapshot = $this->snapshot($campaign, true);
                $campaign->approved_by = $actor->id;
                $campaign->send_key = (string) Str::uuid();
            }

            $campaign->status = $next;
            $campaign->save();
            if ($next === 'cancelled') {
                $campaign->deliveries()->where('status', 'queued')->update(['status' => 'skipped', 'updated_at' => now()]);
            }
            $this->audit->record('newsletter.campaign_'.$next, ['campaign_id' => $campaign->id]);
        });
    }

    public function authorizeRelease(User $actor, NewsletterCampaign $campaign, string $sendKey): void
    {
        $this->authorize($actor, AppPermissions::NEWSLETTER_RELEASE);
        abort_unless($this->configuration->canSendLive(), 403);

        DB::transaction(function () use ($actor, $campaign, $sendKey): void {
            $campaign = NewsletterCampaign::query()->lockForUpdate()->findOrFail($campaign->id);
            abort_unless(in_array($campaign->status, ['approved', 'paused'], true) && hash_equals((string) $campaign->send_key, $sendKey), 409);

            if (! $this->approvedReferencesAreCurrent($campaign)) {
                throw ValidationException::withMessages(['send_key' => __('newsletter.unavailable_item')]);
            }

            $campaign->forceFill([
                'status' => 'scheduled', 'authorized_at' => $campaign->authorized_at ?? now(),
                'release_authorized_by' => $actor->id, 'scheduled_at' => $campaign->scheduled_at ?? now(),
            ])->save();
            $this->audit->record('newsletter.release_authorized', ['campaign_id' => $campaign->id]);
        });
    }

    public function snapshot(NewsletterCampaign $campaign, bool $requireComplete = false): array
    {
        $items = $campaign->items()->orderBy('sort_order')->get();
        if ($requireComplete && $items->isEmpty()) {
            throw ValidationException::withMessages(['items' => __('newsletter.unavailable_item')]);
        }

        $snapshot = [];
        foreach (config('translatable.locales') as $locale) {
            $copy = $campaign->copy[$locale] ?? [];
            if ($requireComplete && (blank($copy['subject'] ?? null) || blank($copy['preheader'] ?? null))) {
                throw ValidationException::withMessages(['copy.'.$locale.'.subject' => __('editorial.incomplete_translation')]);
            }

            $localizedItems = [];
            foreach ($items as $item) {
                $reference = $this->referenceSnapshot($item, $locale);
                if (! $reference && $requireComplete) {
                    throw ValidationException::withMessages(['items' => __('newsletter.unavailable_item')]);
                }
                if ($reference) {
                    $localizedItems[] = $reference;
                }
            }

            $snapshot[$locale] = ['copy' => $copy, 'items' => $localizedItems];
        }

        return $snapshot;
    }

    public function approvedReferencesAreCurrent(NewsletterCampaign $campaign): bool
    {
        $approved = $campaign->approved_snapshot;
        if (! $approved || ! $campaign->approved_by || ! $campaign->send_key) {
            return false;
        }

        $current = $this->snapshot($campaign);
        foreach (config('translatable.locales') as $locale) {
            $references = $approved[$locale]['items'] ?? [];
            if ($references === [] || $this->identities($references) !== $this->identities($current[$locale]['items'])) {
                return false;
            }
        }

        return true;
    }

    public function eligibleSubscribers(NewsletterCampaign $campaign): Builder
    {
        return NewsletterSubscriber::query()->where('status', 'confirmed')->whereNotNull('email')
            ->where('confirmed_at', '<=', $campaign->authorized_at ?? now());
    }

    private function identities(array $items): array
    {
        return array_map(fn (array $item): array => [
            $item['type'], $item['id'], $item['revision'], $item['url'], $item['image'] ?? null,
        ], $items);
    }

    private function referenceSnapshot(NewsletterCampaignItem $item, string $locale): ?array
    {
        $base = $this->configuration->baseUrl();
        if ($base === null) {
            return null;
        }

        if ($item->recipe_id) {
            $model = Recipe::published()->with('translations')->find($item->recipe_id);
            $copy = $model?->translate($locale, false);

            return $this->card('recipe', $model?->id, $model?->current_revision_id, $copy?->title, $copy?->summary,
                $copy?->slug ? $base.route('recipes.show', ['locale' => $locale, 'slug' => $copy->slug], false) : null);
        }

        if ($item->editorial_article_id) {
            $model = EditorialArticle::published()->with('translations')->find($item->editorial_article_id);
            $copy = $model?->translate($locale, false);

            $card = $this->card('article', $model?->id, $model?->edit_version, $copy?->title, $copy?->excerpt,
                $copy?->slug ? $base.route('articles.show', ['locale' => $locale, 'slug' => $copy->slug], false) : null);
            $hero = $card && $model->hero_media_id ? $this->editorial->publicHero($model->hero_media_id) : null;
            if ($hero) {
                $path = $hero->publicUrl();
                if (str_starts_with($path, '/')) {
                    $card['image'] = $base.$path;
                    $card['alt'] = $copy->hero_alt;
                }
            }

            return $card;
        }

        $model = RecipeTip::published()->with('translations')->find($item->recipe_tip_id);
        $recipe = $model?->recipes()->published()->whereRaw('recipe_tip_links.recipe_revision_id IS NOT DISTINCT FROM recipes.current_revision_id')
            ->with('translations')->first();
        $slug = $recipe?->translate($locale, false)?->slug;
        $copy = $model?->translate($locale, false);

        return $this->card('tip', $model?->id, $model?->edit_version, $copy?->heading, $copy?->body,
            $slug ? $base.route('recipes.show', ['locale' => $locale, 'slug' => $slug], false).'#editorial-tips-title' : null);
    }

    private function card(string $type, ?int $id, ?int $revision, ?string $title, ?string $excerpt, ?string $url): ?array
    {
        if (! $id || blank($title) || ! $url) {
            return null;
        }

        return ['type' => $type, 'id' => $id, 'revision' => $revision, 'title' => $title, 'excerpt' => Str::limit((string) $excerpt, 280), 'url' => $url];
    }

    private function authorize(User $actor, string $permission): void
    {
        abort_unless($actor->isStaff() && $actor->can($permission), 403);
    }
}
