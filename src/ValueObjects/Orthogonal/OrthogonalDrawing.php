<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects\Orthogonal;

use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Ортогональный рисунок: вершины в целых точках сетки, рёбра — ломаные
 * из горизонтальных и вертикальных отрезков.
 *
 * Вершина, у которой рёбер больше четырёх, — прямоугольник: у точки на
 * сетке четыре стороны, а у прямоугольника места хватает всем. Её место
 * в `vertexes` — середина прямоугольника, рёбра начинаются на его краю.
 */
final readonly class OrthogonalDrawing
{
    /**
     * @param array<int, Point2D> $vertexes целые координаты
     * @param array<string, list<Point2D>> $edges ребро «a-b» (a < b) => точки от a к b, с изломами
     * @param array<int, array{Point2D, Point2D}> $boxes вершина-прямоугольник => нижний левый и верхний правый углы
     */
    public function __construct(
        public array $vertexes,
        public array $edges,
        public int $bends,
        public array $boxes = [],
    ) {
    }

    public function width(): int
    {
        $xs = array_map(static fn (Point2D $point): float => $point->x, $this->points());

        return $xs === [] ? 0 : (int) (max($xs) - min($xs));
    }

    public function height(): int
    {
        $ys = array_map(static fn (Point2D $point): float => $point->y, $this->points());

        return $ys === [] ? 0 : (int) (max($ys) - min($ys));
    }

    /**
     * @return list<Point2D>
     */
    private function points(): array
    {
        return [
            ...array_values($this->vertexes),
            ...array_merge([], ...array_values($this->edges)),
            ...array_merge([], ...array_values($this->boxes)),
        ];
    }
}
