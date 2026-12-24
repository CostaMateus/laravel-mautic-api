<?php

namespace CostaMateus\Mautic\Testing;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class FakeResponse
{
    /** @internal */
    public function __construct(
        #[\SensitiveParameter] private readonly string $body,
        private readonly int $status = 200,
        #[\SensitiveParameter] private readonly array $headers = [],
        private readonly bool $file = false,
        private readonly ?int $errno = null,
    ) {
        new Response($status, $headers);
    }

    /** @internal */
    public function create(#[\SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        if ($this->errno !== null) {
            throw new ConnectException('Simulated Mautic communication failure.', $request, null, [ 'errno' => $this->errno ]);
        }
        if (!$this->file) {
            return new Response($this->status, $this->headers, $this->body);
        }
        $handle = is_file($this->body) ? @fopen($this->body, 'rb') : false;
        if ($handle === false) {
            throw new \InvalidArgumentException('Cannot open the Mautic response fixture.');
        }

        return new Response($this->status, $this->headers, Utils::streamFor($handle));
    }

    public function __debugInfo(): array { return [ 'status' => $this->status ]; }
}
