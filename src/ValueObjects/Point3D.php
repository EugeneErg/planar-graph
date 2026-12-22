<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects;

/**
 * Точка в пространстве; на шаре — направление из его середины.
 */
final readonly class Point3D
{
    public function __construct(public float $x = .0, public float $y = .0, public float $z = .0)
    {
    }

    public function add(self $other, float $share = 1.0): self
    {
        return new self($this->x + $share * $other->x, $this->y + $share * $other->y, $this->z + $share * $other->z);
    }

    public function scale(float $factor): self
    {
        return new self($this->x * $factor, $this->y * $factor, $this->z * $factor);
    }

    public function dot(self $other): float
    {
        return $this->x * $other->x + $this->y * $other->y + $this->z * $other->z;
    }

    public function cross(self $other): self
    {
        return new self(
            $this->y * $other->z - $this->z * $other->y,
            $this->z * $other->x - $this->x * $other->z,
            $this->x * $other->y - $this->y * $other->x,
        );
    }

    public function length(): float
    {
        return sqrt($this->dot($this));
    }

    /**
     * То же направление на единичном шаре.
     */
    public function unit(): self
    {
        return $this->scale(1 / $this->length());
    }

    public function distance(self $other): float
    {
        return $this->add($other, -1.0)->length();
    }
}
