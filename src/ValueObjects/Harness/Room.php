<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects\Harness;

use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Где жгут прокладывают: что стоит, что может двигаться и как сильно
 * стягивать провода.
 */
final readonly class Room
{
    /**
     * @param array<int, Point2D> $places вершины
     * @param array<int, array{float, float, float, float}> $boxes их прямоугольники: лево, верх, право, низ
     * @param array<int, true> $free развилки, которым можно двигаться
     */
    public function __construct(
        public array $places,
        public array $boxes,
        public array $free,
        public float $force,
    ) {
    }

    /**
     * @param array<int, true> $free
     */
    public function withFree(array $free): self
    {
        return new self($this->places, $this->boxes, $free, $this->force);
    }
}
