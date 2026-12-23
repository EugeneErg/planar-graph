<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Harness\Room;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Места развилок жгута, когда вершины уже стоят.
 *
 * Развилки едут туда, где трассы короче, не задевая ничего по дороге,
 * и сливаются, если вместе дешевле. Мера — логарифм длины трасс,
 * измеренной в просветах, как у проводки без заданных мест
 * (`TutteWeightsRelaxation::relaxWires`), только просвет каждому нужен
 * свой: толстым больше. Масштаб рисунка подберётся сам, поэтому важно
 * только отношение длины к самому тесному месту.
 *
 * Двигаются лишь развилки из `Room::$free`. Что от них не зависит, считается
 * один раз, поэтому правка у края большой схемы стоит недорого.
 *
 * Тесная пара — узел или прямоугольник, концы трассы и нужный просвет
 * в квадрате; без трассы оба конца — один узел.
 *
 * @phpstan-import-type Box from GeometryService
 * @phpstan-type Trunk array{int, int, int}
 * @phpstan-type Pair array{int|null, int, int, Box|null, float}
 * @phpstan-type Rest array{float, float, float}
 */
final readonly class HubPlaceService
{
    /** Степень гладкого минимума просветов, как в `TutteWeightsRelaxation`. */
    private const float POWER = 8.0;

    /**
     * Какую долю от самого тесного места (в квадрате) ещё считать:
     * в восьмой степени остальное не видно.
     */
    private const float VISIBLE = 3e-3;

    private const int ROUNDS = 12;

    /** Круг, давший меньше, — последний. */
    private const float ENOUGH = 3e-3;

    /** Во сколько раз просвет может быть уже нужного рядом со сдвинутым. */
    private const float STRICT = 1.05;

    /** И в остальном рисунке. */
    private const float LOOSE = 4.0;

    public function __construct(
        private MinimizerService $minimizer,
        private GeometryService $geometry,
        private HarnessGeometryService $harness,
    ) {
    }

    /**
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $points
     *
     * @return array<int, Point2D>
     */
    public function move(array $routes, array $points, Room $room): array
    {
        [$boxes, $free, $force] = [$room->boxes, array_intersect_key($room->free, $points), $room->force];
        $nodes = array_keys($free);

        if ($nodes === []) {
            return $points;
        }

        $trunks = $this->getTrunks($routes);
        $needs = $this->getNeeds($trunks, $points, $room);
        $rest = $this->getRest($trunks, $points, $room, $needs);
        [$moving, $still] = $this->divide($trunks, $free);
        $size = max($this->getSize($points), 1e-300);

        $value = INF;

        for ($round = 0; $round < self::ROUNDS; $round++) {
            $start = $points;
            $pairs = $this->getPairs($trunks, $points, $room, $needs, $rest);
            $before = $value;
            [$value] = $this->getCost($points, $moving, $pairs, $rest, $force, false);

            if ($before - $value < self::ENOUGH) {
                break;
            }

            // Просторные места не считаются, поэтому за круг не уехать туда,
            // где они стали бы тесными. Запрещённое — ещё и то, до чего
            // не доехать, ничего не задев: считается от начала круга.
            $reach = $this->getReach($pairs, $points, $rest);
            $meetings = $this->getMeetings($start, $moving, $still, $boxes, $reach);
            $moved = $this->minimizer->minimize(
                function (array $values) use ($start, $nodes, $moving, $meetings, $boxes, $pairs, $rest, $force, $size, $reach): array {
                    $next = $start;

                    foreach ($nodes as $index => $node) {
                        $next[$node] = new Point2D($values[2 * $index] * $size, $values[2 * $index + 1] * $size);

                        if ($this->geometry->distance($start[$node], $next[$node]) > $reach) {
                            return [INF, null];
                        }
                    }

                    if (! $this->isClear($start, $next, $moving, $meetings, $boxes)) {
                        return [INF, null];
                    }

                    [$value, $pull] = $this->getCost($next, $moving, $pairs, $rest, $force, true);
                    $gradient = [];

                    foreach ($nodes as $node) {
                        $gradient[] = ($pull[$node][0] ?? 0.0) * $size;
                        $gradient[] = ($pull[$node][1] ?? 0.0) * $size;
                    }

                    return [$value, $gradient];
                },
                array_merge(...array_map(static fn (int $node): array => [$start[$node]->x / $size, $start[$node]->y / $size], $nodes)),
                1e-5,
                150,
            );

            foreach ($nodes as $index => $node) {
                $points[$node] = new Point2D($moved[2 * $index] * $size, $moved[2 * $index + 1] * $size);
            }
        }

        return $points;
    }

    /**
     * Слить соседние развилки, если вместе они дешевле: короткая трасса
     * между двумя кругами развилок требует больше места, чем один круг.
     *
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $points
     *
     * @return array{array<string, non-empty-list<int>>, array<int, Point2D>}
     */
    public function contract(array $routes, array $points, Room $room): array
    {
        [$boxes, $free] = [$room->boxes, $room->free];
        $trunks = $this->getTrunks($routes);
        $rest = $this->getRest($trunks, $points, $room, $this->getNeeds($trunks, $points, $room));

        // Отказ в силе, пока у самих развилок ничего не поменялось: слияние
        // вдали меняет их выгоду разве что в последних знаках. Когда больше
        // сливать нечего, отказы проверяются ещё раз.
        /** @var array<int, array<int, true>> $refused */
        $refused = [];

        do {
            $changed = $isSkipped = false;
            $trunks = $this->getTrunks($routes);
            [$moving] = $this->divide($trunks, $free);
            $all = $this->getPairs($trunks, $points, $room, $this->getNeeds($trunks, $points, $room), $rest);
            $lines = array_filter($moving, static fn (array $trunk): bool => isset($free[$trunk[0]], $free[$trunk[1]]));
            usort($lines, fn (array $x, array $y): int => $this->geometry->distance($points[$x[0]], $points[$x[1]])
                <=> $this->geometry->distance($points[$y[0]], $points[$y[1]]));

            foreach ($lines as [$a, $b]) {
                if (isset($refused[$a][$b])) {
                    $isSkipped = true;

                    continue;
                }

                $nextRoutes = $routes;
                $near = [$a => true, $b => true];

                foreach ($routes as $wire => $route) {
                    $place = array_search($a, $route, true);

                    if ($place === false) {
                        continue;
                    }

                    $nextRoutes[$wire] = $this->cutLoops(array_map(static fn (int $node): int => $node === $a ? $b : $node, $route));

                    // Провод вернулся в ту же развилку: петля между ними уйдёт.
                    if (count($nextRoutes[$wire]) < count($route) - 1) {
                        $near += array_intersect_key(array_fill_keys($route, true), $free);
                    }
                }

                // Меняется только то, что рядом с ними; остальное — одним итогом.
                $local = $room->withFree($near);
                $base = $this->addStill($rest, $moving, $points, $all, $near, $room->force);
                $value = $this->getValue($trunks, $points, $local, $base);
                $nextTrunks = $this->getTrunks($nextRoutes);
                $used = [];

                foreach ($nextTrunks as [$from, $to]) {
                    $used[$from] = $used[$to] = true;
                }

                foreach ([$points[$a], $this->geometry->averagePoint([$points[$a], $points[$b]]), $points[$b]] as $target) {
                    $nextPoints = [$b => $target] + $points;
                    unset($nextPoints[$a]);
                    // Петля могла унести с собой и другие развилки.
                    $nextPoints = array_diff_key($nextPoints, array_diff_key($free, $used));

                    if ($this->getValue($nextTrunks, $nextPoints, $local, $base) >= $value - 1e-6) {
                        continue;
                    }

                    // Почти в одну точку: ребро между ними ещё есть.
                    $almost = fn (Point2D $from): Point2D => new Point2D(
                        $target->x + ($from->x - $target->x) * 1e-3,
                        $target->y + ($from->y - $target->y) * 1e-3,
                    );
                    $shifted = [$a => $almost($points[$a]), $b => $almost($points[$b])] + $points;
                    [$shaken, $rested] = $this->divide($trunks, [$a => true, $b => true]);

                    $length = $this->geometry->distance($points[$a], $points[$b]);

                    if ($this->isClear($points, $shifted, $shaken, $this->getMeetings($points, $shaken, $rested, $boxes, $length), $boxes)) {
                        [$routes, $points, $changed] = [$nextRoutes, $nextPoints, true];

                        foreach ($trunks as [$from, $to]) {
                            if (isset($near[$from]) || isset($near[$to])) {
                                unset($refused[$from][$to]);
                            }
                        }

                        break 2;
                    }
                }

                $refused[$a][$b] = true;
            }

            if (! $changed && $isSkipped) {
                [$refused, $changed] = [[], true];
            }
        } while ($changed);

        return [$routes, $points];
    }

    /**
     * Трассы, которым тесно: до чужого узла или вершины ближе, чем нужно
     * при этом масштабе. Рядом с новым и сдвинутым — строго. Остальное уже
     * лежало так и раньше, и перекладывать стоит лишь то, что почти слиплось.
     *
     * @param list<Trunk> $trunks
     * @param array<int, Point2D> $points
     * @param array<int, Point2D> $fresh новые и сдвинутые вершины
     *
     * @return array<string, true> «a-b»
     */
    public function getCramped(array $trunks, array $points, Room $room, array $fresh): array
    {
        [$radii, $halves] = $this->getNeeds($trunks, $points, $room);
        $boxes = $room->boxes;
        $enough = static fn (int $vertex): float => isset($fresh[$vertex]) ? self::STRICT : self::LOOSE;
        $result = [];
        $bad = [];

        foreach (array_keys(array_diff_key($points, $room->places)) as $hub) {
            foreach ($points as $node => $point) {
                if ($node !== $hub && $this->geometry->distance($point, $points[$hub]) * $enough($node) < $radii[$hub] + $radii[$node]) {
                    $bad[$hub] = true;
                }
            }

            foreach ($boxes as $vertex => $box) {
                if ($this->geometry->getBoxGap($points[$hub], $points[$hub], $box)[0] * $enough($vertex) ** 2 < $radii[$hub] ** 2) {
                    $bad[$hub] = true;
                }
            }
        }

        foreach ($trunks as $number => [$a, $b]) {
            $isBad = isset($bad[$a]) || isset($bad[$b]);

            foreach ($isBad ? [] : $points as $node => $point) {
                $isBad = $isBad || ($node !== $a && $node !== $b
                    && $this->geometry->distanceToSegment($point, $points[$a], $points[$b]) * $enough($node) < $radii[$node] + $halves[$number]);
            }

            foreach ($isBad ? [] : $boxes as $vertex => $box) {
                $isBad = $isBad || ($vertex !== $a && $vertex !== $b
                    && ($this->isInside($points[$a], $points[$b], $box) || $this->geometry->getBoxGap($points[$a], $points[$b], $box)[0] * $enough($vertex) ** 2 < $halves[$number] ** 2));
            }

            if ($isBad) {
                $result[$a.'-'.$b] = true;
            }
        }

        return $result;
    }

    /**
     * @param array<string, non-empty-list<int>> $routes
     *
     * @return list<Trunk> концы и число проводов
     */
    public function getTrunks(array $routes): array
    {
        $result = [];

        foreach ($routes as $route) {
            for ($i = 1; $i < count($route); $i++) {
                [$a, $b] = [min($route[$i - 1], $route[$i]), max($route[$i - 1], $route[$i])];
                $result[$a.'-'.$b] = [$a, $b, ($result[$a.'-'.$b][2] ?? 0) + 1];
            }
        }

        return array_values($result);
    }

    /**
     * @param non-empty-list<int> $route
     *
     * @return non-empty-list<int>
     */
    public function cutLoops(array $route): array
    {
        $result = [$route[0]];

        foreach (array_slice($route, 1) as $node) {
            $place = array_search($node, $result, true);
            $result = [$result[0], ...array_slice($result, 1, $place === false ? null : $place)];

            if ($place === false) {
                $result[] = $node;
            }
        }

        return $result;
    }

    /**
     * Кто с кем может встретиться, если ни одна развилка не уедет дальше
     * `$reach`: остальных по дороге проверять незачем.
     *
     * @param array<int, Point2D> $points
     * @param list<Trunk> $moving
     * @param list<Trunk> $still
     * @param array<int, Box> $boxes
     *
     * @return list<array{list<array{int, int}>, list<Box>}> для каждой подвижной трассы — чужие трассы и прямоугольники
     */
    private function getMeetings(array $points, array $moving, array $still, array $boxes, float $reach): array
    {
        $areas = [];

        foreach ([[$moving, $reach], [$still, 0.0]] as [$trunks, $by]) {
            foreach ($trunks as [$a, $b]) {
                [$p, $q] = [$points[$a], $points[$b]];
                $areas[] = [$a, $b, min($p->x, $q->x) - $by, min($p->y, $q->y) - $by, max($p->x, $q->x) + $by, max($p->y, $q->y) + $by];
            }
        }

        $result = [];
        $count = count($areas);

        foreach ($moving as $number => [$a, $b]) {
            [, , $left, $top, $right, $bottom] = $areas[$number];
            $lines = $walls = [];

            for ($index = $number + 1; $index < $count; $index++) {
                [$c, $d, $x0, $y0, $x1, $y1] = $areas[$index];

                if ($left <= $x1 && $x0 <= $right && $top <= $y1 && $y0 <= $bottom && $a !== $c && $a !== $d && $b !== $c && $b !== $d) {
                    $lines[] = [$c, $d];
                }
            }

            foreach ($boxes as $vertex => $box) {
                if ($vertex !== $a && $vertex !== $b && $left <= $box[2] && $box[0] <= $right && $top <= $box[3] && $box[1] <= $bottom) {
                    $walls[] = $box;
                }
            }

            $result[] = [$lines, $walls];
        }

        return $result;
    }

    /**
     * Не заденут ли подвижные трассы по дороге другие трассы и чужие вершины.
     *
     * @param array<int, Point2D> $from
     * @param array<int, Point2D> $to
     * @param list<Trunk> $moving
     * @param list<array{list<array{int, int}>, list<Box>}> $meetings
     * @param array<int, Box> $boxes
     */
    private function isClear(array $from, array $to, array $moving, array $meetings, array $boxes): bool
    {
        foreach ($moving as $number => [$a, $b]) {
            // Развилке не место и под своей вершиной.
            foreach ([[$a, $b], [$b, $a]] as [$end, $other]) {
                $box = $boxes[$other] ?? null;

                if ($box !== null && $to[$end]->x > $box[0] && $to[$end]->x < $box[2] && $to[$end]->y > $box[1] && $to[$end]->y < $box[3]) {
                    return false;
                }
            }

            [$p, $q, $r, $s] = [$from[$a], $to[$a], $from[$b], $to[$b]];
            [$left, $top, $right, $bottom] = [min($p->x, $q->x, $r->x, $s->x), min($p->y, $q->y, $r->y, $s->y), max($p->x, $q->x, $r->x, $s->x), max($p->y, $q->y, $r->y, $s->y)];

            foreach ($meetings[$number][0] as [$c, $d]) {
                [$t, $u, $v, $w] = [$from[$c], $to[$c], $from[$d], $to[$d]];

                if ($left <= max($t->x, $u->x, $v->x, $w->x) && min($t->x, $u->x, $v->x, $w->x) <= $right
                    && $top <= max($t->y, $u->y, $v->y, $w->y) && min($t->y, $u->y, $v->y, $w->y) <= $bottom
                    && $this->geometry->segmentsIntersectDuringMotion($p, $q, $r, $s, $t, $u, $v, $w)) {
                    return false;
                }
            }

            foreach ($meetings[$number][1] as [$x0, $y0, $x1, $y1]) {
                if ($left > $x1 || $x0 > $right || $top > $y1 || $y0 > $bottom) {
                    continue;
                }

                foreach ([$q, $s] as $end) {
                    if ($end->x > $x0 && $end->x < $x1 && $end->y > $y0 && $end->y < $y1) {
                        return false;
                    }
                }

                // Пройти сквозь прямоугольник, не задев его диагоналей, нельзя.
                foreach ([[new Point2D($x0, $y0), new Point2D($x1, $y1)], [new Point2D($x0, $y1), new Point2D($x1, $y0)]] as [$t, $u]) {
                    if ($this->geometry->segmentsIntersectDuringMotion($p, $q, $r, $s, $t, $t, $u, $u)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * @param list<Trunk> $trunks
     * @param array<int, Point2D> $points
     * @param Rest $rest
     */
    private function getValue(array $trunks, array $points, Room $room, array $rest): float
    {
        $needs = $this->getNeeds($trunks, $points, $room);
        [$moving] = $this->divide($trunks, $room->free);

        return $this->getCost($points, $moving, $this->getPairs($trunks, $points, $room, $needs, $rest), $rest, $room->force, false)[0];
    }

    /**
     * @param list<Trunk> $trunks
     * @param array<int, true> $free
     *
     * @return array{list<Trunk>, list<Trunk>} подвижные и неподвижные
     */
    private function divide(array $trunks, array $free): array
    {
        $result = [[], []];

        foreach ($trunks as $trunk) {
            $result[isset($free[$trunk[0]]) || isset($free[$trunk[1]]) ? 0 : 1][] = $trunk;
        }

        return $result;
    }

    /**
     * Мера и её градиент.
     *
     * @param array<int, Point2D> $points
     * @param list<Trunk> $moving
     * @param list<Pair> $pairs
     * @param Rest $rest
     *
     * @return array{float, array<int, array{float, float}>}
     */
    private function getCost(array $points, array $moving, array $pairs, array $rest, float $force, bool $isPulling): array
    {
        [$length, $most, $still] = $rest;
        $pull = [];

        foreach ($moving as [$a, $b, $width]) {
            $length += ($force + (1 - $force) * $width) * hypot($points[$a]->x - $points[$b]->x, $points[$a]->y - $points[$b]->y);
        }

        $length = max($length, 1e-300);
        $floor = $most;
        // Тесные места: [узел, конец, конец, место на трассе, dx, dy, квадрат, теснота].
        // У прямоугольника узла нет: он стоит.
        $tight = [];

        foreach ($pairs as [$node, $a, $b, $box, $need]) {
            if ($box !== null) {
                [$square, $place, $dx, $dy] = $this->geometry->getBoxGap($points[$a], $points[$b], $box);
            } else {
                [$p, $q, $r] = [$points[$a], $points[$b], $points[$node ?? $a]];
                [$ex, $ey] = [$q->x - $p->x, $q->y - $p->y];
                [$dx, $dy] = [$r->x - $p->x, $r->y - $p->y];
                $place = ($dx * $ex + $dy * $ey) / ($ex * $ex + $ey * $ey + 1e-300);
                $place = $place < 0.0 ? 0.0 : ($place > 1.0 ? 1.0 : $place);
                [$dx, $dy] = [$dx - $place * $ex, $dy - $place * $ey];
                $square = $dx * $dx + $dy * $dy;
            }

            $square += 1e-300;
            $ratio = $need / $square;
            $most = $ratio > $most ? $ratio : $most;
            $tight[] = [$node, $a, $b, $place, $dx, $dy, $square, $ratio];
        }

        $half = self::POWER / 2;
        $sum = $most > 0.0 ? $still * ($floor / $most) ** $half : 0.0;

        foreach ($tight as $place) {
            $sum += ($place[7] / $most) ** $half;
        }

        $value = log($length) + ($most > 0.0 ? log($most) / 2 + log($sum) / self::POWER : 0.0);

        if (! $isPulling) {
            return [$value, []];
        }

        foreach ($moving as [$a, $b, $width]) {
            [$dx, $dy] = [$points[$a]->x - $points[$b]->x, $points[$a]->y - $points[$b]->y];
            $weight = ($force + (1 - $force) * $width) / ($length * max(hypot($dx, $dy), 1e-300));
            $pull[$a] = [($pull[$a][0] ?? 0.0) + $weight * $dx, ($pull[$a][1] ?? 0.0) + $weight * $dy];
            $pull[$b] = [($pull[$b][0] ?? 0.0) - $weight * $dx, ($pull[$b][1] ?? 0.0) - $weight * $dy];
        }

        foreach ($tight as [$node, $a, $b, $place, $dx, $dy, $square, $ratio]) {
            $weight = -($ratio / $most) ** $half / ($sum * $square);
            [$gx, $gy] = [$weight * $dx, $weight * $dy];

            if ($node !== null) {
                $pull[$node] = [($pull[$node][0] ?? 0.0) + $gx, ($pull[$node][1] ?? 0.0) + $gy];
            }

            $pull[$a] = [($pull[$a][0] ?? 0.0) - (1 - $place) * $gx, ($pull[$a][1] ?? 0.0) - (1 - $place) * $gy];
            $pull[$b] = [($pull[$b][0] ?? 0.0) - $place * $gx, ($pull[$b][1] ?? 0.0) - $place * $gy];
        }

        return [$value, $pull];
    }

    /**
     * Проходит ли отрезок через прямоугольник.
     *
     * @param Box $box
     */
    private function isInside(Point2D $a, Point2D $b, array $box): bool
    {
        [$left, $top, $right, $bottom] = $box;

        return ($a->x >= $left && $a->x <= $right && $a->y >= $top && $a->y <= $bottom)
            || $this->geometry->segmentsIntersect($a, $b, new Point2D($left, $top), new Point2D($right, $bottom))
            || $this->geometry->segmentsIntersect($a, $b, new Point2D($left, $bottom), new Point2D($right, $top));
    }

    /**
     * Сколько места нужно узлам и трассам.
     *
     * @param list<Trunk> $trunks
     * @param array<int, Point2D> $points
     *
     * @return array{array<int, float>, list<float>}
     */
    private function getNeeds(array $trunks, array $points, Room $room): array
    {
        $widest = array_fill_keys(array_keys($points), 1);

        foreach ($trunks as [$a, $b, $width]) {
            $widest[$a] = max($widest[$a], $width);
            $widest[$b] = max($widest[$b], $width);
        }

        $radii = [];

        foreach ($widest as $node => $width) {
            $radii[$node] = $this->harness->getNodeRadius($width, ! isset($room->places[$node]));
        }

        return [$radii, array_map(fn (array $trunk): float => $this->harness->getTrunkHalf($trunk[2]), $trunks)];
    }

    /**
     * Тесные пары, в которых хоть кто-то подвижен.
     *
     * @param list<Trunk> $trunks
     * @param array<int, Point2D> $points
     * @param array{array<int, float>, list<float>} $needs
     * @param Rest $rest
     *
     * @return list<Pair>
     */
    private function getPairs(array $trunks, array $points, Room $room, array $needs, array $rest): array
    {
        [$radii, $halves] = $needs;
        $free = array_intersect_key($room->free, $points);
        $most = $rest[1];
        $pairs = [];
        $ratios = [];

        foreach ($free as $a => $_) {
            $p = $points[$a];

            foreach ($points as $b => $q) {
                if ($a !== $b && (! isset($free[$b]) || $a < $b)) {
                    $need = ($radii[$a] + $radii[$b]) ** 2;
                    $ratio = $need / (($p->x - $q->x) ** 2 + ($p->y - $q->y) ** 2 + 1e-300);

                    if ($ratio > self::VISIBLE * $most) {
                        $most = max($most, $ratio);
                        $pairs[] = [$a, $b, $b, null, $need];
                        $ratios[] = $ratio;
                    }
                }
            }

            foreach ($room->boxes as $box) {
                $need = $radii[$a] ** 2;
                $ratio = $need / ($this->geometry->getBoxGap($p, $p, $box)[0] + 1e-300);

                if ($ratio > self::VISIBLE * $most) {
                    $most = max($most, $ratio);
                    $pairs[] = [null, $a, $a, $box, $need];
                    $ratios[] = $ratio;
                }
            }
        }

        foreach ($trunks as $number => [$a, $b]) {
            $isMoving = isset($free[$a]) || isset($free[$b]);
            [$p, $q, $half] = [$points[$a], $points[$b], $halves[$number]];
            [$ex, $ey] = [$q->x - $p->x, $q->y - $p->y];
            $along = $ex * $ex + $ey * $ey + 1e-300;

            foreach ($isMoving ? $points : array_intersect_key($points, $free) as $node => $r) {
                if ($node !== $a && $node !== $b) {
                    [$dx, $dy] = [$r->x - $p->x, $r->y - $p->y];
                    $place = ($dx * $ex + $dy * $ey) / $along;
                    $place = $place < 0.0 ? 0.0 : ($place > 1.0 ? 1.0 : $place);
                    $need = ($radii[$node] + $half) ** 2;
                    $ratio = $need / (($dx - $place * $ex) ** 2 + ($dy - $place * $ey) ** 2 + 1e-300);

                    if ($ratio > self::VISIBLE * $most) {
                        $most = max($most, $ratio);
                        $pairs[] = [$node, $a, $b, null, $need];
                        $ratios[] = $ratio;
                    }
                }
            }

            foreach ($isMoving ? $room->boxes : [] as $vertex => $box) {
                if ($vertex !== $a && $vertex !== $b) {
                    $need = $half ** 2;
                    $ratio = $need / ($this->geometry->getBoxGap($p, $q, $box)[0] + 1e-300);

                    if ($ratio > self::VISIBLE * $most) {
                        $most = max($most, $ratio);
                        $pairs[] = [null, $a, $b, $box, $need];
                        $ratios[] = $ratio;
                    }
                }
            }
        }

        $result = [];

        foreach ($pairs as $index => $pair) {
            if ($ratios[$index] > self::VISIBLE * $most) {
                $result[] = $pair;
            }
        }

        return $result;
    }

    /**
     * Насколько развилке можно уехать, чтобы не попавшие в `$pairs` места
     * остались просторными: им навстречу друг другу — не больше половины
     * того, что между ними есть.
     *
     * @param list<Pair> $pairs
     * @param array<int, Point2D> $points
     * @param Rest $rest
     */
    private function getReach(array $pairs, array $points, array $rest): float
    {
        $most = $this->addStill($rest, [], $points, $pairs, [], 0.0)[1];

        return $most > 0.0 ? $this->harness->getTrunkHalf(1) / sqrt(self::VISIBLE * $most) / 4 : INF;
    }

    /**
     * Добавить к итогу неподвижного то, чего не касаются узлы `$near`.
     *
     * @param Rest $rest
     * @param list<Trunk> $moving
     * @param array<int, Point2D> $points
     * @param list<Pair> $pairs
     * @param array<int, true> $near
     *
     * @return Rest
     */
    private function addStill(array $rest, array $moving, array $points, array $pairs, array $near, float $force): array
    {
        [$length, $most, $sum] = $rest;
        $ratios = [];

        foreach ($moving as [$a, $b, $width]) {
            if (! isset($near[$a]) && ! isset($near[$b])) {
                $length += ($force + (1 - $force) * $width) * $this->geometry->distance($points[$a], $points[$b]);
            }
        }

        foreach ($pairs as [$node, $a, $b, $box, $need]) {
            if (isset($near[$a]) || isset($near[$b]) || ($node !== null && isset($near[$node]))) {
                continue;
            }

            $square = $box !== null
                ? $this->geometry->getBoxGap($points[$a], $points[$b], $box)[0]
                : $this->geometry->distanceToSegment($points[$node ?? $a], $points[$a], $points[$b]) ** 2;
            $ratios[] = $need / max($square, 1e-300);
        }

        $highest = max([$most, ...$ratios]);

        if ($highest <= 0.0) {
            return [$length, 0.0, 0.0];
        }

        $sum *= ($most / $highest) ** (self::POWER / 2);

        foreach ($ratios as $ratio) {
            $sum += ($ratio / $highest) ** (self::POWER / 2);
        }

        return [$length, $highest, $sum];
    }

    /**
     * Длина и теснота того, что не двигается.
     *
     * @param list<Trunk> $trunks
     * @param array<int, Point2D> $points
     * @param array{array<int, float>, list<float>} $needs
     *
     * @return Rest
     */
    private function getRest(array $trunks, array $points, Room $room, array $needs): array
    {
        [$radii, $halves] = $needs;
        [$boxes, $free, $force] = [$room->boxes, $room->free, $room->force];
        $still = array_diff_key($points, $free);
        $length = 0.0;
        $ratios = [];

        foreach ($still as $a => $first) {
            foreach ($still as $b => $second) {
                if ($a < $b) {
                    $ratios[] = ($radii[$a] + $radii[$b]) ** 2 / max($this->geometry->squaredDistance($first, $second), 1e-300);
                }
            }

            foreach (isset($room->places[$a]) ? [] : $boxes as $box) {
                $ratios[] = $radii[$a] ** 2 / max($this->geometry->getBoxGap($first, $first, $box)[0], 1e-300);
            }
        }

        foreach ($trunks as $number => [$a, $b, $width]) {
            if (isset($free[$a]) || isset($free[$b])) {
                continue;
            }

            $length += ($force + (1 - $force) * $width) * $this->geometry->distance($points[$a], $points[$b]);

            foreach ($still as $node => $point) {
                if ($node !== $a && $node !== $b) {
                    $ratios[] = ($radii[$node] + $halves[$number]) ** 2 / max($this->geometry->distanceToSegment($point, $points[$a], $points[$b]) ** 2, 1e-300);
                }
            }

            foreach ($boxes as $vertex => $box) {
                if ($vertex !== $a && $vertex !== $b) {
                    $ratios[] = $halves[$number] ** 2 / max($this->geometry->getBoxGap($points[$a], $points[$b], $box)[0], 1e-300);
                }
            }
        }

        $most = max([0.0, ...$ratios]);
        $sum = 0.0;

        foreach ($most > 0.0 ? $ratios : [] as $ratio) {
            $sum += ($ratio / $most) ** (self::POWER / 2);
        }

        return [$length, $most, $sum];
    }

    /**
     * @param array<int, Point2D> $points
     */
    private function getSize(array $points): float
    {
        $xs = array_map(static fn (Point2D $point): float => $point->x, array_values($points)) ?: [0.0];
        $ys = array_map(static fn (Point2D $point): float => $point->y, array_values($points)) ?: [0.0];

        return max(max($xs) - min($xs), max($ys) - min($ys));
    }
}
