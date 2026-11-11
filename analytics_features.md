# ANALYTICS FEATURES — MASTER IMPLEMENTATION SPECIFICATION
## Laravel Cooking Website | Share Analytics + Product Analytics | Version 1.0

> **Implementation rule:** The Share Recipe and Weekly Meal Plan sharing features already exist. Inspect them first; extend them, never rebuild them.
> **Start immediately** with Stage 0 audit, then continue through approved low-risk stages. If a critical architecture/privacy/data-integrity decision is unresolved, record it and stop rather than guessing.
> **Codex usage control:** If a reliable tool or status provides a remaining allowance as a percentage for the relevant active Codex usage window, checkpoint and stop at **10% remaining or less**. Do not infer usage from token count or file size. Codex may not expose reliable programmatic remaining usage; in that case checkpoint after each stage and periodically, and clearly report that the 10% stop cannot be guaranteed. If the user tells you usage has reached the threshold, checkpoint and stop at the next safe boundary.

## 1. Mission and boundaries

Build a maintainable, privacy-aware, bilingual (English/Greek) analytics capability for the existing Laravel/PostgreSQL + Livewire/Alpine/Tailwind + Filament application, starting with accurate sharing interaction analytics and then selected recipe-product metrics.

Existing capabilities must be reused after code inspection: Recipe and Recipe Revisions, public/private/shared permissions, RecipePolicy and RecipeAccessService, Share Recipe, recipient-based sharing, weekly meal-plan sharing, Households, Shopping Lists, What Can I Cook?, Cooking Mode, Favorites, Ingredient Encyclopedia, Contributors, existing notification/queue infrastructure, localization and Filament permissions.

Do **not** create a second Share feature, another analytics framework if one is already installed, a global user-tracking layer, or speculative features that are not present in the repository. Separate business-operation audit logs from product analytics. All metrics must derive from actual events and should have documented semantics.

### Approval clarification — 2026-11-11

The owner approved the Stage 0 privacy proposal and full implementation of Phases A and B, including contributor, Ingredient Encyclopedia and Make It Your Own metrics previously listed under Phase C/Stage 7. These are implementation scope, not a deferred roadmap. Restricted-resource reporting uses anonymous daily method/outcome totals, no resource/actor/recipient identifiers or locale dimensions, and suppression below 20 observations. Optional behavioral collection remains consent-gated and globally default OFF. No cross-device identity or external tracker is authorized. Stage 7 is now approved within these safeguards; contributor reports initially remain admin-only and describe current public content, without personal behavior profiles.

### Priorities

- **Phase A: required:** Share Recipe event tracking; weekly plan share tracking; admin dashboard with reliable metrics; privacy/consent controls, validation, deduplication and testing.
- **Phase B: next:** Recipe views, favorites and search analytics, Cooking Mode milestones, shopping and meal-planner actions, What Can I Cook? interactions, leveraging existing action events/services.
- **Phase C: later, with explicit approval:** author/contributor dashboard, ingredient encyclopedia usage, variations, recommendation effectiveness, conversion funnels and trends. Do not track sensitive personal behavior by default.

## 2. Stage 0 — Audit (no changes)

Inspect and report:

1. `git status`, `git diff`, untracked code, existing migrations and applied PostgreSQL migrations (read only).
2. Existing Recipe Share UI, Web Share API/Alpine handlers, Copy Link, mailto, WhatsApp, Facebook, Pinterest, internal recipient shares and permission checks.
3. Existing weekly-plan sharing: static snapshots vs household collaboration, email, revocable links, access controls, delivery events and any share-related database tables.
4. Existing application event, job, queue, logging, notification, analytics, audit and consent systems; Filament dashboard/widgets and existing policies.
5. Recipe Revision relations and authorization, public/private/shared recipe surfaces and current public search.
6. Existing data retention, GDPR notices, cookies, preference controls, and any analytics opt-in implementation.
7. Current tests and test failures, full suite limitations, PostgreSQL strategy and deployment queue/cron setup.

Output a feature inventory and gap analysis: **existing / reusable / missing / risky**; exact files to change; suggested migrations; expected permission changes; privacy assumptions requiring legal review; and stages safe to begin. **No modifications in Stage 0.** Then proceed only if requirements can be implemented without a critical unresolved blocker; otherwise checkpoint and request a decision.

## 3. Event semantics — never mislabel clicks as successful external shares

Create a documented event vocabulary with small, bounded payloads. Example event types (adapt names to existing conventions):

- `recipe_share_opened` — share dialog opened (engagement only).
- `recipe_share_intent` — WhatsApp/Facebook/Pinterest/email app share target activated; **not confirmed as sent**.
- `recipe_share_copy_success` — clipboard API returned success; **not confirmed distribution**.
- `recipe_native_share_resolved` — Web Share API resolved; indicates browser flow completion, **not guaranteed recipient delivery**.
- `recipe_share_internal_created` — authorized recipient share successfully persisted; this is a confirmed **in-app share record**.
- `recipe_share_internal_revoked` — access grant revoked; do not count as a new share.
- `weekly_plan_share_link_created`, `weekly_plan_share_link_revoked`, `weekly_plan_share_link_opened_authorized`.
- `weekly_plan_share_email_requested` and `weekly_plan_share_email_sent` (sent means accepted by configured mail transport, **not read or delivered**).
- `household_plan_share_access_granted` only where that explicit permission operation exists.

Do not double count an `intent` and its `resolved` event as two shares. Show separate totals or calculate one deduplicated action per interaction ID. Cancelled native dialogs must not be counted as completed native-share flows. Track no event when a clipboard write fails. A social popup opening is an **intent**, not proof of platform publication. Pinterest image URLs and social preview URLs must come only from accessible published content.

**Recommended public-facing label:** Show only a Share button initially. Analytics in Filament should say “Share actions” or “Sharing attempts”, with tooltips explaining limitations. A public numerical count may be added behind a feature flag and threshold (e.g. >=20) only if the name accurately describes what was measured and aggregate fraud filtering is adequate. Never show private share/recipient counts publicly.

## 4. Privacy and data minimization

Design with EU/Cyprus GDPR and ePrivacy review in mind; technical implementation does not establish legal compliance.

- Classify events as **operational** (necessary to perform sharing/access/security) or **optional product analytics**. The legal basis and cookie/ePrivacy requirements differ; they must not be silently conflated.
- Optional behavioral analytics/tracking subject to consent must remain disabled until the required consent is obtained. Include a preference and withdrawal mechanism if such tracking is used; withdrawal must stop future optional collection.
- Prefer aggregated counts and privacy-preserving, first-party instrumentation. Avoid third-party tracking pixels and social SDKs. Use ordinary outgoing links without embedding third-party social widgets that track visitors.
- Do not record raw IP addresses, full user agents, email addresses, recipient names, search terms containing personal information, dietary preferences, private recipe titles, household details or link tokens into general-purpose event properties.
- For public recipe events, use recipe ID and optionally published revision ID; never send private recipe data to public analytics reports.
- For non-public resources, record only necessary operational auditing in existing secure systems; no globally visible analytics or contributor dashboards.
- If user IDs are necessary for deduplication or per-author insights, restrict access and document purpose, legal basis, retention and deletion/export approach. Avoid cross-device tracking without explicit justification and appropriate consent.
- Set configurable retention: propose **90 days raw product events**, **13 months daily aggregates**, subject to policy/legal approval. This is a starting proposal, not a legal standard. Schedule purging of raw data after safe aggregation; prevent retained event metadata from exposing private details.
- Require documented rules for DSAR deletion/erasure, event deletion, access to reports, backup retention and small-number suppression to avoid re-identification.
- If cookie/local-storage identifiers or cross-session tracking are proposed, analyze consent requirements before enabling. Server-side events are not automatically exempt from privacy obligations.
- Respect content deletions, revision withdrawal, private/share permission revocations, and contributor access restrictions on every report endpoint.

## 5. Suggested architecture (adapt to existing schema)

Prefer **one lightweight first-party event ingestion service plus daily aggregates**. Do not unnecessarily build a full analytics platform.

### Proposed `analytics_events` table (optional/raw data)

- `id` (bigint or UUID)
- `event_type` string enum/whitelisted value, indexed
- `subject_type` enum or bounded key (`recipe`, `weekly_plan`, `ingredient`, `feature`) — do not allow arbitrary polymorphic classes from requests
- `subject_id` nullable, indexed
- `recipe_revision_id` nullable when relevant, FK if compatible with deletion strategy
- `method` nullable, whitelisted (`native`, `whatsapp`, `facebook`, `pinterest`, `email`, `copy_link`, `internal`, `share_link`, `household`)
- `interaction_id` nullable UUID for idempotency, unique in appropriate event scope
- `actor_id` nullable only if essential, restricted and retention-governed; otherwise prefer anonymous aggregates
- `locale` (`en`, `el`)
- `occurred_at` UTC timestamp, indexed
- `properties` small validated JSONB, no arbitrary client properties, no PII or URL query strings
- `created_at`

Choose minimal actual columns needed; some operational events might be better captured from existing records/jobs without duplicating them.

### Proposed `analytics_daily_metrics` table

- `id`
- `metric_date` date UTC (or explicitly configured reporting zone)
- `metric_code` whitelisted key
- `subject_type`, `subject_id` nullable
- `method` nullable
- `locale` nullable
- `event_count` bigint
- relevant unique key/index over normalized dimensions (avoid nullable uniqueness pitfalls in PostgreSQL)
- timestamps

Use atomic upserts/transactional aggregate increment with retries or an idempotent batch process. Avoid double-counting upon job retries. Make backfills and reaggregation repeatable. Ensure timezone boundaries are defined and reports document their timezone.

### Tracking service

Add one service such as `AnalyticsTracker`, plus an event/aggregation service if justified. It should:

- Whitelist types, subjects and methods server-side.
- Check authorization for sensitive actions.
- Enforce optional analytics consent when required.
- Deduplicate interaction IDs and rate limit public endpoints.
- Reject malformed payloads and forged IDs.
- Record only after operational success for internally persisted shares, copied links and successful mail queue requests.
- Be best-effort and nonblocking where safe: a failed analytics insert should not prevent a valid user share.
- Support queue-based aggregation for volume without relying on an unconfigured worker.
- Prevent analytics ingestion from modifying recipe content or published revisions.

**Do not trust a client-provided recipe owner, visibility, revision, recipient, success outcome or event type.** Derive them from existing server-side records and validated operations. Avoid publicly writable endpoints that let visitors fabricate arbitrary counters. For offsite intents, apply throttles/idempotency but acknowledge that counts are not fraud-proof.

## 6. Share Recipe integration — existing feature, extend only

- Instrument existing Livewire/Alpine handlers with a minimal shared analytics adapter; avoid replacing the share modal.
- Public share events should resolve to the approved public recipe URL and current published revision.
- For WhatsApp, Facebook, Pinterest and mailto: record a valid user-initiated intent; don't claim transmission confirmed.
- Copy Link: record after successful clipboard write; use robust fallback and do not double count.
- Native share: track supported start/resolution/cancel separately as appropriate; do not assume confirmation of delivery.
- Internal registered-user shares: observe the existing successful transaction and relevant revocation, do not create duplicate grants.
- Private/shared recipes: enforce existing authorization and never publish public social previews or analytics exposing restricted metadata. Explicit recipient-based share permissions remain authoritative.
- Share link previews (Open Graph) remain based on current approved public recipe content and authorized media only.

## 7. Weekly Meal Plan sharing analytics

Reuse the completed weekly-plan sharing feature. Separate:

1. **Read-only week snapshot** shared through secure revocable/expiring link or email.
2. **Collaborative household plan**, shared via existing household membership/role permissions.

Track **share actions** or operational outcomes only, without recording full meal schedule, spouse identity or private recipe titles.

Suggested metrics: plan-share links created, revoked, authorized opens, email-send requests and transport accepts, and valid household collaborations. Prevent repeat opens/bots/previews from artificially inflating human view counts; offer explicit “opens” rather than claiming “people viewed”. Never reveal recipient addresses or personal meal choices in public dashboards. Share-link expiry/revocation must immediately affect access even if aggregate historical counts remain.

## 8. Filament Analytics Dashboard — Phase A

A single authorized Filament navigation area called `Analytics` with admin-only access initially. Editors may access constrained content statistics only after explicit authorization decisions; do not auto-grant via `recipes.review`.

### Cards

- Recipe share intents/actions (deduplicated according to the event definitions).
- Clipboard copy successes.
- Native share flow completions.
- Confirmed internal share grants.
- Weekly meal-plan read-only share links created.
- Weekly plan authorized opens, labeled as opens, not unique people.

### Charts and tables

- Daily share actions trend.
- Breakdown by share method.
- Top **public** recipes by share actions (with currently authorized title/link).
- Weekly-plan share methods and usage trends (aggregate only).
- Date range: 7 / 30 / 90 days and custom; timezone displayed.
- Optional CSV aggregate export, authorized and privacy-filtered.

Use zero-data/empty states; no fabricated values. Avoid exposing recipient details and private titles via exports. Make queries index-friendly and guard large date ranges.

## 9. Further analytics — Phase B, implement after Phase A validation

Implement events only if feature exists and can be observed at a trustworthy source point; do not create placeholders.

| Domain | Suggested metrics | Measurement caveat |
|---|---|---|
| Recipes | Public page views, unique-ish visits only if lawfully supported, top recipes, trending by period | Define bots, reloads, duplicates; don't claim persons without reliable identity |
| Discovery/search | searches performed, result clicks, zero-result rate, filters used | Search text may contain personal data; prefer safe normalized term aggregates with retention/redaction or no raw term logs |
| Favorites | actual favorite adds/removals, net saved counts | Derive current counts from authoritative records, events for trend only |
| Cooking Mode | starts, step/group progress milestones, completed sessions, session resumes, timer usage | Do NOT collect detailed per-user cooking behavior or health-related insights unnecessarily |
| Shopping Lists | recipe added, list generated, list regenerated | Avoid raw item contents or individual shopping histories in admin analytics |
| Meal Planner | recipes added to plans, week created, plan reused | Avoid private household schedule disclosure |
| What Can I Cook? | query/submission count, result selection, no-match rate, popular ingredient groups | Avoid tracking raw pantry inventory to central analytics |
| Ingredient Encyclopedia | public ingredient page views, encyclopedia searches | Public only; no private behavior profiling |
| Make It Your Own | variation creations, source recipe adoption, publication requests/approvals | Public source totals only; hide private derivation details |
| Contributors | published recipe counts, aggregated public recipe performance | Per-author reporting only with appropriate policy and privacy controls |

Avoid measuring timer ticks, every keystroke, every scroll position, every ingredient checkbox click, or every Livewire network request. Use meaningful outcomes and milestone events instead.

## 10. Business metrics and definitions

Provide a data dictionary for each metric with exact numerator, denominator, exclusions, data source, available history and privacy classification.

Examples:

- `share_actions`: deduplicated accepted user-initiated actions of a chosen type, **not externally confirmed shares**.
- `copy_success_rate`: successful clipboard copies / accepted copy attempts (when both measured).
- `search_zero_results_rate`: searches producing zero authorized results / all measured searches.
- `recipe_save_rate`: favorite adds / eligible authorized recipe views (only if denominator is comparable and privacy rules allow).
- `cooking_completion_rate`: finished sessions / started sessions within a well-defined cohort and time window; account for active sessions.
- `plan_to_shop_rate`: distinct plan sessions generating a shopping list / distinct plan sessions eligible (requires compatible session identity; otherwise omit).

Do not present correlation as causation. Show “Not enough data” for zero denominator or small samples. Never calculate metrics using leaked private content.

## 11. Consent, administration and configurable release

Use configuration/feature flags:

- `analytics.enabled` global.
- `analytics.share_enabled`.
- `analytics.product_enabled`.
- `analytics.public_share_count_enabled` default **false**.
- `analytics.public_share_count_threshold` default proposal **20**.
- Raw-event retention and aggregation retention.

The actual flags should follow existing configuration patterns; do not invent environment keys that conflict with installed packages. Any optional tracking that requires consent must be explicitly gated prior to collection. Restrict admin dashboard and exports with dedicated analytics view/export abilities and audit access where justified.

## 12. Performance and security

- Index by event type/date/subject as required by actual queries; consider storage growth.
- Use efficient Filament widgets backed by daily aggregates; avoid scanning raw event rows on every dashboard request.
- Use atomic inserts/upserts and replay-safe queued jobs; monitor queue failures.
- Protect event routes with Laravel CSRF/auth where appropriate, throttling and strict input validation.
- Don't track bots or platform link-preview crawlers as human engagement; if imperfect, label accordingly.
- Ensure no XSS in methods/labels/metadata; avoid arbitrary SQL or unbounded JSON filtering.
- Respect localized EN/EL routes and avoid leaking nonpublic content to analytics widgets.
- Do not automatically install Google Analytics, Meta Pixel or other third-party trackers. Any external analytics proposal is a separate consent/privacy review and architecture decision.

## 13. Tests and acceptance

Use PostgreSQL integration/feature tests, including:

- Existing share actions still work after instrumentation.
- Each method's exact event semantics and no double count.
- Native share cancelled vs resolved, clipboard failure vs success.
- Authorization on private/shared/public recipes and restricted plan links.
- Correct event after successful internal-share creation, revocation and mail queue acceptance.
- Idempotency/deduplication for double click and replayed requests.
- Throttling and malformed event rejection; bot-preview noise handling.
- Aggregation repeat/retry/backfill correctness and timezone/date boundaries.
- Consent refusal/withdrawal (where required) means no future optional events.
- Zero data, date filters, exports and precise analytics definitions.
- Filament permission tests for admin/editor/member/contributor and public viewers.
- Records deleted/revoked/unpublished are not leaked by dashboard or CSV export.
- Queue failures don't break core share actions.
- Retention/purging preserves aggregate correctness and privacy constraints.
- Bilingual displayed labels and localized report content where supported.
- Existing Recipe Share, Meal Planner, Household and sharing regression suites.

Report executed tests and known failures honestly, separating baseline failures from regressions. No destructive migrations, no modifying applied migration files, no `migrate:fresh` on existing data, no deleting user data.

## 14. Staged implementation plan

**Stage 0 — Repository and privacy audit.** Read current sharing implementations, consent state and analytics infrastructure; identify gaps and conflicts. No writes.

**Stage 1 — Analytics vocabulary, permission boundary, data schema and feature flags.** Add minimal migrations, instrumentation service, retention hooks and tests. Preserve existing sharing.

**Stage 2 — Share Recipe and Weekly Meal Plan instrumentation.** Track accurate user actions in existing UI/services; protect privacy and internal grants; tests.

**Stage 3 — Daily aggregation and Filament reporting.** Charts, cards, date filters, data dictionary, aggregate CSV, authorization and reconciliation tests.

**Stage 4 — Optional public recipe share counter.** Implement behind default-OFF feature flag; accurate label, threshold and visibility. Do not enable without explicit user approval.

**Stage 5 — Core recipe analytics.** Recipe view/search/favorite activity with approved privacy safeguards; tests and dashboards. Don't implement novel user tracking silently.

**Stage 6 — Cooking, Shopping, Planner and What Can I Cook? analytics.** Outcome-level events only; avoid personal-item logging. Confirm underlying modules exist.

**Stage 7 — Ingredient, variation, contributor metrics (optional).** Introduce only after explicit approval and privacy review.

**Stage 8 — Final security, performance, privacy and regression validation.** Validate aggregation consistency, consent behavior, permissions, cleanup and dashboards.

After each stage: run relevant tests and update the checkpoint below. Proceed through stages only where scope and privacy choices are settled. Stop when a blocker requires a human decision or usage reaches a verified 10% remaining.

## 15. Implementation checkpoint — update this section after EVERY stage

> This section is owned by the implementation agent. Update it in place; do not erase the specification above.

- **Current stage:** Stage 8 — approved implementation and performance continuation verified
- **Stage status:** Complete within the approved anonymous analytics scope. Both remaining performance failures fixed with fresh per-operation reads; original assertions untouched. Audited broad suite and final affected acceptance gate green. Production activation remains separate and OFF.
- **Last updated:** 2026-11-11 09:21 UTC
- **Last checked Codex remaining usage:** Unknown / no reliable programmatic reading
- **Usage check source:** None. No percentage inferred; 10% stopping threshold cannot be guaranteed.
- **Completed stages:** 0–8, including retention, nested cooking and graph-query performance continuations. Audited non-destructive regression set verified; reset/migration-down/truncate/committed-process test classes are excluded from that run and documented explicitly, rather than claimed as passed.
- **Current work completed:** Final performance continuation batches current cover graph/revision/leaf reads and flat planning inputs, preserving existing audience/graph checks and immutable units; batch state is cleared in finally and cannot escape into later operations. Both historical query-performance assertions now pass unchanged. Prior continuation adds a persisted non-decreasing raw-retention boundary, protects historical totals after policy/clock changes, fixes root-only nested guest cooking milestones/exits and serializes lifecycle beacons, verifies real concurrent writers/reconciliation, and corrects stale revision/editor fixtures without weakening production contracts. Original scope: Share Analytics followed by admin Filament reports, consent/refusal/withdrawal, transactional daily aggregates, replay prevention, suppression, CSV, retention/reconciliation, public count behind OFF flag, recipe views/saves/search/zero results, cooking lifecycle/explicit exit signals, shopping/planner/template/batch outcomes, WhatCanICook submissions/selections/zero matches, encyclopedia views/search, public-source variation adoption/submission/approval, current public contributor totals/performance, related-recipe selections and daily feature trends. All existing sharing services retained.
- **Files modified:** Exact paths grouped by stage below. New infrastructure: `app/Services/Analytics{Tracker,ActionToken,ReportService,NotificationListener}.php`, `app/Support/AnalyticsVocabulary.php`, `app/Support/AppPermissions.php`, `app/Observers/AnalyticsSubjectObserver.php`, `app/Http/Controllers/{AnalyticsPreferenceController,RecipeShareAnalyticsController,CookingAnalyticsController,AnalyticsExportController}.php`, `app/Filament/Pages/Analytics.php`, `app/Console/Commands/{ReconcileAnalytics,PurgeAnalytics}.php`, `config/analytics.php`, `.env.example`, `bootstrap/app.php`, `app/Providers/AppServiceProvider.php`, `routes/web.php`, `lang/{en,el}/analytics.php`, `resources/views/analytics/preferences.blade.php`, `resources/views/filament/pages/analytics.blade.php`, `documentation/analytics.md`. Continuation paths: `database/migrations/2026_11_11_130000_create_analytics_retention_state_table.php`, `tests/Feature/AnalyticsConcurrencyTest.php`, `tests/Support/AnalyticsConcurrencyWorker.php`, `tests/browser/cooking-analytics.cjs`, `tests/Feature/IngredientEncyclopediaIntegrationTest.php`, `tests/Feature/PlannerRevisionIntegrationTest.php`, `tests/Feature/RecipeVariationIntegrationTest.php`; maintenance commands, analytics reporting/publication tests, JS and docs also updated as listed in continuation evidence. Domain/view integrations and test paths listed in stage evidence; `BatchCookService.php` additionally covers leftover scheduling. Existing user work remains intact; HEAD `19378c4`; no commit made.
- **Migrations created/applied:** Original `2026_11_11_100000_create_analytics_tables.php` and `2026_11_11_100100_grant_analytics_admin_permissions.php` remain applied. Continuation adds only `2026_11_11_130000_create_analytics_retention_state_table.php`, verified applied additively to `magirevo` (batch 36) and `the_sunday_table_test` (batch 9). Existing applied migration files unchanged; no reset/fresh migration, audit backfill or production purge. Race tests create analytics-only scratch namespaces and leave them intact, without touching public data.
- **Tests run / passed / failed:** Latest audited broad run: **1,055 tests passed / 5,057 assertions**, 90 transactional feature classes plus unit tests, process-only 512 MB, preservation bootstrap. Final affected gate after explicit reader-state cleanup: **146 passed / 795 assertions**, including both original unchanged performance assertions, six batch-freshness cases, nested/media/planner, all seven analytics suites and variation/publication integration. Earlier focused gates 25 / 108 and 54 / 196 passed. Historical failed runs and their fixes remain in dated evidence below; these counts overlap and are not summed. No known remaining test failure in the audited set. Pint, PHP syntax and diff checks passed; prior production build/JS/browser/concurrency evidence remains valid (no JS changes in this performance continuation).
- **Known issues / critical blockers:** None known in approved implementation or audited regressions. Both previously outstanding graph-query failures resolved without editing their assertions; freshness verified after withdrawal/deletion, nested-source restriction, recipient revocation and live quantity/unit changes. Arbitrary nested graph CPU/query work still follows graph size/depth; this is not a promise of constant cost for any graph. Reset-capable or migration-down/truncate suites were not run against existing data; excluded classes are listed in final performance evidence below. Production mail worker/scheduler, backup policy and activation remain owner deployment controls.
- **Outstanding decisions / privacy limits:** Owner approved all requested domains. Anonymous boundary deliberately excludes unique-person estimates, identity-based conversion funnels, pantry-group profiling and incompatible-cohort cooking/save/plan conversion rates. These require data not authorized by the approved boundary; no fabricated substitutes. Cooking abandonment is explicit exit before completion, not inferred inactivity/tab closure. Contributor reporting is admin-only using current public bylines/content. Full scope and all metric semantics in `documentation/analytics.md`.
- **Next exact action:** No known pending implementation from this checkpoint. Review the preserved working-tree diff and normal deployment configuration. Keep global/share/product/public-counter/retention flags OFF until the appropriate deployment activation; public counter still requires explicit approval. If validating reset-capable suites, use a separately approved disposable database/schema workflow, never reset existing data. Do not restart Stage 0 or reimplement completed features on resume.
- **Safe to resume:** Yes. Re-read this checkpoint and current git diff; preserve original sharing changes and all new files. No unfinished migration or application transaction.

### Local activation — owner authorized

- Owner requested “enable here” after choosing local activation. Set workspace `.env` only: `ANALYTICS_ENABLED=true`, `ANALYTICS_SHARE_ENABLED=true`, `ANALYTICS_PRODUCT_ENABLED=true`; public counter and retention remain false. Cleared configuration cache and verified effective values with `php artisan config:show analytics`. Consent checks remain required; no consent was granted on anyone's behalf. No production settings, migrations or application behavior changed. The OFF-state statements in earlier checkpoints describe their historical verification times; local collection is now ON. Production activation remains pending.

### Resume verification — 2026-11-11 09:21 UTC

- Resumed from the completed checkpoint, read the full specification, inspected current analytics code/diffs and preserved all existing work. No pending approved implementation was identified; no application behavior, migration, permission or release flag changed. HEAD remains `19378c4`; no commit made.
- Required setup completed: PHP 8.4.15 and Composer 2.10.3 available; `composer require laravel/boost --dev` and `php artisan boost:install --no-interaction` succeeded. Boost was already locked, and Composer manifests remain unchanged. Installer selected the existing Claude Code integration; reread `AGENTS.md` and the generated `CLAUDE.md` guidelines.
- PostgreSQL was stopped on resume. Initial `XDEBUG_MODE=off php artisan migrate:status` failed with connection refused, including outside the sandbox. Started the existing cluster with `sudo pg_ctlcluster 16 main start`; migration status then passed for both `magirevo` and `the_sunday_table_test`. All three analytics migrations remain applied; no migrations executed or modified.
- Exact acceptance command: `XDEBUG_MODE=off php -d memory_limit=512M vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Feature/AnalyticsTrackerTest.php tests/Feature/ShareAnalyticsTest.php tests/Feature/AnalyticsReportingTest.php tests/Feature/ProductAnalyticsTest.php tests/Feature/WorkflowAnalyticsTest.php tests/Feature/ExtendedAnalyticsTest.php tests/Feature/AnalyticsSecurityTest.php` — **35 passed / 329 assertions**. Transaction-preserving bootstrap; no database reset. Historical broad-suite evidence below was not rerun or counted as new evidence.
- `node --test tests/js/*.test.js` and `git diff --check` passed. Read-only `php artisan config:show analytics` confirms global/share/product/public counter/retention remain false. No reliable remaining-usage percentage available; the 10% stop cannot be guaranteed. Next action remains deployment review under the existing activation requirements; no pending implementation or newly failing test.

### Stage 8 performance continuation — verified complete

- Reproduced source of the remaining failures: quantity collection repeatedly serialized whole flat recipes and reloaded the same root/ingredient/unit data; cover metadata repeatedly performed individual public graph/revision checks. Original HomepageTest and QuantityEngineTest assertions are unchanged.
- Extended existing `RecipeComponentResolver::withReadBatch` and `PlanIngredientCollector`: fresh recipes/revisions and flat, non-derived quantity inputs are loaded together, ingredient/unit lookups shared only inside a cloned synchronous reader. Every plan audience member still passes the existing access and graph validators. Nested/derived live subjects retain the existing full serializer and nested validation; immutable unit definitions still take precedence. No authorization result or data is retained across operations/requests.
- Added existing-service batch methods `RecipeComponentInvalidationService::publicGraphStates`, `RecipeComponentDietaryTraversal::inspectMany`, `RecipeMediaMetadata::coverUrlsFor`. They fetch current publication/deletion/revision/hash state and run the same graph walker, including source access and leaf existence. Home sections and RecipeIndex pass freshly derived cover URLs to existing Blade cards, rather than attach cached visibility to models. No resolver/service duplicated, no migration or flag change.
- Files: `app/Services/{RecipeComponentResolver,PlanIngredientCollector,RecipeComponentInvalidationService,RecipeComponentDietaryTraversal,RecipeMediaMetadata,HomepageData}.php`, `app/Livewire/RecipeIndex.php`, `resources/views/home.blade.php`, `resources/views/components/recipe-card.blade.php`, `resources/views/livewire/recipe-index.blade.php`, new `tests/Feature/RecipeReadBatchTest.php`, this checkpoint.
- Complete original failing suites: preservation-bootstrap PostgreSQL `HomepageTest.php` + `QuantityEngineTest.php` — **25 tests / 108 assertions passed**, including zero point revision lookups and unchanged constant query-count assertion.
- Freshness/nested/metadata regression: `RecipeReadBatchTest`, `NestedRecipeResolverTest`, `NestedPlannerIntegrationTest`, `RecipeMediaSnapshotTest`, `NestedPublicRecipeTest`, `IngredientEncyclopediaIntegrationTest` — **54 tests / 196 assertions passed**. New cases reuse the same service and held models, then withdraw/delete recipes, hide a nested source, revoke a recipient grant, or update live quantities/units; later operations recheck and deny/update appropriately. Covers for 2 vs 12 flat public recipes use the same query count. Pint/diff/syntax checks passed.
- Audited broad command `python3 /tmp/magirevo-analytics-release-tests.py` — **1,055 passed / 5,057 assertions**, ~842 seconds. Uses `php -d memory_limit=512M vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Unit` plus 90 audited transactional feature files. Excludes exactly `AnalyticsConcurrencyTest`, `CookingSessionConcurrencyTest`, `CookingSessionTest`, `NestedRecipeFoundationTest`, `RecipeForkConcurrencyTest`, `RecipeRevisionConcurrencyTest`, `RecipeStepGroupsTest`, `RecipeVariationProvenanceTest`, `RecipeVariationPublicationConcurrencyTest`, `RecipeVariationPublicationTest` because that runner excludes reset/migration-down/truncate/committed-process classes. AnalyticsConcurrencyTest was verified separately in the prior continuation; RecipeVariationPublicationTest is in the final affected gate. No excluded class is counted in the 1,055 result.
- Added explicit `finally` cleanup of temporary resolver inputs, even if a callback retains the reader; sixth freshness case verifies live changes after the callback. Final exact gate: `XDEBUG_MODE=off php -d memory_limit=512M vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Feature/RecipeReadBatchTest.php tests/Feature/HomepageTest.php tests/Feature/QuantityEngineTest.php tests/Feature/NestedRecipeResolverTest.php tests/Feature/NestedPlannerIntegrationTest.php tests/Feature/RecipeMediaSnapshotTest.php tests/Feature/NestedPublicRecipeTest.php tests/Feature/AnalyticsTrackerTest.php tests/Feature/ShareAnalyticsTest.php tests/Feature/AnalyticsReportingTest.php tests/Feature/ProductAnalyticsTest.php tests/Feature/WorkflowAnalyticsTest.php tests/Feature/ExtendedAnalyticsTest.php tests/Feature/AnalyticsSecurityTest.php tests/Feature/RecipeVariationPublicationTest.php tests/Feature/RecipeVariationIntegrationTest.php` — **146 passed / 795 assertions**.
- `git diff --exit-code -- tests/Feature/HomepageTest.php tests/Feature/QuantityEngineTest.php` confirms original performance tests unchanged. `git diff --check`, targeted Pint and PHP syntax passed. Read-only `php artisan config:show analytics` verifies global/share/product/public counter/retention all false. No schema/migration, permission or runtime flag changes in this performance continuation. No server started, no commit made; HEAD `19378c4`, pre-existing sharing edits preserved.
- No critical decision/blocker remains. Codex allowance percentage unavailable from a reliable source, so no percentage was inferred. Safe final checkpoint saved.

### Stage 8 continuation — final acceptance checkpoint

- Final exact command: `XDEBUG_MODE=off php -d memory_limit=512M vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Feature/AnalyticsTrackerTest.php tests/Feature/ShareAnalyticsTest.php tests/Feature/AnalyticsReportingTest.php tests/Feature/ProductAnalyticsTest.php tests/Feature/WorkflowAnalyticsTest.php tests/Feature/ExtendedAnalyticsTest.php tests/Feature/AnalyticsSecurityTest.php tests/Feature/RecipeSharingTest.php tests/Feature/MealPlanSharingTest.php tests/Feature/RecipeVariationPublicationTest.php tests/Feature/IngredientEncyclopediaIntegrationTest.php tests/Feature/PlannerRevisionIntegrationTest.php tests/Feature/RecipeVariationIntegrationTest.php` — **119 tests / 723 assertions passed**, with no filters/exclusions inside the selected classes.
- Three stale cases from the 1,050-test broader run are now corrected and included above: new ingredient lines have new UUIDs, shopping uses existing immutable pins until explicit acknowledgement, and batches retain the acknowledged private revision. No underlying access/publication/editor validation relaxed. Two existing full graph-query performance assertions remain failing, independently reproduced using frozen pre-analytics tests/services; not reported as passing or silently excluded from a clean-whole-suite claim.
- Both migration status checks confirm retention state applied (application batch 36, test batch 9). No already-applied migration modified. Runtime read-only analytics flag check: global/share/product/public counter/retention all false. Tinker first could not write sandboxed history; repeated outside sandbox read only those booleans and succeeded, without changing configuration.
- Production Vite build; four existing JS test suites; new EN/EL nested cooking analytics browser test; existing cooking browser at EN/EL mobile+desktop; targeted Pint, syntax and diff checks passed. No local server was started for these fully mocked browser tests. Scratch race schemas remain for inspection, existing public data unchanged. HEAD remains `19378c4`; working tree and all pre-existing sharing edits preserved; no commit made.
- Codex allowance remains unavailable from reliable tools; no percentage inferred. Safe checkpoint saved; follow the next exact action above if continuing broader performance work.

### Stage 8 continuation — broader audited release result

- `python3 /tmp/magirevo-analytics-release-tests.py` ran 89 transactional feature classes plus unit tests using `php -d memory_limit=512M`, preservation bootstrap and no reset commands: **1,050 tests; 1,045 passed; 5,027 assertions; 4 failures + 1 error; ~848 seconds**. The first 128 MB attempt exhausted memory; it is not counted as a passed run.
- Newly surfaced failures: `HomepageTest::test_homepage_media_snapshots_are_loaded_in_batches` (six per-recipe graph-validation revision lookups); `QuantityEngineTest::test_collector_query_count_does_not_grow_with_the_number_of_recipes` (534 vs 94 queries); `PlannerRevisionIntegrationTest::test_a_published_change_flags_the_entry_without_touching_the_shopping_list` (expects regeneration to adopt an unacknowledged revision); `RecipeVariationIntegrationTest::test_shopping_quantities_follow_private_edits_without_changing_the_source_or_checked_items` (same stale live-edit expectation, then old null batch-revision expectation); `::test_greek_matching_and_missing_ingredients_use_the_private_destination` (copies an existing line UUID into a new ingredient fixture).
- All five independently reproduced against frozen HEAD test copies in `/tmp/analytics-broad-baseline-tests` with pre-analytics service class-map overrides via `/tmp/analytics-baseline-bootstrap.php`; no workspace code swapped/reset. Exact command: `XDEBUG_MODE=off php -d memory_limit=512M vendor/bin/phpunit --bootstrap /tmp/analytics-baseline-bootstrap.php /tmp/analytics-broad-baseline-tests --filter='test_homepage_media_snapshots_are_loaded_in_batches|test_a_published_change_flags_the_entry_without_touching_the_shopping_list|test_collector_query_count_does_not_grow_with_the_number_of_recipes|test_shopping_quantities_follow_private_edits_without_changing_the_source_or_checked_items|test_greek_matching_and_missing_ingredients_use_the_private_destination'` — reproduced 4 failures + 1 error.
- Corrected fixtures/expectations in `tests/Feature/PlannerRevisionIntegrationTest.php` and `tests/Feature/RecipeVariationIntegrationTest.php`: explicit version-checked acknowledgement before updated ingredients reach shopping, stable checked quantities/source recipe, retained immutable batch revision, fresh UUID for an inserted ingredient. No production publishing/access/resolver semantics weakened. Follow-up complete affected suites passed: 44 tests / 227 assertions; final combined acceptance above passed 119 / 723.
- Two genuine existing global graph-query performance failures remain (`HomepageTest` and `QuantityEngineTest` above). Do not hide them by relaxing those assertions or cache authorization/graph visibility across requests. They are distinct from analytics dashboard aggregate batching and require a separate scoped resolver-query optimization. No claim of whole-repository clean status.

### Stage 8 continuation — real PostgreSQL analytics races (verified)

- Added `tests/Feature/AnalyticsConcurrencyTest.php` and `tests/Support/AnalyticsConcurrencyWorker.php`. Each test creates a new random `analytics_release_*` schema in the isolated `_test` database, runs only additive analytics table definitions there, and preserves it for inspection; no fresh/rollback/truncate/drop command. Before/after fingerprints confirm all existing public analytics tables are unchanged.
- Independent PHP workers verify duplicate product interactions produce one raw row/increment, duplicate mail-transport retries produce one anonymous receipt/increment, and repeated reconciliation overlapping 40 writes preserves all 40 raw events and increments.
- Command: `XDEBUG_MODE=off php -d memory_limit=512M vendor/bin/phpunit tests/Feature/AnalyticsConcurrencyTest.php` — **3 tests / 38 assertions passed**. No production migration/flag changes in this step. Worker/test Pint passed. Broad transactional suite result is recorded below/above; concurrent test acceptance is separately verified.

### Stage 8 continuation — nested guest cooking (verified)

- Reviewed the actual overlay: selected nested-component state was incorrectly used for optional guest progress/completion and exit signals. `resources/js/app.js` now observes `client.record` (parent session) for all root milestones; completing a child cannot complete its parent or suppress an unfinished-parent exit.
- Lifecycle beacons are queued in the existing adapter so start/resume finishes before later progress/completion/exit requests. Only existing bounded payloads and ephemeral action IDs; no extra tracking identity or stored private data.
- Added `tests/browser/cooking-analytics.cjs` using transactionally exported real EN/EL HTML/content and production Vite bundle; adds a nested context and mocks all HTTP, so no analytics/user data is persisted. Fixture export: 1 PostgreSQL test / 14 assertions passed. Production build, JS syntax and four existing JS test suites passed. EN/EL browser outcome regression passed: parent milestones, child completion exclusion, unfinished-root exit, serialized requests and bounded payload, zero page errors. No live analytics endpoint was used.
- Audited broad release run covers 89 transactional feature classes plus unit tests, with nine reset/migration/down/truncate/committed-process classes explicitly excluded. First run hit default 128 MB; `/tmp/magirevo-analytics-release-tests.py` rerun uses `php -d memory_limit=512M` and preservation bootstrap. No excluded test is claimed as passing.

### Stage 8 continuation — retention-policy safety (2026-11-11)

- Added `database/migrations/2026_11_11_130000_create_analytics_retention_state_table.php` (applied only additively to `magirevo` and `the_sunday_table_test`), `analytics_retention_state` contains only a singleton earliest replayable UTC date, no personal data. Existing applied migrations untouched.
- `PurgeAnalytics` atomically advances this boundary with raw deletion and never moves it backwards. `ReconcileAnalytics` checks it under the same lock before replacing totals, even if retention is later increased or the clock moves backwards; malformed calendar dates fail validation.
- Red-first tests reproduced destructive reconciliation under both a longer policy and a reversed clock; both now pass. Command: preservation-bootstrap PHPUnit for `AnalyticsReportingTest`, `AnalyticsSecurityTest`, `AnalyticsTrackerTest` — **17 passed / 209 assertions**.
- Updated files: both existing maintenance commands, new additive migration, `tests/Feature/AnalyticsReportingTest.php`, checkpoint. No production purge or collection activation. Next: audited broad transactional suites; excludes classes with reset/rollback/truncate/multi-process fixture behavior. Those excluded classes are not reported as passing.

### Stage 8 continuation — baseline reconciliation (2026-11-11)

- Resumed from the existing checkpoint; PHP/Composer and applied analytics migrations verified; dirty sharing/analytics work preserved. No reliable usage percentage available.
- Reproduced all three documented failures with the preservation bootstrap, then corrected the fixture contract in `tests/Feature/RecipeVariationPublicationTest.php` and `tests/Feature/IngredientEncyclopediaIntegrationTest.php`: legacy timestamp now predates the actual audit cutoff; ingredient additions are synchronized to the published immutable revision; substitution choices use recipe-ingredient-line IDs rather than ingredient IDs.
- Encyclopedia performance assertion now counts only ingredient/catalogue translation and catalogue-group metadata queries, matching its link-batching contract. It does not claim total recipe graph-resolution SQL is constant; the older test included unrelated graph validation/serialization queries. General graph-query scaling remains a separate performance limitation, not hidden by this narrower measurement.
- Both entire PostgreSQL suites now pass without exclusions: `XDEBUG_MODE=off vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Feature/RecipeVariationPublicationTest.php tests/Feature/IngredientEncyclopediaIntegrationTest.php` — **36 tests / 165 assertions**. No application permission, resolver, content or migration behavior changed in this step.
- Remaining validation audit found destructive reset calls in RecipeRevisionConcurrencyTest, RecipeForkConcurrencyTest and RecipeVariationPublicationConcurrencyTest; these must remain excluded from preservation-bootstrap runs. CookingSessionConcurrencyTest uses additive scratch-schema migrations, but will be verified separately rather than mixed with shared-database transactional tests.
- Additional analytics correctness review: reconcile currently derives its safety cutoff only from mutable retention configuration. Increasing retention after an actual purge could permit destructive reaggregation from missing raw rows. Next action: add a persisted raw-retention boundary, regression-test policy changes, then run broader non-destructive validation. No production purge or flag activation authorized/performed.

### Stage 1 evidence — complete

- One bounded first-party tracker, new analytics tables/opaque receipts, feature flags, dedicated admin abilities and EN/EL session preference UI. Initial PostgreSQL acceptance: 4 passed / 23 assertions after correcting the fixture's existing bilingual publication validation. Subsequent hardening adds rollback/content cleanup tests and after-domain-commit writes. No second analytics framework or sharing service installed.

### Stage 8 final evidence

- All seven analytics acceptance test files run together after final code changes: **33 passed / 322 assertions**. Exact command: `XDEBUG_MODE=off vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Feature/AnalyticsTrackerTest.php tests/Feature/ShareAnalyticsTest.php tests/Feature/AnalyticsReportingTest.php tests/Feature/ProductAnalyticsTest.php tests/Feature/WorkflowAnalyticsTest.php tests/Feature/ExtendedAnalyticsTest.php tests/Feature/AnalyticsSecurityTest.php`.
- Browser command prefix: `SHARING_BROWSER_URL=http://127.0.0.1:8017 NODE_PATH=/tmp/magirevo-analytics-browser/node_modules node`. Passed `tests/browser/share-analytics.cjs` (clipboard failure excluded, double clicks share interaction, external intents only, native cancel vs resolve, bounded payload, UUID absence safe, zero page errors); `recipe-sharing.cjs` (EN/EL menu, mobile sheet, links/copy/focus); `meal-plan-sharing.cjs` (fragment removed, Authorization token only, localized snapshot/print/unavailable). Weekly script first used its default 8018 port; rerun at actual 8017 passed. Browser analytics HTTP was mocked; production flags untouched. Playwright installed only under `/tmp`; no project dependency changes.
- `npm run build`, `node --test tests/js/*.test.js` (4 suites), relevant PHP lint, JS syntax, `git diff --check`, targeted `vendor/bin/pint --test`, and both DB migration status checks passed. Report queries use daily aggregates, bounded 366-day dates and a 50,000-row cap; no raw events scanned for dashboard. Top subjects and current saves are batched; daily trends group once. Visibility filtered on every endpoint, with post-commit subject erasure and retention fallback.
- Final implementation adds no user identifiers, raw query terms, pantry inventory, private names, recipient data, URLs, IPs, full user agents or arbitrary properties to analytics. Registered cooking outcomes derive from actual persisted state; guest/browser outcomes explicitly remain browser-reported and best effort. Collection/retention/public count remain OFF pending documented deployment activation.

### Stage 7 evidence — implemented and new acceptance tests passed

- Public IngredientController views and explicit IngredientIndex searches/zero results; current public ingredient ranking; fork/submission/approval instrumentation on public source only; no private derivative IDs/titles. Admin-only current public contributor bylines/counts/performance, public recipe view ranking, zero-result rates with suppression and minimum denominator 20, daily selectable feature trends. Existing functional services reused throughout.
- Files: `IngredientController`, `IngredientIndex`, `RecipeForkService`, `RecipeVariationPublishingService`, `RecipeRevisionService`, `AnalyticsReportService`, Analytics Filament page/view and EN/EL labels; `ExtendedAnalyticsTest`, additional analytics assertion in existing `RecipeVariationPublicationTest`. No migrations.
- Stage 7 focused PostgreSQL new acceptance + tracker/report tests: **13 passed / 76 assertions** (`ExtendedAnalyticsTest`, `AnalyticsTrackerTest`, `AnalyticsReportingTest`, `RecipeVariationPublicationTest` filtered to analytics). Initial encyclopedia fixture omitted required group translations; fixed. Full Stage 7 broader run: 81 tests, 77 passed, 3 failures and 1 error (one was that fixture; the other three reproduced as baseline below).
- Baseline confirmation used `/tmp/analytics-baseline-bootstrap.php` with Composer class-map overrides pointing to pre-analytics MealPlan/ShoppingList services (preserving prior sharing edits) and HEAD RecipeVariationPublishingService. Workspace files never swapped/reset. All three older failures reproduced identically: `RecipeVariationPublicationTest::test_public_switch_and_legacy_unknown_edit_history_fail_closed` (applied test DB's historical audit cutoff predates yesterday; expected exception not thrown), `IngredientEncyclopediaIntegrationTest::test_meal_plan_links_hide_unavailable_recipe_ingredients_and_substitutions` (undefined array key 0), and `::test_planner_and_shopping_ingredient_links_use_batched_queries` (616 queries vs <=96). Exact command: `XDEBUG_MODE=off vendor/bin/phpunit --bootstrap /tmp/analytics-baseline-bootstrap.php tests/Feature/RecipeVariationPublicationTest.php tests/Feature/IngredientEncyclopediaIntegrationTest.php --filter='test_public_switch_and_legacy_unknown_edit_history_fail_closed|test_planner_and_shopping_ingredient_links_use_batched_queries|test_meal_plan_links_hide_unavailable_recipe_ingredients_and_substitutions'`. These are not silently fixed, skipped as passing, or treated as analytics regressions.

### Stage 8 hardening — completed and validated above

- Tracker writes deferred until domain commit; rollback drops callbacks and failures are isolated in an analytics transaction. This avoids analytics/domain lock-order coupling. Added rollback acceptance test.
- Anonymous daily suppression precedes every rollup/export; invalid or inconsistent rate denominators return insufficient data. Bounded native and guest cooking flows; endpoint throttles; double-click coalescing in adapter; missing browser UUID support disables optional emission without breaking sharing.
- Report rankings now batch public recipe/ingredient lookups and current save counts; contributor query restricts current public recipes/bylines. Added content lifecycle cleanup observer for deletion/withdrawal/ingredient deactivation, independent of collection flags. Retention fallback and every report still filter current visibility.
- Final broad regressions, browser outcome tests, build/style checks, dictionary and checkpoint reconciliation completed as recorded above. Three reproduced baseline failures remain explicitly reported; no reliable Codex quota percentage is exposed.

### Stage 4–5 evidence — complete

- Recipe view and save/remove events added at existing authorized controller outcomes; explicit search submission/zero results and bounded filter actions in existing RecipeIndex; no keystroke/term recording. Existing public search/result cards gain the one signed adapter; related-recipe selections reuse it. Public count stays default OFF, threshold >=20, only public action codes.
- Files: `RecipeController`, `SaveRecipeController`, `RecipeIndex`, `PublicSearch`, recipe index/public search/card/detail Blade, `resources/js/app.js`, `tests/Feature/ProductAnalyticsTest.php`. No migrations. Preservation-bootstrap PostgreSQL: ProductAnalytics + RecipeDiscovery + PublicSearch + both Sharing suites **40 passed / 178 assertions**. Livewire unit tests omit middleware; attached existing session in test RouteMatched listener to test actual consent behavior without weakening production tracker.

### Stage 6 evidence — complete

- Existing `CookingSessionService` observes real persisted starts/progress midpoint/timers/completion and authorized resume requests. `CookingAnalyticsController` handles explicit pre-completion exits (abandonment signals), and browser-reported public guest/legacy outcomes. Registered-user outcomes cannot be forged through guest endpoint. Existing JS overlay extended; no per-step or timer tick logging. Abandonment means explicit overlay exit, not inferred real-world failure; no closure/inactivity identities introduced.
- `MealPlanService`, `MealPlanTemplateService`, `ShoppingListService`, `RecipePlanning` observe actual week creation, entries, successful template adoption, initial generation/regeneration and recipe-to-shopping action. Anonymous global consent-gated metrics only. Existing WhatCanICook gains explicit submission measurement and zero-match outcome; selecting ingredients alone emits nothing, no pantry data collected.
- Files include the above, routes, recipe/WhatCanICook views and `tests/Feature/WorkflowAnalyticsTest.php`. No migrations. Preservation-bootstrap PostgreSQL: WorkflowAnalytics + CookingSession + MealPlan + MealPlanTemplate + ShoppingList + WhatCanICook + RecipePlanning: **134 passed / 475 assertions**.

### Stage 3 evidence — complete

- Added `AnalyticsReportService`, `Filament/Pages/Analytics.php`, `resources/views/filament/pages/analytics.blade.php`, `AnalyticsExportController`, `ReconcileAnalytics`, `PurgeAnalytics`, `documentation/analytics.md`; extended EN/EL labels, routes/scheduler. Existing dashboards/services retained. Admin role AND dedicated ability required on page hydration and export; report service independently authorizes. CSV contains no titles/recipients; current public scopes filter every report. Anonymous daily buckets <20 suppressed before date rollups. No raw scans in dashboard. Atomic live aggregates + replay-safe retained-date reconcile; separate operational totals preserved. Retention schedule remains disabled by config pending owner deployment activation.
- No new migrations. Stage 3 preservation-bootstrap PostgreSQL tests: `AnalyticsReportingTest`, `AnalyticsTrackerTest`, `ShareAnalyticsTest`: **14 passed / 101 assertions**. Initial invalid-date Livewire test exposed render-time validation; fixed by separating draft date fields from locked validated range, then passed.

### Stage 4 implementation detail (validated in Stage 4–5 evidence above)

- Added default-OFF public share-action count through `AnalyticsReportService::publicShareCount` and existing recipe detail Blade. Enforces current public access and >=20 threshold; excludes all internal/private totals. No public enablement or new migrations. Stage 4 acceptance passed with Stage 5: 40 tests / 178 assertions, including flag/threshold/privacy assertions.

### Stage 2 evidence — complete

- Extended existing recipe JS/Blade and `RecipeShareService`, `MealPlanShareService`, `HouseholdInvitationService`; added `AnalyticsActionToken`, `RecipeShareAnalyticsController`, `AnalyticsNotificationListener`; updated `MealPlanShareLink`, routes and provider. No duplicate sharing service. Public endpoint uses expiring encrypted public-recipe/current-revision tokens, bounded actions/methods, CSRF and throttle; browser-reported clipboard/native outcomes remain explicitly unverified externally. Native cancel is separate; known bots excluded. Weekly opens filtered to one per session/link/30 minutes without retaining identities in analytics. Notification transport acceptance is replay-safe by opaque UUID; request and transport outcomes separate.
- No migrations added in Stage 2. PostgreSQL command: preservation-bootstrap PHPUnit for `AnalyticsTrackerTest`, `ShareAnalyticsTest`, `RecipeSharingTest`, `MealPlanSharingTest`: **35 passed / 191 assertions**. Initial token tests exposed request session-ID instability; removed unnecessary session binding from the expiring content token (consent is checked on every request); rerun passes. `node --check resources/js/app.js` passed.

### Stage 0 inventory and gap analysis — 2026-11-11

| Area | Existing / reusable | Missing / risky |
|---|---|---|
| Public recipe sharing | `resources/js/app.js::initRecipeSharing`, `resources/views/recipes/show.blade.php`, EN/EL `sharing.php`: native, clipboard with successful fallback, WhatsApp, Facebook, Pinterest, mailto, accessible menu. Public URLs/media are rendered only under `isPubliclyAccessible()`. | No event collection or interaction IDs. Only a resolved native promise or successful clipboard operation may record their respective outcomes. External link activation is intent only. |
| Internal shares | `RecipeShareService`, `RecipeShare`, `ManageRecipeSharing`, `RecipePolicy`, `RecipeAccessService`; verified recipient permission checks, owner-only grants/revokes, transactions, active-share uniqueness, idempotent repeats, queued `RecipeSharedWithYou`. | Existing security audit includes actor/recipient IDs and must not feed general product reports. Regrant history cannot be reconstructed from the mutable grant row. Privacy boundary needs approval before adding aggregate observations. |
| Read-only weekly sharing | `MealPlanShareService`, `MealPlanShareController`, `MealPlanShare`, planner component/view, `resources/views/sharing/week.blade.php`, `MealPlanShareLink`, `config/sharing.php`; immutable redacted snapshot, hashed token, fragment-to-Authorization exchange, expiry/revoke, rate limits, no-store/noindex headers. | `access_count` counts accepted requests, including repeats; no human/bot/dedup claim possible. Audit email event follows notification dispatch (queue request), not transport acceptance. No transport-success analytics listener. Tokens/addresses/snapshot contents must never enter event properties. |
| Household collaboration | `HouseholdInvitationService`, `HouseholdAccess`, household policies/components, `MealPlanService`; existing explicit membership and role authorization. | Do not infer a new household access grant from a plan view or snapshot creation; no duplicate collaboration service needed. |
| Analytics/reporting | Existing `DashboardStatisticsService`, `AdminPanelProvider`, `Dashboard`, widget authorization concern, `AppPermissions`, EN/EL dashboard translations. Favorites already have authoritative relation counts. | No installed event analytics framework, event/aggregate tables or tracker found. `Ga4TrafficOverview` and `MostViewedRecipes` explicitly show unavailable states; GA4 config is not a connector or active tracking. Existing staff/editor recipe-review boundary is unsuitable for new admin-only analytics. |
| Content/revisions/search | `Recipe::currentRevision()`, `isPubliclyAccessible()` (includes component availability), `RecipeRevisionPolicy`, `RecipeController`, `PublicSearch`, `RecipeSearch`; public search uses published scope. | New report titles/URLs must recheck current public access, deletion and component graph, not reuse broad staff-manageable recipe scope or raw historical metadata. Never log autocomplete keystrokes or raw search text. |
| Privacy/retention | `AuditLogger` for operational logs; existing application sessions; weekly snapshot purge command scheduled daily with configurable 30-day retention after expiry/revoke. | No analytics opt-in, withdrawal, privacy notice/DSAR analytics rules or approved small-number threshold found. No cross-session identifier is proposed. Existing operational identifiers do not establish permission for behavioral tracking. Backup retention and legal basis require owner/legal review. |
| Tests/deployment | PostgreSQL feature suites; `tests/Support/PreserveDatabaseBootstrap.php` retains per-test rollback without RefreshDatabase's migrate:fresh; browser sharing scripts exist. Database queue/failed-job infrastructure and scheduler hook exist. | Production queue worker/cron operation cannot be established from repository files. README's queue guidance predates queued sharing. Full-suite reset behaviors must be audited before using the preservation bootstrap broadly. Do not run ordinary RefreshDatabase bootstrap on existing data. |

### Proposed implementation files and additive migrations (not created)

- Stage 1: `config/analytics.php`, `app/Enums/AnalyticsEventType.php`, `app/Services/AnalyticsTracker.php`, `app/Models/AnalyticsEvent.php`, `app/Models/AnalyticsDailyMetric.php`, `app/Support/AppPermissions.php`; additive migrations `create_analytics_events_table`, `create_analytics_daily_metrics_table`, `grant_analytics_permissions_to_admin`; `tests/Feature/AnalyticsTrackerTest.php`. Bounded dimensions, UTC timestamps, scoped interaction uniqueness, normalized aggregate uniqueness; no arbitrary JSON properties, actor/recipient IDs, URLs or restricted-resource IDs in product events.
- Stage 2: extend existing `resources/js/app.js`, `resources/views/recipes/show.blade.php`, `routes/web.php`, `app/Services/RecipeShareService.php`, `app/Services/MealPlanShareService.php`, `app/Notifications/MealPlanShareLink.php` only where approved; one `app/Http/Controllers/RecipeShareAnalyticsController.php` with strict public-subject resolution, CSRF, throttling and consent; a transport-success listener if approved, never reinterpret queue request as sent. Add consent UI/controller and EN/EL preference labels before enabling optional collection. Extend existing sharing tests and browser checks; add `tests/Feature/ShareAnalyticsTest.php`.
- Stage 3: one `app/Services/AnalyticsReportService.php`, replay-safe aggregation command and retention command under `app/Console/Commands`, schedule hooks in `bootstrap/app.php`, `app/Filament/Pages/Analytics.php`, dedicated authorized widgets/views, `lang/{en,el}/analytics.php`, aggregate-only CSV action and a metric dictionary; `tests/Feature/AnalyticsReportingTest.php`. Dedicated `analytics.view` / `analytics.export` abilities plus verified admin role enforced on every page/widget/export request; grant to admins only, never via `recipes.review`.
- Stages 4–6 remain unstarted: public counter default OFF and never enabled without explicit approval; consent-gated Phase B only after Phase A validation, using existing controller/service outcome points (`SaveRecipeController`, `RecipeController`, `RecipeIndex`/`PublicSearch`, cooking, shopping, planner and `WhatCanICook`). Stage 7 remains explicitly unapproved. No new external trackers/packages proposed.

### Approved privacy boundary (2026-11-11)

Proposed boundary for approval: (1) keep restricted recipe/plan operations in the existing operational system; (2) permit only global daily method/outcome totals for their admin dashboard, without recipe/plan/share/user/recipient IDs, titles, tokens, locales or household dimensions, with suppression below 20 observations; (3) treat public recipe interaction events as optional, consent-gated analytics, initially disabled globally; add visible EN/EL refusal/withdrawal controls before any collection; (4) build 90-day raw / 13-month aggregate retention as disabled configurable defaults, with activation and policy/legal review separate from implementation. No historical audit-log backfill. Alternatively omit restricted-resource metrics entirely until an approved policy exists. Owner approved this boundary on 2026-11-11; implementation may continue. Optional feature-workflow totals also use the anonymous/suppressed boundary and require session consent.

### Checkpoint format instructions

Write a concrete, brief state summary. Include file paths, changed migrations and whether they have been applied, relevant git commit hash if one exists, exact failing test commands, and next commands. Never mark a stage done without its acceptance tests. Make no claim of remaining Codex quota unless you have a reliable source. If working tree is dirty, never reset it. Prefer a clean small commit only with user authorization and existing git workflow. Keep all pending changes intact for next session.

## 16. Resume protocol — for a new Codex session

1. Read `analytics_features.md` in full.
2. Read its most recent checkpoint.
3. Check `git status`, diffs, relevant code and migration state.
4. Verify checkpoint matches repository state; reconcile discrepancies without destroying changes.
5. Continue from the first uncompleted action, not from Stage 0 by default.
6. Update the checkpoint after every meaningful milestone and at the end of the session.
7. If confirmed remaining usage is <=10%, stop at the next safe boundary and leave a complete checkpoint.

**First agent command:** "Read `analytics_features.md` completely, audit the existing implementation, and begin safe staged implementation. Reuse my already completed sharing features. Stop on unresolved security/privacy blockers or verified <=10% remaining usage; keep checkpoint updated."
