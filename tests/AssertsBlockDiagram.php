<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalDrawing;
use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Проверки схемы из блоков, общие для всех её раскладок.
 */
trait AssertsBlockDiagram
{
    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, PadSize> $sizes
     *
     * @return int сколько пересечений
     */
    private static function assertValid(OrthogonalDrawing $drawing, array $connections, array $sizes): int
    {
        $edges = [];

        foreach ($connections as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                if ($a < $b) {
                    $edges[] = $a.'-'.$b;
                }
            }
        }

        self::assertEqualsCanonicalizing($edges, array_keys($drawing->edges));
        self::assertEqualsCanonicalizing(array_keys($connections), array_keys($drawing->boxes));
        $segments = [];

        foreach ($drawing->boxes as $vertex => [$low, $high]) {
            self::assertEqualsWithDelta([$sizes[$vertex]->width, $sizes[$vertex]->height], [$high->x - $low->x, $high->y - $low->y], 1e-6);
        }

        foreach ($drawing->edges as $edge => $points) {
            self::assertStraight($points);
            [$a, $b] = array_map(intval(...), explode('-', $edge));

            foreach ([[$a, $points[0]], [$b, $points[count($points) - 1]]] as [$vertex, $end]) {
                [$low, $high] = $drawing->boxes[$vertex];
                $away = [$end->x - $low->x, $high->x - $end->x, $end->y - $low->y, $high->y - $end->y];
                self::assertEqualsWithDelta(0.0, min($away), 1e-6, $edge.' не доходит до края '.$vertex);
            }

            for ($index = 1; $index < count($points); $index++) {
                [$p, $q] = [$points[$index - 1], $points[$index]];
                $box = [min($p->x, $q->x), min($p->y, $q->y), max($p->x, $q->x), max($p->y, $q->y)];

                foreach ($drawing->boxes as $vertex => [$low, $high]) {
                    self::assertFalse(
                        $box[0] < $high->x - 1e-6 && $box[2] > $low->x + 1e-6 && $box[1] < $high->y - 1e-6 && $box[3] > $low->y + 1e-6,
                        $edge.' под блоком '.$vertex,
                    );
                }

                $segments[] = [$edge, $box];
            }
        }

        $crossings = 0;

        foreach ($segments as $number => [$edge, $box]) {
            foreach (array_slice($segments, $number + 1) as [$other, $next]) {
                if ($edge === $other) {
                    continue;
                }

                $isMet = $box[0] < $next[2] + 1e-6 && $next[0] < $box[2] + 1e-6 && $box[1] < $next[3] + 1e-6 && $next[1] < $box[3] + 1e-6;

                if ($isMet) {
                    // Встретиться можно только поперёк, и не на повороте.
                    [$flat, $tall] = $box[1] === $box[3] ? [$box, $next] : [$next, $box];
                    self::assertTrue(
                        $tall[0] > $flat[0] + 1e-6 && $tall[0] < $flat[2] - 1e-6 && $flat[1] > $tall[1] + 1e-6 && $flat[1] < $tall[3] - 1e-6,
                        $edge.' касается '.$other,
                    );
                    $crossings++;
                }
            }
        }

        return $crossings;
    }

    /**
     * @param list<Point2D> $points
     */
    private static function assertStraight(array $points): void
    {
        for ($index = 1; $index < count($points); $index++) {
            self::assertTrue($points[$index - 1]->x === $points[$index]->x || $points[$index - 1]->y === $points[$index]->y);
        }
    }
}
