<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects\Orthogonal;

use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Рисунок по слоям, как плата: вершины — площадки, общие для всех слоёв,
 * рёбра — дорожки по целой сетке. Внутри слоя дорожки не касаются друг
 * друга и чужих площадок; дорожки разных слоёв лежат друг над другом
 * и не мешают.
 */
final readonly class LayeredDrawing
{
    /**
     * @param array<int, Point2D> $vertexes середина площадки
     * @param array<int, array{Point2D, Point2D}> $pads площадка: нижний левый и верхний правый углы
     * @param list<array<string, list<Point2D>>> $layers по слою: ребро «a-b» (a < b) => точки дорожки
     */
    public function __construct(
        public array $vertexes,
        public array $pads,
        public array $layers,
    ) {
    }

    /** Общая длина дорожек всех слоёв. */
    public function length(): float
    {
        $result = 0.0;

        foreach ($this->layers as $layer) {
            foreach ($layer as $polyline) {
                for ($i = 1; $i < count($polyline); $i++) {
                    $result += abs($polyline[$i]->x - $polyline[$i - 1]->x) + abs($polyline[$i]->y - $polyline[$i - 1]->y);
                }
            }
        }

        return $result;
    }

    /**
     * @return array{Point2D, Point2D} нижний левый и верхний правый углы всего рисунка
     */
    public function bounds(): array
    {
        $points = [
            ...array_values($this->vertexes),
            ...array_merge([], ...array_values($this->pads)),
        ];

        foreach ($this->layers as $layer) {
            foreach ($layer as $trace) {
                array_push($points, ...$trace);
            }
        }

        $xs = array_map(static fn (Point2D $point): float => $point->x, $points);
        $ys = array_map(static fn (Point2D $point): float => $point->y, $points);

        return $points === []
            ? [new Point2D(), new Point2D()]
            : [new Point2D(min([INF, ...$xs]), min([INF, ...$ys])), new Point2D(max([-INF, ...$xs]), max([-INF, ...$ys]))];
    }
}
