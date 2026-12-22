<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Point2D;
use LogicException;

/**
 * Триангуляция Делоне: точки соединяются с ближайшими соседями, треугольники
 * не бывают узкими без нужды.
 *
 * Точки добавляются по одной, треугольник под точкой делится, а потом общая
 * сторона двух треугольников переворачивается, пока описанный круг одного
 * задевает вершину другого (Лоусон). Любой промежуточный вид — уже
 * триангуляция, поэтому точки на одной прямой и на одном круге не мешают.
 */
final readonly class TriangulationService
{
    private const float EPSILON = 1e-9;

    /**
     * @param array<int, Point2D> $points
     * @param array{int, int, int, int} $corners четыре точки против часовой стрелки, внутри которых лежат все остальные
     *
     * @return list<array{int, int, int}> треугольники против часовой стрелки
     */
    public function triangulate(array $points, array $corners): array
    {
        [$a, $b, $c, $d] = $corners;
        /** @var array<int, array<int, int>> $third сторона => третья вершина треугольника слева от неё */
        $third = [];
        $this->add($third, $a, $b, $c);
        $this->add($third, $a, $c, $d);

        foreach (array_keys(array_diff_key($points, array_flip($corners))) as $point) {
            $this->insert($third, $points, $point);
        }

        $result = [];

        foreach ($third as $a => $others) {
            foreach ($others as $b => $c) {
                if ($a < $b && $a < $c) {
                    $result[] = [$a, $b, $c];
                }
            }
        }

        return $result;
    }

    /**
     * @param array<int, array<int, int>> $third
     * @param array<int, Point2D> $points
     */
    private function insert(array &$third, array $points, int $point): void
    {
        $best = null;
        $depth = -INF;

        // Треугольник, внутри которого точка лежит глубже всего: на общей
        // стороне подойдёт любой из двух.
        foreach ($third as $a => $others) {
            foreach ($others as $b => $c) {
                if ($a < $b && $a < $c) {
                    $inside = min(
                        $this->height($points[$a], $points[$b], $points[$point]),
                        $this->height($points[$b], $points[$c], $points[$point]),
                        $this->height($points[$c], $points[$a], $points[$point]),
                    );

                    if ($inside > $depth) {
                        [$best, $depth] = [[$a, $b, $c], $inside];
                    }
                }
            }
        }

        if ($best === null) {
            throw new LogicException('Точка вне триангуляции.');
        }

        $size = $this->distance($points[$best[0]], $points[$best[1]]);
        $walk = $best;

        // На стороне: делятся оба треугольника, у которых она общая.
        foreach ([0, 1, 2] as $index) {
            [$a, $b, $c] = [$best[$index], $best[($index + 1) % 3], $best[($index + 2) % 3]];

            if ($depth < self::EPSILON * $size && $this->height($points[$a], $points[$b], $points[$point]) <= $depth && isset($third[$b][$a])) {
                $walk = [$a, $third[$b][$a], $b, $c];
                unset($third[$a][$b], $third[$b][$a]);

                break;
            }
        }

        $count = count($walk);

        foreach ($walk as $index => $a) {
            $this->add($third, $a, $walk[($index + 1) % $count], $point);
        }

        foreach ($walk as $index => $a) {
            $this->flip($third, $points, $a, $walk[($index + 1) % $count], $point);
        }
    }

    /**
     * Перевернуть сторону a–b, если вершина за ней попала в круг
     * треугольника с новой точкой, и проверить открывшиеся стороны.
     *
     * @param array<int, array<int, int>> $third
     * @param array<int, Point2D> $points
     */
    private function flip(array &$third, array $points, int $a, int $b, int $point): void
    {
        $far = $third[$b][$a] ?? null;

        if ($far === null || ! $this->isInCircle($points[$a], $points[$b], $points[$point], $points[$far])) {
            return;
        }

        unset($third[$a][$b], $third[$b][$a]);
        $this->add($third, $a, $far, $point);
        $this->add($third, $far, $b, $point);
        $this->flip($third, $points, $a, $far, $point);
        $this->flip($third, $points, $far, $b, $point);
    }

    /**
     * @param array<int, array<int, int>> $third
     */
    private function add(array &$third, int $a, int $b, int $c): void
    {
        $third[$a][$b] = $c;
        $third[$b][$c] = $a;
        $third[$c][$a] = $b;
    }

    /**
     * Насколько точка слева от прямой.
     */
    private function height(Point2D $a, Point2D $b, Point2D $point): float
    {
        return $this->turn($a, $b, $point) / max($this->distance($a, $b), 1e-300);
    }

    private function turn(Point2D $a, Point2D $b, Point2D $c): float
    {
        return ($b->x - $a->x) * ($c->y - $a->y) - ($b->y - $a->y) * ($c->x - $a->x);
    }

    /**
     * Лежит ли точка строго внутри описанного круга; заодно четырёхугольник
     * обязан быть выпуклым, иначе переворачивать нечего.
     */
    private function isInCircle(Point2D $a, Point2D $b, Point2D $c, Point2D $point): bool
    {
        if ($this->turn($a, $point, $c) <= 0 || $this->turn($point, $b, $c) <= 0) {
            return false;
        }

        // Сумма углов напротив общей стороны больше развёрнутого.
        $first = $this->angle($c, $a, $b);
        $second = $this->angle($point, $b, $a);

        return $first + $second > M_PI + self::EPSILON;
    }

    private function angle(Point2D $at, Point2D $a, Point2D $b): float
    {
        return abs(atan2(
            ($a->x - $at->x) * ($b->y - $at->y) - ($a->y - $at->y) * ($b->x - $at->x),
            ($a->x - $at->x) * ($b->x - $at->x) + ($a->y - $at->y) * ($b->y - $at->y),
        ));
    }

    private function distance(Point2D $a, Point2D $b): float
    {
        return hypot($a->x - $b->x, $a->y - $b->y);
    }
}
