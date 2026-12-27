<?php

namespace CostaMateus\Mautic\Authentication;

use CostaMateus\Mautic\Exceptions\MauticException;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Encryption\Encrypter;

/** @internal */
final class SharedClientCredentialsCache
{
    public function __construct(
        private readonly CacheManager $cache,
        private readonly Encrypter $encrypter,
    ) {}

    public function key(string $connection, #[\SensitiveParameter] string $identity): string
    {
        return 'mautic:client-credentials:'.hash_hmac('sha256', serialize([ $connection, $identity ]), $this->encrypter->getKey());
    }

    /**
     * @template T
     * @param callable(Repository, int): T $operation
     * @return T
     */
    public function locked(string $store, string $key, #[\SensitiveParameter] callable $operation): mixed
    {
        $cache = $this->cache->store($store);
        $backend = $cache->getStore();
        if (!$backend instanceof LockProvider) {
            throw new MauticException('Mautic Client Credentials requires an atomic cache store.');
        }
        return $backend->lock($key.':lock', 30)->block(5, function () use ($operation, $cache) {
            return $operation($cache, hrtime(true) + 29_000_000_000);
        });
    }

    public function read(Repository $cache, string $key): ?string
    {
        $value = $cache->get($key);
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new MauticException('Invalid Mautic token cache entry.');
        }
        $entry = json_decode($this->encrypter->decrypt($value, false), true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($entry) || ($entry[ 'key' ] ?? null) !== $key
            || !is_string($entry[ 'token' ] ?? null) || !is_int($entry[ 'expires' ] ?? null)) {
            throw new MauticException('Invalid Mautic token cache entry.');
        }
        return time() < $entry[ 'expires' ] ? $entry[ 'token' ] : null;
    }

    public function write(Repository $cache, string $key, #[\SensitiveParameter] string $token, int $expires): void
    {
        $ttl = $expires - time();
        if ($ttl < 1 || !$cache->put($key, $this->encrypter->encrypt(
            json_encode([ 'key' => $key, 'token' => $token, 'expires' => $expires ], JSON_THROW_ON_ERROR), false,
        ), $ttl)) {
            throw new MauticException('Could not store the Mautic token.');
        }
    }
}
