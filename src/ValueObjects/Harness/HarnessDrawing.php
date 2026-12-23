<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects\Harness;

use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Рисунок жгутом: провода идут общими трассами вплотную друг к другу и
 * расходятся в развилках. Каждый провод — своя линия, его можно проследить
 * от конца до конца. Оси — как в SVG, y вниз.
 */
final readonly class HarnessDrawing
{
    /**
     * @param array<int, Point2D> $vertexes
     * @param array<string, list<WirePiece>> $wires ребро «a-b» (a < b) => куски от вершины a к вершине b
     * @param list<array{Point2D, Point2D}> $ties стяжки поперёк трасс
     * @param list<list<string>> $bundles трассы: рёбра в том порядке, как лежат рядом
     * @param float $trench общая длина трасс: сколько прокладывать
     * @param float $wire общая длина проводов: сколько резать
     * @param array<string, list<array{Point2D, Point2D}>> $bridges ребро => отрезки, где его провод лежит поверх чужого
     * @param array<int, Point2D> $hubs развилки и изгибы; номера, которых нет у вершин
     * @param array<string, non-empty-list<int>> $routes ребро «a-b» => вершины и развилки от a к b. Вместе с `$hubs`
     *     этого хватает, чтобы рисунок потом правился (`HarnessLayoutService::patch`)
     */
    public function __construct(
        public array $vertexes,
        public array $wires,
        public array $ties,
        public array $bundles,
        public float $trench,
        public float $wire,
        public array $bridges = [],
        public array $hubs = [],
        public array $routes = [],
    ) {
    }

    /**
     * @return array{Point2D, Point2D} верхний левый и нижний правый углы
     */
    public function bounds(): array
    {
        $points = array_values($this->vertexes);

        foreach ($this->wires as $pieces) {
            foreach ($pieces as $piece) {
                $points[] = $piece->to;
            }
        }

        $xs = array_map(static fn (Point2D $point): float => $point->x, $points) ?: [0.0];
        $ys = array_map(static fn (Point2D $point): float => $point->y, $points) ?: [0.0];

        return [new Point2D(min($xs), min($ys)), new Point2D(max($xs), max($ys))];
    }
}
