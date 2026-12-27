<?php

use CostaMateus\Mautic\Authentication\ClientCredentialsTokens;
use CostaMateus\Mautic\Exceptions\MauticException;
use CostaMateus\Mautic\Webhooks\WebhookController;
use CostaMateus\Mautic\Webhooks\WebhookReceived;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Encryption\Encrypter as LaravelEncrypter;
use Illuminate\Http\Request;

$tests[ 'signed webhook batches resume after partial failure and isolate receivers' ] = static function () use ($app): void {
    $config = $app[ 'config' ];
    $original = $config->get('mautic.webhooks');
    $secret = 'synthetic-webhook-secret';
    $config->set('mautic.webhooks', [
        'receivers' => [
            'first' => [ 'connection' => 'main', 'secret' => $secret, 'events' => [ 'fixture' ], 'cache_store' => 'file' ],
            'second' => [ 'connection' => 'main', 'secret' => 'other-secret', 'events' => [ 'fixture' ], 'cache_store' => 'file' ],
        ],
        'max_body_bytes' => 128,
        'max_events' => 2,
    ]);
    $controller = $app->make(WebhookController::class);
    $send = static function (string $body, string $receiver = 'first', ?string $key = null, ?array $signatures = null) use ($controller, $secret): int {
        $request = Request::create('/hooks/'.$receiver, 'POST', content: $body);
        $request->headers->set('Webhook-Signature', $signatures ?? [ base64_encode(hash_hmac('sha256', $body, $key ?? $secret, true)) ]);
        return $controller($request, $receiver)->getStatusCode();
    };
    $events = [];
    $fail = true;
    $concurrent = null;
    $body = '{"fixture":[{"order":1},{"order":2}]}';
    $app[ 'events' ]->listen(WebhookReceived::class, static function (WebhookReceived $event) use (&$events, &$fail, &$concurrent, $send, $body): void {
        $events[] = $event;
        if ($fail && $event->payload[ 'order' ] === 2) {
            $concurrent = $send($body);
            $fail = false;
            throw new RuntimeException('Synthetic listener failure');
        }
    });
    try {
        check($send($body, 'unknown') === 404 && $send($body, 'second') === 401, 'Receiver selection was not isolated');
        check($send($body, signatures: [ 'a', 'b' ]) === 401 && $send($body, signatures: []) === 401, 'Invalid signature cardinality accepted');
        $signature = base64_encode(hash_hmac('sha256', $body, $secret, true));
        check($send($body.' ', signatures: [ $signature ]) === 401, 'Signature was not bound to the exact bytes');
        check($send('{"fixture":[{},false]}') === 400 && $send('{"fixture":[{}],"other":[{}]}') === 400
            && $send('{"fixture":[{},{},{}]}') === 413 && $send(str_repeat(' ', 129)) === 413
            && $events === [], 'Invalid batch caused a side effect');
        check($send($body) === 503 && $concurrent === 503 && count($events) === 2, 'Partial failure or in-progress delivery was not rejected');
        check($send($body) === 200 && count($events) === 3 && $events[ 1 ]->deliveryKey === $events[ 2 ]->deliveryKey
            && $events[ 0 ]->deliveryKey !== $events[ 1 ]->deliveryKey, 'Retry did not resume at the failed item');
        check($send($body) === 200 && count($events) === 3, 'Completed delivery was dispatched again');
        check($send($body, 'second', 'other-secret') === 200 && count($events) === 5
            && $events[ 3 ]->receiver === 'second' && $events[ 3 ]->connection === 'main'
            && $events[ 3 ]->deliveryKey !== $events[ 0 ]->deliveryKey, 'Receiver replay state was shared');
        $limitBody = $body.str_repeat(' ', 128 - strlen($body));
        check($send($limitBody) === 200, 'Exact byte limit was rejected');
    } finally {
        $app[ 'events' ]->forget(WebhookReceived::class);
        $config->set('mautic.webhooks', $original);
    }
};

$tests[ 'shared Client Credentials cache encrypts tokens and invalidates conditionally' ] = static function () use ($app, $cachePath): void {
    $app->instance(Encrypter::class, new LaravelEncrypter(random_bytes(32), 'AES-256-CBC'));
    $config = [
        'name' => 'cache-fixture', 'baseUrl' => 'https://synthetic.invalid', 'clientKey' => 'fixture',
        'clientSecret' => 'synthetic-client-secret', 'client_credentials_cache_store' => 'file',
    ];
    $response = static fn (string $token): Response => new Response(200, [], json_encode(
        [ 'access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => 120 ], JSON_THROW_ON_ERROR,
    ));
    $responses = new MockHandler([ $response('first-fixture-token'), $response('second-fixture-token'), $response('third-fixture-token') ]);
    $client = new Client([ 'handler' => $responses ]);
    $first = new ClientCredentialsTokens($client);
    $second = new ClientCredentialsTokens($client);
    check($first->get($config) === 'first-fixture-token' && $second->get($config) === 'first-fixture-token'
        && $responses->count() === 2, 'Shared cache did not reuse the first token');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cachePath, FilesystemIterator::SKIP_DOTS)) as $file) {
        $contents = file_get_contents($file->getPathname());
        check(!str_contains($contents, 'first-fixture-token') && !str_contains($contents, 'synthetic-client-secret'),
            'The shared cache contained plaintext credentials');
    }
    $first->forgetForConfig($config, 'first-fixture-token');
    check($second->get($config) === 'second-fixture-token', 'Invalidated token was reused');
    $first->forgetForConfig($config, 'first-fixture-token');
    check($first->get($config) === 'second-fixture-token' && $responses->count() === 1, 'A stale 401 removed the replacement token');
    $rotated = array_replace($config, [ 'clientSecret' => 'rotated-fixture-secret' ]);
    check($second->get($rotated) === 'third-fixture-token' && $first->get($config) === 'second-fixture-token',
        'Credential rotation did not isolate the token identity');
    try {
        $first->get(array_replace($config, [ 'client_credentials_cache_store' => 'missing-store' ]));
        throw new RuntimeException('Failed cache silently used a different store');
    } catch (MauticException $failure) {
        check($failure->getPrevious() === null && !str_contains($failure->getMessage(), 'missing-store'), 'Cache failure exposed internal state');
    }
};
