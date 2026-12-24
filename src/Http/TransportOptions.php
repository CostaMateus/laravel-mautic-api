<?php

namespace CostaMateus\Mautic\Http;

use InvalidArgumentException;

final readonly class TransportOptions
{
    public function __construct(
        public ?float $connectTimeout = null,
        public ?float $timeout = null,
        public ?bool $allowRedirects = null,
        public ?bool $httpErrors = null,
        public ?true $verifyTls = null,
        public bool $disableProxy = false,
        public ?int $maxResponseBytes = null,
        #[\SensitiveParameter] public ?\Psr\Http\Message\StreamInterface $downloadSink = null,
        public ?int $downloadErrorBytes = null,
    ) {
        if ($maxResponseBytes !== null && $maxResponseBytes < 1) {
            throw new InvalidArgumentException('Response limit must be positive.');
        }
        foreach ([ $connectTimeout, $timeout ] as $value) {
            if ($value !== null && (!is_finite($value) || $value <= 0)) {
                throw new InvalidArgumentException('Transport timeouts must be finite and positive.');
            }
        }
    }

    public function __debugInfo(): array
    {
        $options = get_object_vars($this);
        unset($options[ 'downloadSink' ]);
        return $options;
    }
}
