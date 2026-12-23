<?php
namespace CostaMateus\Mautic\Exceptions;

class RateLimitException extends ApiException {
    public function getRetryAfter(): ?int { return $this->retryAfter; }
}
