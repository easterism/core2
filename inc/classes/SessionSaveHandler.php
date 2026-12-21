<?php

namespace Core2;

use Laminas\Session\SaveHandler\SaveHandlerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Session save handler backed by PSR-16 cache.
 *
 * Unlike Laminas\Session\SaveHandler\Cache, returns an empty string for a
 * missing session instead of false, preventing PHP warning
 * "Failed to read session data: user".
 */
class SessionSaveHandler implements SaveHandlerInterface
{
    public function __construct(
        private readonly CacheInterface $cacheStorage
    ) {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        return (string) $this->cacheStorage->get($this->getCacheKey($id), '');
    }

    public function write(string $id, string $data): bool
    {
        return $this->cacheStorage->set($this->getCacheKey($id), $data);
    }

    public function destroy(string $id): bool
    {
        if (!$this->cacheStorage->has($this->getCacheKey($id))) {
            return true;
        }

        return $this->cacheStorage->delete($this->getCacheKey($id));
    }

    public function gc(int $maxlifetime): int|false
    {
        return 0;
    }

    public function create_sid(): string
    {
        $id = session_create_id();

        return is_string($id) ? $id : bin2hex(random_bytes(16));
    }

    public function validateId(string $id): bool
    {
        return $this->cacheStorage->has($this->getCacheKey($id));
    }

    private function getCacheKey(string $id): string
    {
        return hash('xxh32', $id);
    }
}
