<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('newsletter_subscribers', function (Blueprint $table): void {
            $table->id();
            $table->string('email')->nullable()->unique();
            $table->char('email_fingerprint', 64)->unique();
            $table->string('locale', 2);
            $table->string('status', 16)->default('pending');
            $table->string('source', 32);
            $table->string('notice_version', 32);
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('unsubscribed_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'locale', 'id']);
        });

        Schema::create('newsletter_consent_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('newsletter_subscriber_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 16);
            $table->char('token_hash', 64)->unique();
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('used_at')->nullable();
            $table->timestampsTz();
            $table->index(['newsletter_subscriber_id', 'purpose'], 'newsletter_consent_subscriber_purpose');
        });

        Schema::create('newsletter_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('release_authorized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('status', 16)->default('draft');
            $table->jsonb('copy');
            $table->jsonb('approved_snapshot')->nullable();
            $table->uuid('send_key')->nullable()->unique();
            $table->timestampTz('scheduled_at')->nullable();
            $table->timestampTz('authorized_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'scheduled_at']);
        });

        Schema::create('newsletter_campaign_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('newsletter_campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recipe_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('editorial_article_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('recipe_tip_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->index(['newsletter_campaign_id', 'sort_order'], 'newsletter_items_order');
            foreach (['recipe_id', 'editorial_article_id', 'recipe_tip_id'] as $reference) {
                $table->unique(['newsletter_campaign_id', $reference], 'newsletter_items_unique_'.$reference);
            }
        });

        Schema::create('newsletter_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('newsletter_campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('newsletter_subscriber_id')->nullable()->constrained()->nullOnDelete();
            $table->string('locale', 2);
            $table->string('status', 16)->default('queued');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('provider_message_id')->nullable();
            $table->timestampTz('attempted_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampsTz();
            $table->unique(['newsletter_campaign_id', 'newsletter_subscriber_id'], 'newsletter_delivery_recipient_unique');
            $table->index(['newsletter_campaign_id', 'status'], 'newsletter_delivery_campaign_status');
        });

        DB::statement('ALTER TABLE newsletter_campaign_items ADD CONSTRAINT newsletter_item_one_reference CHECK (num_nonnulls(recipe_id, editorial_article_id, recipe_tip_id) = 1)');
        DB::statement('CREATE UNIQUE INDEX newsletter_lower_email_unique ON newsletter_subscribers (lower(email)) WHERE email IS NOT NULL');
        DB::statement("ALTER TABLE newsletter_subscribers ADD CONSTRAINT newsletter_locale_check CHECK (locale IN ('en', 'el'))");
    }

    public function down(): void
    {
        foreach (['newsletter_deliveries', 'newsletter_campaign_items', 'newsletter_campaigns', 'newsletter_consent_tokens', 'newsletter_subscribers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
