<?php

declare(strict_types=1);

namespace Tests;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Случайные плоские графы, детерминированные по seed.
 *
 * Фикстуры проверяют то, о чём уже догадались; случайные графы находят то,
 * о чём не догадались. Так нашлись три старые ошибки — дубли точек
 * сочленения, потерянные грани и общий цвет у соседних кусков, — и каждая
 * жила с 2024 года, потому что ни одна фикстура на неё не наступала.
 *
 * Каждый вид собран так, что плоский по построению: проверять планарность
 * генератору не нужно. Номера вершин перемешиваются — алгоритм не должен
 * зависеть от того, в каком порядке граф строили.
 */
final readonly class RandomGraphs
{
    private const array KINDS = ['stacked', 'stacked_drop', 'outer', 'tree', 'grid', 'subdiv', 'union', 'hang'];

    private Randomizer $random;

    public function __construct(int $seed)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    /**
     * @return array{string, array<int, array<int, true>>} вид и связи
     */
    public function planar(): array
    {
        $kind = self::KINDS[$this->random->getInt(0, count(self::KINDS) - 1)];
        $size = $this->random->getInt(4, 22);

        [$count, $edges] = match ($kind) {
            'stacked' => $this->stacked($size),
            'stacked_drop' => $this->drop($this->stacked($size), [0.15, 0.3, 0.5][$this->random->getInt(0, 2)]),
            'outer' => $this->outerplanar($size),
            'tree' => $this->tree($size),
            'grid' => $this->drop($this->grid($this->random->getInt(2, 5), $this->random->getInt(2, 5)), [0, 0.1, 0.25][$this->random->getInt(0, 2)]),
            'subdiv' => $this->subdivide($this->stacked($this->random->getInt(4, 10)), $this->random->getInt(1, 8)),
            'union' => $this->union($this->stacked($this->random->getInt(3, 9)), $this->outerplanar($this->random->getInt(3, 9))),
            'hang' => $this->hangTrees($this->stacked($this->random->getInt(4, 10)), $this->random->getInt(1, 8)),
        };

        return [$kind, $this->relabel($count, $edges)];
    }

    /**
     * Заведомо непланарный граф: подразбиение K5 или K3,3, к которому
     * подвешены деревья; плоская триангуляция с одним лишним ребром
     * (рёбер `3V − 5`, а у плоского не больше `3V − 6`); или такое
     * подразбиение рядом с плоским куском.
     *
     * @return array{string, array<int, array<int, true>>} вид и связи
     */
    public function nonPlanar(): array
    {
        $kind = ['k5', 'k33', 'stacked_plus', 'union'][$this->random->getInt(0, 3)];

        [$count, $edges] = match ($kind) {
            'k5' => $this->hangTrees($this->subdivide($this->complete(5), $this->random->getInt(0, 8)), $this->random->getInt(0, 3)),
            'k33' => $this->hangTrees($this->subdivide($this->bipartite(), $this->random->getInt(0, 8)), $this->random->getInt(0, 3)),
            'stacked_plus' => $this->addMissing($this->stacked($this->random->getInt(5, 16))),
            'union' => $this->union($this->stacked($this->random->getInt(3, 9)), $this->subdivide($this->complete(5), $this->random->getInt(0, 4))),
        };

        return [$kind, $this->relabel($count, $edges)];
    }

    /**
     * Самое неудобное для укладки: куски, которые держатся за остальное двумя
     * соединёнными вершинами, один в другом. Именно их Татт с равными весами
     * сжимал до точности чисел.
     *
     * @return array<int, array<int, true>>
     */
    public function nested(int $steps): array
    {
        $edges = [];
        $this->add($edges, 0, 1);
        $this->add($edges, 1, 2);
        $this->add($edges, 0, 2);
        $count = 3;

        for ($step = 0; $step < $steps; $step++) {
            // Половина — на последние рёбра: так вложения выходят глубже.
            $places = array_values($edges);
            $from = $this->random->getInt(0, 1) === 0 ? 0 : max(0, count($places) - 4);
            [$a, $b] = $places[$this->random->getInt($from, count($places) - 1)];
            $kind = $this->random->getInt(0, 2);
            $this->add($edges, $a, $count);
            $last = $kind === 0 ? $count : $count + 1;

            if ($kind > 0) {
                $this->add($edges, $count, $last);
            }

            if ($kind === 2) {
                $this->add($edges, $a, $last);
                $this->add($edges, $count, $b);
            }

            $this->add($edges, $last, $b);
            $count = $last + 1;
        }

        return $this->relabel($count, $edges);
    }

    /**
     * @return array{int, array<string, array{int, int}>}
     */
    private function complete(int $count): array
    {
        $edges = [];

        for ($a = 0; $a < $count; $a++) {
            for ($b = $a + 1; $b < $count; $b++) {
                $this->add($edges, $a, $b);
            }
        }

        return [$count, $edges];
    }

    /**
     * K3,3: три дома и три колодца.
     *
     * @return array{int, array<string, array{int, int}>}
     */
    private function bipartite(): array
    {
        $edges = [];

        foreach ([0, 1, 2] as $a) {
            foreach ([3, 4, 5] as $b) {
                $this->add($edges, $a, $b);
            }
        }

        return [6, $edges];
    }

    /**
     * Добавить одно ребро, которого в графе нет.
     *
     * @param array{int, array<string, array{int, int}>} $graph
     *
     * @return array{int, array<string, array{int, int}>}
     */
    private function addMissing(array $graph): array
    {
        [$count, $edges] = $graph;
        $missing = [];

        for ($a = 0; $a < $count; $a++) {
            for ($b = $a + 1; $b < $count; $b++) {
                if (! isset($edges[$a.'-'.$b])) {
                    $missing[] = [$a, $b];
                }
            }
        }

        [$a, $b] = $missing[$this->random->getInt(0, count($missing) - 1)];
        $this->add($edges, $a, $b);

        return [$count, $edges];
    }

    /**
     * Стопочная триангуляция: новая вершина садится в случайную грань,
     * внешняя тоже считается. Рёбер ровно 3V − 6 — плотнее плоский не бывает.
     *
     * @return array{int, array<string, array{int, int}>}
     */
    private function stacked(int $count): array
    {
        $edges = [];
        $this->add($edges, 0, 1);
        $this->add($edges, 1, 2);
        $this->add($edges, 0, 2);
        $faces = [[0, 1, 2], [0, 1, 2]];

        for ($vertex = 3; $vertex < $count; $vertex++) {
            $index = $this->random->getInt(0, count($faces) - 1);
            [$a, $b, $c] = $faces[$index];
            array_splice($faces, $index, 1);
            $this->add($edges, $a, $vertex);
            $this->add($edges, $b, $vertex);
            $this->add($edges, $c, $vertex);
            array_push($faces, [$a, $b, $vertex], [$b, $c, $vertex], [$a, $c, $vertex]);
        }

        return [max($count, 3), $edges];
    }

    /**
     * Цикл с непересекающимися хордами: все вершины на внешней грани.
     *
     * @return array{int, array<string, array{int, int}>}
     */
    private function outerplanar(int $count): array
    {
        $edges = [];

        for ($vertex = 0; $vertex < $count; $vertex++) {
            $this->add($edges, $vertex, ($vertex + 1) % $count);
        }

        $chords = [];

        for ($try = $this->random->getInt(0, $count - 1); $try > 0; $try--) {
            $a = $this->random->getInt(0, $count - 1);
            $b = $this->random->getInt(0, $count - 1);
            [$a, $b] = [min($a, $b), max($a, $b)];

            if ($b - $a < 2 || ($a === 0 && $b === $count - 1)) {
                continue;
            }

            foreach ($chords as [$c, $d]) {
                if (($a < $c && $c < $b && $b < $d) || ($c < $a && $a < $d && $d < $b)) {
                    continue 2;
                }
            }

            $chords[] = [$a, $b];
            $this->add($edges, $a, $b);
        }

        return [$count, $edges];
    }

    /**
     * @return array{int, array<string, array{int, int}>}
     */
    private function tree(int $count): array
    {
        $edges = [];

        for ($vertex = 1; $vertex < $count; $vertex++) {
            $this->add($edges, $vertex, $this->random->getInt(0, $vertex - 1));
        }

        return [$count, $edges];
    }

    /**
     * @return array{int, array<string, array{int, int}>}
     */
    private function grid(int $width, int $height): array
    {
        $edges = [];

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $vertex = $y * $width + $x;

                if ($x + 1 < $width) {
                    $this->add($edges, $vertex, $vertex + 1);
                }

                if ($y + 1 < $height) {
                    $this->add($edges, $vertex, $vertex + $width);
                }
            }
        }

        return [$width * $height, $edges];
    }

    /**
     * Выкинуть часть рёбер: граф может развалиться на куски и обрасти
     * висячими вершинами — так и задумано.
     *
     * @param array{int, array<string, array{int, int}>} $graph
     *
     * @return array{int, array<string, array{int, int}>}
     */
    private function drop(array $graph, float $chance): array
    {
        [$count, $edges] = $graph;

        return [$count, array_filter($edges, fn (): bool => $this->random->nextFloat() >= $chance)];
    }

    /**
     * Поделить рёбра новыми вершинами.
     *
     * @param array{int, array<string, array{int, int}>} $graph
     *
     * @return array{int, array<string, array{int, int}>}
     */
    private function subdivide(array $graph, int $times): array
    {
        [$count, $edges] = $graph;

        for (; $times > 0 && $edges !== []; $times--) {
            ksort($edges);
            $key = array_keys($edges)[$this->random->getInt(0, count($edges) - 1)];
            [$a, $b] = $edges[$key];
            unset($edges[$key]);
            $this->add($edges, $a, $count);
            $this->add($edges, $count, $b);
            $count++;
        }

        return [$count, $edges];
    }

    /**
     * Два графа рядом, без общих вершин.
     *
     * @param array{int, array<string, array{int, int}>} $first
     * @param array{int, array<string, array{int, int}>} $second
     *
     * @return array{int, array<string, array{int, int}>}
     */
    private function union(array $first, array $second): array
    {
        [$count, $edges] = $first;

        foreach ($second[1] as [$a, $b]) {
            $this->add($edges, $a + $count, $b + $count);
        }

        return [$count + $second[0], $edges];
    }

    /**
     * Подвесить к графу деревья: точки сочленения и односвязные куски.
     *
     * @param array{int, array<string, array{int, int}>} $graph
     *
     * @return array{int, array<string, array{int, int}>}
     */
    private function hangTrees(array $graph, int $times): array
    {
        [$count, $edges] = $graph;

        for (; $times > 0; $times--) {
            $this->add($edges, $count, $this->random->getInt(0, $count - 1));
            $count++;
        }

        return [$count, $edges];
    }

    /**
     * Перемешать номера и собрать матрицу смежности. Вершины, оставшиеся
     * без рёбер, остаются в графе одиночками.
     *
     * @param array<string, array{int, int}> $edges
     *
     * @return array<int, array<int, true>>
     */
    private function relabel(int $count, array $edges): array
    {
        $order = $this->random->shuffleArray(range(0, $count - 1));
        $connections = array_fill(0, $count, []);

        foreach ($edges as [$a, $b]) {
            $connections[$order[$a]][$order[$b]] = true;
            $connections[$order[$b]][$order[$a]] = true;
        }

        return $connections;
    }

    /**
     * @param array<string, array{int, int}> $edges
     */
    private function add(array &$edges, int $a, int $b): void
    {
        [$a, $b] = [min($a, $b), max($a, $b)];
        $edges[$a.'-'.$b] = [$a, $b];
    }
}
