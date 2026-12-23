<?php
namespace CostaMateus\Mautic\Responses;

use ArrayIterator;
use Countable;
use Illuminate\Support\Collection;
use IteratorAggregate;
use Traversable;

/** @implements IteratorAggregate<int, array> */
final readonly class MauticCollectionResponse extends ResponseMetadata implements Countable, IteratorAggregate
{
    /** @internal */
    public function __construct(
        private array $page,
        private int $reportedTotal,
        private int $offset,
        private ?int $requestedLimit,
        array $raw,
        int $status,
        string $connection,
        string $resource,
        string $operation,
    ) {
        parent::__construct($raw, $status, $connection, $resource, $operation);
    }

    /** @return list<array> */
    public function items(): array { return $this->page; }
    public function total(): int { return $this->reportedTotal; }
    public function count(): int { return count($this->page); }
    public function start(): int { return $this->offset; }
    public function limit(): ?int { return $this->requestedLimit; }
    public function hasMore(): bool { return $this->count() > 0 && $this->count() < $this->total() - $this->start(); }
    public function nextStart(): ?int { return $this->hasMore() ? $this->start() + $this->count() : null; }
    public function isEmpty(): bool { return $this->page === []; }
    public function isNotEmpty(): bool { return !$this->isEmpty(); }
    public function first(): ?array { return $this->page[ 0 ] ?? null; }
    public function last(): ?array { return $this->page[ $this->count() - 1 ] ?? null; }

    /** @return Collection<int, array> */
    public function collect(): Collection { return new Collection($this->page); }

    public function getIterator(): Traversable { return new ArrayIterator($this->page); }
    public function toArray(): array { return $this->page; }
}
