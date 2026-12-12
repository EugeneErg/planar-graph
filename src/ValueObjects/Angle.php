<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects;

use function PHPUnit\Framework\isNan;

class Angle implements \JsonSerializable
{
    public const int BETWEEN_FLAG_IS_SECTION = 1;

    public const int BETWEEN_FLAG_INCLUDE_A = 2;

    public const int BETWEEN_FLAG_INCLUDE_B = 4;

    public function __construct(private readonly float $value = 0)
    {
    }

    public static function pi(float $value = 1): self
    {
        return new self(M_PI * $value);
    }

    public static function degrees(float $value = 0): self
    {
        return new self(deg2rad($value));
    }

    public static function radian(float $value = 0): self
    {
        return new self($value);
    }

    public static function percent(float $value = 0): self
    {
        return new self($value * M_PI / 50);
    }

    public static function asin(float $num): self
    {
        if (asin($num) === NAN) {
            throw new \Exception((string) $num);
        }

        return new self(asin($num));
    }

    public static function max(self ...$angles): ?self
    {
        return array_reduce(
            $angles,
            fn (?Angle $result, Angle $next): Angle => $result === null || $next->greaterThan($result) ? $next : $result,
        );
    }

    public function greaterThan(self $angle): bool
    {
        return $this->value > $angle->value;
    }

    public function lessThanOrEqual(self $angle): bool
    {
        return $this->value <= $angle->value;
    }

    public function greaterThanOrEqual(self $angle): bool
    {
        return $this->value >= $angle->value;
    }

    public function modulo(): self
    {
        $result = fmod($this->value, M_PI * 2);

        return new self($result + ($result < 0 ? (M_PI * 2) : 0));
    }

    public function absolute(): self
    {
        return new self(abs($this->value));
    }

    public function minus(self $angle): self
    {
        return new self($this->value - $angle->value);
    }

    public function plus(self $angle): self
    {
        return new self($this->value + $angle->value);
    }

    public function between(self $angleA, self $angleB, int $flags = 0): bool
    {
        $isSection = $this->hasFlag(self::BETWEEN_FLAG_IS_SECTION, $flags);
        $isIncludeA = $this->hasFlag(self::BETWEEN_FLAG_INCLUDE_A, $flags);
        $isIncludeB = $this->hasFlag(self::BETWEEN_FLAG_INCLUDE_B, $flags);

        if ($isSection && $angleB->minus($angleA)->modulo()->value > M_PI) {
            return  $this->between(
                $angleB,
                $angleA,
                ($isIncludeA ? self::BETWEEN_FLAG_INCLUDE_B : 0) | ($isIncludeB ? self::BETWEEN_FLAG_INCLUDE_A : 0)
            );
        }

        $moduloAngleA = $angleA->modulo()->value;
        $moduloAngleB = $angleB->modulo()->value;

        if ($moduloAngleA < $moduloAngleB) {
            return $this->betweenFloat($moduloAngleA, $moduloAngleB, $flags);
        }

        return $this->betweenFloat($moduloAngleA, 2 * M_PI, $flags | self::BETWEEN_FLAG_INCLUDE_B)
            || $this->betweenFloat(0, $moduloAngleB, $flags | self::BETWEEN_FLAG_INCLUDE_A);
    }

    public function getPi(): float
    {
        return $this->value / M_PI;
    }

    public function getDegrees(): float
    {
        return rad2deg($this->value);
    }

    public function getRadian(): float
    {
        return $this->value;
    }

    public function getPercent(): float
    {
        return $this->value * 50 / M_PI;
    }

    public function __toString(): string
    {
        return (string) $this->value;
    }

    public function jsonSerialize(): float
    {
        return $this->value;
    }

    public function __debugInfo(): array
    {
        return ['value' => $this->value];
    }

    private function hasFlag(int $expected, int $value): bool
    {
        return ($expected & $value) === $expected;
    }

    private function betweenFloat(float $angleA, float $angleB, int $flag): bool
    {
        return (
            $this->value > $angleA
            || ($this->hasFlag(self::BETWEEN_FLAG_INCLUDE_A, $flag) && $this->value === $angleA)
        ) && (
            $this->value < $angleB
            || ($this->hasFlag(self::BETWEEN_FLAG_INCLUDE_B, $flag) && $this->value === $angleB)
        );
    }

    public function isEqual(self $angle, float $delta = 0.00000001): bool
    {
        return $this->minus($angle)->absolute() < new self($delta);
    }

    public function divided(float $divider): self
    {
        return new self($this->value / $divider);
    }

    public function times(float $multiplier): self
    {
        return new self($this->value * $multiplier);
    }

    public function sin(): float
    {
        return sin($this->value);
    }

    public function cos(): float
    {
        return cos($this->value);
    }
}
