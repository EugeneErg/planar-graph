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
 *
 * Отрезки, которые обязаны стать сторонами, возвращаются тем же переворотом:
 * всё, что их пересекает, переворачивается, пока отрезок не станет стороной.
 */
final readonly class TriangulationService
{
    private const float EPSILON = 1e-9;

    /**
     * @param array<int, Point2D> $points
     * @param array{int, int, int, int} $corners четыре точки против часовой стрелки, внутри которых лежат все остальные
     * @param list<array{int, int}> $segments обязательные стороны; друг друга и чужих точек не касаются
     *
     * @return list<array{int, int, int}> треугольники против часовой стрелки
     */
    public function triangulate(array $points, array $corners, array $segments = []): array
    {
        [$a, $b, $c, $d] = $corners;
        /** @var array<int, array<int, int>> $third сторона => третья вершина треугольника слева от неё */
        $third = [];
        $this->add($third, $a, $b, $c);
        $this->add($third, $a, $c, $d);

        $near = [$a, $b];

        foreach (array_keys(array_diff_key($points, array_flip($corners))) as $point) {
            $near = $this->insert($third, $points, $point, $near);
        }

        foreach ($segments as [$from, $to]) {
            $this->restore($third, $points, $from, $to);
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
     * @param array{int, int} $near сторона какого-нибудь треугольника неподалёку
     *
     * @return array{int, int} сторона рядом с новой точкой
     */
    private function insert(array &$third, array $points, int $point, array $near): array
    {
        [$best, $depth] = $this->find($third, $points, $point, $near);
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

        return [$point, $walk[0]];
    }

    /**
     * Треугольник, в котором лежит точка: от соседнего к соседнему через
     * сторону, за которой она лежит дальше всего.
     *
     * @param array<int, array<int, int>> $third
     * @param array<int, Point2D> $points
     * @param array{int, int} $near
     *
     * @return array{array{int, int, int}, float} треугольник и глубина точки в нём
     */
    private function find(array $third, array $points, int $point, array $near): array
    {
        [$a, $b] = $near;

        // У Делоне такая прогулка не ходит по кругу, счётчик — от ошибок
        // округления: где бы она ни кончилась, точка у самой стороны.
        for ($left = 3 * count($points) + 9; ; $left--) {
            $c = $third[$a][$b];
            $sides = [[$a, $b], [$b, $c], [$c, $a]];
            $depth = INF;
            $worst = $sides[0];

            foreach ($sides as [$from, $to]) {
                $height = $this->height($points[$from], $points[$to], $points[$point]);

                if ($height < $depth) {
                    [$depth, $worst] = [$height, [$from, $to]];
                }
            }

            if ($depth >= 0 || $left <= 0 || ! isset($third[$worst[1]][$worst[0]])) {
                return [[$a, $b, $c], $depth];
            }

            [$b, $a] = $worst;
        }
    }

    /**
     * Сделать отрезок стороной (Слоун).
     *
     * @param array<int, array<int, int>> $third
     * @param array<int, Point2D> $points
     */
    private function restore(array &$third, array $points, int $from, int $to): void
    {
        $crossing = $this->getCrossing($third, $points, $from, $to);

        for ($left = 20 * count($crossing) ** 2; $crossing !== [] && $left > 0; $left--) {
            [$a, $b] = array_shift($crossing);
            [$c, $d] = [$third[$a][$b], $third[$b][$a]];

            // Невыпуклый четырёхугольник перевернуть нельзя: подождёт соседних.
            if ($this->turn($points[$c], $points[$a], $points[$d]) <= 0 || $this->turn($points[$d], $points[$b], $points[$c]) <= 0) {
                $crossing[] = [$a, $b];

                continue;
            }

            unset($third[$a][$b], $third[$b][$a]);
            $this->add($third, $a, $d, $c);
            $this->add($third, $d, $b, $c);

            if ($this->isCrossing($points[$from], $points[$to], $points[$c], $points[$d])
                && ! in_array($c, [$from, $to], true) && ! in_array($d, [$from, $to], true)) {
                $crossing[] = [$c, $d];
            }
        }
    }

    /**
     * Стороны, которые пересекает отрезок, по порядку от его начала.
     *
     * @param array<int, array<int, int>> $third
     * @param array<int, Point2D> $points
     *
     * @return list<array{int, int}>
     */
    private function getCrossing(array $third, array $points, int $from, int $to): array
    {
        if (isset($third[$from][$to]) || isset($third[$to][$from])) {
            return [];
        }

        foreach ($third[$from] as $a => $b) {
            if (! $this->isCrossing($points[$from], $points[$to], $points[$a], $points[$b])) {
                continue;
            }

            $result = [[$a, $b]];

            while (isset($third[$b][$a]) && $third[$b][$a] !== $to) {
                $next = $third[$b][$a];
                [$a, $b] = $this->isCrossing($points[$from], $points[$to], $points[$a], $points[$next]) ? [$a, $next] : [$next, $b];
                $result[] = [$a, $b];
            }

            return $result;
        }

        return [];
    }

    private function isCrossing(Point2D $a, Point2D $b, Point2D $c, Point2D $d): bool
    {
        return $this->turn($a, $b, $c) * $this->turn($a, $b, $d) < 0 && $this->turn($c, $d, $a) * $this->turn($c, $d, $b) < 0;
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
