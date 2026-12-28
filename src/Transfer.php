<?php

declare(strict_types=1);

namespace ValkeySimply;

use Generator;

/**
 * Export keys to a file and import them back.
 *
 * Two export formats:
 * - **json**: this application's own format, which the import reads. Every key
 *   and value goes through {@see Codec}, so binary data survives, and hashes are
 *   written as [field, value] pairs rather than objects for the same reason.
 * - **redis**: a script of commands that `redis-cli` can replay
 *   (`redis-cli < export.redis`). Each key is deleted first, so replaying it
 *   restores the exported state instead of appending to what is there.
 *
 * Collections and large strings are read in chunks, and the file is written as
 * it is read, so an export never holds more than one chunk in memory.
 */
final class Transfer
{
    public const int FORMAT_VERSION = 1;

    private const int CHUNK = 500;

    /**
     * The longest string that is read and written in one piece.
     */
    private const int WHOLE_STRING = 1048576;

    /**
     * How much of a longer string is read at a time. A multiple of three, so
     * that the base64 of each piece ends without padding.
     */
    private const int RANGE = 786432;

    public function __construct(private readonly Client $client) {}

    /**
     * Keys matching a pattern, a batch at a time.
     *
     * @return Generator<int, string>
     */
    public function matching(string $pattern, ?string $type): Generator
    {
        $cursor = '0';

        do {
            $command = ['SCAN', $cursor, 'MATCH', $pattern === '' ? '*' : $pattern, 'COUNT', 1000];

            if ($type !== null && in_array($type, Keys::TYPES, true)) {
                $command[] = 'TYPE';
                $command[] = $type;
            }

            [$cursor, $batch] = $this->client->call(...$command);

            foreach ($batch as $key) {
                yield (string) $key;
            }
        } while ($cursor !== '0');
    }

    /**
     * Write an export of the given keys.
     *
     * With a deadline, the export stops at the first key it comes to after
     * it, and the file says it is incomplete in a way its format allows: the
     * JSON stays valid and imports back, with `"incomplete": true` after its
     * keys; the redis-cli script ends in a comment. A key is never cut in
     * two, so one key larger than the time allowed is still written whole.
     *
     * @param  iterable<string>  $keys
     * @param  callable(string): void  $write
     * @param  ?float  $deadline  the time, as microtime(true) tells it, to stop at
     */
    public function export(iterable $keys, string $format, int $db, callable $write, ?float $deadline = null): int
    {
        $count = 0;
        $incomplete = false;

        if ($format === 'json') {
            $write(sprintf(
                "{\n\"format\": \"valkey-simply\",\n\"version\": %d,\n\"db\": %d,\n\"exported_at\": %s,\n\"keys\": [",
                self::FORMAT_VERSION,
                $db,
                json_encode(gmdate('c')),
            ));
        } else {
            $write(sprintf("# Valkey Simply export, db %d, %s\n# Replay with: redis-cli -n %d < this-file\n", $db, gmdate('c'), $db));
        }

        foreach ($keys as $key) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                $incomplete = true;

                break;
            }

            $written = $format === 'json'
                ? $this->writeJson($key, $count > 0 ? ",\n" : "\n", $write)
                : $this->writeCommands($key, $write);

            if ($written) {
                $count++;
            }
        }

        if ($format === 'json') {
            $write("\n]".($incomplete ? ",\n\"incomplete\": true" : '')."\n}\n");
        } elseif ($incomplete) {
            $write(sprintf("# EXPORT INCOMPLETE: stopped at its time limit after %d keys. The rest are missing.\n", $count));
        }

        return $count;
    }

    /**
     * Write one key as a JSON entry, a chunk of its value at a time. False
     * when the key vanished or is of a type that is not exported.
     *
     * @param  callable(string): void  $write
     */
    private function writeJson(string $key, string $separator, callable $write): bool
    {
        [$type, $ttl] = $this->describe($key);

        if ($type === null) {
            return false;
        }

        $head = sprintf('%s{"key":%s,"type":"%s","ttl":%d,"value":', $separator, self::json(Codec::encode($key)), $type, $ttl);

        if ($type === 'string') {
            return $this->writeJsonString($key, $head, $write);
        }

        $write($head.'[');
        $first = true;

        foreach ($this->chunks($key, $type) as $chunk) {
            $items = match ($type) {
                'hash' => array_map(static fn (array $pair): array => [Codec::encode($pair[0]), Codec::encode($pair[1])], $chunk),
                'zset' => array_map(static fn (array $pair): array => [Codec::encode($pair[0]), $pair[1]], $chunk),
                'stream' => array_map(static fn (array $item): array => [
                    'id' => $item['id'],
                    'fields' => array_map(static fn (array $pair): array => [Codec::encode($pair[0]), Codec::encode($pair[1])], $item['fields']),
                ], $chunk),
                default => array_map(Codec::encode(...), $chunk),
            };

            // The chunk as a JSON list, without its brackets.
            $write(($first ? '' : ',').substr(self::json($items), 1, -1));
            $first = false;
        }

        $write(']}');

        return true;
    }

    /**
     * @param  callable(string): void  $write
     */
    private function writeJsonString(string $key, string $head, callable $write): bool
    {
        if ((int) $this->client->call('STRLEN', $key) <= self::WHOLE_STRING) {
            $value = $this->client->call('GET', $key);

            if ($value === null) {
                return false;
            }

            $write($head.self::json(Codec::encode((string) $value)).'}');

            return true;
        }

        // Too large to hold several copies of: read in ranges and written as
        // base64, which the import reads whatever the bytes are. Each range
        // is a multiple of three bytes, so the pieces join into one encoding.
        $write($head.'{"$b64":"');

        foreach ($this->ranges($key) as $bytes) {
            $write(base64_encode($bytes));
        }

        $write('"}}');

        return true;
    }

    /**
     * Write one key as redis-cli commands, a chunk of its value at a time.
     *
     * @param  callable(string): void  $write
     */
    private function writeCommands(string $key, callable $write): bool
    {
        [$type, $ttl] = $this->describe($key);

        if ($type === null) {
            return false;
        }

        if ($type === 'string') {
            if ((int) $this->client->call('STRLEN', $key) <= self::WHOLE_STRING) {
                $value = $this->client->call('GET', $key);

                if ($value === null) {
                    return false;
                }

                $write(self::line(['DEL', $key])."\n".self::line(['SET', $key, (string) $value])."\n");
            } else {
                $write(self::line(['DEL', $key])."\n".self::line(['SET', $key]).' "');

                foreach ($this->ranges($key) as $bytes) {
                    $write(self::escape($bytes));
                }

                $write("\"\n");
            }
        } else {
            $write(self::line(['DEL', $key])."\n");
            $command = ['hash' => 'HSET', 'list' => 'RPUSH', 'set' => 'SADD', 'zset' => 'ZADD', 'stream' => 'XADD'][$type];

            foreach ($this->chunks($key, $type) as $chunk) {
                $lines = '';

                if ($type === 'stream') {
                    foreach ($chunk as $item) {
                        $lines .= self::line(['XADD', $key, $item['id'], ...array_merge(...$item['fields'])])."\n";
                    }
                } else {
                    foreach (array_chunk($chunk, 100) as $part) {
                        $arguments = match ($type) {
                            'hash' => array_merge(...$part),
                            'zset' => array_merge(...array_map(static fn (array $pair): array => [$pair[1], $pair[0]], $part)),
                            default => $part,
                        };

                        $lines .= self::line([$command, $key, ...$arguments])."\n";
                    }
                }

                $write($lines);
            }
        }

        if ($ttl > 0) {
            $write(self::line(['PEXPIRE', $key, (string) $ttl])."\n");
        }

        return true;
    }

    /**
     * A key's type and remaining TTL in milliseconds, or nulls when it
     * vanished or is of a type that is not exported.
     *
     * @return array{0: ?string, 1: int}
     */
    private function describe(string $key): array
    {
        $type = (string) $this->client->call('TYPE', $key);

        return in_array($type, Keys::TYPES, true) ? [$type, (int) $this->client->call('PTTL', $key)] : [null, -2];
    }

    /**
     * A collection's elements, a chunk at a time, in the shape each type is
     * exported in: values, [field, value] or [member, score] pairs, or
     * stream entries.
     *
     * A *SCAN command may return an element more than once across calls.
     * Duplicates are left in: replayed, a repeated HSET or SADD changes
     * nothing, and weeding them out would mean holding the whole key.
     *
     * @return Generator<int, list<mixed>>
     */
    private function chunks(string $key, string $type): Generator
    {
        if ($type === 'hash' || $type === 'set') {
            $cursor = '0';

            do {
                [$cursor, $batch] = $this->client->call($type === 'hash' ? 'HSCAN' : 'SSCAN', $key, $cursor, 'COUNT', self::CHUNK);
                $batch = array_map('strval', $batch);

                if ($batch !== []) {
                    yield $type === 'hash' ? array_chunk($batch, 2) : $batch;
                }
            } while ($cursor !== '0');

            return;
        }

        if ($type === 'list' || $type === 'zset') {
            for ($start = 0; ; $start += self::CHUNK) {
                $batch = $type === 'list'
                    ? $this->client->call('LRANGE', $key, $start, $start + self::CHUNK - 1) ?? []
                    : array_chunk($this->client->call('ZRANGE', $key, $start, $start + self::CHUNK - 1, 'WITHSCORES') ?? [], 2);

                if ($batch !== []) {
                    yield $type === 'list' ? array_map('strval', $batch) : array_map(static fn (array $pair): array => array_map('strval', $pair), $batch);
                }

                if (count($batch) < self::CHUNK) {
                    return;
                }
            }
        }

        $start = '-';

        do {
            $batch = $this->client->call('XRANGE', $key, $start, '+', 'COUNT', self::CHUNK) ?? [];
            $items = [];

            foreach ($batch as [$id, $flat]) {
                $items[] = ['id' => (string) $id, 'fields' => array_chunk(array_map('strval', $flat), 2)];
            }

            if ($items !== []) {
                yield $items;
                $start = '('.end($items)['id'];
            }
        } while (count($batch) === self::CHUNK);
    }

    /**
     * A large string, a range at a time.
     *
     * @return Generator<int, string>
     */
    private function ranges(string $key): Generator
    {
        for ($start = 0; ; $start += self::RANGE) {
            $bytes = (string) $this->client->call('GETRANGE', $key, $start, $start + self::RANGE - 1);

            if ($bytes !== '') {
                yield $bytes;
            }

            if (strlen($bytes) < self::RANGE) {
                return;
            }
        }
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Import a JSON export.
     *
     * @param  bool  $replace  overwrite keys that exist; otherwise they are skipped
     * @return array{imported: int, skipped: int, failed: list<array{key: string, error: string}>}
     */
    public function import(string $json, bool $replace): array
    {
        $document = json_decode($json, true, 512, JSON_BIGINT_AS_STRING);

        if (! is_array($document) || ($document['format'] ?? null) !== 'valkey-simply' || ! isset($document['keys']) || ! is_array($document['keys'])) {
            throw new UserError('This is not a Valkey Simply JSON export.');
        }

        if ((int) ($document['version'] ?? 0) > self::FORMAT_VERSION) {
            throw new UserError('This export was made by a newer version of Valkey Simply.');
        }

        return $this->importEntries($document['keys'], $replace);
    }

    /**
     * Import the entries of a JSON export's "keys" list, or a part of it: a
     * large file is sent a batch at a time, so no request holds all of it.
     *
     * @param  array<mixed>  $entries
     * @param  bool  $replace  overwrite keys that exist; otherwise they are skipped
     * @return array{imported: int, skipped: int, failed: list<array{key: string, error: string}>}
     */
    public function importEntries(array $entries, bool $replace): array
    {
        $result = ['imported' => 0, 'skipped' => 0, 'failed' => []];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                $result['failed'][] = ['key' => '?', 'error' => 'Malformed entry.'];

                continue;
            }

            $label = isset($entry['key']) ? Codec::display($this->safeDecode($entry['key'])) : '?';

            try {
                $key = Codec::decode($entry['key'] ?? null);

                if (! $replace && (int) $this->client->call('EXISTS', $key) === 1) {
                    $result['skipped']++;

                    continue;
                }

                $this->client->transaction($this->restoreCommands($key, $entry));
                $result['imported']++;
            } catch (UserError $e) {
                $result['failed'][] = ['key' => $label, 'error' => $e->getMessage()];
            }
        }

        return $result;
    }

    /**
     * The commands that recreate one exported key from scratch.
     *
     * @param  array<string, mixed>  $entry
     * @return list<list<string|int>>
     */
    private function restoreCommands(string $key, array $entry): array
    {
        $type = $entry['type'] ?? null;
        $value = $entry['value'] ?? null;

        if (! in_array($type, Keys::TYPES, true)) {
            throw new UserError('Unsupported key type.');
        }

        if ($type !== 'string' && (! is_array($value) || ! array_is_list($value))) {
            throw new UserError('Malformed value.');
        }

        // UNLINK frees a large key off the main thread; DEL would hold every
        // other client up for as long as that takes.
        $commands = [['UNLINK', $key]];

        if ($type === 'string') {
            $commands[] = ['SET', $key, Codec::decode($value)];
        } elseif ($type === 'stream') {
            foreach ($value as $item) {
                $id = $item['id'] ?? null;

                if (! is_string($id) || preg_match('/^\d+-\d+$/', $id) !== 1 || ! is_array($item['fields'] ?? null) || $item['fields'] === []) {
                    throw new UserError('Malformed stream entry.');
                }

                $commands[] = ['XADD', $key, $id, ...$this->flattenPairs($item['fields'])];
            }
        } else {
            $command = ['hash' => 'HSET', 'list' => 'RPUSH', 'set' => 'SADD', 'zset' => 'ZADD'][$type];

            foreach (array_chunk($value, self::CHUNK) as $chunk) {
                $arguments = match ($type) {
                    'hash' => $this->flattenPairs($chunk),
                    'zset' => $this->flattenScores($chunk),
                    default => array_map(Codec::decode(...), $chunk),
                };

                $commands[] = [$command, $key, ...$arguments];
            }
        }

        $ttl = (int) ($entry['ttl'] ?? -1);

        if ($ttl > 0) {
            $commands[] = ['PEXPIRE', $key, $ttl];
        }

        return $commands;
    }

    /**
     * One redis-cli command line, every argument double-quoted and escaped the
     * way redis-cli's own parser reads it back.
     *
     * @param  list<string>  $arguments
     */
    public static function line(array $arguments): string
    {
        return implode(' ', array_map(static fn (string $argument): string => '"'.self::escape($argument).'"', $arguments));
    }

    /**
     * Bytes as they are written between redis-cli's double quotes.
     */
    private static function escape(string $bytes): string
    {
        return (string) preg_replace_callback('/["\\\\]|[^\x20-\x7e]/', static fn (array $match): string => match ($match[0]) {
            '"' => '\\"',
            '\\' => '\\\\',
            "\n" => '\\n',
            "\r" => '\\r',
            "\t" => '\\t',
            default => sprintf('\\x%02x', ord($match[0])),
        }, $bytes);
    }

    /**
     * @param  array<mixed>  $pairs
     * @return list<string>
     */
    private function flattenPairs(array $pairs): array
    {
        $flat = [];

        foreach ($pairs as $pair) {
            if (! is_array($pair) || count($pair) !== 2) {
                throw new UserError('Malformed field/value pair.');
            }

            $flat[] = Codec::decode($pair[0]);
            $flat[] = Codec::decode($pair[1]);
        }

        return $flat;
    }

    /**
     * @param  array<mixed>  $pairs
     * @return list<string>
     */
    private function flattenScores(array $pairs): array
    {
        $flat = [];

        foreach ($pairs as $pair) {
            if (! is_array($pair) || count($pair) !== 2 || ! is_numeric($pair[1]) && ! in_array($pair[1], ['inf', '+inf', '-inf'], true)) {
                throw new UserError('Malformed sorted set member.');
            }

            $flat[] = (string) $pair[1];
            $flat[] = Codec::decode($pair[0]);
        }

        return $flat;
    }

    private function safeDecode(mixed $value): string
    {
        try {
            return Codec::decode($value);
        } catch (UserError) {
            return '?';
        }
    }
}
