<?php

declare(strict_types=1);

namespace ValkeySimply\Tests;

use ValkeySimply\ExportLock;
use ValkeySimply\Transfer;
use ValkeySimply\UserError;

final class TransferTest extends TestCase
{
    private Transfer $transfer;

    public function setUp(): void
    {
        $this->transfer = new Transfer($this->client());
    }

    public function testJsonExportImportsBackToTheSameData(): void
    {
        $snapshot = $this->seed();

        $json = $this->export('json');
        $this->redis->flushDB();

        $result = $this->transfer->import($json, replace: false);

        self::assertSame(['imported' => 7, 'skipped' => 0, 'failed' => []], $result);
        self::assertSame($snapshot, $this->snapshot());
        self::assertTrue($this->redis->pttl('str') > 0, 'The TTL should be restored.');
    }

    public function testImportSkipsOrReplacesExistingKeys(): void
    {
        $this->redis->set('k', 'exported');
        $json = $this->export('json');
        $this->redis->set('k', 'changed');

        self::assertSame(1, $this->transfer->import($json, replace: false)['skipped']);
        self::assertSame('changed', $this->redis->get('k'));

        self::assertSame(1, $this->transfer->import($json, replace: true)['imported']);
        self::assertSame('exported', $this->redis->get('k'));
    }

    public function testImportReportsBadEntriesAndKeepsGoing(): void
    {
        $json = json_encode(['format' => 'valkey-simply', 'version' => 1, 'keys' => [
            ['key' => 'good', 'type' => 'string', 'ttl' => -1, 'value' => 'v'],
            ['key' => 'bad', 'type' => 'hash', 'ttl' => -1, 'value' => [['only-one']]],
            ['key' => 'weird', 'type' => 'nope', 'ttl' => -1, 'value' => 'v'],
        ]]);

        $result = $this->transfer->import((string) $json, replace: false);

        self::assertSame(1, $result['imported']);
        self::assertSame(['bad', 'weird'], array_column($result['failed'], 'key'));
        self::assertThrows(UserError::class, fn () => $this->transfer->import('{"hello": 1}', false), 'not a JSON export of keys');
    }

    public function testRedisCliExportReplaysToTheSameData(): void
    {
        $cli = trim((string) shell_exec('command -v redis-cli'));

        if ($cli === '') {
            throw new Skipped('redis-cli is not installed.');
        }

        $snapshot = $this->seed();
        $script = $this->export('redis');
        $this->redis->flushDB();

        $target = $this->redisTarget();
        $connection = $target['socket'] !== null
            ? '-s '.escapeshellarg($target['socket'])
            : '-h '.escapeshellarg($target['host']).' -p '.$target['port'];

        $process = proc_open(sprintf('%s %s -n %d', $cli, $connection, $target['db']), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], $script);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        proc_close($process);

        self::assertSame($snapshot, $this->snapshot());
    }

    public function testKeysTooLargeForOneReadAreExportedInChunksAndComeBackWhole(): void
    {
        $cli = trim((string) shell_exec('command -v redis-cli'));
        $target = $this->redisTarget();

        foreach ($cli === '' ? ['json'] : ['json', 'redis'] as $format) {
            $this->redis->flushDB();
            $this->redis->set('text', str_repeat("ten bytes\n", 150000));
            $this->redis->set('binary', str_repeat("\x00\xff\"q\\", 300001));

            for ($i = 0; $i < 1300; $i++) {
                $this->redis->hSet('hash', 'field'.$i, 'value'.$i);
                $this->redis->rPush('list', 'item'.$i);
                $this->redis->sAdd('set', 'member'.$i);
                $this->redis->zAdd('zset', $i / 4, 'member'.$i);
                $this->redis->xAdd('stream', ($i + 1).'-0', ['n' => (string) $i]);
            }

            $before = $this->contents();
            $file = $this->export($format);
            $this->redis->flushDB();

            if ($format === 'json') {
                self::assertSame(7, $this->transfer->import($file, replace: false)['imported']);
            } else {
                $connection = $target['socket'] !== null
                    ? '-s '.escapeshellarg($target['socket'])
                    : '-h '.escapeshellarg($target['host']).' -p '.$target['port'];
                $process = proc_open(sprintf('%s %s -n %d', $cli, $connection, $target['db']), [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
                fwrite($pipes[0], $file);
                fclose($pipes[0]);
                proc_close($process);
            }

            self::assertTrue($before === $this->contents(), "The {$format} export did not bring every key back whole.");
        }
    }

    public function testOnlyOneExportOfAnInstanceRunsAtATime(): void
    {
        $dir = self::tempDir().'/locks';
        $first = new ExportLock($dir);
        $second = new ExportLock($dir);

        self::assertTrue($first->acquire('h42'));
        self::assertTrue(! $second->acquire('h42'), 'A second export of the same instance must be refused.');
        self::assertTrue($second->acquire('h43'), 'Another instance is not held back.');

        $first->release();
        self::assertTrue((new ExportLock($dir))->acquire('h42'));
        self::assertThrows(UserError::class, fn () => $first->acquire('../h42'), 'Invalid target');
    }

    /**
     * What every key holds, in an order that does not depend on encoding.
     *
     * @return array<string, mixed>
     */
    private function contents(): array
    {
        $hash = $this->redis->hGetAll('hash');
        ksort($hash);
        $set = $this->redis->sMembers('set');
        sort($set);

        return [
            'text' => $this->redis->get('text'),
            'binary' => $this->redis->get('binary'),
            'hash' => $hash,
            'list' => $this->redis->lRange('list', 0, -1),
            'set' => $set,
            'zset' => $this->redis->zRange('zset', 0, -1, true),
            'stream' => $this->redis->xRange('stream', '-', '+'),
        ];
    }

    /**
     * Seed one key of every type, including binary data, and return a snapshot.
     *
     * @return array<string, mixed>
     */
    private function seed(): array
    {
        $this->redis->setex('str', 3600, "line\nbreak \"quoted\"");
        $this->redis->set("bin\xff", "\x00\x01\xfe");
        $this->redis->hMSet('hash', ['a' => '1', "b\xff" => "\x00"]);
        $this->redis->rPush('list', 'x', 'y', 'x');
        $this->redis->sAdd('set', 'm1', 'm2');
        $this->redis->zAdd('zset', 1.5, 'a', -2, 'b');
        $this->redis->xAdd('stream', '1-1', ['f' => 'v']);

        return $this->snapshot();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        $keys = $this->redis->keys('*');
        sort($keys);
        $snapshot = [];

        foreach ($keys as $key) {
            // A set has no member order, and since Redis 7.2 a small set's DUMP
            // keeps insertion order, so compare its sorted members instead.
            if ($this->redis->type($key) === \Redis::REDIS_SET) {
                $members = $this->redis->sMembers($key);
                sort($members);
                $snapshot[bin2hex($key)] = ['set' => $members];

                continue;
            }

            $snapshot[bin2hex($key)] = $this->redis->dump($key);
        }

        return $snapshot;
    }

    private function export(string $format): string
    {
        $buffer = '';
        $this->transfer->export($this->transfer->matching('*', null), $format, 0, function (string $chunk) use (&$buffer): void {
            $buffer .= $chunk;
        });

        return $buffer;
    }
}
