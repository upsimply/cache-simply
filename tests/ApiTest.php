<?php

declare(strict_types=1);

namespace ValkeySimply\Tests;

use ValkeySimply\Api;
use ValkeySimply\Codec;
use ValkeySimply\Connection;
use ValkeySimply\Session;
use ValkeySimply\UserError;

final class ApiTest extends TestCase
{
    private Session $session;

    private Api $api;

    public function setUp(): void
    {
        $this->client();
        $target = $this->redisTarget();

        $config = $this->redisConfig(['session' => ['save_path' => self::tempDir()]]);
        $this->session = new Session($config);
        $this->api = new Api($config, $this->session, new Connection($config));

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $this->session->signIn(['target' => 'test', 'user' => null, 'password' => null, 'db' => $target['db'], 'prefix' => null, 'label' => 'Test']);

        // What the browser sends back on every later request: a session is
        // only ever reopened for a request that carries its cookie.
        $_COOKIE[session_name()] = session_id();
    }

    public function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        unset($_COOKIE[session_name()]);

        parent::tearDown();
    }

    public function testChangesRequireTheCsrfToken(): void
    {
        $body = ['key' => 'k', 'type' => 'string', 'value' => 'v'];

        self::assertThrows(UserError::class, fn () => $this->api->handle('POST', 'create', [], $body, 'wrong'), 'token');
        self::assertSame(false, $this->redis->exists('k') > 0);

        $this->session->start();
        $created = $this->api->handle('POST', 'create', [], $body, $this->session->csrf());

        self::assertSame(Codec::id('k'), $created['id']);
        self::assertSame('v', $this->redis->get('k'));
    }

    public function testReadsMustBeGetAndChangesMustBePost(): void
    {
        $this->session->start();
        $csrf = $this->session->csrf();

        self::assertThrows(UserError::class, fn () => $this->api->handle('POST', 'scan', [], [], $csrf), 'Method');
        self::assertThrows(UserError::class, fn () => $this->api->handle('GET', 'delete', ['ids' => []], [], $csrf), 'Method');
    }

    public function testAnImportArrivesABatchOfKeysAtATime(): void
    {
        $csrf = $this->session->csrf();
        $this->redis->set('kept', 'old');

        $result = $this->api->handle('POST', 'import', [], ['mode' => 'skip', 'keys' => [
            ['key' => 'kept', 'type' => 'string', 'ttl' => -1, 'value' => 'new'],
            ['key' => 'added', 'type' => 'hash', 'ttl' => -1, 'value' => [['f', 'v']]],
            'not an entry',
        ]], $csrf);

        self::assertSame(1, $result['imported']);
        self::assertSame(1, $result['skipped']);
        self::assertSame(1, count($result['failed']));
        self::assertSame('old', $this->redis->get('kept'));
        self::assertSame('v', $this->redis->hGet('added', 'f'));

        self::assertThrows(UserError::class, fn () => $this->api->handle('POST', 'import', [], ['keys' => []], $csrf), 'between 1 and 5000');
        self::assertThrows(UserError::class, fn () => $this->api->handle('POST', 'import', [], ['keys' => [[]]], null), 'session token');
    }

    public function testSignedOutSessionsAreRejected(): void
    {
        $this->session->signOut();

        $error = self::assertThrows(UserError::class, fn () => $this->api->handle('GET', 'scan', [], []));
        self::assertSame(401, $error->status);
    }

    public function testIdleSessionsExpire(): void
    {
        $this->session->start();
        $_SESSION['seen_at'] = time() - 4000;

        self::assertSame(null, $this->session->grant());
    }

    public function testARequestWorksInTheDatabaseItNamesWithoutSwitchingTheSession(): void
    {
        $target = $this->redisTarget();
        $other = $target['db'] === 14 ? 13 : 14;

        $this->redis->select($other);
        $this->redis->flushDB();
        $this->redis->set('elsewhere', '1');
        $this->redis->select($target['db']);
        $this->redis->set('here', '1');

        try {
            $named = $this->api->handle('GET', 'scan', ['pattern' => '*', 'db' => (string) $other], []);
            $default = $this->api->handle('GET', 'scan', ['pattern' => '*'], []);

            self::assertSame(['elsewhere'], array_column($named['keys'], 'label'));
            self::assertSame(['here'], array_column($default['keys'], 'label'), 'The named database is not remembered.');
        } finally {
            $this->redis->select($other);
            $this->redis->flushDB();
            $this->redis->select($target['db']);
        }
    }

    public function testAnUnknownDatabaseIsRejected(): void
    {
        foreach (['16', '-1', '1.5', 'abc'] as $db) {
            self::assertThrows(UserError::class, fn () => $this->api->handle('GET', 'scan', ['db' => $db], []), 'Unknown database');
        }
    }

    public function testScanRunsAgainstTheGrantedDatabaseOnly(): void
    {
        $this->redis->set('mine', '1');

        $page = $this->api->handle('GET', 'scan', ['pattern' => '*'], []);

        self::assertSame(['mine'], array_column($page['keys'], 'label'));
    }
}
