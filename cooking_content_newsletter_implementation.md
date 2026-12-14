# Cooking Website — Recipe Tips, Editorial Articles & Newsletter
## Codex implementation specification | Laravel + PostgreSQL + Livewire + Filament | EN / EL

**Goal:** Build one coherent, production-ready editorial content ecosystem, with recipe-linked tips and articles, and newsletters that can reuse that approved content. Implement all stages, not documentation-only. Use existing infrastructure wherever it already exists.

## Non-negotiable rules
1. **Stage 0 audit first.** Inspect repository, Git status, migrations, current features #84 (newsletter/articles) and #85 (recipe tips), existing recipe editor, Filament, models, roles/policies, translation conventions, media, SEO, routing, queues/mailer, analytics and `TODO.md`. Existing plans are not proof of implementation. Do not overwrite or duplicate existing code or database objects.
2. Follow the installed versions and repository conventions; do not assume route names, models, packages, tables, or permissions. Reuse shared services and existing locale routes `en`/`el` (or actual routing convention), Astrotomic Translatable if presently used, Filament authorization, existing media storage and revision workflow.
3. All editorial **content** is independent from **distribution**: articles and tips are authored/published; newsletters select existing approved content and send to subscribers. Avoid a giant polymorphic 'one table for everything' design where it harms validation or lifecycle.
4. Content linking must respect recipe privacy, public status, revision visibility and expiry. Never expose a private/shared recipe through an article, public newsletter, metadata, embedded images or URL. Broken links/removed recipes must fail safely.
5. English and Greek are first-class. Require both translations before public publication if that is the site's current editorial policy; permit incomplete draft translations. Localized slugs, canonical/hreflang where consistent; sensible fallback only where explicitly approved.
6. No routine confirmations: continue stages automatically. **Stop on critical blockers** affecting data loss, legal consent, sending to real subscribers, or irreversible schema changes. **Never send a real marketing campaign without explicit user approval**; tests use fakes/Mailtrap sandbox.
7. Write a checkpoint after every stage to a dedicated **Implementation Checkpoint** at the end of this file, or if this file cannot be modified, to `TODO.md` under a uniquely named section (do not overwrite existing TODO). Record status, files, migrations, tests, blockers, next step. Do not reset progress. Stop safely at a checkpoint when **verified** remaining Codex usage <=10%; if usage cannot be read, never fabricate a percentage.

## Product concept / relationships
- **Recipe Tip:** Short reusable advice tied to one or more eligible recipes; optional broader article link; types e.g. preparation, storage, substitution, technique, troubleshooting, serving, make-ahead, freezing. Not the same as ingredient encyclopedia tips. No medical/nutrition/safety claim without approved evidence.
- **Editorial Article:** Full editorial page with sections, images, SEO, author, editorial review, optional related public recipes, ingredients, categories and tips. An article can link to several recipes; one recipe can link to several articles and tips. Tip ↔ article linkage is optional, many-to-many if use cases justify it; prevent duplicate pivots.
- **Newsletter:** Independent email campaign built from pre-approved/public Article, Recipe and Tip references plus limited campaign copy. Snapshot the approved localized content/link metadata at send time so a changed article does not silently change a sent email. Only to active, eligible opt-in subscribers.
- Example: "Secrets for perfect pizza" article → links to pizza recipes → each recipe shows related tips → newsletter promotes the article, recipe cards and a tip. Content authored once; independently managed and reused.

## Stage 0 — Repository audit & implementation plan
- Inspect current feature status, use existing components, preserve migrations/data, verify policies and route/model naming. Determine whether Tip, Article, Newsletter, Subscriber, Campaign, Consent entities already exist. Check Filament permissions/Shield conventions, user roles, existing publishing service, revisions, analytics tracker vocabulary, Mailtrap environment, scheduler, queue, email templates, and optional emailing provider.
- Record a concise stage plan and files likely affected. Check `git status` (do not discard unrelated edits). Run existing targeted tests to establish baseline only if safe and configured for test DB; do not send real mail. Update checkpoint.

## Stage 1 — Data model and safe migrations
Design **only missing** additive PostgreSQL migrations, indexes, foreign keys and model relationships, named to match project conventions. Suggested logical entities (adapt; do not blindly create duplicates):

### Tips
- `recipe_tips`: id, type, status (draft/review/published/archived), author/approver IDs, sort rank, timestamps, optional publish date; use optimistic locking or existing edit/version policy. Optional `article_id` or explicit link pivot depending on existing architecture.
- `recipe_tip_translations`: tip_id, locale, heading, body (safe limited rich text), optional short summary, localized slug only if tips have standalone pages. Unique composite constraints.
- `recipe_tip_links`: tip_id, recipe_id, optional recipe_revision_id only if needed for historical association, sort_order, placement or featured flag. Enforce uniqueness. Public rendering always rechecks current public accessibility; do not trust relationship alone.

### Articles
- `editorial_articles`: id, author_id, editor_id, editorial status, category/featured/publish_at, published_at, hero media relation, dates; reuse existing revision/publishing abstractions if appropriate, otherwise transactional version history for public edits.
- `editorial_article_translations`: article_id, locale, title, slug, excerpt, body blocks/rich content, SEO title/description. Unique localized slug in appropriate scope. No unsafe HTML.
- `article_recipe_links`, `article_ingredient_links`, optionally `article_tip_links`: ordered many-to-many links; reuse existing categories/tags or add editorial taxonomies only if justified.
- Consider draft revisions and publication snapshots for articles to avoid public readers seeing unfinished edits. Align with existing recipe editorial approval without misusing recipe-specific tables.

### Newsletter
- `newsletter_subscribers`: normalized email with case-insensitive uniqueness, locale preference, consent status (pending/confirmed/unsubscribed/suppressed), subscribed/confirmed/unsubscribed timestamps, source, consent notice version, sparse proof-of-consent metadata (minimize PII), optional user_id, preference fields; do not auto-subscribe all users or import without consent.
- `newsletter_consent_tokens`: purpose-specific verify/unsubscribe token with **hash stored, not raw token**, expiry and single-use semantics where relevant. Signed-link patterns acceptable when they satisfy verification, revocation and exposure controls.
- `newsletter_campaigns`: draft/review/approved/scheduled/sending/sent/paused/cancelled, localized subject/preheader/intro/outro, selected published content references, delivery schedule, approver, unique send idempotency key and timestamps.
- `newsletter_campaign_items`: item type/reference (recipe/article/tip), sort order, optional display style, approved snapshot data or snapshot table (including recipient locale at send time). Do not use unrestricted polymorphism for arbitrary untrusted models.
- `newsletter_deliveries`: campaign, subscriber, status (queued/sent/failed/skipped), attempt count, provider message ID if available, timestamp; uniqueness `(campaign_id, subscriber_id)` to prevent double sends. Privacy-focused minimal logs.
- Subscriber deletion/retention and suppression strategy: do not accidentally resubscribe someone who unsubscribed. Store only data needed to honor suppression, consistent with policy.

Add rollback-safe migrations without destructive drops; indexes for public listing, relation lookups, subscriber eligibility and campaigns. Update factories/relationships. Do not migrate production as part of this task unless explicitly directed for production deployment.

## Stage 2 — Shared editorial services and Filament management
- Implement reusable `TipPublishingService`, `ArticlePublishingService`, `EditorialLinkService` (names illustrative), validation, policies and status transitions; use established application patterns.
- Filament resources/pages for Recipe Tips, Articles, Subscribers (privacy-safe), and Campaigns. Restrict create/edit/review/publish, subscriber export and campaigns to explicit permissions; separate contributor/editor/admin rights. No editorial self-approval if existing policy forbids it.
- Localized EN/EL editor tabs, media picker with caption/alt text, preview unpublished content via signed/authenticated preview, relation pickers/search for public recipes, ingredients and articles; drag-sort linked cards.
- Tip lifecycle: create draft → link recipe(s) → write EN/EL → review → publish → appears on recipe pages; archived tips disappear from public pages but historical data remains where relevant.
- Article lifecycle: draft → related entities → review → scheduled/published → archive. Sanitize/escape rich text; never allow arbitrary executable markup; safe image/media URLs.
- Reuse existing auditing/versioning; if new moderation audit is needed implement minimal event log.

## Stage 3 — Public Recipe Tips & Advice integration
- On eligible public recipe page render an unobtrusive "Tips & Advice" section with type labels; optional "Storage", "Make ahead", "Substitutions", "Troubleshooting" display. Prioritize user experience and mobile readability, not visual clutter.
- Link to related public editorial articles, ingredient encyclopedia and optional related recipes; article link cards reverse-link to recipe.
- Handle bilingual translations and localized links; safe empty state (hide section if none). Respect recipe version and privacy restrictions and hide archived/unapproved tips.
- Integrate with printable recipe page only when the tip should be printable; optional collapse/expand; ensure no breakage to Cooking Mode, servings, revisions or Make It Your Own variations. Variations must not automatically inherit factual advice if assumptions change.
- Add appropriate accessible headings, keyboard interaction, semantic metadata and caching with invalidation on content changes.

## Stage 4 — Public Editorial Articles hub
- Build localized `/en/articles` and `/el/articles` (or established route conventions); paginated discoverable article listing, categories/topic filters, featured article, search, article detail with hero image, byline, published/updated dates, reading-time estimate (optional), safe table of contents for long pieces, related articles and related public recipes.
- Related ingredient encyclopedia pages and related recipe tips when published; no leakage of private/shared recipes.
- SEO: localized unique URLs, title/description, canonical/hreflang, OpenGraph image, XML sitemap (if existing), structured Article/BlogPosting schema only with valid fields; no duplicate content. Account for scheduled publish and unpublish.
- Integrate article navigation into existing homepage/My Kitchen where suitable, without redesigning unrelated pages.

## Stage 5 — Newsletter subscription & preferences
- Public EN/EL subscription form in homepage/footer/articles; optional signed-in profile preferences. Explain frequency and content. Unchecked, unbundled consent; optional topic choices only if useful. Rate-limit and protect against bot submissions. Show privacy notice link.
- **Double opt-in recommended:** subscribe request creates PENDING; send confirmation email with expiring token; only after confirmation becomes CONFIRMED. Avoid account enumeration and token leakage. Existing registered users are *not* auto-subscribed. Opt-out promptly, without forcing a login; use tamper-resistant unsubscribe URL and clear success message. No tracking pixels by default.
- Support unsubscribe from every promotional email; confirm preferences and locale; allow resubscribe only following a fresh affirmative opt-in. Honor subscriber deletion/access requests with an appropriate, minimal suppression mechanism.
- Security: secure URL generation, APP_URL HTTPS in production, token hashes, validation, throttling, CSRF, mass-assignment guard, minimal error information.
- Legal check: GDPR/ePrivacy direct-marketing requirements vary by context; obtain project-owner approval of consent notice, policy, lawful basis, retention and contact details before real subscriber acquisition/send. Do not assert compliance by code alone.

## Stage 6 — Newsletter campaign composer, previews and scheduling
- Filament Campaign Resource with locale-dependent subject/preheader, curated sections (articles, recipes, tips), preview desktop/mobile EN/EL, recipient count estimates, test send to authorized tester using sandbox, approval workflow and scheduled send option.
- Only approved/public content may enter campaign; capture title/excerpt/image/link **snapshots** for each locale at approval/send. If content goes private/unpublished before send, block it or require explicit replacement, not leak it. Include a plain-text alternative and accessible HTML with correct alt text.
- Sending via Laravel Mail/Notifications + queues and scheduling compatible with installed Laravel version; no unbounded synchronous bulk sending. Queue chunks/jobs, recipient eligibility immediately before send, transaction-safe idempotency, throttling, retry/backoff, failure/suppression handling. Avoid duplicate deliveries after worker retries or command restarts.
- Correct recipient locale and opt-in eligibility; every email includes working unsubscribe link and sender information. No attachment-based mass content by default.
- Campaign states and controls: draft → reviewed/approved → scheduled → sending → sent (or cancelled/paused). No editing of live campaign snapshot; test sends clearly marked. **Never dispatch a real campaign during development or automatically on specification completion.** A separate explicit human approval is required for a live send.
- Validate actual mail quota/cost separately; Mailtrap sandbox is for testing and not the real marketing provider. Expose environmental readiness checks without logging secrets.

## Stage 7 — Analytics integration
- Reuse existing `AnalyticsTracker`, vocabulary, reporting and consent/privacy framework—do not create a second analytics system. Suggested events:
  - `article_view` (consent-aware), `article_recipe_click`, `article_related_tip_click`;
  - `recipe_tip_view` or `recipe_tip_expand` (only when meaningfully displayed/engaged; avoid duplicate on every render);
  - `newsletter_subscription_requested`, `newsletter_subscription_confirmed`, `newsletter_unsubscribed` as **operational** aggregate events with no raw email/token; `newsletter_campaign_sent` and eligible send/delivery counts (operational, not proof of inbox delivery);
  - Optional consented `newsletter_link_click` via safe redirect, not compulsory; no open tracking pixel by default.
- Respect global analytics flags and reporting permissions. Do not put subscriber identifiers, raw emails, newsletter tokens, personal/private recipes or full URLs with tokens in analytics.
- Filament reporting by article/tip/topic/campaign and language, date window, links to recipes, subscribers confirmed/unsubscribed, send/failed/skipped counts; clarify submitted vs actually delivered. Add CSV exports only through existing admin permission checks.
- For links to recipes and articles, track attribution only in privacy-preserving aggregate manner and if policy/consent supports it.

## Stage 8 — Tests and quality gates
Automated tests/factories (adapt to framework) must cover:
- Bilingual validation and locale routes, untranslated drafts vs public publication policy, slug collision, article SEO and scheduled publish.
- Recipe ↔ tips ↔ articles many-to-many linking, ordering, unlink, archived status, privacy/revision policy, no private recipe leakage from articles/newsletters/OpenGraph/search/sitemap.
- Filament permissions: contributor cannot publish/approve/campaign-send; no cross-user/private recipe exposure; sanitized content and safe uploads.
- Signup/double opt-in, duplicate emails, expired/reused confirmation tokens, bot/rate limits, unsubscribed/suppressed, changed preferences, signed routes, unsubscribe without login.
- Campaign approval/snapshots, exclusion of private/unpublished content, send concurrency/idempotency and queue retry, failed job handling, no unconfirmed recipients.
- HTML + plain text, mobile/responsive, accessibility; Mailtrap sandbox/manual smoke test; avoid real sends.
- Analytics events adhere to consent flags, are scoped correctly and never store subscriber sensitive fields.
- Regression: recipe editor, recipe revisions, Filament, public recipe routes, Cooking Mode, Shopping Lists, Meal Planner, sharing, existing mail notifications.
- Run safe relevant tests and migrations in a dedicated local/test database, not production. Record exact commands and results, do not claim passed tests not executed.

## Stage 9 — Documentation, completion and deployment handoff
- Document editorial roles and workflow, links between tips/articles/recipes, subscriber consent flow, newsletter sending process, failure/retry, scheduler/worker setup, localization, moderation, analytics, backup/retention and required production environment configuration.
- Update `TODO.md` by marking #84 and #85 only when all their intended parts are genuinely implemented. Mark any limitations/remaining production prerequisites honestly. Ensure docs are concise and actionable.
- Production readiness checklist (not automatic deployment): backed-up data, additive migrations, HTTPS/APP_URL, branded sender domain SPF/DKIM/DMARC, SMTP or ESP limits, queue workers & scheduler, opt-in content approved, privacy policy, tested unsubscribe, sending permissions, monitoring.
- Do not enable live sending or schedule/send campaigns until explicitly approved.

## Stage checkpoint protocol — mandatory
After each stage update the appended checkpoint with:
- Stage number and status (NOT STARTED / IN PROGRESS / DONE / BLOCKED)
- What was implemented and whether integrated into frontend/Filament
- Exact files created/modified and migrations added/applied in local/test
- Commands/tests actually executed and pass/fail results
- Pending tasks/blockers and exact next Codex command
- Git status/commit reference if relevant (do not commit unless existing workflow explicitly requires it)
- Verified remaining Codex usage only if available; stop safely at <=10% when verifiable.

## Codex invocation
**Read `cooking_content_newsletter_implementation.md` completely. Start with Stage 0 audit, then implement Stages 1–9 sequentially without routine approvals. Reuse existing app infrastructure, make only safe additive changes and finish full integration. After each stage update the Implementation Checkpoint in this file. Never send real newsletter emails or deploy to production without explicit user approval. If verified Codex usage remaining is <=10%, stop at a safe checkpoint; if not observable, do not invent a number. Preserve existing work and document any blockers.**

---

## Implementation Checkpoint
| Stage | Status | Notes |
|---|---|---|
| 0 — Audit | DONE | Existing stack and feature gaps verified. See Stage 0 record. |
| 1 — Schema | DONE | Editorial and newsletter schemas applied in disposable PostgreSQL. |
| 2 — Editorial Admin | DONE | Editorial staff can author, preview, review and publish. Subscriber/campaign listings restricted. |
| 3 — Recipe Tips Frontend | DONE | Localized tips and opt-in print output, guarded by current recipe revision and public visibility. |
| 4 — Articles Frontend | DONE | Localized searchable listings and article detail with live relationship filtering and SEO. |
| 5 — Subscribers | DONE | Bilingual opt-in confirmation, unsubscribe, language preferences and suppression. Acquisition defaults off. |
| 6 — Campaigns & Queue | DONE | Bilingual composition, independent approval, locked snapshots and separate release controls. |
| 7 — Analytics | DONE | Existing tracker records consented editorial engagement and anonymous operational counters. |
| 8 — Tests | DONE | Targeted PostgreSQL, Chromium, two-process submission check, JavaScript and Mailtrap sandbox passed. |
| 9 — Handoff | DONE | Runbook and TODO updated. Local validation complete; production activation pending owner approval. |

### Latest checkpoint notes
- Date: 2026-12-13
- Stage: 9 — DONE
- Completed: bilingual tip and article workflows, consent and preferences, campaign composing and guarded release, reporting, verification and deployment handoff.
- Files changed: stage records below list the implementation files. Handoff is in `documentation/editorial-newsletter.md` and `TODO.md`.
- Database migrations: four additive migrations applied to fresh disposable PostgreSQL databases, none applied to production.
- Tests/commands and results: final targeted regression run passed 49 tests and 398 assertions; final focused editorial/newsletter/analytics run passed 19 tests and 152 assertions. Build, JS, Pint, production-mode config and route cache checks, mobile browser checks, Mailtrap sandbox, and the two-process delivery check passed.
- Remaining/blockers: production privacy/consent, sending provider and quota, queue/scheduler and logging verification, and explicit owner approval for acquisition, retention and any live campaign. Acquisition, live release and retention remain disabled in the workspace.
- Next action: use the deployment runbook to verify staging and obtain owner approval before enabling acquisition or a real send. No other implementation stage remains.
- Verified Codex usage remaining: unavailable.

### Stage 0 record

- Laravel 13.39, Filament 5.11, Livewire 4.4, Astrotomic 11.17, Shield 4.3, and Boost 2.10 are installed. PHP and Composer are available. Boost setup was completed in this workspace before this task.
- Feature #84 has no application entities or routes. Feature #85 has ingredient advice, but no recipe-linked editorial tips. Preserve unrelated work, including the existing authentication changes.
- Reuse `Recipe::published()` and `Recipe::isPubliclyAccessible()`, localized recipe translations and URLs, existing media storage, and the Shield role/permission mapping. Keep editorial versions out of recipe revision tables and apply their separation of authorship and approval.
- The application already has a database queue, Mailtrap sandbox configuration, a scheduler, and consent-aware `AnalyticsTracker`. Use the existing analytics vocabulary and extend it through its normal configuration. Keep acquisition and live delivery disabled pending owner approval.
- Commands executed: `git status --short`, `php -v`, `composer -V`, `composer show --direct`, `php artisan route:list --path=articles`, and targeted source/migration searches. The route query confirmed there are no article routes. No migrations or mail were run in Stage 0. No baseline integration suite was repeated in this audit.
- Files changed: this checkpoint only. No commit created. Verified Codex usage is unavailable.
- Next action: implement Stage 1 additive schema and Eloquent relationships, then validate on a fresh isolated PostgreSQL database.

### Stage 1 record

- Added separate article, article translation/version, tip and tip translation tables with ordered recipe, ingredient and tip pivots. Added subscriber, hashed consent token, campaign, typed item and delivery tables. Newsletter recipient addresses and fingerprints are hidden from model serialization. Unsigned delivery state is service-managed.
- Files: `database/migrations/2026_12_13_160000_create_editorial_content_tables.php`, `database/migrations/2026_12_13_160100_create_newsletter_tables.php`, `app/Models/{EditorialArticle,EditorialArticleTranslation,EditorialArticleVersion,RecipeTip,RecipeTipTranslation,NewsletterSubscriber,NewsletterConsentToken,NewsletterCampaign,NewsletterCampaignItem,NewsletterDelivery,Recipe}.php`.
- Ran PHP lint, Pint and `git diff --check`. Both new migrations applied using `APP_ENV=testing DB_HOST=/tmp/magirevo-editorial-pg DB_PORT=55441 DB_DATABASE=magirevo_editorial_test DB_USERNAME=codespace DB_PASSWORD= php artisan migrate --force --no-interaction`. No production migrations or sends.
- No frontend or Filament changes in this stage. Next action: permission grants, transactional publication with bilingual validation, and Filament management in Stage 2.

### Stage 2 record

- Added transactional draft editing with edit-version checks, independent review, required EN/EL publication content, scheduled article visibility, archive and approved article history. Rich content is escaped plain-text paragraphs. The hero picker is limited to already-public category images from existing storage.
- Filament resources are under `/admin/editorial`; editorial actions use existing verified staff permissions and signed preview. Subscriber and campaign listings are permission-restricted. Composition actions belong to Stage 6.
- Files: `app/Services/EditorialPublishingService.php`, `app/Support/AppPermissions.php`, `app/Filament/Resources/Editorial/**`, `app/Http/Controllers/EditorialPreviewController.php`, `resources/views/editorial/preview.blade.php`, `lang/{en,el}/editorial.php`, `routes/web.php`, `tests/Feature/EditorialPublishingTest.php`. Migration `2026_12_13_160200_grant_editorial_permissions.php` applied only to the disposable database.
- `php artisan route:list --path=admin` confirmed all four resources. On the isolated PostgreSQL connection, `vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Feature/EditorialPublishingTest.php` passed (2 tests, 11 assertions).
- Next action: bind tips to their reviewed recipe revisions and add the public/print sections. Reverse article links will become usable when the article route is added in Stage 4.

### Stage 3 record

- Added collapsible EN/EL tips on public recipes and a print-only eligibility switch. Tip links are attached to the recipe revision selected in the editor and are hidden on later revisions until reviewed again. No inheritance onto a variation. Archived and unpublished tips are excluded; recipe routes remain the source of access decisions.
- Files: `app/Models/{Recipe,RecipeTip,EditorialArticle}.php`, `app/Services/EditorialPublishingService.php`, `app/Http/Controllers/RecipeController.php`, `resources/views/recipes/{show,print,partials/editorial-tips}.blade.php`, `resources/css/app.css`, `tests/Feature/EditorialPublishingTest.php`. Applied `2026_12_13_160300_bind_recipe_tips_to_reviewed_revisions.php` in the disposable test database only.
- Ran `php artisan migrate --force --no-interaction` and `vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Feature/EditorialPublishingTest.php` against isolated PostgreSQL. All 3 tests and 20 assertions passed.
- Next action: localized article listing, detail and links, public media, search, metadata and sitemap in Stage 4.

### Stage 4 record

- Added `/{locale}/articles` and localized slugs, featured ordering, search, topic filters, pagination, related links, current public recipe and ingredient checks, approved hero metadata, locale alternates, Article structured data and sitemap entries. Article discovery links from the shared footer. Drafts and scheduled content remain absent until publication time.
- Files: `app/Http/Controllers/{EditorialArticleController,SitemapController}.php`, `routes/web.php`, `resources/views/{editorial/index,editorial/show,sitemap,components/site/footer}.blade.php`, `resources/css/app.css`, `lang/{en,el}/editorial.php`, `tests/Feature/EditorialPublishingTest.php`. No new migrations.
- `npm run build`, Pint, route listing, and `git diff --check` passed. `vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Feature/EditorialPublishingTest.php` on isolated PostgreSQL passed (4 tests, 34 assertions).
- Next action: build opt-in, confirmation, unsubscribe and language preferences. Keep actual acquisition off until an owner-approved notice and policy are configured.

### Stage 5 record

- Added unbundled EN/EL signup, trapping and throttling, encrypted confirmation jobs, single-use hashed confirmation tokens, no-login unsubscribe, and token-gated locale preferences. Suppression removes the address and invalidates outstanding grants while retaining the keyed fingerprint. Ordinary registration never subscribes anyone.
- Files: `config/newsletter.php`, `app/Services/{NewsletterConfiguration,NewsletterSubscriptions}.php`, `app/Http/Controllers/NewsletterSubscriptionController.php`, `app/Jobs/RequestNewsletterSubscription.php`, `app/Notifications/ConfirmNewsletterSubscription.php`, `app/Providers/AppServiceProvider.php`, `app/Filament/Resources/Editorial/NewsletterSubscriberResource.php`, `routes/web.php`, `resources/views/{newsletter/*,components/site/footer}.blade.php`, `resources/css/app.css`, `lang/{en,el}/newsletter.php`, `tests/Feature/NewsletterSubscriptionTest.php`. No new migrations.
- Disposable PostgreSQL command `vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Feature/NewsletterSubscriptionTest.php` passed (2 tests, 34 assertions) with faked notifications. No real acquisition or sending.
- Next action: localized campaign composition, frozen snapshots, eligibility checks and guarded dispatch. Production acquisition requires owner-approved notice, privacy policy and retention settings.

### Stage 6 record

- Added campaign composing, localized preview and sandbox test-send controls, independent approval, frozen item/copy snapshots, and separate release authorization with a campaign key. Live scheduling defaults off. The queue checks content, eligibility and opt-out status again at send time. An ambiguous external submission is marked uncertain rather than re-sent; the unsubscribe grant is committed before the provider call.
- Files: `app/Services/{NewsletterCampaigns,NewsletterConfiguration,NewsletterDeliveryService,EditorialPublishingService}.php`, `app/Jobs/SendNewsletterDelivery.php`, `app/Console/Commands/DispatchNewsletter.php`, `app/Mail/NewsletterEdition.php`, `app/Filament/Resources/Editorial/{NewsletterCampaignResource,EditorialContentResource}.php`, `app/Http/Controllers/NewsletterCampaignPreviewController.php`, `bootstrap/app.php`, `routes/web.php`, `resources/views/newsletter/mail/{html,text}.blade.php`, `lang/{en,el}/newsletter.php`, `tests/Feature/NewsletterCampaignTest.php`. No new migrations.
- Disposable PostgreSQL command `vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Feature/NewsletterCampaignTest.php` passed (3 tests, 20 assertions). The tests used queue fakes and the in-memory mail transport. Fixed a snapshot-comparison failure caused by PostgreSQL JSONB object key reordering. No real campaign approved, queued or sent.
- Next action: recording and reporting through the existing privacy-aware analytics subsystem. Add the separate Mailtrap sandbox smoke check during Stage 8.

### Stage 7 record

- Extended existing analytics vocabulary, tracker, reporting and purge with article views, recipe link clicks, article/tip expansion, and aggregate newsletter operation counts. Only consented public editorial events have subject IDs. Subscription and delivery event receipts use anonymous dimensions. Campaign reports show aggregate statuses by language and date and distinguish submission from inbox delivery.
- Files: `app/Support/AnalyticsVocabulary.php`, `app/Services/{AnalyticsTracker,AnalyticsReportService,NewsletterDeliveryService,NewsletterSubscriptions}.php`, `app/Console/Commands/PurgeAnalytics.php`, `app/Http/Controllers/{EditorialAnalyticsController,EditorialArticleController,NewsletterSubscriptionController}.php`, `routes/web.php`, `resources/js/app.js`, `resources/views/{editorial/show,recipes/partials/editorial-tips,filament/pages/analytics}.blade.php`, `lang/{en,el}/analytics.php`, `tests/Feature/{EditorialPublishingTest,NewsletterSubscriptionTest}.php`. No new migrations.
- Disposable PostgreSQL command `vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Feature/EditorialPublishingTest.php tests/Feature/NewsletterSubscriptionTest.php tests/Feature/NewsletterCampaignTest.php tests/Feature/ProductAnalyticsTest.php` passed (14 tests, 122 assertions). `npm run build`, Pint and `git diff --check` passed.
- Next action: test expiration, CSRF, revision changes, ambiguous SMTP attempts, recipe/planner regressions and Mailtrap sandbox.

### Stage 8 record

- Added executable Filament draft/slug collision, revision invalidation, token expiry/CSRF and ambiguous-provider retry tests. Completed direct article backlinks and verified safe paragraph headings. Fixed a JavaScript regression by moving editorial listeners outside the nested-planning initializer. Added provider pacing for newsletter jobs.
- Files: `tests/Feature/{EditorialPublishingTest,NewsletterSubscriptionTest,NewsletterCampaignTest}.php`, `app/Http/Controllers/{EditorialArticleController,EditorialPreviewController,NewsletterCampaignPreviewController,RecipeController}.php`, `app/Jobs/SendNewsletterDelivery.php`, `app/Providers/AppServiceProvider.php`, `config/newsletter.php`, `resources/js/app.js`, `resources/views/{editorial/show,recipes/show}.blade.php`, `lang/{en,el}/editorial.php`. No new migrations.
- Disposable PostgreSQL focused regression run: 48 tests and 391 assertions passed. The full-directory discovery attempt exited 255 without a result; the explicit-file run with a 512 MB ceiling passed. Exact command below. No full-suite pass is claimed.
- `node --test tests/js/*.test.js` passed (4 files), and `npm run build` passed. Chromium confirmed Greek locale, labelled email and consent fields, unchecked required consent and no horizontal overflow at 390 px.
- `bash /tmp/magirevo-newsletter-check/race.sh` used disposable PostgreSQL and in-memory mail; two independent workers produced one recorded submission attempt. The private Mailtrap smoke script confirmed a synthetic signup and sent a marked Greek HTML/plain-text preview with a working unsubscribe link. The preview-only retry passed after the sandbox rejected the immediately consecutive first preview with its per-second limit. No real campaign sent.
- Next action: operational readiness and retention instructions, deployment safeguards, update features #84/#85 with remaining owner approvals, and final focused verification.

The PostgreSQL run used this command with the disposable connection variables documented in Stage 1:

```sh
php -d memory_limit=512M vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php --filter='EditorialPublishingTest|NewsletterSubscriptionTest|NewsletterCampaignTest|ProductAnalyticsTest|PasswordResetTest|PublicNavigationTest|test_admin_can_approve_in_review_revision_from_the_view_page|test_direct_edit_of_a_live_recipe_is_blocked|test_authenticated_users_can_start_and_resume_a_private_immutable_session|test_generation_is_idempotent|test_greek_planner_renders_translated_labels_and_recipe_titles|test_owner_shares_with_a_verified_user_who_is_notified_and_can_read_it|test_email_delivery_is_queued_to_the_requested_address_and_keeps_token_out_of_audit_metadata|test_only_public_published_recipes_appear_in_the_sitemap_and_listing' tests/Feature/EditorialPublishingTest.php tests/Feature/NewsletterSubscriptionTest.php tests/Feature/NewsletterCampaignTest.php tests/Feature/ProductAnalyticsTest.php tests/Feature/PasswordResetTest.php tests/Feature/PublicNavigationTest.php tests/Feature/RecipeRevisionResourceTest.php tests/Feature/CookingSessionTest.php tests/Feature/ShoppingListTest.php tests/Feature/MealPlanTest.php tests/Feature/RecipeSharingTest.php tests/Feature/MealPlanSharingTest.php tests/Feature/SecurityValidationTest.php
```

### Stage 9 record

- Added the secret-free `php artisan newsletter:status` check, disabled-by-default retention, exact subscriber lookup, and production transport safeguards. Cancellation marks unsent queued deliveries skipped. Updated the operations guide, README and TODO #84/#85. Added tip-to-recipe report links and retention coverage.
- Files: `documentation/editorial-newsletter.md`, `TODO.md`, `README.md`, `.env.example`, `config/newsletter.php`, `bootstrap/app.php`, `app/Console/Commands/{NewsletterStatus,PurgeNewsletter}.php`, `app/Services/{NewsletterConfiguration,NewsletterSubscriptions,NewsletterCampaigns,AnalyticsReportService}.php`, `app/Filament/Resources/Editorial/NewsletterSubscriberResource.php`, `lang/{en,el}/newsletter.php`, `tests/Feature/{NewsletterSubscriptionTest,EditorialPublishingTest}.php`. No new migrations.
- The Stage 8 explicit-file PostgreSQL command reran successfully (49 tests, 398 assertions). The final disposable PostgreSQL command `vendor/bin/phpunit --bootstrap tests/Support/PreserveDatabaseBootstrap.php tests/Feature/EditorialPublishingTest.php tests/Feature/NewsletterSubscriptionTest.php tests/Feature/NewsletterCampaignTest.php tests/Feature/ProductAnalyticsTest.php` passed (19 tests, 152 assertions).
- `php artisan newsletter:status --no-interaction` reported acquisition, live release and retention disabled. `CACHE_STORE=array php artisan schedule:list --no-interaction` showed the dispatch and retention schedule. `php artisan config:cache` and `php artisan route:cache` succeeded using temporary cache paths with production-mode settings. `node --test tests/js/*.test.js`, `npm run build`, Pint and `git diff --check` passed.
- Git working tree changes were left uncommitted. No production settings, migrations, subscribers or release actions were applied. No live campaign sent.
