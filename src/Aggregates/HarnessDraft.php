<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

use EugeneErg\Graphs\ValueObjects\Embedding;
use EugeneErg\Graphs\ValueObjects\Harness\Crossed;
use EugeneErg\Graphs\ValueObjects\Harness\Harness;
use LogicException;
use SplPriorityQueue;

/**
 * Каркас жгута, который ещё выбирают: какие поля захлопнуты и к какой
 * развилке подключена каждая вершина.
 *
 * Поле захлопнуто — его края сошлись, и провода с них лежат рядом. На его
 * месте развилка; развилки соседних захлопнутых полей связаны через их общее
 * ребро. Захлопнутые поля, стоящие вокруг вершины подряд, — веер: из него
 * выходит один хвост, к одной из развилок веера, и все провода этой стороны
 * идут по нему.
 *
 * Провод идёт вдоль своего ребра по захлопнутому полю, поэтому огибает то же,
 * что огибало ребро, и провода не переплетаются. Если открыты поля с обеих
 * сторон ребра, провод остаётся прямым.
 *
 * Пересечение — тоже вершина укладки, но невидимая: открытое поле ему не
 * нужно, обматывать там нечего. Когда поля вокруг него захлопнуты, оно
 * растворяется в развилке, а провода проходят её крест-накрест. Дорога
 * ребра с пересечениями складывается из кусков, и петли из неё
 * вырезаются: пересекать чужих ей всё равно можно.
 *
 * Длины здесь без координат: поле — правильный многоугольник со стороной 1.
 *
 * Узлы — строки: `v:5` вершина, `h:3` развилка поля, `m:a:b` место на ребре
 * со стороны поля слева от `a → b`, `s:5:7` начало хвоста вершины 5.
 */
final class HarnessDraft
{
    /** Цена провода, который проходит один узел дважды: такой каркас не нарисовать. */
    private const float LOOP = 1e6;

    /** Наименьшая цена длины провода при выборе дороги. */
    private const float DETOUR = 0.02;

    /** @var array<int, array<int, int>> полуребро => грань слева */
    private array $left = [];

    /** @var array<int, array<int, int>> угол, где в грани пришли в вершину из соседа => куда уходят */
    private array $leave = [];

    /** @var array<int, true> открытые поля */
    private array $open = [];

    /** @var array<int, array<int, array{int, int}>> вершина => сосед перед углом => [веер, место в веере] */
    private array $place = [];

    /** @var array<int, list<non-empty-list<int>>> вершина => веера: соседи перед углами против часовой стрелки */
    private array $fans = [];

    /** @var array<int, array<int, int>> вершина => веер => место угла, к чьей развилке идёт хвост */
    private array $tails = [];

    /** @var array<string, non-empty-list<string>> ребро => узлы */
    private array $routes = [];

    /** @var array<string, int> трасса «x|y» => сколько проводов */
    private array $used = [];

    /** @var array<int, list<string>> вершина => рёбра, которые через неё идут */
    private array $edges = [];

    private float $cost = 0.0;

    private readonly Embedding $embedding;

    /** @var array<int, true> */
    private readonly array $vertexes;

    public function __construct(private readonly Crossed $crossed, private readonly float $force)
    {
        $this->embedding = $crossed->embedding;
        $this->vertexes = $crossed->vertexes();
        $embedding = $this->embedding;

        foreach ($embedding->faces as $face => $walk) {
            $this->open[$face] = true;
            $count = count($walk);

            foreach ($walk as $index => $vertex) {
                $this->left[$vertex][$walk[($index + 1) % $count]] = $face;
                $this->leave[$vertex][$walk[($index - 1 + $count) % $count]] = $walk[($index + 1) % $count];
            }
        }

        foreach (array_keys($embedding->rotation) as $vertex) {
            $this->updateFans($vertex);
        }

        foreach ($crossed->chains as $edge => $chain) {
            foreach ($chain as $vertex) {
                $this->edges[$vertex][] = $edge;
            }

            $this->lay($edge);
        }
    }

    public function cost(): float
    {
        return $this->cost;
    }

    public function isOpen(int $face): bool
    {
        return isset($this->open[$face]);
    }

    public function countOpen(): int
    {
        return count($this->open);
    }

    /**
     * Можно ли рисовать: ни один провод не проходит узел дважды.
     */
    public function isValid(): bool
    {
        return $this->cost < self::LOOP;
    }

    /**
     * Можно ли захлопнуть поле: у каждой его вершины должно остаться хотя
     * бы одно открытое, иначе провода обматывали бы её кругом.
     */
    public function canClose(int $face): bool
    {
        if ($face === $this->embedding->outer || ! isset($this->open[$face])) {
            return false;
        }

        foreach ($this->embedding->faces[$face] as $vertex) {
            if (! isset($this->vertexes[$vertex])) {
                continue;
            }

            foreach ($this->left[$vertex] as $other) {
                if ($other !== $face && isset($this->open[$other])) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * Захлопнуть открытое поле или открыть захлопнутое. Хвосты
     * переставляются только у вершин этого поля, остальные — в `settle`.
     */
    public function toggle(int $face): void
    {
        if (isset($this->open[$face])) {
            unset($this->open[$face]);
        } else {
            $this->open[$face] = true;
        }

        $vertexes = array_values(array_unique($this->embedding->faces[$face]));
        $this->relay($vertexes, function () use ($vertexes): void {
            foreach ($vertexes as $vertex) {
                $this->updateFans($vertex);
            }
        });
        $this->attach($vertexes);
    }

    public function settle(): void
    {
        $this->attach(array_keys($this->fans));
    }

    /**
     * Убрать трассы, чьим проводам дешевле пойти по соседним.
     *
     * Плоский жгут этого не может: провода, сменив дорогу, пересеклись бы.
     * А у проводов в изоляции дорога своя только по привычке, и пока они
     * за неё держатся, вместо ствола выходит связка отдельных линий.
     */
    public function thin(): void
    {
        do {
            $better = false;
            $trunks = $this->used;
            // Тонкие раньше: их проводов хватает места у соседей.
            asort($trunks);

            foreach (array_keys($trunks) as $trunk) {
                if (! isset($this->used[$trunk])) {
                    continue;
                }

                $before = [$this->routes, $this->used, $this->cost];

                if (! $this->withdraw($trunk) || $this->cost > $before[2] - 1e-9) {
                    [$this->routes, $this->used, $this->cost] = $before;
                } else {
                    $better = true;
                }
            }
        } while ($better);
    }

    /**
     * Снять с трассы все провода и проложить их по остальным.
     */
    private function withdraw(string $trunk): bool
    {
        [$a, $b] = explode('|', $trunk);
        $wires = array_keys(array_filter($this->routes, static function (array $route) use ($a, $b): bool {
            $place = array_search($a, $route, true);

            return $place !== false && in_array($b, [$route[$place - 1] ?? null, $route[$place + 1] ?? null], true);
        }));
        $links = [];

        foreach (array_keys($this->used) as $segment) {
            if ($segment !== $trunk) {
                [$x, $y] = explode('|', $segment);
                $links[$x][$y] = $links[$y][$x] = $this->getLength($x, $y);
            }
        }

        foreach ($wires as $wire) {
            $this->count($this->routes[$wire], -1);
        }

        foreach ($wires as $wire) {
            $chain = $this->crossed->chains[$wire];
            $route = $this->findRoute($links, 'v:'.$chain[0], 'v:'.$chain[count($chain) - 1]);

            if ($route === null) {
                return false;
            }

            $this->routes[$wire] = $route;
            $this->count($route, 1);
        }

        return true;
    }

    /**
     * Самая дешёвая дорога по трассам: занятая другими стоит только длины
     * провода. Через чужие вершины идти нельзя.
     *
     * @param array<string, array<string, float>> $links
     *
     * @return non-empty-list<string>|null
     */
    private function findRoute(array $links, string $from, string $to): ?array
    {
        // Даже когда важны только трассы, из равных нужна дорога короче.
        $wire = max(1 - $this->force, self::DETOUR);
        $cost = [$from => 0.0];
        $previous = [];
        $done = [];
        $queue = new SplPriorityQueue();
        $queue->insert($from, 0.0);

        while (! $queue->isEmpty()) {
            /** @var string $node */
            $node = $queue->extract();

            if (isset($done[$node])) {
                continue;
            }

            $done[$node] = true;

            if ($node === $to) {
                break;
            }

            if ($node !== $from && $node[0] === 'v' && isset($this->vertexes[(int) substr($node, 2)])) {
                continue;
            }

            foreach ($links[$node] ?? [] as $next => $length) {
                $free = isset($this->used[$node < $next ? $node.'|'.$next : $next.'|'.$node]);
                $total = $cost[$node] + $length * ($wire + ($free ? 0.0 : $this->force)) + 1e-9;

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
            array_unshift($route, $previous[$node]);
        }

        return $route;
    }

    public function toHarness(): Harness
    {
        $numbers = [];
        $next = max([0, ...array_keys($this->embedding->rotation)]) + 1;
        $rotation = [];

        foreach ($this->getRotation() as $node => $around) {
            foreach ([$node, ...$around] as $key) {
                $numbers[$key] ??= $key[0] === 'v' ? (int) substr($key, 2) : $next++;
            }

            $rotation[$numbers[$node]] = array_map(static fn (string $key): int => $numbers[$key], $around);
        }

        $routes = array_map(
            static fn (array $route): array => array_map(static fn (string $key): int => $numbers[$key], $route),
            $this->routes,
        );
        // Изгибы убираются, но места соседей в списке не сдвигаются.
        [$corner, $place] = $this->getOuterCorner();
        [$rotation, $routes] = $this->straighten($rotation, $routes);
        ksort($rotation);

        return new Harness(
            $rotation,
            $routes,
            array_values(array_diff(array_keys($rotation), array_keys($this->vertexes))),
            [$corner, $rotation[$corner][$place]],
        );
    }

    /**
     * Где каркас касается внешнего поля: вершина и место соседа, за которым
     * против часовой стрелки оно лежит.
     *
     * @return array{int, int}
     */
    private function getOuterCorner(): array
    {
        $rotation = $this->getRotation();

        foreach ($this->embedding->halfEdges($this->embedding->outer) as [$vertex, $neighbour]) {
            // Узел с двумя соседями могут убрать как изгиб.
            $linked = array_flip($rotation['v:'.$vertex] ?? []);

            if (! isset($this->vertexes[$vertex]) && count($linked) < 3) {
                continue;
            }

            $around = $this->embedding->rotation[$vertex];
            $start = (int) array_search($neighbour, $around, true);

            for ($step = 0; $step < count($around); $step++) {
                $other = $around[($start - $step + count($around)) % count($around)];

                // Перед внешним полем против часовой стрелки — либо прямой
                // провод, либо хвост веера, который за ним кончается.
                foreach ([$step > 0 ? $this->getTail($vertex, $other) : null, 'v:'.$other] as $key) {
                    if ($key !== null && isset($linked[$key])) {
                        return [$vertex, $linked[$key]];
                    }
                }
            }
        }

        throw new LogicException('Каркас не касается внешнего поля.');
    }

    /**
     * Хвост, который начинается в углу за этим соседом.
     */
    private function getTail(int $vertex, int $corner): ?string
    {
        return isset($this->place[$vertex][$corner]) ? $this->tail($vertex, $this->place[$vertex][$corner][0]) : null;
    }

    /**
     * Узел на два конца — просто изгиб. Он убирается, если его концы не
     * связаны и без него: иначе две трассы слились бы в одну.
     *
     * @param array<int, list<int>> $rotation
     * @param array<string, non-empty-list<int>> $routes
     *
     * @return array{array<int, list<int>>, array<string, non-empty-list<int>>}
     */
    private function straighten(array $rotation, array $routes): array
    {
        do {
            $changed = false;

            foreach (array_keys($rotation) as $node) {
                if (isset($this->vertexes[$node]) || count($rotation[$node]) !== 2) {
                    continue;
                }

                [$a, $b] = $rotation[$node];

                if ($a === $b || in_array($b, $rotation[$a], true)) {
                    continue;
                }

                $rotation[$a] = array_map(static fn (int $other): int => $other === $node ? $b : $other, $rotation[$a]);
                $rotation[$b] = array_map(static fn (int $other): int => $other === $node ? $a : $other, $rotation[$b]);
                unset($rotation[$node]);
                $changed = true;

                foreach ($routes as $edge => $route) {
                    $rest = array_values(array_filter($route, static fn (int $other): bool => $other !== $node));

                    if ($rest !== []) {
                        $routes[$edge] = $rest;
                    }
                }
            }
        } while ($changed);

        return [$rotation, $routes];
    }

    /**
     * Соседи каждого узла против часовой стрелки — только те, к которым
     * идёт хоть один провод.
     *
     * @return array<string, list<string>>
     */
    private function getRotation(): array
    {
        $linked = [];

        foreach (array_keys($this->used) as $segment) {
            [$a, $b] = explode('|', $segment);
            $linked[$a][$b] = true;
            $linked[$b][$a] = true;
        }

        $result = [];

        foreach ($this->embedding->rotation as $vertex => $around) {
            $order = [];

            foreach ($around as $neighbour) {
                $order[] = 'v:'.$neighbour;

                if (isset($this->place[$vertex][$neighbour])) {
                    $order[] = $this->tail($vertex, $this->place[$vertex][$neighbour][0]);
                }
            }

            $result['v:'.$vertex] = $order;
        }

        foreach ($this->embedding->faces as $face => $walk) {
            $order = [];

            foreach ($walk as $index => $vertex) {
                $next = $walk[($index + 1) % count($walk)];

                if (isset($this->place[$vertex][$next])) {
                    [$fan, $place] = $this->place[$vertex][$next];

                    if ($this->tails[$vertex][$fan] === $place) {
                        $order[] = $this->tail($vertex, $fan);
                    }
                }

                $order[] = 'm:'.$vertex.':'.$next;
            }

            $result['h:'.$face] = $order;
        }

        // Место на ребре и начало хвоста стоят между двумя узлами.
        foreach ($linked as $node => $around) {
            $result[$node] ??= array_map(strval(...), array_keys($around));
        }

        $filtered = [];

        foreach ($result as $node => $order) {
            if (isset($linked[$node])) {
                $filtered[$node] = array_values(array_unique(array_filter(
                    $order,
                    static fn (string $other): bool => isset($linked[$node][$other]),
                )));
            }
        }

        return $filtered;
    }

    /**
     * Веера вершины: захлопнутые поля вокруг неё, стоящие подряд.
     */
    private function updateFans(int $vertex): void
    {
        $around = $this->embedding->rotation[$vertex];
        $this->place[$vertex] = [];
        $this->fans[$vertex] = [];
        $this->tails[$vertex] = [];
        $start = null;

        foreach ($around as $index => $neighbour) {
            if (isset($this->open[$this->left[$vertex][$neighbour]])) {
                $start = $index;

                break;
            }
        }

        // У настоящей вершины открытое поле есть всегда, а вокруг пересечения
        // могут быть захлопнуты все: тогда веер — весь круг, а где его
        // разрезать, неважно.
        if ($start === null) {
            if ($around === []) {
                return;
            }

            $this->fans[$vertex] = [$around];
            $this->tails[$vertex] = [intdiv(count($around), 2)];

            foreach ($around as $index => $neighbour) {
                $this->place[$vertex][$neighbour] = [0, $index];
            }

            return;
        }

        $fan = [];

        foreach ([...array_slice($around, $start), ...array_slice($around, 0, $start + 1)] as $neighbour) {
            if (! isset($this->open[$this->left[$vertex][$neighbour]])) {
                $fan[] = $neighbour;

                continue;
            }

            if ($fan !== []) {
                $number = count($this->fans[$vertex]);

                foreach ($fan as $place => $other) {
                    $this->place[$vertex][$other] = [$number, $place];
                }

                $this->fans[$vertex][] = $fan;
                $this->tails[$vertex][] = intdiv(count($fan), 2);
                $fan = [];
            }
        }
    }

    /**
     * Подключить хвосты этих вершин к той развилке веера, с которой дешевле.
     *
     * @param list<int> $vertexes
     */
    private function attach(array $vertexes): void
    {
        do {
            $better = false;

            foreach ($vertexes as $vertex) {
                foreach ($this->fans[$vertex] as $number => $fan) {
                    foreach (array_keys($fan) as $place) {
                        $previous = $this->tails[$vertex][$number];

                        if ($place === $previous) {
                            continue;
                        }

                        $cost = $this->cost;
                        $this->move($vertex, $number, $place);

                        if ($this->cost < $cost - 1e-9) {
                            $better = true;
                        } else {
                            $this->move($vertex, $number, $previous);
                        }
                    }
                }
            }
        } while ($better);
    }

    private function move(int $vertex, int $fan, int $place): void
    {
        $this->relay([$vertex], function () use ($vertex, $fan, $place): void {
            $this->tails[$vertex][$fan] = $place;
        });
    }

    /**
     * Снять провода этих вершин, изменить каркас и проложить их заново.
     *
     * @param list<int> $vertexes
     * @param callable(): void $change
     */
    private function relay(array $vertexes, callable $change): void
    {
        $edges = [];

        foreach ($vertexes as $vertex) {
            $edges += array_fill_keys($this->edges[$vertex] ?? [], true);
        }

        foreach (array_keys($edges) as $edge) {
            $this->count($this->routes[$edge], -1);
        }

        $change();

        foreach (array_keys($edges) as $edge) {
            $this->lay($edge);
        }
    }

    private function lay(string $edge): void
    {
        $chain = $this->crossed->chains[$edge];
        $route = ['v:'.$chain[0]];

        for ($i = 1; $i < count($chain); $i++) {
            array_push($route, ...array_slice($this->getRoute($chain[$i - 1], $chain[$i]), 1));
        }

        if (count($chain) > 2) {
            $route = self::cutLoops($route);
        }

        $this->routes[$edge] = $route;
        $this->count($route, 1);
    }

    /**
     * @param non-empty-list<string> $route
     *
     * @return non-empty-list<string>
     */
    private static function cutLoops(array $route): array
    {
        $result = [];
        $places = [];

        foreach ($route as $node) {
            if (isset($places[$node])) {
                foreach (array_splice($result, $places[$node] + 1) as $loop) {
                    unset($places[$loop]);
                }

                continue;
            }

            $places[$node] = count($result);
            $result[] = $node;
        }

        return $result === [] ? $route : $result;
    }

    /**
     * @param non-empty-list<string> $route
     */
    private function count(array $route, int $sign): void
    {
        $this->cost += $sign * self::LOOP * (count($route) - count(array_unique($route)));

        for ($i = 1; $i < count($route); $i++) {
            [$a, $b] = [$route[$i - 1], $route[$i]];
            $segment = $a < $b ? $a.'|'.$b : $b.'|'.$a;
            $length = $this->getLength($a, $b);
            $before = $this->used[$segment] ?? 0;
            $after = $before + $sign;
            $this->cost += $length * ($sign * (1 - $this->force) + $this->force * (($after > 0 ? 1 : 0) - ($before > 0 ? 1 : 0)));

            if ($after > 0) {
                $this->used[$segment] = $after;
            } else {
                unset($this->used[$segment]);
            }
        }
    }

    private function getLength(string $a, string $b): float
    {
        if ($a[0] === 'h') {
            [$a, $b] = [$b, $a];
        }

        if ($b[0] !== 'h') {
            return $a[0] === 'v' && $b[0] === 'v' ? 1.0 : 0.0;
        }

        $angle = M_PI / max(3, count($this->embedding->faces[(int) substr($b, 2)]));

        return $a[0] === 's' ? 1 / (2 * sin($angle)) : 1 / (2 * tan($angle));
    }

    /**
     * @return non-empty-list<string>
     */
    private function getRoute(int $a, int $b): array
    {
        if (isset($this->open[$this->left[$a][$b]])) {
            if (isset($this->open[$this->left[$b][$a]])) {
                return ['v:'.$a, 'v:'.$b];
            }

            return array_reverse($this->getRoute($b, $a));
        }

        $result = [];

        // Туда и обратно по одной трассе — не дорога, а лишний хвост.
        foreach ([
            'v:'.$a,
            ...$this->getWay($a, $b),
            ...array_reverse($this->getWay($b, $this->leave[$b][$a])),
            'v:'.$b,
        ] as $node) {
            $count = count($result);

            if ($count > 0 && $result[$count - 1] === $node) {
                continue;
            }

            if ($count > 1 && $result[$count - 2] === $node) {
                array_pop($result);

                continue;
            }

            $result[] = $node;
        }

        return $result === [] ? ['v:'.$a] : $result;
    }

    /**
     * От вершины по её хвосту до развилки того поля, чей угол стоит
     * за соседом `$corner`.
     *
     * @return list<string>
     */
    private function getWay(int $vertex, int $corner): array
    {
        [$number, $target] = $this->place[$vertex][$corner];
        $fan = $this->fans[$vertex][$number];
        $place = $this->tails[$vertex][$number];
        $result = [$this->tail($vertex, $number), 'h:'.$this->left[$vertex][$fan[$place]]];

        while ($place !== $target) {
            $forward = $place < $target;
            $edge = $fan[$forward ? $place + 1 : $place];
            $sides = ['m:'.$edge.':'.$vertex, 'm:'.$vertex.':'.$edge];
            $place += $forward ? 1 : -1;
            array_push($result, ...($forward ? $sides : array_reverse($sides)));
            $result[] = 'h:'.$this->left[$vertex][$fan[$place]];
        }

        return $result;
    }

    private function tail(int $vertex, int $fan): string
    {
        return 's:'.$vertex.':'.$this->fans[$vertex][$fan][0];
    }
}
