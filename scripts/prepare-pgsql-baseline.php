<?php

// Run on a reviewed Laravel dump from an isolated migration-only database.
if (PHP_SAPI !== 'cli' || $argc !== 2 || ! is_file($argv[1])) {
    throw new RuntimeException('Expected a local Laravel PostgreSQL dump file.');
}

$dump = file_get_contents($argv[1]);
$files = glob(__DIR__.'/../database/migration-history/*.php');
$history = array_map(fn (string $file) => basename($file, '.php'), $files);

if (count($history) !== 78 || end($history) !== '2026_12_13_180536_create_cooking_record_photos_table'
    || preg_match_all('/^COPY /m', $dump) !== 1
    || ! preg_match('/^COPY public\.migrations \(id, migration, batch\) FROM stdin;\n(.*?)\n\\\\\.$/ms', $dump, $matches)
    || array_column(array_map(fn ($line) => explode("\t", $line), explode("\n", $matches[1])), 1) !== $history
    || preg_match('/^(CREATE SCHEMA|INSERT INTO|UPDATE |DELETE FROM|DROP )/m', $dump)) {
    throw new RuntimeException('Expected only the reviewed 78-migration public baseline.');
}

// Table-only resets may leave the functions and DBA-owned extensions in place.
$dump = preg_replace('/^CREATE FUNCTION public\./m', 'CREATE OR REPLACE FUNCTION public.', $dump, -1, $functions);
$dump = preg_replace('/^COMMENT ON EXTENSION (pg_trgm|unaccent) IS .*;$/m', '', $dump);
if ($functions !== 22) {
    throw new RuntimeException('Unexpected application function count.');
}

// Laravel invokes psql without ON_ERROR_STOP. Commit schema and ledger together.
echo "-- Prepared by scripts/prepare-pgsql-baseline.php\n\\set ON_ERROR_STOP on\nBEGIN;\n", rtrim($dump), "\nCOMMIT;\n";
