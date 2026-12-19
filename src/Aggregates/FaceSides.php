<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

use EugeneErg\Graphs\ValueObjects\DirectionGraph;

/**
 * Что уже заняли найденные грани ветви: стороны рёбер и углы у вершин.
 *
 * Правило «каждое ребро — ровно в двух гранях» ещё не делает набор граней
 * плоской укладкой. Грани могут склеиться и в проективную плоскость, если
 * не следить за направлением: на сфере две грани, сошедшиеся на ребре,
 * проходят его в разные стороны. Поэтому пройденная сторона ребра
 * запоминается, и следующая грань идёт по ребру только в свободную.
 *
 * Углы — то же у вершины. Грани вокруг вершины смыкаются в одно кольцо:
 * у вершины с четырьмя рёбрами нельзя замкнуть кольцо на двух, иначе она
 * становится точкой, в которой сходятся два конуса, а оставшимся рёбрам
 * негде лечь.
 */
final class FaceSides
{
    /** @var array<int, array<int, true>> пройденные стороны: откуда → куда */
    private array $sides = [];

    /** @var array<int, array<int, list<int>>> углы у вершины: сосед → соседи */
    private array $corners = [];

    /**
     * @param array<int, int> $degrees рёбер у вершины в этой ветви
     */
    public function __construct(private array $degrees)
    {
    }

    /**
     * Вершины ушли внутрь найденного обхода и разбираются отдельно:
     * у их соседей на этой арене рёбер стало меньше.
     *
     * @param int[] $vertexes
     */
    public function forget(array $vertexes, DirectionGraph $branch): void
    {
        $gone = array_flip($vertexes);

        foreach ($vertexes as $vertex) {
            foreach (array_keys($branch->getConnection($vertex) ?? []) as $neighbour) {
                if (! isset($gone[$neighbour]) && isset($this->degrees[$neighbour])) {
                    $this->degrees[$neighbour]--;
                }
            }
        }
    }

    /**
     * Можно ли грани пройти ребро от `$from` к `$to`.
     */
    public function isFree(int $from, int $to): bool
    {
        return ! isset($this->sides[$from][$to]);
    }

    /**
     * Можно ли грани пройти через вершину `$vertex` от соседа `$a` к `$b`.
     * Нельзя, если этот угол замыкает кольцо вокруг вершины раньше,
     * чем в него вошли все её рёбра.
     */
    public function isCornerFree(int $a, int $vertex, int $b): bool
    {
        $corners = $this->corners[$vertex] ?? [];

        if (! isset($corners[$a], $corners[$b])) {
            return true;
        }

        $previous = null;
        $current = $a;
        $count = 1;

        do {
            $next = null;

            foreach ($corners[$current] ?? [] as $neighbour) {
                if ($neighbour !== $previous) {
                    $next = $neighbour;

                    break;
                }
            }

            if ($next === null) {
                return true;
            }

            $previous = $current;
            $current = $next;
            $count++;
        } while ($current !== $b && $current !== $a);

        return $current === $b && $count === ($this->degrees[$vertex] ?? 0);
    }

    /**
     * Может ли грань пройти обход `$cycle` в его порядке: все стороны
     * свободны, и ни один угол не замыкает кольцо раньше времени.
     *
     * @param int[] $cycle
     */
    public function fits(array $cycle): bool
    {
        $cycle = array_values($cycle);
        $count = count($cycle);

        foreach ($cycle as $pos => $vertex) {
            $next = $cycle[($pos + 1) % $count];

            if (
                ! $this->isFree($vertex, $next)
                || ! $this->isCornerFree($cycle[($pos + $count - 1) % $count], $vertex, $next)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Грань прошла обход `$cycle` в его порядке.
     *
     * @param int[] $cycle
     */
    public function mark(array $cycle): void
    {
        $cycle = array_values($cycle);
        $count = count($cycle);

        foreach ($cycle as $pos => $vertex) {
            $previous = $cycle[($pos + $count - 1) % $count];
            $next = $cycle[($pos + 1) % $count];
            $this->sides[$vertex][$next] = true;
            $this->corners[$vertex][$previous][] = $next;
            $this->corners[$vertex][$next][] = $previous;
        }
    }
}
