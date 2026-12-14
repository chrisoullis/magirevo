<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class SchemaReferenceTest extends TestCase
{
    public function test_reference_is_read_only_and_detects_drift_without_rewriting_files(): void
    {
        $base = base_path();
        $database = database_path();
        $temp = sys_get_temp_dir().'/schema-reference-'.bin2hex(random_bytes(12));
        File::makeDirectory($temp, 0700);
        try {
            app()->setBasePath($temp)->useDatabasePath($database);
            $root = $temp.'/documentation/database';
            $queries = [];
            DB::listen(function ($query) use (&$queries) {
                $queries[] = $query->sql;
            });
            $this->artisan('schema:reference --check')->assertFailed();
            $this->assertDirectoryDoesNotExist($root);
            $this->artisan('schema:reference')->assertSuccessful();
            $this->assertContains('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY', $queries);
            $this->assertStringContainsString('recipe_step_group_translation_guard()', File::get("$root/functions.md"));
            $this->assertStringContainsString('meal_plan_share_snapshot_immutable', File::get("$root/triggers.md"));
            $this->assertStringContainsString('gin_trgm_ops', File::get("$root/indexes.md"));
            $this->assertStringContainsString('t_categories["categories"] --> t_media["media"]', File::get("$root/relationships.md"));
            $file = "$root/tables/categories.md";
            $original = File::get($file);
            $this->assertStringContainsString('categories_parent_not_self_check', $original);
            $this->assertStringContainsString('ON DELETE SET NULL', $original);
            $this->artisan('schema:reference --check')->assertSuccessful();
            File::put($file, 'stale');
            $this->artisan('schema:reference --check')->assertFailed();
            $this->assertSame('stale', File::get($file));
            $this->artisan('schema:reference --table=../README')->assertFailed();
            $this->artisan('schema:reference --table=categories')->assertSuccessful();
            $this->assertSame($original, File::get($file));
            File::put("$root/tables/obsolete.md", 'obsolete');
            $this->artisan('schema:reference --check')->assertFailed();
        } finally {
            app()->setBasePath($base)->useDatabasePath($database);
            File::deleteDirectory($temp);
        }
    }
}
