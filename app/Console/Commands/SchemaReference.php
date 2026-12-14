<?php

namespace App\Console\Commands;

use App\Support\BaselineMigrator;
use App\Support\PostgresSchemaReference;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

class SchemaReference extends Command
{
    protected $signature = 'schema:reference {--table= : Generate one table page} {--check : Report differences without writing files}';

    protected $description = 'Document the public PostgreSQL schema in documentation/database';

    public function handle(PostgresSchemaReference $reference): int
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'pgsql') {
            $this->error('PostgreSQL is required.');

            return self::FAILURE;
        }
        $migrations = BaselineMigrator::history() + app('migrator')->getMigrationFiles(database_path('migrations'));
        if (! $db->getSchemaBuilder()->hasTable('public.migrations')
            || array_diff(array_keys($migrations), $db->table('public.migrations')->useWritePdo()->pluck('migration')->all())) {
            $this->error('Use a fully migrated PostgreSQL database to generate the reference.');

            return self::FAILURE;
        }

        $pages = $reference->generate($db);
        $root = base_path('documentation/database');
        if ($this->option('table') !== null) {
            $path = 'tables/'.$this->option('table').'.md';
            if (! isset($pages[$path])) {
                $this->error('Unknown public table.');

                return self::FAILURE;
            }
            $pages = [$path => $pages[$path]];
        } else {
            foreach (glob($root.'/tables/*.md') as $file) {
                if (! isset($pages['tables/'.basename($file)])) {
                    $this->error('Review obsolete table page before regenerating: '.basename($file));

                    return self::FAILURE;
                }
            }
        }

        $changed = 0;
        foreach ($pages as $path => $body) {
            $file = "$root/$path";
            if (is_file($file) && File::get($file) === $body) {
                continue;
            }
            $changed++;
            if ($this->option('check')) {
                $this->warn("Outdated or missing: $path");

                continue;
            }
            File::ensureDirectoryExists(dirname($file));
            File::replace($file, $body, 0644);
            if (File::get($file) !== $body) {
                throw new RuntimeException("Failed to write $path");
            }
        }

        $this->info(count($pages)." pages compared, $changed differences.");

        return $this->option('check') && $changed ? self::FAILURE : self::SUCCESS;
    }
}
