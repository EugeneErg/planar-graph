<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

use SplPriorityQueue;

/**
 * Провода на сети возможных трасс: по какой дороге идёт каждый.
 *
 * Трасса, занятая хоть одним проводом, другим стоит только длины провода,
 * поэтому провода собираются вместе. `$force` делит цену между длиной трасс
 * и длиной проводов. Дороги могут пересекаться в узлах сети.
 */
final class WireNet
{
    /** Наименьшая цена длины провода при выборе дороги. */
    private const float DETOUR = 0.02;

    /** @var array<int|string, non-empty-list<int|string>> провод => узлы */
    private array $routes = [];

    /** @var array<int|string, array<int|string, int>> узел => узел => сколько проводов */
    private array $used = [];

    /**
     * @param array<int|string, array<int|string, float>> $links узел => узел => длина трассы между ними
     * @param array<int|string, true> $closed узлы, через которые идти нельзя: дорога в них только кончается
     */
    public function __construct(private readonly array $links, private readonly array $closed, private readonly float $force)
    {
    }

    /**
     * Проложить провод по самой дешёвой дороге.
     */
    public function lay(int|string $wire, int|string $from, int|string $to): bool
    {
        $route = $this->findRoute($from, $to, null);

        if ($route === null) {
            return false;
        }

        $this->put($wire, $route);

        return true;
    }

    /**
     * @param non-empty-list<int|string> $route
     */
    public function put(int|string $wire, array $route): void
    {
        $this->routes[$wire] = $route;
        $this->count($route, 1);
    }

    public function take(int|string $wire): void
    {
        $this->count($this->routes[$wire], -1);
        unset($this->routes[$wire]);
    }

    /**
     * Переложить провода по одному, пока становится дешевле: первые
     * ложились, ещё не зная, где пройдут остальные.
     *
     * @param array<int|string, true>|null $wires только эти; null — все
     */
    public function reroute(?array $wires = null): void
    {
        do {
            $better = false;

            foreach ($wires === null ? $this->routes : array_intersect_key($this->routes, $wires) as $wire => $route) {
                $this->count($route, -1);
                $next = $this->findRoute($route[0], $route[count($route) - 1], null) ?? $route;

                if ($this->getPrice($next) < $this->getPrice($route) - 1e-9) {
                    $better = true;
                    $route = $next;
                }

                $this->routes[$wire] = $route;
                $this->count($route, 1);
            }
        } while ($better);
    }

    /**
     * Убрать трассы, чьим проводам вместе дешевле пойти по соседним:
     * поодиночке им с трассы не уйти, пока на ней остаются другие.
     *
     * @param array<int|string, true>|null $nodes только трассы у этих узлов; null — все
     */
    public function thin(?array $nodes = null): void
    {
        do {
            $better = false;
            $trunks = [];

            foreach ($this->used as $a => $others) {
                foreach ($others as $b => $width) {
                    if ($a < $b && ($nodes === null || isset($nodes[$a]) || isset($nodes[$b]))) {
                        $trunks[] = [$width, $a, $b];
                    }
                }
            }

            // Тонкие раньше: их проводам хватает места у соседей. Из равных —
            // длинные: на них экономят больше. Порядок задан до конца, иначе
            // рисунок зависел бы от того, какую трассу проложили первой.
            usort($trunks, fn (array $x, array $y): int => [$x[0], round($this->links[$y[1]][$y[2]], 9), $x[1], $x[2]]
                <=> [$y[0], round($this->links[$x[1]][$x[2]], 9), $y[1], $y[2]]);

            foreach ($trunks as [, $a, $b]) {
                $better = (isset($this->used[$a][$b]) && $this->withdraw($a, $b)) || $better;
            }
        } while ($better);
    }

    /**
     * @return array<int|string, non-empty-list<int|string>>
     */
    public function routes(): array
    {
        return $this->routes;
    }

    /**
     * Снять с трассы все провода и проложить их по остальным занятым,
     * если так дешевле.
     */
    private function withdraw(int|string $a, int|string $b): bool
    {
        $before = [$this->routes, $this->used];
        $moved = array_filter($this->routes, static function (array $route) use ($a, $b): bool {
            $place = array_search($a, $route, true);

            return $place !== false && in_array($b, [$route[$place - 1] ?? null, $route[$place + 1] ?? null], true);
        });
        $was = $this->getTotal();
        $network = $this->used;
        unset($network[$a][$b], $network[$b][$a]);

        foreach ($moved as $route) {
            $this->count($route, -1);
        }

        foreach ($moved as $wire => $route) {
            $next = $this->findRoute($route[0], $route[count($route) - 1], $network);

            if ($next === null) {
                [$this->routes, $this->used] = $before;

                return false;
            }

            $this->routes[$wire] = $next;
            $this->count($next, 1);
        }

        if ($this->getTotal() < $was - 1e-9) {
            return true;
        }

        [$this->routes, $this->used] = $before;

        return false;
    }

    private function getTotal(): float
    {
        $total = 0.0;

        foreach ($this->used as $a => $others) {
            foreach ($others as $b => $width) {
                $total += $a < $b ? $this->links[$a][$b] * ($this->force + (1 - $this->force) * $width) : 0.0;
            }
        }

        return $total;
    }

    /**
     * Сколько прибавит к общей цене провод на этой дороге.
     *
     * @param non-empty-list<int|string> $route
     */
    private function getPrice(array $route): float
    {
        $price = 0.0;

        for ($i = 1; $i < count($route); $i++) {
            $price += $this->getStep($route[$i - 1], $route[$i]);
        }

        return $price;
    }

    private function getStep(int|string $a, int|string $b): float
    {
        // Даже когда важны только трассы, из равных нужна дорога короче.
        return $this->links[$a][$b] * (max(1 - $this->force, self::DETOUR) + (isset($this->used[$a][$b]) ? 0.0 : $this->force)) + 1e-12;
    }

    /**
     * @param array<int|string, array<int|string, int>>|null $network только по этим трассам; null — по всем
     *
     * @return non-empty-list<int|string>|null
     */
    private function findRoute(int|string $from, int|string $to, ?array $network): ?array
    {
        $cost = [$from => 0.0];
        $previous = [];
        $done = [];
        $queue = new SplPriorityQueue();
        $queue->insert($from, 0.0);

        while (! $queue->isEmpty()) {
            /** @var int|string $node */
            $node = $queue->extract();

            if (isset($done[$node])) {
                continue;
            }

            $done[$node] = true;

            if ($node === $to) {
                break;
            }

            if ($node !== $from && isset($this->closed[$node])) {
                continue;
            }

            foreach (array_keys(($network ?? $this->links)[$node] ?? []) as $next) {
                $total = $cost[$node] + $this->getStep($node, $next);

                if ($total < ($cost[$next] ?? INF)) {
                    $cost[$next] = $total;
                    $previous[$next] = $node;
                    $queue->insert($next, -$total);
                }
            }
        }

        if (! isset($done[$to])) {
            return null;
        }

        $route = [$to];

        for ($node = $to; $node !== $from; $node = $previous[$node]) {
            $route[] = $previous[$node];
        }

        return array_reverse($route);
    }

    /**
     * @param non-empty-list<int|string> $route
     */
    private function count(array $route, int $sign): void
    {
        for ($i = 1; $i < count($route); $i++) {
            foreach ([[$route[$i - 1], $route[$i]], [$route[$i], $route[$i - 1]]] as [$a, $b]) {
                $this->used[$a][$b] = ($this->used[$a][$b] ?? 0) + $sign;

                if ($this->used[$a][$b] === 0) {
                    unset($this->used[$a][$b]);
                }
            }
        }
    }
}
