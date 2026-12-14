<?php

namespace App\Support;

use Illuminate\Database\Migrations\Migrator;
use RuntimeException;

final class BaselineMigrator extends Migrator
{
    /** Laravel resolves these paths after loading the SQL baseline on a new database. */
    public function paths(): array
    {
        $paths = parent::paths();
        if (! $this->repositoryExists()) {
            return $paths;
        }

        $history = self::history();
        $ran = $this->getRepository()->getRan();
        $names = array_keys($history);
        $applied = array_values(array_intersect($names, $ran));
        if ($applied === $names) {
            return $paths;
        }

        if ($applied !== array_slice($names, 0, count($applied)) || ($ran && ! $applied)) {
            throw new RuntimeException('Unexpected migration history. Review the ledger before upgrading.');
        }

        $archive = database_path('migration-history');
        if (array_keys($this->getMigrationFiles($archive)) !== $names) {
            throw new RuntimeException('Migration archive differs from its manifest.');
        }

        foreach ($history as $name => $digest) {
            if (hash_file('sha256', "$archive/$name.php") !== $digest) {
                throw new RuntimeException("Migration archive checksum mismatch for $name.");
            }
        }

        return [...$paths, $archive];
    }

    /** @return array<string, string> Original migration names mapped to file checksums. */
    public static function history(): array
    {
        $history = [];
        foreach (file(database_path('migration-history/SHA256SUMS'), FILE_IGNORE_NEW_LINES) as $line) {
            [$digest, $filename] = explode('  ', $line);
            $history[basename($filename, '.php')] = $digest;
        }
        if (count($history) !== 78) {
            throw new RuntimeException('Expected exactly 78 archived migrations.');
        }

        return $history;
    }
}
