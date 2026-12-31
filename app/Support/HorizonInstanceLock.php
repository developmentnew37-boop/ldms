<?php

namespace App\Support;

/**
 * Exclusive file lock that keeps a single Horizon master running.
 * The operating system releases it when the holding process ends.
 */
class HorizonInstanceLock
{
    /**
     * @var resource|null
     */
    private $handle = null;

    public function __construct(private string $path) {}

    public function acquire(): bool
    {
        if ($this->handle !== null) {
            return true;
        }

        $handle = fopen($this->path, 'c');

        if ($handle === false) {
            return false;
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
        if ($this->handle === null) {
            return;
        }

        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }
}
