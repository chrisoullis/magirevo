<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class TestDatabaseGuard
{
    private const DATABASE = 'the_sunday_table_test';

    public function handle(ConnectionEstablished $event): void
    {
        try {
            self::verify($event->connection);
        } catch (\Throwable $exception) {
            // Laravel caches the connection before dispatching this event.
            DB::purge($event->connection->getName());
            throw $exception;
        }
    }

    public static function verify(Connection $database): void
    {
        if (! app()->environment('testing')
            || $database->getDriverName() !== 'pgsql'
            || $database->getDatabaseName() !== self::DATABASE
            || $database->selectOne('SELECT current_database() AS name', [], false)->name !== self::DATABASE) {
            throw new RuntimeException('Tests require APP_ENV=testing and PostgreSQL database '.self::DATABASE.'. Refusing to proceed.');
        }
    }
}
