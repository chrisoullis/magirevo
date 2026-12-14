<?php

namespace Tests\Feature;

use App\Support\AppPermissions;
use App\Support\BaselineMigrator;
use Illuminate\Database\Migrations\MigrationRepositoryInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgresBaselineTest extends TestCase
{
    use DatabaseTransactions;

    public function test_baseline_contains_only_migration_history_and_preserves_incremental_initialization(): void
    {
        $sql = file_get_contents(database_path('schema/pgsql-schema.sql'));
        $this->assertStringContainsString("\\set ON_ERROR_STOP on\nBEGIN;", $sql);
        $this->assertStringEndsWith("COMMIT;\n", $sql);
        $this->assertSame(1, preg_match_all('/^COPY /m', $sql));
        $this->assertStringContainsString('COPY public.migrations (id, migration, batch) FROM stdin;', $sql);
        $this->assertDoesNotMatchRegularExpression('/^CREATE FUNCTION /m', $sql);
        preg_match_all('/^\d+\t([^\t]+)\t\d+$/m', $sql, $rows);
        $files = array_keys(app('migrator')->getMigrationFiles(database_path('migrations')));
        $this->assertSame(array_keys(BaselineMigrator::history()), $rows[1]);
        $this->assertSame([], array_intersect($files, $rows[1]));
        $this->assertNotContains(database_path('migration-history'), app('migrator')->paths());
        $this->assertSame('2026_12_13_200000_initialize_schema_reference_data', $files[0]);
    }

    public function test_only_older_databases_discover_the_archive_and_gaps_are_rejected(): void
    {
        $names = array_keys(BaselineMigrator::history());
        $repository = $this->createStub(MigrationRepositoryInterface::class);
        $repository->method('repositoryExists')->willReturn(true);
        $repository->method('getRan')->willReturn(
            array_slice($names, 0, 60),
            $names,
            [$names[0], $names[2]],
        );
        $migrator = new BaselineMigrator($repository, app('db'), app('files'));
        $migrator->path('/package');
        $this->assertSame(['/package', database_path('migration-history')], $migrator->paths());
        $this->assertSame(['/package'], $migrator->paths());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unexpected migration history');
        $migrator->paths();
    }

    public function test_initialization_preserves_existing_plan_settings_and_permissions(): void
    {
        $this->assertDatabaseHas('plans', ['code' => 'free']);
        $this->assertDatabaseHas('recipe_revision_settings', ['key' => 'variation_edit_audit_since']);
        $this->assertDatabaseHas('analytics_retention_state', ['id' => 1]);
        $this->assertDatabaseHas('roles', ['name' => AppPermissions::ADMIN]);
        DB::table('plans')->where('code', 'free')->update(['max_personal_recipes' => 43]);
        DB::table('recipe_revision_settings')->where('key', 'content_guard')->update(['value' => 'enforce']);
        $tables = ['roles', 'permissions', 'role_has_permissions', 'plans', 'recipe_revision_settings', 'analytics_retention_state'];
        $snapshot = fn () => collect($tables)->mapWithKeys(fn ($table) => [
            $table => DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->sort()->values()->all(),
        ])->all();
        $before = $snapshot();
        (require database_path('migrations/2026_12_13_200000_initialize_schema_reference_data.php'))->up();
        $this->assertSame($before, $snapshot());
    }
}
