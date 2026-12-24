<?php

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Seiger\sMultisite\Models\sMultisite;

/** Supply the effective site URL independently of the console environment. */
function evo(): Container
{
    return $GLOBALS['app'];
}

/** Capture both login and logout plans without writing session tokens to disk. */
function ms_run_put(string $id, array $payload, int $ttl): void
{
    $GLOBALS['plans'][] = array_column($payload['steps'], 'host');
}

require __DIR__ . '/bootstrap.php';
require dirname(__DIR__, 2) . '/database/migrations/2023_08_31_150405_create_s_multisites_table.php';

/** Provide the CMS settings read by the default site migration. */
$app = new class extends Container {
    public string $url = 'http://localhost/';

    /** Return the simulated site URL and normal defaults for other settings. */
    public function getConfig(string $key, mixed $default = null): mixed
    {
        return $key === 'site_url' ? $this->url : $default;
    }
};
$events = new Dispatcher($app);
$app->instance('events', $events);
$app->instance('cache', new Repository(new ArrayStore()));
$db = new Manager($app);
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'evo_']);
$db->setEventDispatcher($events);
$db->bootEloquent();
$app->instance('db', $db->getDatabaseManager());
$app->instance('db.schema', $db->getConnection()->getSchemaBuilder());
Facade::setFacadeApplication($app);
require dirname(__DIR__, 2) . '/plugins/sMultisitePlugin.php';

unset($_SERVER['HTTP_HOST'], $_SERVER['EVO_SITE_URL'], $_ENV['EVO_SITE_URL']);
putenv('EVO_SITE_URL');
putenv('SMULTI_SSO_SECRET=' . bin2hex(random_bytes(32)));
$migration = new CreateSMultisitesTable();
foreach ([
    [null, 'http://localhost/', '', '', 0],
    [null, 'http://localhost/', 'ftp://invalid.test/', '', 0],
    [null, '/', '', '', 0],
    [null, 'https://main.test/subdir/', '', 'main.test', 1],
    [null, '/', 'https://main.test/', 'main.test', 1],
    [null, 'http://localhost/', 'http://localhost/', 'localhost', 1],
    ['web.test', 'http://localhost/', 'https://main.test/', 'web.test', 1],
    ['localhost', 'http://localhost/', '', 'localhost', 1],
] as [$requestHost, $app->url, $configuredUrl, $domain, $active]) {
    $_ENV['EVO_SITE_URL'] = $configuredUrl;
    $_SERVER['HTTP_HOST'] = $requestHost;
    $migration->up();
    $row = sMultisite::where('key', 'default')->sole();
    if ($row->domain !== $domain || $row->active !== $active) {
        throw new RuntimeException("Unexpected default for {$app->url} with host {$requestHost}");
    }
    $migration->down();
}

// Reproduce an existing database with an active localhost seed.
$_SERVER['HTTP_HOST'] = 'localhost';
$migration->up();
$_SERVER['HTTP_HOST'] = 'main.test';
session_start();
$plans = [];
$events->dispatch('evolution.OnManagerLogin');
$events->dispatch('evolution.OnManagerLogout');
if ($plans || isset($_SESSION['ms_run_login'])) {
    throw new RuntimeException('An active localhost seed must not start SSO from a named site');
}

$hosts = ['MAIN.test', 'https://Peer.test/', 'peer.test', 'localhost:8080', '127.0.0.1',
    '[::1]', '::1', '[0:0:0:0:0:0:0:1]', 'off.test'];
foreach ($hosts as $i => $host) {
    sMultisite::create([
        'resource' => $i + 1, 'key' => 'site' . $i, 'site_name' => $host,
        'domain' => $host, 'active' => (int)($host !== 'off.test'),
    ]);
}
$events->dispatch('evolution.OnManagerLogin');
$events->dispatch('evolution.OnManagerLogout');
session_destroy();
if ($plans !== [['peer.test'], ['peer.test']]) {
    throw new RuntimeException('Both SSO events must keep exactly one active remote peer');
}
$_SERVER['HTTP_HOST'] = '127.0.0.1';
if (!in_array('localhost', ms_sso_hosts()[1], true)) {
    throw new RuntimeException('Local development sites must still be able to use loopback peers');
}
echo "CLI domain seeds and Manager SSO targets passed\n";
