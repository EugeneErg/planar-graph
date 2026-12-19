<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects;

/**
 * Кадр выворачивания: когда он, где вершины и как идут рёбра.
 *
 * Рёбра в нём не отрезки, а ломаные: на сфере прямое ребро изгибается.
 * Ребро, через которое проходит полюс, разбито на две половины: в момент
 * прохода каждая уходит на край круга, а край — это и есть полюс. В
 * остальные кадры половины сходятся в одной точке и выглядят одним ребром.
 * Число половин и точек у ребра одинаково во всех кадрах — так один кадр
 * плавно перетекает в другой.
 */
final readonly class InsideOutFrame
{
    /**
     * @param float $moment доля всего выворачивания, от 0 до 1
     * @param array<int, Point2D> $vertexes
     * @param array<string, list<list<Point2D>>> $edges ребро «a-b» (a < b) => половины, точки от a к b
     * @param array<string, true> $faded рёбра, которые в этом кадре полупрозрачны: через них или
     *                                    рядом с ними проходит полюс, и их точки обегают край круга
     */
    public function __construct(
        public float $moment,
        public array $vertexes,
        public array $edges,
        public array $faded = [],
    ) {
    }

    public static function edgeKey(int $a, int $b): string
    {
        return min($a, $b).'-'.max($a, $b);
    }
}
