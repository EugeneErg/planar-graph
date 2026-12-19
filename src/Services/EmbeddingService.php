<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Embedding;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Укладка из готового плоского рисунка.
 *
 * Порядок соседей вокруг вершины берётся по углу в рисунке, грани —
 * обходом полурёбер: пришли в вершину по ребру, уходим по следующему
 * по часовой стрелке от него — тогда грань всё время слева. Внешняя
 * грань — та, что обходится по часовой стрелке (площадь со знаком
 * отрицательна).
 *
 * Строить укладку заново не нужно: `PlanarService` её уже нашёл, и
 * рисунок без пересечений хранит её целиком.
 */
final readonly class EmbeddingService
{
    public function __construct(private GeometryService $geometry)
    {
    }

    /**
     * @param array<int, Point2D> $coordinates плоский рисунок одного связного куска
     * @param array<int, array<int, true>> $connections
     */
    public function fromLayout(array $coordinates, array $connections): Embedding
    {
        $rotation = [];

        foreach ($connections as $vertex => $neighbours) {
            $order = array_keys($neighbours);
            usort($order, static fn (int $a, int $b): int => self::angle($coordinates[$vertex], $coordinates[$a])
                <=> self::angle($coordinates[$vertex], $coordinates[$b]));
            $rotation[$vertex] = $order;
        }

        $position = [];

        foreach ($rotation as $vertex => $order) {
            foreach ($order as $index => $neighbour) {
                $position[$vertex][$neighbour] = $index;
            }
        }

        $used = [];
        $faces = [];
        $outer = 0;
        $smallest = INF;

        foreach ($rotation as $from => $order) {
            foreach ($order as $to) {
                if (isset($used[$from][$to])) {
                    continue;
                }

                $walk = [];
                [$a, $b] = [$from, $to];

                while (! isset($used[$a][$b])) {
                    $used[$a][$b] = true;
                    $walk[] = $a;
                    // У вершины b следующее после a по часовой стрелке —
                    // предыдущее против: грань остаётся слева.
                    $around = $rotation[$b];
                    $next = $around[($position[$b][$a] - 1 + count($around)) % count($around)];
                    [$a, $b] = [$b, $next];
                }

                $area = $this->geometry->doubleArea(array_map(static fn (int $vertex): Point2D => $coordinates[$vertex], $walk));

                if ($area < $smallest) {
                    [$smallest, $outer] = [$area, count($faces)];
                }

                $faces[] = $walk;
            }
        }

        return new Embedding($rotation, $faces, $outer);
    }

    private static function angle(Point2D $from, Point2D $to): float
    {
        return atan2($to->y - $from->y, $to->x - $from->x);
    }
}
