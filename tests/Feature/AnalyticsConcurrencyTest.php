<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Committed fixtures live only in a new additive namespace; existing schemas are never reset. */
class AnalyticsConcurrencyTest extends TestCase
{
    private string $schema;

    private array $originalAnalytics;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertStringEndsWith('_test', DB::connection()->getDatabaseName());
        $this->originalAnalytics = $this->publicAnalytics();
        $this->schema = 'analytics_release_'.bin2hex(random_bytes(8));
        DB::statement('CREATE SCHEMA "'.$this->schema.'"');
        config(['database.connections.pgsql.search_path' => [$this->schema, 'public']]);
        DB::purge('pgsql');
        $this->assertSame($this->schema, DB::selectOne('SELECT current_schema() AS schema')->schema);
        foreach (['2026_11_11_100000_create_analytics_tables.php', '2026_11_11_130000_create_analytics_retention_state_table.php'] as $migration) {
            (require database_path('migration-history/'.$migration))->up();
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->originalAnalytics)) {
            $this->assertSame($this->originalAnalytics, $this->publicAnalytics(), 'Analytics races changed existing public analytics data.');
        }
        // Preserve the new scratch namespace for inspection; no drop/truncate/reset commands.
        parent::tearDown();
    }

    private function publicAnalytics(): array
    {
        $fingerprints = [];
        foreach (['analytics_events', 'analytics_daily_metrics', 'analytics_receipts', 'analytics_retention_state'] as $table) {
            $fingerprints[$table] = (array) DB::selectOne('SELECT count(*) AS rows, md5(coalesce(string_agg(row_to_json(t)::text, chr(10) ORDER BY row_to_json(t)::text), \'\')) AS hash FROM public.'.$table.' t');
        }

        return $fingerprints;
    }

    private function race(array $jobs): array
    {
        $barrier = (string) (microtime(true) + 0.5);
        $processes = [];
        foreach ($jobs as [$action, $interactions]) {
            $process = proc_open([PHP_BINARY, base_path('tests/Support/AnalyticsConcurrencyWorker.php'), $this->schema,
                DB::connection()->getDatabaseName(), $action, json_encode($interactions, JSON_THROW_ON_ERROR), $barrier],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(),
                [...getenv(), 'APP_ENV' => 'testing', 'DB_DATABASE' => DB::connection()->getDatabaseName(), 'DB_URL' => '', 'XDEBUG_MODE' => 'off']);
            $this->assertIsResource($process);
            $processes[] = [$process, $pipes];
        }
        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), $error);
            $this->assertJson($output, $error);
            $results[] = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    public function test_concurrent_product_replay_counts_one_event_and_one_increment(): void
    {
        $id = (string) Str::uuid();
        $results = $this->race([['product', [$id]], ['product', [$id]]]);
        $this->assertSame(1, array_sum(array_column($results, 'accepted')));
        $this->assertDatabaseCount('analytics_events', 1);
        $this->assertSame(1, (int) DB::table('analytics_daily_metrics')->sum('event_count'));
    }

    public function test_concurrent_transport_retries_create_one_anonymous_receipt(): void
    {
        $id = (string) Str::uuid();
        $results = $this->race([['operational', [$id]], ['operational', [$id]]]);
        $this->assertSame(1, array_sum(array_column($results, 'accepted')));
        $this->assertDatabaseCount('analytics_events', 0);
        $this->assertDatabaseCount('analytics_receipts', 1);
        $this->assertSame(1, (int) DB::table('analytics_daily_metrics')->sum('event_count'));
    }

    public function test_reconciliation_and_concurrent_writes_preserve_every_increment(): void
    {
        $ids = array_map(fn () => (string) Str::uuid(), range(1, 40));
        $results = $this->race([['product', $ids], ['reconcile', array_fill(0, 10, null)]]);
        $this->assertSame(40, $results[0]['accepted']);
        $this->assertSame(10, $results[1]['accepted']);
        $this->assertDatabaseCount('analytics_events', 40);
        $this->assertSame(40, (int) DB::table('analytics_daily_metrics')->sum('event_count'));
    }
}
