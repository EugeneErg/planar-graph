<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\WireNet;
use EugeneErg\Graphs\ValueObjects\Harness\Harness;
use EugeneErg\Graphs\ValueObjects\Harness\HarnessDrawing;
use EugeneErg\Graphs\ValueObjects\Harness\Room;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Каркас жгута между вершинами, которые уже стоят.
 *
 * Провода прокладываются по сети возможных трасс (`HarnessNetworkService`,
 * `WireNet`), лишние трассы убираются, а развилки потом сдвигаются туда,
 * где трассы короче (`HubPlaceService`). Вершины не двигаются.
 *
 * Правка идёт тем же путём, только сеть уже не пуста: прежние трассы, до
 * которых правке нет дела, лежат где лежали, а перекладываются провода,
 * чью дорогу она задела, — и лишь от последней целой развилки до следующей.
 *
 * Провода пересекаются, но только в развилках.
 *
 * @phpstan-import-type Box from GeometryService
 */
final readonly class HarnessPlaceService
{
    private const int ROUNDS = 6;

    public function __construct(
        private HarnessNetworkService $network,
        private HubPlaceService $hubs,
        private GeometryService $geometry,
    ) {
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D> $places
     * @param array<int, Box> $boxes прямоугольники вершин: лево, верх, право, низ
     * @param HarnessDrawing|null $before прежний рисунок в тех же единицах
     *
     * @return array{Harness, array<int, Point2D>, array<int, Box>} каркас, места его узлов и прямоугольники,
     *     которые провода обошли: налезавшие друг на друга сжаты
     */
    public function create(array $connections, array $places, float $force, array $boxes = [], ?HarnessDrawing $before = null): array
    {
        $boxes = $this->separate($boxes);
        $wires = $this->getWires($connections, $places);
        [$old, $hubs] = $before === null ? [[], []] : $this->getOld($before, $wires, $places);
        [$whole, $broken] = $this->getSurvivors($old, $hubs, new Room($places, $boxes, [], $force), array_filter($places, fn (Point2D $place, int $vertex): bool => ! isset($before?->vertexes[$vertex]) || $this->isMoved($before->vertexes[$vertex], $place), ARRAY_FILTER_USE_BOTH));
        $parts = $whole;

        foreach ($broken as $wire => [$head, $tail]) {
            [$parts[$wire.'<'], $parts[$wire.'>']] = [$head, $tail];
        }

        $trunks = array_map(static fn (array $trunk): array => [$trunk[0], $trunk[1]], $this->hubs->getTrunks($parts));
        $kept = array_intersect_key($hubs, array_flip(array_merge(...array_values($parts))));
        [$links, $points, $ways] = $this->network->create($places, $boxes, $kept, $trunks);
        $net = new WireNet($links, array_fill_keys(array_keys($places), true), $force);
        $changed = array_diff_key($wires, $whole);
        $others = array_fill_keys(array_keys($changed), true);
        $isWhole = $kept === [] && $whole === [];

        foreach ($whole as $wire => $route) {
            $net->put($wire, $this->follow($route, $ways));
        }

        foreach ($broken as $wire => [$head, $tail]) {
            $net->put($wire.'<', $this->follow($head, $ways));
            $net->put($wire.'>', $this->follow($tail, $ways));
        }

        foreach ($changed as $wire => [$a, $b]) {
            if (! isset($broken[$wire])) {
                $net->lay($wire, $a, $b);

                continue;
            }

            [$head, $tail] = $broken[$wire];
            $net->lay($wire, $head[count($head) - 1], $tail[0]);
            /** @var array<string, non-empty-list<int>> $routes */
            $routes = $net->routes();
            array_map($net->take(...), [$wire, $wire.'<', $wire.'>']);
            $net->put($wire, $this->hubs->cutLoops([...$routes[$wire.'<'], ...array_slice($routes[$wire], 1), ...array_slice($routes[$wire.'>'], 1)]));
        }

        $net->reroute($isWhole ? null : $others);
        /** @var array<string, non-empty-list<int>> $routes */
        $routes = $net->routes();
        $net->thin($isWhole ? null : array_diff_key(
            array_fill_keys(array_merge(...array_values(array_intersect_key($routes, $changed))), true),
            $places,
            $kept,
            array_flip(array_merge(...array_values($ways))),
        ));
        /** @var array<string, non-empty-list<int>> $routes */
        $routes = $net->routes();

        return [...$this->settle($routes, $points, $kept, $old, new Room($places, $boxes, [], $force)), $boxes];
    }

    /**
     * Развести развилки по местам.
     *
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $points
     * @param array<int, Point2D> $kept развилки прежнего каркаса
     * @param array<string, non-empty-list<int>> $old
     *
     * @return array{Harness, array<int, Point2D>}
     */
    private function settle(array $routes, array $points, array $kept, array $old, Room $room): array
    {
        [$routes, $points] = $this->straighten($routes, $points, $room->withFree(array_fill_keys(array_keys(array_diff_key($points, $room->places)), true)));
        // Прежняя развилка трогается с места, только если к ней пришло
        // новое или от неё ушло прежнее.
        [$around, $was] = [$this->getAround($routes), $this->getAround($old)];
        $still = array_filter($kept, static fn (int $hub): bool => isset($around[$hub], $was[$hub])
            && array_diff_key($around[$hub], $was[$hub]) === [] && array_diff_key($was[$hub], $around[$hub]) === [], ARRAY_FILTER_USE_KEY);

        $active = null;

        for ($round = 0; $round < self::ROUNDS; $round++) {
            [$before, $around] = [$routes, $this->getAround($routes)];
            $free = array_diff_key($points, $room->places, $still);
            $room = $room->withFree(array_fill_keys(array_keys($active === null ? $free : array_intersect_key($free, $active)), true));
            [$routes, $points] = $round === 0 ? [$routes, $points] : $this->straighten($routes, $points, $room);
            $points = $this->hubs->move($routes, $points, $room);
            [$routes, $points] = $this->hubs->contract($routes, $points, $room);
            // Развилки переехали, длины другие: какая-то трасса могла
            // стать лишней.
            $routes = $this->thin($routes, $points, $room, $still === [] && $round === 0);

            if ($routes === $before) {
                break;
            }

            // Дальше двигаются только развилки, у которых сменились соседи,
            // и сами эти соседи: остальные уже на местах.
            $now = $this->getAround($routes);
            $active = [];

            foreach ($now as $node => $others) {
                if (array_diff_key($others, $around[$node] ?? []) !== [] || array_diff_key($around[$node] ?? [], $others) !== []) {
                    $active += [$node => true] + $others;
                }
            }
        }

        [$routes, $points] = $this->renumber($routes, array_intersect_key($points, $room->places + $this->getAround($routes)), $room->places);
        ksort($routes);

        return [$this->toHarness($routes, $points, $room->places), $points];
    }

    /**
     * Провода с концами, длинные первыми: они и станут стволами, а короткие
     * к ним примкнут.
     *
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D> $places
     *
     * @return array<string, array{int, int, float}>
     */
    private function getWires(array $connections, array $places): array
    {
        $wires = [];

        foreach ($connections as $a => $others) {
            foreach (array_keys($others) as $b) {
                if ($a < $b) {
                    $wires[$a.'-'.$b] = [$a, $b, $this->geometry->distance($places[$a], $places[$b])];
                }
            }
        }

        uasort($wires, static fn (array $x, array $y): int => $y[2] <=> $x[2]);

        return $wires;
    }

    /**
     * Налезающие друг на друга прямоугольники сжимаются, пока между ними
     * не пройдёт провод: иначе сети между ними нет.
     *
     * @param array<int, Box> $boxes
     *
     * @return array<int, Box>
     */
    private function separate(array $boxes): array
    {
        $across = $along = array_fill_keys(array_keys($boxes), 1.0);

        foreach ($boxes as $a => [$left, $top, $right, $bottom]) {
            foreach ($boxes as $b => [$x0, $y0, $x1, $y1]) {
                if ($a >= $b || $left >= $x1 || $x0 >= $right || $top >= $y1 || $y0 >= $bottom) {
                    continue;
                }

                $x = abs($left + $right - $x0 - $x1) / ($right - $left + $x1 - $x0);
                $y = abs($top + $bottom - $y0 - $y1) / ($bottom - $top + $y1 - $y0);

                if ($x > $y) {
                    [$across[$a], $across[$b]] = [min($across[$a], 0.8 * $x), min($across[$b], 0.8 * $x)];
                } else {
                    [$along[$a], $along[$b]] = [min($along[$a], 0.8 * $y), min($along[$b], 0.8 * $y)];
                }
            }
        }

        foreach ($boxes as $vertex => [$left, $top, $right, $bottom]) {
            [$x, $y] = [($left + $right) / 2, ($top + $bottom) / 2];
            [$width, $height] = [($right - $left) / 2 * $across[$vertex], ($bottom - $top) / 2 * $along[$vertex]];
            $boxes[$vertex] = [$x - $width, $y - $height, $x + $width, $y + $height];
        }

        return $boxes;
    }

    /**
     * Прежние дороги проводов, которые ещё есть и чьи концы не сдвинулись.
     *
     * @param array<string, array{int, int, float}> $wires
     * @param array<int, Point2D> $places
     *
     * @return array{array<string, non-empty-list<int>>, array<int, Point2D>} дороги и развилки под новыми номерами
     */
    private function getOld(HarnessDrawing $before, array $wires, array $places): array
    {
        $next = max([0, ...array_keys($places)]) + 1;
        $numbers = $hubs = $routes = [];

        foreach ($before->hubs as $hub => $point) {
            $numbers[$hub] = $next;
            $hubs[$next++] = $point;
        }

        foreach (array_intersect_key($before->routes, $wires) as $wire => $route) {
            [$a, $b] = $wires[$wire];
            $inside = array_slice($route, 1, -1);

            if (count($route) < 2 || $route[0] !== $a || $route[count($route) - 1] !== $b
                || array_diff_key(array_flip($inside), $numbers) !== [] || count(array_unique($route)) < count($route)
                || ! isset($before->vertexes[$a], $before->vertexes[$b])
                || $this->isMoved($before->vertexes[$a], $places[$a]) || $this->isMoved($before->vertexes[$b], $places[$b])) {
                continue;
            }

            $routes[$wire] = [$a, ...array_map(static fn (int $hub): int => $numbers[$hub], $inside), $b];
        }

        return [$routes, $hubs];
    }

    private function isMoved(Point2D $from, Point2D $to): bool
    {
        return $from->x !== $to->x || $from->y !== $to->y;
    }

    /**
     * Что от прежних дорог осталось: целые и начала с концами остальных.
     *
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $hubs
     * @param array<int, Point2D> $fresh новые и сдвинутые вершины
     *
     * @return array{array<string, non-empty-list<int>>, array<string, array{non-empty-list<int>, non-empty-list<int>}>}
     */
    private function getSurvivors(array $routes, array $hubs, Room $room, array $fresh): array
    {
        $points = $room->places + array_intersect_key($hubs, array_flip(array_merge(...array_values($routes))));
        $trunks = $this->hubs->getTrunks($routes);
        $bad = $this->hubs->getCramped($trunks, $points, $room, $fresh);
        $good = [];

        // Каркас обязан быть плоским, а рисунок мог прийти откуда угодно.
        foreach ($trunks as [$a, $b]) {
            foreach (isset($bad[$a.'-'.$b]) ? [] : $good as [$c, $d]) {
                if ($a !== $c && $a !== $d && $b !== $c && $b !== $d && $this->geometry->segmentsIntersect($points[$a], $points[$b], $points[$c], $points[$d])) {
                    $bad[$a.'-'.$b] = true;

                    break;
                }
            }

            if (! isset($bad[$a.'-'.$b])) {
                $good[] = [$a, $b];
            }
        }

        $whole = $broken = [];

        foreach ($routes as $wire => $route) {
            $holes = [];

            for ($i = 1; $i < count($route); $i++) {
                if (isset($bad[min($route[$i - 1], $route[$i]).'-'.max($route[$i - 1], $route[$i])])) {
                    $holes[] = $i;
                }
            }

            if ($holes === []) {
                $whole[$wire] = $route;
            } else {
                $broken[$wire] = [
                    [$route[0], ...array_slice($route, 1, $holes[0] - 1)],
                    [...array_slice($route, $holes[count($holes) - 1], -1), $route[count($route) - 1]],
                ];
            }
        }

        return [$whole, $broken];
    }

    /**
     * Та же дорога по сети: трасса в ней разбита на куски.
     *
     * @param non-empty-list<int> $route
     * @param array<string, list<int>> $ways
     *
     * @return non-empty-list<int>
     */
    private function follow(array $route, array $ways): array
    {
        $result = [$route[0]];

        for ($i = 1; $i < count($route); $i++) {
            [$a, $b] = [$route[$i - 1], $route[$i]];
            array_push($result, ...($a < $b ? $ways[$a.'-'.$b] : array_reverse($ways[$b.'-'.$a])), ...[$b]);
        }

        return $result;
    }

    /**
     * Узел на два конца — просто изгиб. Он убирается, если в треугольнике,
     * который он срезает, ничего не стоит: тогда новая прямая ничего
     * не заденет. А когда развилки уже на местах — ещё и если прямой
     * не будет теснее, чем в самом тесном месте рисунка.
     *
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $points
     * @param array{float, array<int, float>, array<string, float>}|null $limits теснота, радиусы узлов и полуширины трасс
     *
     * @return array{array<string, non-empty-list<int>>, array<int, Point2D>}
     */
    private function straighten(array $routes, array $points, Room $room, ?array $limits = null): array
    {
        $around = $this->getAround($routes);
        $points = array_intersect_key($points, $room->places + $around);
        $removed = [];

        do {
            $changed = false;

            foreach (array_intersect_key($around, $room->free) as $node => $_) {
                if (count($around[$node]) !== 2) {
                    continue;
                }

                [$a, $b] = array_keys($around[$node]);

                if (isset($around[$a][$b]) || ! $this->isEmpty($points, $room->boxes, $a, $node, $b)) {
                    continue;
                }

                unset($around[$node], $around[$a][$node], $around[$b][$node], $points[$node]);
                $around[$a][$b] = $around[$b][$a] = $removed[$node] = $changed = true;
            }
        } while ($changed);

        return [array_map(
            static fn (array $route): array => array_values(array_filter($route, static fn (int $node): bool => ! isset($removed[$node]))) ?: $route,
            $routes,
        ), $points];
    }

    /**
     * @param array<int, Point2D> $points
     * @param array<int, Box> $boxes
     */
    private function isEmpty(array $points, array $boxes, int $a, int $b, int $c): bool
    {
        [$p, $q, $r] = [$points[$a], $points[$b], $points[$c]];
        $size = max($this->geometry->distance($p, $r), 1e-300);
        $others = array_diff_key($points, [$a => true, $b => true, $c => true]);

        // Прямоугольник, который не задет старой дорогой, заходит в
        // треугольник только углом.
        foreach (array_diff_key($boxes, [$a => true, $c => true]) as [$left, $top, $right, $bottom]) {
            if ($left <= max($p->x, $q->x, $r->x) && min($p->x, $q->x, $r->x) <= $right && $top <= max($p->y, $q->y, $r->y) && min($p->y, $q->y, $r->y) <= $bottom) {
                array_push($others, new Point2D($left, $top), new Point2D($right, $top), new Point2D($right, $bottom), new Point2D($left, $bottom));
            }
        }

        $turn = static fn (Point2D $a, Point2D $b, Point2D $c): float => ($b->x - $a->x) * ($c->y - $a->y) - ($b->y - $a->y) * ($c->x - $a->x);

        // Изгиба почти нет: внутри лежать нечему, а точки той же прямой
        // дальше по ней не мешают.
        $isFlat = abs($turn($p, $q, $r)) <= 1e-9 * $size ** 2;

        foreach ($others as $point) {
            $signs = [$turn($p, $q, $point), $turn($q, $r, $point), $turn($r, $p, $point)];

            // Точка на самой прямой мешает так же, как точка внутри.
            if (! $isFlat && (min($signs) >= -1e-9 * $size ** 2 || max($signs) <= 1e-9 * $size ** 2)) {
                return false;
            }

            if ($this->geometry->distanceToSegment($point, $p, $r) < 1e-6 * $size) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $points
     *
     * @return array<string, non-empty-list<int>>
     */
    private function thin(array $routes, array $points, Room $room, bool $isWhole): array
    {
        $links = [];

        foreach ($this->hubs->getTrunks($routes) as [$a, $b]) {
            $links[$a][$b] = $links[$b][$a] = $this->geometry->distance($points[$a], $points[$b]);
        }

        $net = new WireNet($links, array_fill_keys(array_keys($room->places), true), $room->force);
        $near = [];

        foreach ($routes as $wire => $route) {
            $net->put($wire, $route);

            if (array_intersect_key(array_flip($route), $room->free) !== []) {
                $near[$wire] = true;
            }
        }

        $net->reroute($isWhole ? null : $near);
        $net->thin($isWhole ? null : $room->free);
        /** @var array<string, non-empty-list<int>> $result */
        $result = $net->routes();

        return $result;
    }

    /**
     * Развилки — сразу за вершинами: от правки к правке номера не растут.
     *
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $points
     * @param array<int, Point2D> $places
     *
     * @return array{array<string, non-empty-list<int>>, array<int, Point2D>}
     */
    private function renumber(array $routes, array $points, array $places): array
    {
        $next = max([0, ...array_keys($places)]) + 1;
        $numbers = array_combine(array_keys($places), array_keys($places));
        $result = $places;

        foreach (array_diff_key($points, $places) as $hub => $point) {
            $numbers[$hub] = $next;
            $result[$next++] = $point;
        }

        return [array_map(static fn (array $route): array => array_map(static fn (int $node): int => $numbers[$node], $route), $routes), $result];
    }

    /**
     * @param array<string, non-empty-list<int>> $routes
     *
     * @return array<int, array<int, true>>
     */
    private function getAround(array $routes): array
    {
        $result = [];

        foreach ($this->hubs->getTrunks($routes) as [$a, $b]) {
            $result[$a][$b] = true;
            $result[$b][$a] = true;
        }

        return $result;
    }

    /**
     * @param array<string, non-empty-list<int>> $routes
     * @param array<int, Point2D> $points
     * @param array<int, Point2D> $places
     */
    private function toHarness(array $routes, array $points, array $places): Harness
    {
        $rotation = array_fill_keys(array_keys($points), []);

        foreach ($this->getAround($routes) as $node => $others) {
            $angles = [];

            foreach (array_keys($others) as $other) {
                // Против часовой стрелки на картинке, где ось y вниз.
                $angles[$other] = -atan2($points[$other]->y - $points[$node]->y, $points[$other]->x - $points[$node]->x);
            }

            asort($angles);
            $rotation[$node] = array_keys($angles);
        }

        $first = array_key_first(array_filter($rotation)) ?? 0;

        return new Harness(
            $rotation,
            $routes,
            array_values(array_diff(array_keys($points), array_keys($places))),
            [$first, $rotation[$first][0] ?? $first],
        );
    }
}
