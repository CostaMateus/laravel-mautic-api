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
    ) {
        foreach ([ $connectTimeout, $timeout ] as $value) {
            if ($value !== null && (!is_finite($value) || $value <= 0)) {
                throw new InvalidArgumentException('Transport timeouts must be finite and positive.');
            }
        }
    }
}
