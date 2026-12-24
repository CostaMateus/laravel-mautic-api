<?php

namespace CostaMateus\Mautic\Observability;

use CostaMateus\Mautic\Observability\Enums\{AuthenticationAction, ErrorCategory, HttpMethod, OperationType, Outcome, Resource, Source};
use CostaMateus\Mautic\Observability\Events\{AuthenticationCompleted, ObservationEvent, OperationCompleted, TransportAttemptCompleted};
use Illuminate\Contracts\Config\Repository;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Exception\{ConnectException, RequestException, GuzzleException};
use CostaMateus\Mautic\Exceptions as Errors;

/** @internal */
final class ObservationRuntime
{
    private array $scopes = [];

    public function __construct(
        private ConnectionCatalog $catalog,
        private ObserverDispatcher $dispatcher,
        private Repository $config,
    ) {
    }

    private function key(): int
    {
        $fiber = \Fiber::getCurrent();
        return $fiber === null ? 0 : spl_object_id($fiber);
    }

    private function scope(): ?OperationScope
    {
        return $this->scopes[ $this->key() ] ?? null;
    }

    public function run(
        string $connection,
        OperationType $type,
        Resource $resource,
        ?string $method,
        bool $simulated,
        #[\SensitiveParameter] callable $operation,
    ): mixed {
        $key = $this->key();
        $previous = $this->scope();
        $scope = null;
        try {
            if (!$this->dispatcher->delivering()
                && (!$simulated || $this->config->get('mautic.observability.observe_fakes') === true)) {
                $descriptor = $this->catalog->descriptor($connection);
                if ($descriptor !== null) {
                    $scope = new OperationScope($descriptor, ObservationEvent::identifier(),
                        $simulated ? Source::Simulated : Source::Real, $type, $resource,
                        HttpMethod::tryFrom(strtoupper($method ?? 'GET')) ?? HttpMethod::Unknown, hrtime(true));
                }
            }
        } catch (\Throwable) {
            // Monitoring must not change the original operation.
        }
        $this->scopes[ $key ] = $scope;
        try {
            return $operation();
        } catch (\Throwable $error) {
            if ($scope !== null) {
                $scope->outcome = Outcome::Failure;
                $scope->error = self::errorCategory($error) ?? $scope->error ?? ErrorCategory::Unknown;
                $scope->status = self::errorStatus($error) ?? $scope->status;
            }
            throw $error;
        } finally {
            if ($previous === null) {
                unset($this->scopes[ $key ]);
            } else {
                $this->scopes[ $key ] = $previous;
            }

            if ($scope !== null) {
                try {
                    $terminal = new OperationCompleted($scope->connection, $scope->id, $scope->source,
                        self::elapsed($scope->started), $scope->type, $scope->resource, $scope->method,
                        $scope->outcome, $scope->status, $scope->error, $scope->attempts ?: null);
                    foreach ($scope->events as $event) {
                        $this->dispatcher->dispatch($event);
                    }
                    $this->dispatcher->dispatch($terminal);
                } catch (\Throwable) {
                    // Fail open, including failures during event construction.
                }
            }
        }
    }

    public function attempt(#[\SensitiveParameter] callable $send): ResponseInterface
    {
        $scope = $this->scope();
        if ($scope === null) {
            return $send();
        }

        $started = hrtime(true);
        $status = null;
        $category = null;
        $outcome = Outcome::Unknown;
        $attempt = ++$scope->attempts;
        try {
            $response = $send();
            try {
                $status = self::validStatus($response->getStatusCode());
                $category = self::statusCategory($status);
                $outcome = $category !== null ? Outcome::Failure : ($status >= 200 && $status < 300 ? Outcome::Success : Outcome::Unknown);
            } catch (\Throwable) {
                // A custom response may not supply usable metadata.
            }
            return $response;
        } catch (\Throwable $error) {
            $status = self::errorStatus($error);
            $category = self::errorCategory($error) ?? ErrorCategory::Unknown;
            $outcome = Outcome::Failure;
            throw $error;
        } finally {
            $scope->status = $status;
            $scope->error = $category;
            $scope->outcome = $outcome;
            try {
                // Defer delivery until the operation is over so observers cannot consume a retry budget.
                if (count($scope->events) < 64) {
                    $scope->events[] = new TransportAttemptCompleted($scope->connection, $scope->id, $scope->source,
                        self::elapsed($started), $scope->method, $attempt, $outcome, $status, $category);
                }
            } catch (\Throwable) {
                // Fail open.
            }
        }
    }

    public function authentication(
        string $connection,
        AuthenticationAction $action,
        Outcome $outcome,
        ?int $status,
        ?ErrorCategory $category,
        int $started,
    ): void {
        try {
            if ($this->dispatcher->delivering()) {
                return;
            }
            $descriptor = $this->catalog->descriptor($connection);
            $scope = $this->scope();
            if ($descriptor === null || ($scope !== null && ($scope->source !== Source::Real
                || $scope->connection->connectionId !== $descriptor->connectionId))) {
                return;
            }
            $event = new AuthenticationCompleted($descriptor, $scope?->id, Source::Real,
                self::elapsed($started), $action, $outcome, self::validStatus($status),
                $category ?? ($outcome === Outcome::Failure ? self::statusCategory($status) ?? ErrorCategory::Authentication : null));
            if ($scope === null) {
                $this->dispatcher->dispatch($event);
            } elseif (count($scope->events) < 64) {
                $scope->events[] = $event;
            }
        } catch (\Throwable) {
            // Authentication behavior must not depend on observations.
        }
    }

    /** @internal Record actual PSR metadata even if an overriding factory bypassed attempt instrumentation. */
    public function responseStatus(int $status): void
    {
        $scope = $this->scope();
        if ($scope !== null && $scope->attempts === 0) {
            $scope->status = self::validStatus($status);
            $scope->error = self::statusCategory($scope->status);
            $scope->outcome = $scope->error !== null ? Outcome::Failure
                : ($scope->status !== null && $scope->status >= 200 && $scope->status < 300 ? Outcome::Success : Outcome::Unknown);
        }
    }

    public function invalidResponse(): void
    {
        $scope = $this->scope();
        if ($scope !== null && $scope->outcome === Outcome::Success) {
            $scope->outcome = Outcome::Failure;
            $scope->error = ErrorCategory::InvalidResponse;
        }
    }

    private static function elapsed(int $start): int
    {
        return intdiv(max(0, hrtime(true) - $start), 1000000);
    }

    /** @internal */
    public static function errorStatus(#[\SensitiveParameter] \Throwable $error): ?int
    {
        try {
            if ($error instanceof RequestException) {
                return self::validStatus($error->getResponse()?->getStatusCode());
            }
            if ($error instanceof Errors\MauticException) {
                return self::validStatus($error->getStatusCode());
            }
        } catch (\Throwable) {
            // A custom exception may not supply usable metadata.
        }
        return null;
    }

    private static function validStatus(?int $status): ?int
    {
        return $status !== null && $status >= 100 && $status <= 599 ? $status : null;
    }

    private static function statusCategory(?int $status): ?ErrorCategory
    {
        return match (true) {
            $status === 401 => ErrorCategory::Authentication,
            $status === 403 => ErrorCategory::Authorization,
            $status === 404 => ErrorCategory::NotFound,
            $status === 422 => ErrorCategory::Validation,
            $status === 429 => ErrorCategory::RateLimit,
            $status !== null && $status >= 500 => ErrorCategory::Server,
            $status !== null && $status >= 400 => ErrorCategory::Unknown,
            default => null,
        };
    }

    /** @internal */
    public static function errorCategory(#[\SensitiveParameter] \Throwable $error): ?ErrorCategory
    {
        $status = self::statusCategory(self::errorStatus($error));
        // A precise package exception is more informative than a generic status.
        if ($status !== null && $status !== ErrorCategory::Unknown
            && !$error instanceof Errors\MauticException) {
            return $status;
        }
        try {
            if (($error instanceof ConnectException || $error instanceof RequestException)
                && ($error->getHandlerContext()[ 'errno' ] ?? null) === 28) {
                return ErrorCategory::Timeout;
            }
        } catch (\Throwable) {
            // Do not allow custom exception metadata to replace the original exception.
        }

        return match (true) {
            $error instanceof Errors\ConfigurationException => ErrorCategory::Configuration,
            $error instanceof Errors\AuthenticationException => ErrorCategory::Authentication,
            $error instanceof Errors\AuthorizationException => ErrorCategory::Authorization,
            $error instanceof Errors\TimeoutException => ErrorCategory::Timeout,
            $error instanceof Errors\TransportException => ErrorCategory::Transport,
            $error instanceof Errors\InvalidResponseException => ErrorCategory::InvalidResponse,
            $error instanceof Errors\ResponseSizeExceededException => ErrorCategory::ResponseSizeExceeded,
            $error instanceof Errors\FileTransferException => ErrorCategory::FileTransfer,
            $error instanceof Errors\ValidationException => ErrorCategory::Validation,
            $error instanceof Errors\EmailSendException => ErrorCategory::Validation,
            $error instanceof GuzzleException => ErrorCategory::Transport,
            $error instanceof \InvalidArgumentException => ErrorCategory::Configuration,
            default => $status,
        };
    }
}
