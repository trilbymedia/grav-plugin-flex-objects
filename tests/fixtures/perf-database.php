<?php

declare(strict_types=1);

/**
 * A large database directory on a test site, for timing the list, count, show and delete check of database storage.
 *
 * Run from the root of a Grav site that has this plugin enabled:
 *
 *     php user/plugins/flex-objects/tests/fixtures/perf-database.php seed [count]   writes `perf100k` (100,000 objects by default) to the site's flex database
 *     php user/plugins/flex-objects/tests/fixtures/perf-database.php measure <user> times the four requests in this process and counts the storage calls
 *     php user/plugins/flex-objects/tests/fixtures/perf-database.php remove         deletes the rows, the blueprint and the config entry again
 *
 * `seed` writes `user/blueprints/flex-objects/perf100k.yaml` (a short-form blueprint with `storage: database`) and adds it to `directories` in `user/config/plugins/flex-objects.yaml`. After `seed` and after `remove`, run `bin/grav clear`.
 *
 * `measure <username>` runs each request as that super admin account, through the plugin's API controller, ten times after one warm-up, and prints the median, along with how often the storage was asked a query and how often it read every key. The spec's targets: a filtered, searched and sorted list page under 150 ms, a count under 50 ms, show under 30 ms and a delete check under 50 ms, with no read of every key.
 */

use Grav\Common\Grav;
use Grav\Common\Processors\InitializeProcessor;
use Grav\Common\Yaml;
use Grav\Framework\Flex\FlexDirectory;
use Grav\Plugin\FlexObjects\Api\FlexApiController;
use Grav\Plugin\FlexObjects\Storage\DatabaseStorage;

const TYPE = 'perf100k';
const BLUEPRINT = <<<'YAML'
title: Performance test
description: Fixture written by tests/fixtures/perf-database.php. Remove it with `perf-database.php remove`.
type: flex-objects
storage: database
icon: gauge
label: '{{ object.title }}'

form:
  fields:
    title:
      type: text
      label: Title
      list: link
      search: true
    sku:
      type: text
      label: SKU
      search: true
    status:
      type: select
      label: Status
      options:
        open: Open
        closed: Closed
        waiting: Waiting
      list: true
      filter: true
    price:
      type: number
      label: Price
      list: true
      filter: true
    published:
      type: toggle
      label: Published
      list: true
      validate:
        type: bool
    released:
      type: date
      label: Released
      list: true
      filter: true
    parent:
      type: relation
      to: perf100k
      label: Parent
      on_delete: nullify
      list: true

YAML;

$action = $argv[1] ?? '';
if (!in_array($action, ['seed', 'measure', 'remove'], true)) {
    fwrite(STDERR, "Usage: php perf-database.php seed [count] | measure <username> | remove   (from the root of a Grav site)\n");
    exit(2);
}
if (!is_file('index.php') || !is_dir('user')) {
    fwrite(STDERR, "Run this from the root of a Grav site.\n");
    exit(2);
}

define('GRAV_CLI', true);
define('GRAV_REQUEST_TIME', microtime(true));
$autoload = require 'vendor/autoload.php';
date_default_timezone_set(@date_default_timezone_get());
mb_internal_encoding('UTF-8');

$blueprintFile = 'user/blueprints/flex-objects/' . TYPE . '.yaml';
$configFile = 'user/config/plugins/flex-objects.yaml';
$entry = 'blueprints://flex-objects/' . TYPE . '.yaml';

if ($action === 'seed') {
    @mkdir(dirname($blueprintFile), 0775, true);
    file_put_contents($blueprintFile, BLUEPRINT);
    setDirectories($configFile, $entry, true);
}

$grav = Grav::instance(['loader' => $autoload]);
$grav->setup();
InitializeProcessor::initializeCli($grav);
$grav['plugins']->init();
$grav->fireEvent('onPluginsInitialized');
$grav['themes']->init();

/** @var FlexDirectory|null $directory */
$directory = $grav['flex']->getDirectory(TYPE);

if ($action === 'remove') {
    if ($directory !== null && $directory->getStorage() instanceof DatabaseStorage) {
        $storage = $directory->getStorage();
        $db = $grav['flex_db'];
        $c = $db->connection();
        $c->transaction(static function ($c) use ($storage): void {
            $c->execute("DELETE FROM {$storage->valuesTable()} WHERE type = ?", [TYPE]);
            $c->execute("DELETE FROM {$storage->objectsTable()} WHERE type = ?", [TYPE]);
        });
        // The state of its stored values, kept by the reindexer.
        $db->kv()->delete($storage->reindexer()->stateKey());
        echo "Deleted the rows of " . TYPE . "\n";
    }
    @unlink($blueprintFile);
    setDirectories($configFile, $entry, false);
    echo "Removed the blueprint and the config entry. Run bin/grav clear.\n";
    exit(0);
}

if ($directory === null || !$directory->getStorage() instanceof DatabaseStorage) {
    fwrite(STDERR, "The " . TYPE . " directory is not a database directory on this site.\n");
    exit(1);
}
/** @var DatabaseStorage $storage */
$storage = $directory->getStorage();

if ($action === 'seed') {
    $count = max(1, (int)($argv[2] ?? 100000));
    mt_srand(100000);
    $words = ['alpha', 'beta', 'gamma', 'delta', 'Report', 'Item', 'Widget', 'Gadget', 'blue', 'Red', 'green', 'large', 'small', 'Crème', 'naïve', 'Straße', 'zeta', 'omega', 'Quarterly', 'annual'];
    $statuses = ['open', 'closed', 'waiting'];
    $start = microtime(true);
    $connection = $grav['flex_db']->connection();
    for ($done = 0; $done < $count;) {
        $rows = [];
        for ($i = 0; $i < 1000 && $done < $count; $i++, $done++) {
            $key = sprintf('p%06d', $done + 1);
            $rows[$key] = [
                'title' => ucfirst($words[mt_rand(0, 19)]) . ' ' . $words[mt_rand(0, 19)] . ' ' . mt_rand(1, 5000),
                'sku' => sprintf('SKU-%05d-%s', mt_rand(0, 99999), $statuses[mt_rand(0, 2)]),
                'status' => $statuses[mt_rand(0, 2)],
                'price' => mt_rand(0, 100000) / 100,
                'published' => mt_rand(0, 3) > 0,
                'released' => date('Y-m-d', 1577836800 + mt_rand(0, 6 * 365) * 86400),
            ];
            // One object in ten has a parent among the first thousand, so a delete check has references to find.
            if ($done % 10 === 9) {
                $rows[$key]['parent'] = sprintf('p%06d', 1 + ($done % 1000));
            }
        }
        $connection->transaction(static fn () => $storage->replaceRows($rows));
        if ($done % 10000 === 0 || $done === $count) {
            printf("%d objects, %.1f s\n", $done, microtime(true) - $start);
        }
    }
    $storage->reindex();
    printf("Seeded %d objects in %.1f s. Run bin/grav clear.\n", $count, microtime(true) - $start);
    exit(0);
}

// measure
$username = (string)($argv[2] ?? 'admin');
$user = $grav['accounts']->load($username);
if (!$user->exists() || !($user->get('access.admin.super') || $user->get('access.api.super'))) {
    fwrite(STDERR, "'{$username}' is not a super admin account on this site. Pass one: measure <username>.\n");
    exit(1);
}
// As after a login: authorize() only answers for an authenticated account.
$user->authenticated = true;
$user->authorized = true;
$grav['user'] = $user;
$controller = new FlexApiController($grav, $grav['config']);
// A different object on each run of show and the delete check, so no run reads an object the last one loaded. The delete check runs on objects others point at.
$keys = static fn (int $run): string => sprintf('p%06d', 1 + $run * 9091);
$parents = static fn (int $run): string => sprintf('p%06d', 10 + $run * 90);

$requests = [
    'list: filtered, searched, sorted page' => ['index', ['filters' => ['status' => 'open', 'price' => ['from' => '100', 'to' => '800']], 'search' => 'report', 'sort' => 'price', 'order' => 'desc', 'page' => 3, 'per_page' => 20], []],
    'list: first page, default order' => ['index', ['per_page' => 20], []],
    'count' => ['count', [], []],
    'show' => ['show', [], ['key' => $keys]],
    'delete check (references)' => ['references', [], ['key' => $parents]],
];

$failed = false;
foreach ($requests as $name => [$method, $query, $route]) {
    $times = [];
    $calls = null;
    for ($run = 0; $run < 11; $run++) {
        $before = $storage->getCallCounts();
        $request = (new \Grav\Framework\Psr7\ServerRequest('GET', '/api/v1/flex-objects/' . TYPE))
            ->withQueryParams($query)
            ->withAttribute('route_params', ['type' => TYPE] + array_map(static fn ($value) => is_callable($value) ? $value($run) : $value, $route))
            ->withAttribute('api_user', $user);
        $t = hrtime(true);
        $response = $controller->{$method}($request);
        $ms = (hrtime(true) - $t) / 1e6;
        $after = $storage->getCallCounts();
        if ($run > 0) {
            $times[] = $ms;
        }
        $calls = ['query' => $after['query'] - $before['query'], 'existing_keys' => $after['existing_keys'] - $before['existing_keys']];
        if ($response->getStatusCode() !== 200) {
            fwrite(STDERR, "{$name}: HTTP {$response->getStatusCode()} " . (string)$response->getBody() . "\n");
            $failed = true;
            break;
        }
    }
    sort($times);
    $body = json_decode((string)$response->getBody(), true);
    printf("%-40s median %6.1f ms (min %5.1f, max %5.1f)  queries %d, getExistingKeys %d%s\n", $name, $times[5] ?? 0, $times[0] ?? 0, end($times) ?: 0, $calls['query'], $calls['existing_keys'], isset($body['meta']['pagination']['total']) ? ', total ' . $body['meta']['pagination']['total'] : '');
    if ($calls['existing_keys'] !== 0) {
        $failed = true;
    }
}
exit($failed ? 1 : 0);

function setDirectories(string $file, string $entry, bool $add): void
{
    $config = is_file($file) ? (array)Yaml::parse((string)file_get_contents($file)) : [];
    $list = array_values(array_filter((array)($config['directories'] ?? []), static fn ($item) => $item !== $entry));
    if ($add) {
        $list[] = $entry;
    }
    $config['directories'] = $list;
    file_put_contents($file, Yaml::dump($config));
}
