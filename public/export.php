<?php

declare(strict_types=1);

use ValkeySimply\AccountLimit;
use ValkeySimply\Client;
use ValkeySimply\Codec;
use ValkeySimply\Connection;
use ValkeySimply\Session;
use ValkeySimply\Transfer;
use ValkeySimply\UserError;

$config = require dirname(__DIR__).'/bootstrap.php';

valkey_simply_headers();

$session = Session::forRequest($config);

// Always posted, with the session's CSRF token: a link on another site could
// otherwise start an export of the whole keyspace in a signed-in browser.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    exit('Method not allowed.');
}

try {
    $grant = $session->grant($_POST['db'] ?? null);
} catch (UserError $e) {
    http_response_code($e->status);
    header('Content-Type: text/plain; charset=utf-8');
    exit($e->getMessage());
}

if ($grant === null || ! $session->verifyCsrf($_POST['csrf'] ?? null)) {
    http_response_code($grant === null ? 401 : 419);
    header('Content-Type: text/plain; charset=utf-8');
    exit($grant === null ? 'Your session has ended. Open the cache again from your control panel.' : 'Your session token is out of date. Reload the page.');
}

$session->release();

// Either a selection of keys, by id, or everything matching a pattern.
$input = $_POST;
$format = ($input['format'] ?? 'json') === 'redis' ? 'redis' : 'json';

try {
    $transfer = new Transfer(new Client((new Connection($config))->open($grant)));

    $ids = is_string($input['ids'] ?? null) && $input['ids'] !== '' ? array_filter(explode(',', $input['ids'])) : null;

    $keys = $ids !== null
        ? array_map(Codec::fromId(...), array_values($ids))
        : $transfer->matching(is_string($input['pattern'] ?? null) ? $input['pattern'] : '*', is_string($input['type'] ?? null) && $input['type'] !== '' ? $input['type'] : null);
} catch (UserError $e) {
    http_response_code($e->status);
    header('Content-Type: text/plain; charset=utf-8');
    exit($e->getMessage());
}

// An export streams for as long as the keyspace takes and holds a PHP worker
// all the while, so an account has one at a time. The place is the account's,
// not the sign-on's, and is kept until the request ends, the browser giving
// up on the download included.
$limit = new AccountLimit((string) $config->get('lock_dir'));

if (! $limit->acquire($session->account($grant), AccountLimit::EXPORTS, $config->int('limits.concurrent_exports'))) {
    http_response_code(429);
    header('Retry-After: 30');
    header('Content-Type: text/plain; charset=utf-8');
    exit('An export of the cache is still running. Wait for it to finish, or cancel it, and try again.');
}

set_time_limit(0);

// However large the keyspace, the worker is given back after so long: the
// file then ends where it got to, and says so.
$budget = $config->int('limits.export_budget');
$deadline = $budget > 0 ? microtime(true) + $budget : null;

$filename = sprintf('redis-%s-db%d-%s.%s', preg_replace('/[^A-Za-z0-9_-]/', '', $grant['target']), $grant['db'], gmdate('Ymd-His'), $format === 'json' ? 'json' : 'redis');

header($format === 'json' ? 'Content-Type: application/json; charset=utf-8' : 'Content-Type: text/plain; charset=utf-8');
header('Content-Disposition: attachment; filename="'.$filename.'"');
header('X-Accel-Buffering: no');

try {
    $transfer->export($keys, $format, $grant['db'], static function (string $chunk): void {
        echo $chunk;
        flush();
    }, $deadline);
} catch (UserError $e) {
    // Headers are gone by now; the best that can be done is to make the file
    // visibly incomplete rather than silently short.
    echo "\n# EXPORT FAILED: ".$e->getMessage()."\n";
}

$limit->release();
