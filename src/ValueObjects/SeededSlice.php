<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects;

/**
 * Срез со случайным, но повторимым выбором: то же зерно — те же позиции.
 * Нужен, чтобы перебирать варианты укладки и получать один и тот же
 * рисунок при каждом запуске.
 */
final class SeededSlice implements SliceInterface
{
    /** @var int[] */
    private array $path = [];

    private int $state;

    public function __construct(int $seed)
    {
        $this->state = $seed * 2654435761 % 4294967296 ?: 1;
    }

    public function getNextValue(int $size): int
    {
        // xorshift32: своё состояние, общий генератор PHP не трогается.
        $this->state ^= ($this->state << 13) & 0xFFFFFFFF;
        $this->state ^= $this->state >> 17;
        $this->state ^= ($this->state << 5) & 0xFFFFFFFF;
        $result = $size < 1 ? 0 : $this->state % $size;
        $this->path[] = $result;

        return $result;
    }

    public function getPath(): array
    {
        return $this->path;
    }
}
