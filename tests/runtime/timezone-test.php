<?php

use Illuminate\Support\Facades\Event;
use Seiger\sMultisite\Controllers\sMultisiteController;
use Seiger\sMultisite\Models\sMultisite as M;
use Seiger\sMultisite\sMultisite;

function evo()
{
    return $GLOBALS['evo'];
}
function ms_multisite_table_ready()
{
    return true;
}
function check($ok, $label)
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    echo "OK {$label}\n";
}
require __DIR__ . '/bootstrap.php';

$app = new Illuminate\Container\Container();
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$events = new Illuminate\Events\Dispatcher($app);
$app->instance('events', $events);
$app->instance('cache', new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));
$app->instance('UrlProcessor', new stdClass());
$db = new Illuminate\Database\Capsule\Manager();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'evo_']);
$db->setEventDispatcher($events);
$db->setAsGlobal();
$db->bootEloquent();
$schema = $db->getConnection()->getSchemaBuilder();
$app->instance('db.schema', $schema);
Seiger\sMultisite\Support\ActiveDomainCache::listen($events);

// The table as it was before this column.
$db->getConnection()->statement('CREATE TABLE evo_s_multisites (id INTEGER PRIMARY KEY, domain TEXT, active INTEGER, hide_from_tree INTEGER DEFAULT 0, resource INTEGER, "key" TEXT, site_name TEXT, site_start INTEGER, error_page INTEGER, unauthorized_page INTEGER, site_color TEXT, created_at TEXT, updated_at TEXT)');
foreach (['default' => 'main.test', 'texas' => 'tx.test', 'plain' => 'plain.test'] as $key => $host) {
    M::create(['domain' => $host, 'active' => 1, 'resource' => 0, 'key' => $key, 'site_name' => $key, 'site_start' => 1, 'error_page' => 1, 'unauthorized_page' => 1, 'site_color' => '']);
}

$evo = new class
{
    public array $config = ['site_timezone' => 'Europe/Bratislava'];
    public function setConfig($k, $v)
    {
        $this->config[$k] = $v;
    }
    public function getConfig($k, $default = null)
    {
        return $this->config[$k] ?? $default;
    }
};
date_default_timezone_set('Europe/Bratislava');
$sites = new sMultisite();
check($sites->timezone('texas') === 'Europe/Bratislava', 'before the migration every site has the system zone');

$migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_26_000000_add_timezone_to_multisites.php';
$migration->up();
$migration->up();
check($schema->hasColumn('s_multisites', 'timezone') && M::whereNotNull('timezone')->count() === 0, 'migration is repeatable and sets no zone');

$ids = M::pluck('id', 'key');
$controller = (new ReflectionClass(sMultisiteController::class))->newInstanceWithoutConstructor();
$update = new ReflectionMethod($controller, 'updateExistingDomains');
$save = static fn (string $key, array $item) => $update->invoke($controller, [$ids[$key] => $item + ['active' => 1]]);

$save('texas', ['timezone' => 'America/Chicago']);
check($sites->timezone('texas') === 'America/Chicago', 'a saved zone is returned');
$save('texas', ['timezone' => 'Mars/Base']);
check(M::find($ids['texas'])->timezone === 'America/Chicago', 'an unknown zone does not replace the saved one');
$save('texas', ['timezone' => ['America/Denver']]);
check(M::find($ids['texas'])->timezone === 'America/Chicago', 'a value that is not text is ignored');
$save('texas', ['site_name' => 'Texas']);
check(M::find($ids['texas'])->timezone === 'America/Chicago', 'a form without the field keeps the zone');
$save('default', ['timezone' => 'America/Denver']);
check(M::find($ids['default'])->timezone === null && $sites->timezone('default') === 'Europe/Bratislava', 'the default site always has the system zone');
check($sites->timezone('plain') === 'Europe/Bratislava' && $sites->timezone('missing') === 'Europe/Bratislava', 'no zone and an unknown site fall back to the system zone');

$source = file_get_contents(dirname(__DIR__, 2) . '/plugins/sMultisitePlugin.php');
$start = strpos($source, "Event::listen('evolution.OnLoadSettings'");
$end = strpos($source, "\n});", $start) + 4;
eval('use Illuminate\Support\Facades\Event; use Illuminate\Support\Facades\Cache; use EvolutionCMS\Facades\UrlProcessor;' . substr($source, $start, $end - $start));
$load = static function (string $host) use ($events, $evo): void {
    $_SERVER['HTTP_HOST'] = $host;
    $events->dispatch('evolution.OnLoadSettings', [['config' => []]]);
};
$load('tx.test');
check($evo->config['domain_timezone'] === 'America/Chicago' && $sites->timezone() === 'America/Chicago', 'the current domain sets domain_timezone');
check($evo->config['site_timezone'] === 'Europe/Bratislava' && date_default_timezone_get() === 'Europe/Bratislava', 'site_timezone and the zone of PHP stay as they were');
$load('plain.test');
check($evo->config['domain_timezone'] === 'Europe/Bratislava', 'a domain without a zone gets the system zone');
$load('unknown.test');
check($evo->config['domain_timezone'] === 'Europe/Bratislava', 'an unknown host gets the system zone');

$zones = array_column($sites->domains(), 'timezone', 'key');
check($zones === ['default' => 'Europe/Bratislava', 'texas' => 'America/Chicago', 'plain' => 'Europe/Bratislava'], 'domains() lists the zones');

// A zone written to the default row past the form, as an import would.
M::where('key', 'default')->update(['timezone' => 'America/Denver']);
check(M::find($ids['default'])->timezone === 'America/Denver', 'the default row holds a zone of its own');
$load('main.test');
check($sites->timezone('default') === 'Europe/Bratislava' && $sites->timezone() === 'Europe/Bratislava', 'timezone() ignores a zone stored for the default site');
check($evo->config['site_key'] === 'default' && $evo->config['domain_timezone'] === 'Europe/Bratislava', 'domain_timezone ignores a zone stored for the default site');
$zones = array_column($sites->domains(), 'timezone', 'key');
check($zones === ['default' => 'Europe/Bratislava', 'texas' => 'America/Chicago', 'plain' => 'Europe/Bratislava'], 'domains() ignores a zone stored for the default site');

$save('texas', ['timezone' => '']);
check(M::find($ids['texas'])->timezone === null && $sites->timezone('texas') === 'Europe/Bratislava', 'an empty choice removes the zone');

$migration->down();
check(!$schema->hasColumn('s_multisites', 'timezone'), 'rollback removes the column');
echo "ALL TIME ZONE CHECKS PASSED\n";
