<?php

use App\Services\AnalyticsTracker;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $schema, $database, $action, $interactions, $barrier] = $argv;
if (! preg_match('/^analytics_release_[a-f0-9]{16}$/D', $schema) || ! str_ends_with($database, '_test')) {
    throw new RuntimeException('Analytics races require an isolated schema in a test database.');
}
config(['database.connections.pgsql.database' => $database, 'database.connections.pgsql.url' => null,
    'database.connections.pgsql.search_path' => [$schema, 'public'], 'analytics.enabled' => true,
    'analytics.share_enabled' => true, 'analytics.product_enabled' => true, 'session.driver' => 'array']);
DB::purge('pgsql');
if (DB::selectOne('SELECT current_schema() AS schema')->schema !== $schema) {
    throw new RuntimeException('Scratch schema was not selected.');
}
$session = $app['session']->driver();
$session->start();
$session->put('analytics_consent', true);
$app['request']->setLaravelSession($session);
$interactions = json_decode($interactions, true, flags: JSON_THROW_ON_ERROR);
while (microtime(true) < (float) $barrier) {
    usleep(1000);
}
$accepted = 0;
foreach ($interactions as $interaction) {
    $accepted += match ($action) {
        'product' => app(AnalyticsTracker::class)->feature('search_performed', $interaction) ? 1 : 0,
        'operational' => app(AnalyticsTracker::class)->operational('weekly_plan_share_email_sent', 'email', $interaction) ? 1 : 0,
        'reconcile' => Artisan::call('analytics:reconcile', ['date' => now('UTC')->toDateString()]) === 0 ? 1 : throw new RuntimeException('Reconciliation failed.'),
        default => throw new RuntimeException('Unknown analytics worker action.'),
    };
}
echo json_encode(['accepted' => $accepted], JSON_THROW_ON_ERROR);
