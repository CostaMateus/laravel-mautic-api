<?php

namespace CostaMateus\Mautic\Webhooks;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use stdClass;

final class WebhookController
{
    public function __construct(
        private readonly Repository $config,
        private readonly CacheManager $cache,
        private readonly Dispatcher $events,
    ) {}

    public function __invoke(#[\SensitiveParameter] Request $request, string $receiver): Response
    {
        $receivers = $this->config->get('mautic.webhooks.receivers', []);
        $settings = is_array($receivers) ? ($receivers[ $receiver ] ?? null) : null;
        if (!is_array($settings)) {
            return new Response('', 404);
        }

        $secret = $settings[ 'secret' ] ?? null;
        $connection = $settings[ 'connection' ] ?? null;
        $types = $settings[ 'events' ] ?? null;
        $store = $settings[ 'cache_store' ] ?? null;
        $connections = $this->config->get('mautic.connections', []);
        $maxBytes = $this->config->get('mautic.webhooks.max_body_bytes', 1048576);
        $maxEvents = $this->config->get('mautic.webhooks.max_events', 100);
        $ttl = $this->config->get('mautic.webhooks.replay_ttl', 86400);
        if (!is_string($secret) || trim($secret) === '' || !is_string($connection) || $connection === ''
            || !is_array($connections) || !is_array($connections[ $connection ] ?? null)
            || !is_array($types) || $types === [] || !is_string($store) || $store === ''
            || !is_int($maxBytes) || $maxBytes < 1 || $maxBytes === PHP_INT_MAX
            || !is_int($maxEvents) || $maxEvents < 1 || !is_int($ttl) || $ttl < 120) {
            return new Response('', 503);
        }

        try {
            $stream = $request->getContent(true);
            $body = stream_get_contents($stream, $maxBytes + 1);
            if ($body === false) {
                return new Response('', 503);
            }
            if (strlen($body) > $maxBytes) {
                return new Response('', 413);
            }

            $signatures = $request->headers->all('Webhook-Signature');
            if (count($signatures) !== 1 || !hash_equals(base64_encode(hash_hmac('sha256', $body, $secret, true)), $signatures[ 0 ])) {
                return new Response('', 401);
            }

            $decoded = json_decode($body, false, 32);
            if (!$decoded instanceof stdClass || ($batch = get_object_vars($decoded)) === []) {
                return new Response('', 400);
            }
            $total = 0;
            foreach ($batch as $type => $items) {
                if (!in_array($type, $types, true) || !is_array($items) || $items === []) {
                    return new Response('', 400);
                }
                $total += count($items);
                if ($total > $maxEvents) {
                    return new Response('', 413);
                }
                foreach ($items as $item) {
                    if (!$item instanceof stdClass) {
                        return new Response('', 400);
                    }
                }
            }
            // The signed bytes and receiver identify a retransmission, not an upstream event ID.
            $key = 'mautic:webhook:'.hash('sha256', serialize([ $receiver, $connection, hash('sha256', $body) ]));
            $cache = $this->cache->store($store);
            $atomicStore = $cache->getStore();
            if (!$atomicStore instanceof LockProvider) {
                return new Response('', 503);
            }
            // ponytail: one bounded lease; slow consumers should enqueue work and return promptly.
            $lock = $atomicStore->lock($key.':lock', 120);
            $deadline = hrtime(true) + 120_000_000_000;
            if (!$lock->get()) {
                return new Response('', 503);
            }
            try {
                $completed = $cache->get($key, 0);
                if (!is_int($completed) || $completed < 0 || $completed > $total) {
                    return new Response('', 503);
                }
                $position = 0;
                foreach ($batch as $type => $items) {
                    foreach ($items as $item) {
                        if (++$position <= $completed) {
                            continue;
                        }
                        if (hrtime(true) >= $deadline) {
                            return new Response('', 503);
                        }
                        $this->events->dispatch(new WebhookReceived($receiver, $connection, $type, get_object_vars($item), hash('sha256', $key.':'.$position)));
                        if (hrtime(true) >= $deadline || !$cache->put($key, $position, $ttl)) {
                            return new Response('', 503);
                        }
                    }
                }
                return new Response('', 200);
            } finally {
                $lock->release();
            }
        } catch (\Throwable) {
            return new Response('', 503);
        }
    }
}
