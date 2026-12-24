<?php

namespace CostaMateus\Mautic\Testing;

final class RecordedRequest
{
    private const SENSITIVE = '/authorization|cookie|token|secret|password|credential|api[-_]?key|^state$|^code$/i';

    /** @internal */
    public function __construct(
        private readonly string $connection,
        private readonly string $method,
        private readonly string $endpoint,
        #[\SensitiveParameter] private readonly array $query,
        #[\SensitiveParameter] private readonly mixed $data,
        #[\SensitiveParameter] private readonly array $headers,
        private readonly string $format,
        private readonly string $operationId,
        private readonly int $attempt,
        private readonly array $attachments,
        private readonly bool $download,
    ) {}

    public function connection(): string { return $this->connection; }
    public function method(): string { return $this->method; }
    public function endpoint(): string { return $this->endpoint; }
    public function query(): array { return self::sanitize($this->query); }
    public function data(): mixed { return self::sanitize($this->data); }
    public function headers(): array { return $this->headers; }
    public function header(string $name): ?string { return $this->headers[ strtolower($name) ] ?? null; }
    public function format(): string { return $this->format; }
    public function operationId(): string { return $this->operationId; }
    public function attempt(): int { return $this->attempt; }
    public function attachments(): array { return $this->attachments; }
    public function isDownload(): bool { return $this->download; }

    /** @internal */
    public static function sanitize(#[\SensitiveParameter] mixed $value, int $depth = 0): mixed
    {
        if ($depth > 32) {
            return null;
        }
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (!is_array($value)) {
            return is_scalar($value) ? $value : null;
        }
        $clean = [];
        foreach ($value as $key => $item) {
            if (!preg_match(self::SENSITIVE, (string) $key)) {
                $clean[ $key ] = self::sanitize($item, $depth + 1);
            }
        }
        return $clean;
    }

    public function __debugInfo(): array { return [ 'operationId' => $this->operationId, 'attempt' => $this->attempt ]; }
    public function __serialize(): array { throw new \LogicException('Recorded Mautic requests cannot be serialized.'); }
}
