<?php

namespace CostaMateus\Mautic\Testing;

use CostaMateus\Mautic\Exceptions\ExhaustedFakeSequenceException;
use CostaMateus\Mautic\Exceptions\UnmatchedFakeRequestException;

final class MauticFake
{
    private array $rules = [];
    private array $records = [];
    private int $active = 0;

    /** @internal */
    public function __construct(private readonly ?string $connection = null, private readonly ?self $root = null) {}

    public function forConnection(string $connection): self
    {
        if ($connection === '') {
            throw new \InvalidArgumentException('Invalid Mautic fake connection.');
        }
        return new self($connection, $this->root ?? $this);
    }

    public function when(string $method, string $endpoint, #[\SensitiveParameter] FakeResponse|ResponseSequence|callable $response): self
    {
        $method = strtoupper($method);
        if (!preg_match('/^(?:[A-Z]+|\*)$/D', $method) || $endpoint === '' || str_contains($endpoint, '?')
            || preg_match('~[:#\x00-\x20\x7f\\\\]~', $endpoint)) {
            throw new \InvalidArgumentException('Invalid Mautic fake rule.');
        }
        $endpoint = ltrim($endpoint, '/');
        $root = $this->root ?? $this;
        $key = serialize([ $this->connection, $method, $endpoint ]);
        if (isset($root->rules[ $key ])) {
            throw new \InvalidArgumentException('Duplicate Mautic fake rule.');
        }
        $root->rules[ $key ] = [
            'method' => $method, 'endpoint' => $endpoint, 'connection' => $this->connection,
            'response' => $response, 'offset' => 0,
        ];

        return $this;
    }

    /** @internal */
    public function run(callable $operation): mixed
    {
        ++$this->active;
        try {
            return $operation();
        } finally {
            --$this->active;
        }
    }

    /** @internal */
    public function assertIdle(): void
    {
        if ($this->active !== 0) {
            throw new \LogicException('Cannot replace an active Mautic fake.');
        }
    }

    /** @internal */
    public function match(#[\SensitiveParameter] RecordedRequest $request): FakeResponse
    {
        $this->records[] = $request;
        $selected = [];
        $best = -1;
        foreach ($this->rules as $key => $rule) {
            if (($rule[ 'connection' ] !== null && $rule[ 'connection' ] !== $request->connection())
                || ($rule[ 'method' ] !== '*' && $rule[ 'method' ] !== $request->method())
                || !preg_match('~^'.str_replace('\*', '.*', preg_quote($rule[ 'endpoint' ], '~')).'$~Ds', $request->endpoint())) {
                continue;
            }
            $score = ($rule[ 'connection' ] !== null ? 4 : 0) + ($rule[ 'method' ] !== '*' ? 2 : 0)
                + (!str_contains($rule[ 'endpoint' ], '*') ? 1 : 0);
            if ($score > $best) {
                $selected = [];
                $best = $score;
            }
            if ($score === $best) {
                $selected[] = $key;
            }
        }
        if ($selected === []) {
            throw new UnmatchedFakeRequestException('No Mautic fake rule matched the request.');
        }
        if (count($selected) !== 1) {
            throw new \LogicException('Multiple Mautic fake rules matched at the same priority.');
        }
        $rule = &$this->rules[ $selected[ 0 ] ];
        $response = $rule[ 'response' ];
        if ($response instanceof ResponseSequence) {
            $response = $response->responses[ $rule[ 'offset' ] ] ?? throw new ExhaustedFakeSequenceException('Mautic fake sequence is exhausted.');
            ++$rule[ 'offset' ];
        }
        if (is_callable($response)) {
            $response = $response($request);
        }
        if (!$response instanceof FakeResponse) {
            throw new \LogicException('The Mautic fake callback must return a fake response.');
        }

        return $response;
    }

    public function recorded(?callable $predicate = null): array
    {
        return array_values(array_filter(($this->root ?? $this)->records,
            fn (RecordedRequest $record): bool => ($this->connection === null || $record->connection() === $this->connection)
                && ($predicate === null || $predicate($record))));
    }

    public function assertSent(callable $predicate): void
    {
        if ($this->recorded($predicate) === []) {
            throw new \RuntimeException('No matching Mautic request was sent.');
        }
    }

    public function assertNotSent(callable $predicate): void
    {
        if ($this->recorded($predicate) !== []) {
            throw new \RuntimeException('An unexpected Mautic request was sent.');
        }
    }

    public function assertSentCount(int $count): void
    {
        if (count($this->recorded()) !== $count) {
            throw new \RuntimeException('Unexpected number of recorded Mautic requests.');
        }
    }

    public function assertNothingSent(): void { $this->assertSentCount(0); }

    public function assertSequencesAreEmpty(): void
    {
        foreach (($this->root ?? $this)->rules as $rule) {
            if (($this->connection === null || $rule[ 'connection' ] === $this->connection)
                && $rule[ 'response' ] instanceof ResponseSequence && $rule[ 'offset' ] < count($rule[ 'response' ]->responses)) {
                throw new \RuntimeException('A Mautic fake sequence still has pending responses.');
            }
        }
    }

    public function __debugInfo(): array { return [ 'count' => count($this->recorded()) ]; }
    public function __serialize(): array { throw new \LogicException('Mautic fakes cannot be serialized.'); }
}
