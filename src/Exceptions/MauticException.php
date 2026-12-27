<?php

namespace CostaMateus\Mautic\Exceptions;

use Exception;

class MauticException extends Exception
{
    private ?string $connectionName = null;
    private ?string $resource = null;
    private ?string $operation = null;
    private ?int $statusCode = null;
    private array $errors = [];
    protected ?int $retryAfter = null;

    /** @internal */
    public static function forOperation(
        string $message, string $connection, string $resource, string $operation,
        ?int $status = null, array $errors = [], ?int $retryAfter = null,
    ): static {
        $exception = new static($message, $status ?? 0); // @phpstan-ignore new.static (Keep the extensible exception constructor; subclasses used by this factory accept the standard exception arguments.)
        $exception->connectionName = $connection;
        $exception->resource = $resource;
        $exception->operation = $operation;
        $exception->statusCode = $status;
        $exception->errors = $errors;
        $exception->retryAfter = $retryAfter;

        return $exception;
    }

    public function getConnectionName(): ?string { return $this->connectionName; }
    public function getResource(): ?string { return $this->resource; }
    public function getOperation(): ?string { return $this->operation; }
    public function getStatusCode(): ?int { return $this->statusCode; }
    public function getErrors(): array { return $this->errors; }
}
