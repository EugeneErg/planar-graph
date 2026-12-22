<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects;

/**
 * Выворачивание на шаре целиком (`BallInsideOutService`).
 */
final readonly class BallFilm
{
    /**
     * @param non-empty-list<BallFrame> $frames
     * @param list<array{int, int}> $edges
     * @param int[] $outer поле, которое было внешним
     */
    public function __construct(public array $frames, public array $edges, public array $outer)
    {
    }
}
