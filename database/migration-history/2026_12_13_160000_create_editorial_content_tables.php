<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('editorial_articles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('hero_media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->boolean('featured')->default(false);
            $table->timestampTz('publish_at')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->unsignedInteger('edit_version')->default(1);
            $table->timestampsTz();
            $table->index(['status', 'published_at']);
        });

        Schema::create('editorial_article_translations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('editorial_article_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 2);
            $table->string('title')->default('');
            $table->string('slug')->nullable();
            $table->text('excerpt')->nullable();
            $table->text('body')->nullable();
            $table->string('seo_title')->nullable();
            $table->string('seo_description')->nullable();
            $table->string('hero_alt')->nullable();
            $table->string('hero_caption')->nullable();
            $table->unique(['editorial_article_id', 'locale'], 'editorial_article_locale_unique');
            $table->unique(['locale', 'slug']);
        });

        Schema::create('recipe_tips', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 24);
            $table->string('status', 20)->default('draft');
            $table->boolean('printable')->default(false);
            $table->timestampTz('published_at')->nullable();
            $table->unsignedInteger('edit_version')->default(1);
            $table->timestampsTz();
            $table->index(['status', 'published_at']);
        });

        Schema::create('recipe_tip_translations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('recipe_tip_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 2);
            $table->string('heading')->default('');
            $table->text('body')->nullable();
            $table->unique(['recipe_tip_id', 'locale']);
        });

        Schema::create('editorial_article_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('editorial_article_id')->constrained()->cascadeOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('edit_version');
            $table->jsonb('snapshot');
            $table->timestampTz('created_at');
            $table->unique(['editorial_article_id', 'edit_version'], 'editorial_article_version_unique');
        });

        foreach ([
            'recipe_tip_links' => ['recipe_tip', 'recipe'],
            'article_recipe_links' => ['editorial_article', 'recipe'],
            'article_ingredient_links' => ['editorial_article', 'ingredient'],
            'article_tip_links' => ['editorial_article', 'recipe_tip'],
        ] as $tableName => [$left, $right]) {
            Schema::create($tableName, function (Blueprint $table) use ($left, $right): void {
                $table->foreignId($left.'_id')->constrained()->cascadeOnDelete();
                $table->foreignId($right.'_id')->constrained()->cascadeOnDelete();
                $table->unsignedInteger('sort_order')->default(0);
                $table->primary([$left.'_id', $right.'_id']);
                $table->index([$right.'_id', $left.'_id']);
            });
        }

        DB::statement("ALTER TABLE editorial_article_translations ADD CONSTRAINT article_locale_check CHECK (locale IN ('en', 'el'))");
        DB::statement("ALTER TABLE recipe_tip_translations ADD CONSTRAINT recipe_tip_locale_check CHECK (locale IN ('en', 'el'))");
    }

    public function down(): void
    {
        foreach (['article_tip_links', 'article_ingredient_links', 'article_recipe_links', 'recipe_tip_links', 'editorial_article_versions', 'recipe_tip_translations', 'recipe_tips', 'editorial_article_translations', 'editorial_articles'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
