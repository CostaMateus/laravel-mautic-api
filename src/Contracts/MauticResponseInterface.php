<?php
namespace CostaMateus\Mautic\Contracts;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use JsonSerializable;

/** @extends Arrayable<array-key, mixed> */
interface MauticResponseInterface extends Arrayable, Jsonable, JsonSerializable
{
    public function raw(): array;
    public function status(): int;
    public function connection(): string;
    public function resource(): string;
    public function operation(): string;
    public function toArray(): array;
    public function toJson($options = 0): string;
    public function jsonSerialize(): array;
}
