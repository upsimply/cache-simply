<?php

declare(strict_types=1);

namespace ValkeySimply;

/**
 * Lets one export of an instance run at a time.
 *
 * An export streams for as long as the keyspace takes and holds a PHP worker
 * all the while, and the pool is shared by every account on the server: a
 * handful started together by one account would leave nobody else a worker.
 * Everything else the app does is short, or is cut into short requests.
 *
 * The lock is a file lock, so it goes with the request however the request
 * ends. Where the lock directory cannot be used, exports are not held back.
 */
final class ExportLock
{
    /**
     * @var resource|null
     */
    private $handle = null;

    public function __construct(private readonly string $directory) {}

    /**
     * Take the lock for a target. False when an export of it is running.
     */
    public function acquire(string $target): bool
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $target) !== 1) {
            throw new UserError('Invalid target.', 403);
        }

        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            return true;
        }

        $handle = @fopen($this->directory.'/'.$target.'.lock', 'c');

        if ($handle === false) {
            return true;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        $this->handle = $handle;

        return true;
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }
}
