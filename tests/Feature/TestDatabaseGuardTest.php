<?php

namespace Tests\Feature;

use App\Support\TestDatabaseGuard;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class TestDatabaseGuardTest extends TestCase
{
    public function test_an_unsafe_connection_is_rejected_even_on_retry(): void
    {
        config(['database.connections.unsafe' => [
            'driver' => 'pgsql',
            'database' => 'another_test',
            'host' => 'invalid.invalid',
        ]]);

        foreach ([1, 2] as $attempt) {
            try {
                DB::connection('unsafe');
                $this->fail("Unsafe connection accepted on attempt {$attempt}.");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Refusing to proceed', $exception->getMessage());
            }
        }
    }

    public function test_the_write_database_must_match_the_configured_test_database(): void
    {
        $connection = $this->createMock(PostgresConnection::class);
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('getDatabaseName')->willReturn('the_sunday_table_test');
        $connection->expects($this->once())->method('selectOne')
            ->with('SELECT current_database() AS name', [], false)
            ->willReturn((object) ['name' => 'magirevo']);

        $this->expectException(RuntimeException::class);
        TestDatabaseGuard::verify($connection);
    }
}
