# Editorial content and the My Kitchen newsletter

## Editorial workflow

- In Filament, open **Editorial → Recipe tips** or **Editorial articles**. Verified staff with editorial edit permission can create drafts. The draft author can edit and submit that draft. A different staff member with editorial review permission can publish it or return it for changes. Archive an article before editing and re-reviewing it. Approved article history remains in the database.
- Complete English and Greek before publication. Use a localized, lowercase hyphenated slug for each article. Separate body paragraphs with a blank line. Start a standalone paragraph with two hash characters and a space to make it an article section. Two or more sections produce a table of contents.
- Select already-public recipes, ingredients, and tips where applicable, then drag to reorder. A tip is reviewed against the selected recipe revision. After a new recipe revision, archive the tip, return it to draft and relink it for review. Select **Printable** to include the tip in print views. Related cards, analytics and newsletter inclusion check current visibility.
- Choose hero media from approved public category images, using the existing image-management workflow. Supply localized alternative text and optional captions. Review rights, food-safety advice, and any health or nutrition claims before approving content. Omit claims without documented approved evidence.
- A future publication time hides the article from listings, detail routes and the sitemap until it is due. Archive content to remove it from public views immediately. Use the signed preview to review draft text.

## Consent and subscriber requests

Signup is off by default. Before enabling acquisition, obtain owner approval for the English and Greek checkbox copy, linked privacy notice, lawful basis, sender identity and contact address, retention periods, and handling of access, erasure and suppression. Keep the approved notice text per version. The deployed confirmation process only uses the current approved notice version. Relevant sources include the [Hellenic DPA's electronic marketing guidance](https://www.dpa.gr/el/enimerwtiko/thematikes_enotites/proothisiproiontwn/hlektronika_mesa_proothisi) and [Article 13 of the ePrivacy Directive](https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX%3A32002L0058).

- The checkbox is separate and unchecked. Signup creates a pending record. Only a completed confirmation form activates delivery. A site account is independent of newsletter consent. Every campaign email links to the opt-out and language settings.
- Authorized newsletter staff can look up an address by exact match without displaying a bulk list of addresses. Follow the approved request-verification process before sharing records or suppressing a subscriber. Suppression removes the deliverable email, invalidates grants and retains a keyed fingerprint. A normal opt-out permits a new affirmative signup and confirmation. Administrative suppression blocks it.
- Store NEWSLETTER_FINGERPRINT_KEY as a stable, independent secret of at least 32 characters. Back it up alongside the production application configuration. Replacing it without migrating fingerprints would undermine suppression. Avoid exporting the subscriber table into general analytics or application logs.
- When the owner approves retention, the newsletter purge command removes expired grants, never-confirmed abandoned signups and old delivery rows for terminal campaigns. Defaults are 14 days for abandoned signups and 365 days for terminal deliveries. Suppression fingerprints are retained. Apply the approved policy to backups and data held by the provider as well.

## Campaign workflow

1. Staff with permission to compose newsletter campaigns draft the name, EN/EL subjects and preheaders, optional copy, schedule and ordered article, recipe and tip references. Review both signed previews at desktop and mobile widths.
2. Use **Send Mailtrap test** with the configured sandbox recipient. This action checks the SMTP host against Mailtrap’s sandbox and labels the message. It does not create campaign delivery records.
3. Submit the draft. A different staff member with newsletter approval permission approves the localized snapshots. Verify the recipient estimate and content. If assets, references or publication state change before delivery, the campaign can pause. Cancel it and compose a replacement if the approved snapshot is no longer suitable.
4. Only after explicit project-owner approval, a staff member with newsletter release permission can enter the campaign approval key in **Authorize live delivery**. The production enable flag must also be on. The scheduler processes authorized campaigns at their due time.
5. The worker rechecks consent, locale and public content before every recipient. Use **Pause** to stop further deliveries, or **Cancel** to end a paused or scheduled campaign. Already submitted messages remain with the provider. A transport acceptance is shown as **Submitted**. Review uncertain delivery status against the provider dashboard before deciding whether to resend. Monitor provider bounces, complaints, and suppression rules.

The existing permission-backed analytics panel shows public article and tip engagement, anonymous subscription activity, and aggregate campaign states by locale and date. The new events follow the product analytics flags. Newsletter analytics carry no recipient identifiers, raw addresses, tokens, or tracking URLs. Emails omit tracking pixels.

## Deployment

- Back up PostgreSQL and verify a restore. Apply the four new additive migrations with the application’s normal deployment command. Grant editorial and newsletter abilities using the existing Shield roles, with authorship, approval and release reviewed separately.
- Set APP_ENV to production, APP_DEBUG to false, and APP_URL to the canonical HTTPS origin. Configure a dedicated private SMTP or supported provider with a branded sender domain and verified SPF, DKIM and DMARC. Populate NEWSLETTER_SENDER_DETAILS with the approved sender identity and contact details. Test deliverability and confirm provider quotas before release.
- Keep NEWSLETTER_ACQUISITION_ENABLED, NEWSLETTER_LIVE_ENABLED and NEWSLETTER_RETENTION_ENABLED off until the corresponding owner approvals. Supply NEWSLETTER_NOTICE_VERSION, the HTTPS NEWSLETTER_PRIVACY_URL and NEWSLETTER_FINGERPRINT_KEY before acquisition. Keep NEWSLETTER_SANDBOX_RECIPIENT unset on production.
- Run a supervised asynchronous queue worker with a timeout above the job’s 45 seconds and below the queue reservation timeout. Start with one delivery worker and the default NEWSLETTER_SENDS_PER_SECOND value of 1, then adjust for approved provider capacity. Use a shared cache when running multiple workers.
- Run Laravel’s scheduler every minute. The dispatch command processes only explicitly authorized work. The retention command is scheduled daily and exits unless enabled.
- Inspect configuration with the status command below. It makes no SMTP request. Rebuild config cache and restart workers after deployment configuration changes.
- Disable provider click rewriting and tracking pixels. At the proxy, CDN and APM, redact token path segments for /{locale}/newsletter/{confirm,unsubscribe,preferences}/{token} and suppress capture of newsletter request and staff action bodies. Protect queue, failed-job, backup and provider logs. Review alerting for queued, failed, uncertain and paused campaigns. Verify consent and unsubscribe on staging before any real campaign.

    php artisan newsletter:status
    php artisan config:cache
    php artisan queue:restart

No production deployment, subscriber acquisition, or real campaign release was performed during implementation.
