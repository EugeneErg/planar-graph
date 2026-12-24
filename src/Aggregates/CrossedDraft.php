<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

/**
 * Укладка, в которую по одному вставляют рёбра через чужие. На месте
 * пересечения встаёт невидимая вершина с четырьмя соседями.
 *
 * Два ребра пересекаются не больше раза, а рёбра с общим концом — никогда:
 * иначе их можно было бы распутать, и рисунок врал бы о сложности графа.
 */
final class CrossedDraft
{
    /** @var array<string, non-empty-list<int>> ребро => вершины от конца к концу через пересечения */
    private array $chains = [];

    /** @var array<int, array<int, string>> кусок ребра в обе стороны => чьё это ребро */
    private array $owners = [];

    /**
     * @param array<int, list<int>> $rotation соседи против часовой стрелки
     * @param int $next номер первого пересечения: он и все больше него свободны
     */
    public function __construct(private array $rotation, private int $next)
    {
        foreach ($rotation as $vertex => $around) {
            foreach ($around as $neighbour) {
                if ($vertex < $neighbour) {
                    $this->setChain($vertex.'-'.$neighbour, [$vertex, $neighbour]);
                }
            }
        }
    }

    /**
     * @return array<int, list<int>>
     */
    public function rotation(): array
    {
        return $this->rotation;
    }

    /**
     * @return array<string, non-empty-list<int>>
     */
    public function chains(): array
    {
        return $this->chains;
    }

    public function countCrossings(string $edge): int
    {
        return count($this->chains[$edge]) - 2;
    }

    /**
     * Вставить ребро так, чтобы пересечь как можно меньше чужих: кратчайший
     * путь по полям от одного конца до другого.
     *
     * @return bool false, если такого пути нет
     */
    public function insert(int $a, int $b): bool
    {
        [$left, $faces] = $this->getFaces();
        $target = [];

        foreach ($this->rotation[$b] as $neighbour) {
            $target[$left[$b][$neighbour]] ??= $neighbour;
        }

        // Поле => [из какого поля, через какой кусок]; для первых — угол у вершины a.
        $previous = [];
        $corners = [];
        $queue = [];

        foreach ($this->rotation[$a] as $neighbour) {
            $face = $left[$a][$neighbour];

            if (! isset($corners[$face])) {
                $corners[$face] = $neighbour;
                $queue[] = $face;
            }
        }

        $last = null;

        for ($i = 0; $i < count($queue); $i++) {
            $face = $queue[$i];

            if (isset($target[$face])) {
                $last = $face;

                break;
            }

            $crossed = [];

            for ($current = $face; isset($previous[$current]); $current = $previous[$current][0]) {
                $crossed[$this->owners[$previous[$current][1]][$previous[$current][2]]] = true;
            }

            foreach ($faces[$face] as [$x, $y]) {
                $owner = $this->owners[$x][$y];
                $beyond = $left[$y][$x];

                if (isset($corners[$beyond]) || isset($previous[$beyond]) || isset($crossed[$owner]) || $this->hasEnd($owner, $a, $b)) {
                    continue;
                }

                $previous[$beyond] = [$face, $x, $y];
                $queue[] = $beyond;
            }
        }

        if ($last === null) {
            return false;
        }

        $cuts = [];

        for ($face = $last; isset($previous[$face]); $face = $previous[$face][0]) {
            array_unshift($cuts, [$previous[$face][1], $previous[$face][2]]);
        }

        $this->lay($a, $b, $corners[$face], $target[$last], $cuts);

        return true;
    }

    /**
     * Снять ребро: пересечения на нём исчезают, пересечённые рёбра срастаются.
     */
    public function remove(string $edge): void
    {
        $chain = $this->chains[$edge];
        $count = count($chain);
        $this->unsetChain($edge);

        for ($i = 0; $i < $count; $i++) {
            $around = array_filter(
                $this->rotation[$chain[$i]],
                static fn (int $neighbour): bool => $neighbour !== ($chain[$i - 1] ?? null) && $neighbour !== ($chain[$i + 1] ?? null),
            );

            if ($i === 0 || $i === $count - 1) {
                $this->rotation[$chain[$i]] = array_values($around);

                continue;
            }

            [$x, $y] = array_values($around);
            $other = $this->owners[$x][$chain[$i]];
            $rest = $this->chains[$other];
            $this->unsetChain($other);
            $this->replace($x, $chain[$i], $y);
            $this->replace($y, $chain[$i], $x);
            unset($this->rotation[$chain[$i]]);
            // Концы ребра — настоящие вершины, пропадает только середина.
            $this->setChain($other, [
                $rest[0],
                ...array_filter(array_slice($rest, 1), static fn (int $vertex): bool => $vertex !== $chain[$i]),
            ]);
        }
    }

    /**
     * @param int $cornerA сосед, за которым против часовой стрелки ребро выходит из a
     * @param list<array{int, int}> $cuts пересекаемые куски: слева от каждого — поле, откуда приходим
     */
    private function lay(int $a, int $b, int $cornerA, int $cornerB, array $cuts): void
    {
        $chain = [$a];

        foreach ($cuts as [$x, $y]) {
            $node = $this->next++;
            $chain[] = $node;
            $owner = $this->owners[$x][$y];
            $rest = $this->chains[$owner];
            $this->unsetChain($owner);
            $this->replace($x, $y, $node);
            $this->replace($y, $x, $node);
            $place = (int) array_search($x, $rest, true);

            if (($rest[$place + 1] ?? null) !== $y) {
                $place--;
            }

            array_splice($rest, $place + 1, 0, [$node]);
            $this->rotation[$node] = [$y, $x];
            $this->setChain($owner, $rest);
        }

        $chain[] = $b;

        foreach (array_keys($cuts) as $index) {
            // Приходим слева от x → y, уходим направо.
            $around = $this->rotation[$chain[$index + 1]];
            $this->rotation[$chain[$index + 1]] = [$around[0], $chain[$index], $around[1], $chain[$index + 2]];
        }

        $this->insertAfter($a, $cornerA, $chain[1]);
        $this->insertAfter($b, $cornerB, $chain[count($chain) - 2]);
        $this->setChain($a.'-'.$b, $chain);
    }

    private function insertAfter(int $vertex, int $corner, int $new): void
    {
        // Рёбра с общим концом не пересекаются, поэтому сосед в углу
        // остался прежним.
        array_splice($this->rotation[$vertex], (int) array_search($corner, $this->rotation[$vertex], true) + 1, 0, [$new]);
    }

    private function replace(int $vertex, int $from, int $to): void
    {
        $this->rotation[$vertex] = array_map(static fn (int $other): int => $other === $from ? $to : $other, $this->rotation[$vertex]);
    }

    private function hasEnd(string $edge, int $a, int $b): bool
    {
        $chain = $this->chains[$edge];

        return array_intersect([$chain[0], $chain[count($chain) - 1]], [$a, $b]) !== [];
    }

    /**
     * @param non-empty-list<int> $chain
     */
    private function setChain(string $edge, array $chain): void
    {
        $this->chains[$edge] = $chain;

        for ($i = 1; $i < count($chain); $i++) {
            $this->owners[$chain[$i - 1]][$chain[$i]] = $edge;
            $this->owners[$chain[$i]][$chain[$i - 1]] = $edge;
        }
    }

    private function unsetChain(string $edge): void
    {
        $chain = $this->chains[$edge];
        unset($this->chains[$edge]);

        for ($i = 1; $i < count($chain); $i++) {
            unset($this->owners[$chain[$i - 1]][$chain[$i]], $this->owners[$chain[$i]][$chain[$i - 1]]);
        }
    }

    /**
     * @return array{array<int, array<int, int>>, list<list<array{int, int}>>} полуребро => поле слева; поля как полурёбра
     */
    private function getFaces(): array
    {
        $position = array_map(array_flip(...), $this->rotation);
        $left = [];
        $faces = [];

        foreach ($this->rotation as $start => $around) {
            foreach ($around as $neighbour) {
                if (isset($left[$start][$neighbour])) {
                    continue;
                }

                [$a, $b] = [$start, $neighbour];
                $walk = [];

                while (! isset($left[$a][$b])) {
                    $left[$a][$b] = count($faces);
                    $walk[] = [$a, $b];
                    $next = $this->rotation[$b];
                    [$a, $b] = [$b, $next[($position[$b][$a] - 1 + count($next)) % count($next)]];
                }

                $faces[] = $walk;
            }
        }

        return [$left, $faces];
    }
}
