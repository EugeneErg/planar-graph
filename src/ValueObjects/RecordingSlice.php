<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects;

/**
 * Срез, который запоминает свои ответы.
 *
 * Нужен, чтобы построить ту же укладку второй раз: ответы потом отдаются
 * `ConstSlice`, и все развилки проходятся так же. Срез у пользователя может
 * быть случайным, и спросить его второй раз — получить другую укладку.
 */
final class RecordingSlice implements SliceInterface
{
    /** @var list<int> */
    private array $path = [];

    public function __construct(private readonly SliceInterface $slice)
    {
    }

    public function getNextValue(int $size): int
    {
        $value = $this->slice->getNextValue($size);
        $this->path[] = $value;

        return $value;
    }

    /**
     * @return list<int>
     */
    public function getPath(): array
    {
        return $this->path;
    }
}
