<?php

namespace CostaMateus\Mautic\Http;

use CostaMateus\Mautic\Exceptions\InvalidResponseException;
use JsonException;

final readonly class MauticHttpResponse
{
    private const HEADERS = [ 'content-type', 'content-length', 'retry-after', 'date', 'etag', 'last-modified', 'cache-control' ];

    private array $safeHeaders;
    private bool $jsonBody;

    /** @internal */
    public function __construct(
        private int $code,
        private string $name,
        private string $verb,
        private string $path,
        #[\SensitiveParameter] private string $content,
        #[\SensitiveParameter] array $headers,
    ) {
        $this->safeHeaders = array_intersect_key(array_change_key_case($headers), array_flip(self::HEADERS));
        $type = strtolower(trim(explode(';', $this->contentType() ?? '')[ 0 ]));
        $this->jsonBody = $this->hasBody() && ($type === 'application/json' || str_ends_with($type, '+json'));
        try {
            $this->json();
        } catch (JsonException) {
            throw InvalidResponseException::forOperation('Invalid Mautic JSON response.', $name, $path, $verb, $code);
        }
    }

    public function status(): int { return $this->code; }
    public function connection(): string { return $this->name; }
    public function method(): string { return $this->verb; }
    public function endpoint(): string { return $this->path; }
    public function body(): string { return $this->content; }
    public function hasBody(): bool { return $this->content !== ''; }
    public function isJson(): bool { return $this->jsonBody; }
    public function json(): mixed { return $this->jsonBody ? json_decode($this->content, flags: JSON_THROW_ON_ERROR) : null; }
    public function contentType(): ?string { return $this->header('Content-Type'); }
    public function header(string $name): ?string { return $this->headerValues($name)[ 0 ] ?? null; }
    public function headerValues(string $name): array { return $this->safeHeaders[ strtolower($name) ] ?? []; }
    public function headers(): array { return $this->safeHeaders; }

    public function __debugInfo(): array { return [ 'status' => $this->code, 'connection' => $this->name, 'method' => $this->verb ]; }
    public function __serialize(): array { throw new \LogicException('HTTP responses cannot be serialized.'); }
}
