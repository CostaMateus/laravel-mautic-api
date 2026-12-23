<?php

namespace CostaMateus\Mautic\Http\Transport;

use CostaMateus\Mautic\Contracts\HttpTransportInterface;
use CostaMateus\Mautic\Http\TransportOptions;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class GuzzleTransport implements HttpTransportInterface
{
    public function __construct(private readonly ?ClientInterface $client = null) {}

    public function send(#[\SensitiveParameter] RequestInterface $request, TransportOptions $options): ResponseInterface
    {
        return ($this->client ?? new Client())->send($request, array_filter([
            'connect_timeout' => $options->connectTimeout,
            'timeout' => $options->timeout,
            'allow_redirects' => $options->allowRedirects,
            'http_errors' => $options->httpErrors,
            'verify' => $options->verifyTls,
            'proxy' => $options->disableProxy ? '' : null,
        ], static fn (mixed $value): bool => $value !== null));
    }
}
