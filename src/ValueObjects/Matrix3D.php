<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects;

/**
 * Линейное отображение пространства, по строкам.
 */
final readonly class Matrix3D
{
    public function __construct(public Point3D $first, public Point3D $second, public Point3D $third)
    {
    }

    public static function identity(): self
    {
        return self::diagonal(1.0, 1.0, 1.0);
    }

    public static function diagonal(float $x, float $y, float $z): self
    {
        return new self(new Point3D($x), new Point3D(.0, $y), new Point3D(.0, .0, $z));
    }

    /**
     * Поворот вокруг единичной оси против часовой стрелки.
     */
    public static function rotation(Point3D $axis, float $angle): self
    {
        [$sin, $cos] = [sin($angle), cos($angle)];
        $rest = 1 - $cos;

        return new self(
            new Point3D($cos + $rest * $axis->x * $axis->x, $rest * $axis->x * $axis->y - $sin * $axis->z, $rest * $axis->x * $axis->z + $sin * $axis->y),
            new Point3D($rest * $axis->y * $axis->x + $sin * $axis->z, $cos + $rest * $axis->y * $axis->y, $rest * $axis->y * $axis->z - $sin * $axis->x),
            new Point3D($rest * $axis->z * $axis->x - $sin * $axis->y, $rest * $axis->z * $axis->y + $sin * $axis->x, $cos + $rest * $axis->z * $axis->z),
        );
    }

    /**
     * Кратчайший поворот, который переводит одно направление в другое.
     *
     * @return array{Point3D, float} ось и угол
     */
    public static function shortestTurn(Point3D $from, Point3D $to): array
    {
        $axis = $from->cross($to);
        $length = $axis->length();

        // Направления совпали или противоположны: годится любая ось поперёк.
        if ($length < 1e-12) {
            $side = abs($from->x) < 0.9 ? new Point3D(1.0) : new Point3D(.0, 1.0);

            return [$from->cross($side)->unit(), $from->dot($to) > 0 ? .0 : M_PI];
        }

        return [$axis->scale(1 / $length), atan2($length, $from->dot($to))];
    }

    public function apply(Point3D $point): Point3D
    {
        return new Point3D($this->first->dot($point), $this->second->dot($point), $this->third->dot($point));
    }

    public function multiply(self $other): self
    {
        $columns = $other->transpose();

        return new self($columns->apply($this->first), $columns->apply($this->second), $columns->apply($this->third));
    }

    public function transpose(): self
    {
        return new self(
            new Point3D($this->first->x, $this->second->x, $this->third->x),
            new Point3D($this->first->y, $this->second->y, $this->third->y),
            new Point3D($this->first->z, $this->second->z, $this->third->z),
        );
    }

    public function mix(self $other, float $share): self
    {
        return new self(
            $this->first->scale(1 - $share)->add($other->first, $share),
            $this->second->scale(1 - $share)->add($other->second, $share),
            $this->third->scale(1 - $share)->add($other->third, $share),
        );
    }

    public function determinant(): float
    {
        return $this->first->dot($this->second->cross($this->third));
    }
}
