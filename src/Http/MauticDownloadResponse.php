<?php

namespace CostaMateus\Mautic\Http;

use LogicException;

final readonly class MauticDownloadResponse
{
    /** @internal */
    public function __construct(private MauticHttpResponse $metadata, #[\SensitiveParameter] private string $destination, private int $length) {}

    public function status(): int { return $this->metadata->status(); }
    public function connection(): string { return $this->metadata->connection(); }
    public function method(): string { return $this->metadata->method(); }
    public function endpoint(): string { return $this->metadata->endpoint(); }
    public function path(): string { return $this->destination; }
    public function bytes(): int { return $this->length; }
    public function contentType(): ?string { return $this->metadata->contentType(); }
    public function header(string $name): ?string { return $this->metadata->header($name); }
    public function headerValues(string $name): array { return $this->metadata->headerValues($name); }
    public function headers(): array { return $this->metadata->headers(); }
    public function __serialize(): array { throw new LogicException('Download responses cannot be serialized.'); }
    public function __debugInfo(): array { return [ 'status' => $this->status(), 'bytes' => $this->bytes() ]; }
}
