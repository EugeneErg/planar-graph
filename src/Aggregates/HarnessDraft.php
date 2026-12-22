<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

use EugeneErg\Graphs\ValueObjects\Embedding;
use EugeneErg\Graphs\ValueObjects\Harness\Harness;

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
 * Длины здесь без координат: поле — правильный многоугольник со стороной 1.
 *
 * Узлы — строки: `v:5` вершина, `h:3` развилка поля, `m:a:b` место на ребре
 * со стороны поля слева от `a → b`, `s:5:7` начало хвоста вершины 5.
 */
final class HarnessDraft
{
    /** Цена провода, который проходит один узел дважды: такой каркас не нарисовать. */
    private const float LOOP = 1e6;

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

    private float $cost = 0.0;

    public function __construct(private readonly Embedding $embedding, private readonly float $force)
    {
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

        foreach ($embedding->rotation as $vertex => $around) {
            foreach ($around as $neighbour) {
                if ($vertex < $neighbour) {
                    $this->lay($vertex, $neighbour);
                }
            }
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
     * Захлопнуть открытое поле или открыть захлопнутое.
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
        $this->attach();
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
        [$rotation, $routes] = $this->straighten($rotation, $routes);
        ksort($rotation);
        [$from, $to] = $this->embedding->halfEdges($this->embedding->outer)[0];
        $route = $routes[min($from, $to).'-'.max($from, $to)];

        return new Harness(
            $rotation,
            $routes,
            array_values(array_diff(array_keys($rotation), array_keys($this->embedding->rotation))),
            [$from, $from < $to ? $route[1] : $route[count($route) - 2]],
        );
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
                if (isset($this->embedding->rotation[$node]) || count($rotation[$node]) !== 2) {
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

        if ($start === null) {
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
     * Подключить каждый хвост к той развилке веера, с которой дешевле.
     */
    private function attach(): void
    {
        do {
            $better = false;

            foreach ($this->fans as $vertex => $fans) {
                foreach ($fans as $number => $fan) {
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
            foreach ($this->embedding->rotation[$vertex] as $neighbour) {
                $edges[min($vertex, $neighbour).'-'.max($vertex, $neighbour)] = [min($vertex, $neighbour), max($vertex, $neighbour)];
            }
        }

        foreach (array_keys($edges) as $edge) {
            $this->count($this->routes[$edge], -1);
        }

        $change();

        foreach ($edges as [$a, $b]) {
            $this->lay($a, $b);
        }
    }

    private function lay(int $a, int $b): void
    {
        $route = $this->getRoute($a, $b);
        $this->routes[$a.'-'.$b] = $route;
        $this->count($route, 1);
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
