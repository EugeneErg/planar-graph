<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Orthogonal\RoutingGrid;
use EugeneErg\Graphs\ValueObjects\Point2D;
use LogicException;
use SplPriorityQueue;

/**
 * Прокладка верхних слоёв «коротко»: каждая дорожка — кратчайший путь
 * с наименьшим числом изломов (излом стоит как `BEND` клеток) по свободным
 * клеткам, мимо чужих площадок и дорожек своего слоя.
 *
 * Дорожки слоя кладутся по одной, ближние — первыми. Ранняя дорожка может
 * пройти не с той стороны от площадки, и поздней в этом слое места не
 * останется: при заданных площадках дорожке порой пришлось бы обвивать
 * чужие, а кратчайшие пути такого не находят (на K8 второй слой не
 * сходится и за сотню кругов переразводки). Такая дорожка поднимается
 * в следующий слой — как на плате, где слоёв столько, сколько нужно
 * трассировке. В пустом слое место находится всегда, поэтому прокладка
 * кончается. Плата за короткие дорожки — слоёв на рисунке бывает больше,
 * чем у разбора (`LayerService`); без этой платы — `TopologicalRoutingService`.
 */
final readonly class ShortestRoutingService
{
    private const int BEND = 3;

    private const int ATTEMPTS = 4;

    private const array DIRECTIONS = [[1, 0], [0, 1], [-1, 0], [0, -1]];

    /**
     * @param list<array<int, array<int, true>>> $layers верхние слои, без первого
     *
     * @return list<array<string, list<Point2D>>> дорожки верхних слоёв; их бывает больше, чем слоёв на входе
     */
    public function route(RoutingGrid $grid, array $layers): array
    {
        $routed = [];
        $carried = [];

        for ($index = 0; $index < count($layers) || $carried !== []; $index++) {
            $edges = [...$carried, ...$this->getEdges($layers[$index] ?? [], $grid)];
            [$traces, $carried] = $this->routeLayer($edges, $grid);

            if ($traces === [] && $carried !== []) {
                // В пустом слое дорожка ложится всегда: площадки не
                // запирают друг друга. Раз не легла ни одна — это ошибка.
                throw new LogicException('Дорожке не нашлось места даже в пустом слое.');
            }

            ksort($traces);
            $routed[] = $traces;
        }

        return $routed;
    }

    /**
     * Дорожки кладутся по одной, ближние — первыми, и занятое уже не
     * отдают. Если какой-то не нашлось места, слой пробуется ещё раз,
     * начиная с неё: обычно ей мешали легшие раньше. Остаётся лучшая
     * попытка — с наименьшим числом неуложенных.
     *
     * @param list<array{int, int}> $edges
     *
     * @return array{array<string, list<Point2D>>, list<array{int, int}>} уложенные и неуложенные
     */
    private function routeLayer(array $edges, RoutingGrid $grid): array
    {
        $best = null;

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $used = [];
            $traces = [];
            $failed = [];

            foreach ($edges as [$a, $b]) {
                $path = $this->findPath($grid, $a, $b, $used);

                if ($path === null) {
                    $failed[] = [$a, $b];

                    continue;
                }

                foreach ($path as [$x, $y]) {
                    $used[$x.':'.$y] = true;
                }

                $traces[$a.'-'.$b] = RoutingGrid::polyline($path);
            }

            if ($best === null || count($failed) < count($best[1])) {
                $best = [$traces, $failed];
            }

            if ($failed === []) {
                break;
            }

            $edges = [...$failed, ...array_values(array_filter(
                $edges,
                static fn (array $edge): bool => ! in_array($edge, $failed, true),
            ))];
        }

        return $best;
    }

    /**
     * Самый дешёвый путь от края площадки `$a` до края площадки `$b` по
     * свободным клеткам: шаг стоит единицу, излом — ещё `BEND`.
     *
     * Поиск идёт к цели: в очереди цена вместе с остатком пути напрямую,
     * меньше которого он не бывает.
     *
     * @param array<string, true> $used
     *
     * @return list<array{int, int}>|null
     */
    private function findPath(RoutingGrid $grid, int $a, int $b, array $used): ?array
    {
        if (! $this->isReachable($grid, $a, $b, $used)) {
            return null;
        }

        [$low, $high] = $grid->pads[$b];
        [$x0, $y0, $x1, $y1] = [(int) $low->x, (int) $low->y, (int) $high->x, (int) $high->y];
        $rest = static fn (int $x, int $y): int => max($x0 - $x, 0, $x - $x1) + max($y0 - $y, 0, $y - $y1);
        $queue = new SplPriorityQueue();
        $queue->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        $cost = [];
        $previous = [];
        $order = 0;

        foreach ($grid->rim($a) as [$x, $y]) {
            if (isset($used[$x.':'.$y])) {
                continue;
            }

            foreach (array_keys(self::DIRECTIONS) as $direction) {
                $cost[$x.':'.$y.':'.$direction] = 0;
                $queue->insert([$x, $y, $direction, 0], [-$rest($x, $y), $order--]);
            }
        }

        while (! $queue->isEmpty()) {
            /** @var array{int, int, int, int} $item */
            $item = $queue->extract();
            [$x, $y, $direction, $spent] = $item;
            $state = $x.':'.$y.':'.$direction;

            if ($spent > ($cost[$state] ?? PHP_INT_MAX)) {
                continue;
            }

            if ($grid->owner($x, $y) === $b) {
                return $this->unwind($state, $previous);
            }

            foreach (self::DIRECTIONS as $next => [$dx, $dy]) {
                $nx = $x + $dx;
                $ny = $y + $dy;
                $step = $spent + 1 + ($next === $direction ? 0 : self::BEND);
                $key = $nx.':'.$ny.':'.$next;

                if ($step >= ($cost[$key] ?? PHP_INT_MAX) || ! $this->isFree($grid, $nx, $ny, $b, $used)) {
                    continue;
                }

                $cost[$key] = $step;
                $previous[$key] = $state;
                $queue->insert([$nx, $ny, $next, $step], [-$step - $rest($nx, $ny), $order--]);
            }
        }

        return null;
    }

    /**
     * Есть ли путь вообще. Площадку обычно запирают вплотную, и если
     * искать путь к запертой с другого конца, обойти придётся всё поле.
     * Поэтому заливка идёт с обоих концов по очереди: кончится меньшая.
     *
     * @param array<string, true> $used
     */
    private function isReachable(RoutingGrid $grid, int $a, int $b, array $used): bool
    {
        $seen = [[], []];
        $waves = [[], []];

        foreach ([$a, $b] as $side => $from) {
            foreach ($grid->rim($from) as [$x, $y]) {
                if (! isset($used[$x.':'.$y])) {
                    $seen[$side][$x.':'.$y] = true;
                    $waves[$side][] = [$x, $y];
                }
            }
        }

        while (true) {
            foreach ([[0, $b], [1, $a]] as [$side, $to]) {
                $wave = [];

                foreach ($waves[$side] as [$x, $y]) {
                    foreach (self::DIRECTIONS as [$dx, $dy]) {
                        [$nx, $ny] = [$x + $dx, $y + $dy];
                        $cell = $nx.':'.$ny;

                        if (isset($seen[$side][$cell]) || ! $this->isFree($grid, $nx, $ny, $to, $used)) {
                            continue;
                        }

                        if (isset($seen[1 - $side][$cell]) || $grid->owner($nx, $ny) === $to) {
                            return true;
                        }

                        $seen[$side][$cell] = true;
                        $wave[] = [$nx, $ny];
                    }
                }

                if ($wave === []) {
                    return false;
                }

                $waves[$side] = $wave;
            }
        }
    }

    /**
     * Можно ли дорожке на эту клетку. Чужие площадки обходятся, и по своей
     * дорожка не идёт — она с неё только сходит.
     *
     * @param array<string, true> $used
     */
    private function isFree(RoutingGrid $grid, int $x, int $y, int $target, array $used): bool
    {
        if (isset($used[$x.':'.$y]) || ! $grid->contains($x, $y)) {
            return false;
        }

        $pad = $grid->owner($x, $y);

        return $pad === null || $pad === $target;
    }

    /**
     * @param array<string, string> $previous
     *
     * @return list<array{int, int}>
     */
    private function unwind(string $state, array $previous): array
    {
        $path = [];

        for ($current = $state; $current !== null; $current = $previous[$current] ?? null) {
            [$x, $y] = array_map(intval(...), explode(':', $current));
            $path[] = [$x, $y];
        }

        return array_reverse($path);
    }

    /**
     * Рёбра слоя, ближние — первыми.
     *
     * @param array<int, array<int, true>> $connections
     *
     * @return list<array{int, int}>
     */
    private function getEdges(array $connections, RoutingGrid $grid): array
    {
        $edges = [];

        foreach ($connections as $a => $neighbours) {
            foreach (array_keys($neighbours) as $b) {
                if ($a < $b) {
                    $edges[] = [$a, $b];
                }
            }
        }

        $pads = $grid->pads;
        $distance = static fn (int $a, int $b): float => abs($pads[$a][0]->x - $pads[$b][0]->x)
            + abs($pads[$a][0]->y - $pads[$b][0]->y);

        usort($edges, static fn (array $x, array $y): int => [$distance(...$x), $x] <=> [$distance(...$y), $y]);

        return $edges;
    }
}
