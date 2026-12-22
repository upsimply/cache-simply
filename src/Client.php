<?php

declare(strict_types=1);

namespace ValkeySimply;

use Redis;
use RedisException;

/**
 * A thin layer over phpredis that speaks raw commands and fails loudly.
 *
 * Everything goes through rawCommand with literal replies, so a status reply
 * reads as the string Redis sent ("OK", "string") rather than `true`, and a
 * command either returns its reply or throws. phpredis itself reports a
 * command error by returning false and leaving the message in getLastError(),
 * which is indistinguishable from a nil reply unless it is checked every time.
 */
final class Client
{
    public function __construct(public readonly Redis $redis)
    {
        $redis->setOption(Redis::OPT_REPLY_LITERAL, true);
    }

    /**
     * Run one command and return its reply; a nil reply comes back as null.
     */
    public function call(string|int|float ...$args): mixed
    {
        $this->redis->clearLastError();

        try {
            $reply = $this->redis->rawCommand(...array_map('strval', $args));
        } catch (RedisException $e) {
            // phpredis throws for some error replies (NOPERM among them) as
            // well as for a broken connection; only the latter is a 502.
            if (preg_match('/^[A-Z]{2,}\s/', $e->getMessage()) === 1) {
                throw new UserError(self::describe($e->getMessage()));
            }

            throw new UserError('Redis connection error: '.$e->getMessage(), 502);
        }

        if ($reply === false) {
            $error = $this->redis->getLastError();

            if ($error !== null) {
                throw new UserError(self::describe($error));
            }

            return null;
        }

        return $reply;
    }

    /**
     * Run a Lua script by its hash, sending the source only when the server
     * does not hold it yet: the key list asks for the same script on every
     * page, and its text is longer than most of its replies.
     *
     * @param  list<string>  $keys
     */
    public function script(string $source, array $keys, string|int|float ...$arguments): mixed
    {
        try {
            return $this->call('EVALSHA', sha1($source), count($keys), ...$keys, ...$arguments);
        } catch (UserError $e) {
            if (! str_starts_with($e->getMessage(), 'NOSCRIPT')) {
                throw $e;
            }

            return $this->call('EVAL', $source, count($keys), ...$keys, ...$arguments);
        }
    }

    /**
     * Run a batch of commands inside MULTI/EXEC and return their replies.
     *
     * The whole batch is sent in one round trip. Redis discards a transaction
     * one of whose commands it refused to queue, and says only that it did;
     * the batch is then sent again a command at a time, which nothing has
     * been applied to prevent, to learn which command it was and why.
     *
     * @param  list<list<string|int|float>>  $commands
     * @return list<mixed>
     */
    public function transaction(array $commands): array
    {
        if ($commands === []) {
            return [];
        }

        $this->redis->clearLastError();

        try {
            $this->redis->multi(Redis::PIPELINE);
            $this->redis->rawCommand('MULTI');

            foreach ($commands as $command) {
                $this->redis->rawCommand(...array_map('strval', $command));
            }

            $this->redis->rawCommand('EXEC');

            $sent = $this->redis->exec();
        } catch (RedisException $e) {
            if (str_starts_with($e->getMessage(), 'EXECABORT')) {
                return $this->stepwise($commands);
            }

            throw new UserError('Redis connection error: '.$e->getMessage(), 502);
        }

        return $this->applied(is_array($sent) ? end($sent) : null);
    }

    /**
     * The same transaction, a command per round trip, so that the command
     * Redis refuses is the one whose error is reported.
     *
     * @param  list<list<string|int|float>>  $commands
     * @return list<mixed>
     */
    private function stepwise(array $commands): array
    {
        $this->call('MULTI');

        try {
            foreach ($commands as $command) {
                $this->call(...$command);
            }
        } catch (UserError $e) {
            $this->redis->clearLastError();
            $this->redis->rawCommand('DISCARD');

            throw $e;
        }

        return $this->applied($this->call('EXEC'));
    }

    /**
     * The replies of an EXEC, or the error of the command that failed in it.
     *
     * @return list<mixed>
     */
    private function applied(mixed $replies): array
    {
        if (! is_array($replies)) {
            throw new UserError('The change was not applied: the transaction was aborted.');
        }

        foreach ($replies as $reply) {
            if ($reply === false && ($error = $this->redis->getLastError()) !== null) {
                throw new UserError(self::describe($error));
            }
        }

        return array_values($replies);
    }

    /**
     * Turn a Redis error into a message worth showing.
     */
    public static function describe(string $error): string
    {
        if (str_starts_with($error, 'NOPERM')) {
            return 'Not permitted: '.trim(substr($error, 6));
        }

        if (str_starts_with($error, 'WRONGTYPE')) {
            return 'The key holds a different type of value than this operation expects.';
        }

        if (str_starts_with($error, 'OOM')) {
            return 'Redis is out of memory and refused the write.';
        }

        return preg_replace('/^ERR\s+/', '', $error) ?? $error;
    }
}
