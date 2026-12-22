<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Point3D;

/**
 * Геометрия на единичном шаре: рёбра — дуги больших кругов.
 */
final readonly class BallGeometryService
{
    /** Ближе этого к концу дуги пересечение не считается: концы бывают общими. */
    private const float TOLERANCE = 1e-12;

    /**
     * Сколько пар рёбер без общей вершины пересекается.
     *
     * @param array<int, Point3D> $points
     * @param list<array{int, int}> $edges
     */
    public function countCrossings(array $points, array $edges): int
    {
        $result = 0;
        $normals = array_map(static fn (array $edge): Point3D => $points[$edge[0]]->cross($points[$edge[1]]), $edges);

        foreach ($edges as $index => [$a, $b]) {
            $normal = $normals[$index];

            for ($other = 0; $other < $index; $other++) {
                [$c, $d] = $edges[$other];

                if ($a === $c || $a === $d || $b === $c || $b === $d) {
                    continue;
                }

                $before = $normal->dot($points[$c]);
                $after = $normal->dot($points[$d]);

                // Концы второй дуги по одну сторону от плоскости первой.
                if ($before * $after >= 0) {
                    continue;
                }

                $crossing = $points[$c]->scale(abs($after))->add($points[$d], abs($before));

                if (
                    $normal->cross($points[$a])->dot($crossing) > self::TOLERANCE
                    && $points[$b]->cross($normal)->dot($crossing) > self::TOLERANCE
                ) {
                    $result++;
                }
            }
        }

        return $result;
    }
}
