<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

use Closure;

/**
 * Дыры собранной части ветви: то, что на сфере ещё не покрыто найденными
 * гранями. Собранная часть двусвязна — начинается с обхода, а каждая новая
 * грань дописывает к ней пути между её вершинами, — поэтому край каждой дыры
 * — простой цикл.
 *
 * Новая грань ложится в одну дыру и делит её: каждый новый путь грани
 * отрезает от дыры кусок между своими концами. Лечь в дыру грань может,
 * только если её вершины на краю идут по краю в том же порядке, что и по
 * самой грани, а её рёбра, уже служившие краем, — края этой же дыры. Иначе
 * грань легла бы через собранное, и набор граней склеился бы не в сферу.
 */
final class Holes
{
    /** @var list<list<int>> */
    private array $holes = [];

    /**
     * @param int[] $cycle
     */
    public function add(array $cycle): void
    {
        $this->holes[] = array_values($cycle);
    }

    /**
     * @return list<list<int>>
     */
    public function all(): array
    {
        return $this->holes;
    }

    public function isEmpty(): bool
    {
        return $this->holes === [];
    }

    /**
     * Положить грань в дыру и разделить дыру её новыми путями.
     *
     * @param int[] $cycle обход грани
     * @param array<int, bool> $known вершины собранной части до этой грани
     * @param Closure(int, int): bool $isBorder ребро уже служило краем
     */
    public function place(array $cycle, array $known, Closure $isBorder): bool
    {
        $cycle = array_values($cycle);

        foreach ($this->holes as $index => $hole) {
            foreach ([$cycle, array_reverse($cycle)] as $walk) {
                $parts = $this->split($hole, $walk, $known, $isBorder);

                if ($parts !== null) {
                    array_splice($this->holes, $index, 1, $parts);

                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Грань, которая сама и есть дыра: её обход совпадает с краем.
     *
     * @param int[] $cycle
     */
    public function close(array $cycle): bool
    {
        foreach ($this->holes as $index => $hole) {
            if ($this->isSameCycle($hole, array_values($cycle))) {
                array_splice($this->holes, $index, 1);

                return true;
            }
        }

        return false;
    }

    /**
     * Дыры, на краю которых лежат все эти вершины.
     *
     * @param int[] $vertexes
     * @return list<list<int>>
     */
    public function containing(array $vertexes): array
    {
        return array_values(array_filter(
            $this->holes,
            static fn (array $hole): bool => array_diff($vertexes, $hole) === [],
        ));
    }

    /**
     * Обход `$walk` идёт по краю дыры в ту же сторону: вершины собранной
     * части встречаются в нём в порядке края. Между соседними такими
     * вершинами грань идёт либо по ребру края, либо новым путём; новый путь
     * вместе с дугой края между теми же вершинами и есть новая дыра.
     *
     * @param list<int> $hole
     * @param list<int> $walk
     * @param array<int, bool> $known
     * @param Closure(int, int): bool $isBorder
     * @return list<list<int>>|null
     */
    private function split(array $hole, array $walk, array $known, Closure $isBorder): ?array
    {
        $positions = array_flip($hole);
        $count = count($walk);
        $length = count($hole);
        $stops = [];

        foreach ($walk as $index => $vertex) {
            if (isset($known[$vertex])) {
                if (! isset($positions[$vertex])) {
                    return null;
                }

                $stops[] = $index;
            }
        }

        if (count($stops) < 2) {
            return null;
        }

        // Вершины края идут по грани в порядке края: суммарно грань обходит
        // край ровно один раз.
        $turn = 0;
        $stopCount = count($stops);

        for ($i = 0; $i < $stopCount; $i++) {
            $from = $positions[$walk[$stops[$i]]];
            $to = $positions[$walk[$stops[($i + 1) % $stopCount]]];
            $turn += ($to - $from + $length) % $length;
        }

        if ($turn !== $length) {
            return null;
        }

        $parts = [];

        for ($i = 0; $i < $stopCount; $i++) {
            $start = $stops[$i];
            $end = $stops[($i + 1) % $stopCount];
            $from = $positions[$walk[$start]];
            $to = $positions[$walk[$end]];
            $inner = [];

            for ($j = ($start + 1) % $count; $j !== $end; $j = ($j + 1) % $count) {
                $inner[] = $walk[$j];
            }

            $arc = ($to - $from + $length) % $length;

            if ($inner === [] && $isBorder($walk[$start], $walk[$end])) {
                // Грань идёт по краю: это должно быть ребро именно этой дыры.
                if ($arc !== 1) {
                    return null;
                }

                continue;
            }

            // Новый путь: дыра — дуга края от начала до конца пути и сам путь
            // обратно.
            $part = [];

            for ($k = 0; $k <= $arc; $k++) {
                $part[] = $hole[($from + $k) % $length];
            }

            $parts[] = array_merge($part, array_reverse($inner));
        }

        return $parts;
    }

    /**
     * @param list<int> $a
     * @param list<int> $b
     */
    private function isSameCycle(array $a, array $b): bool
    {
        $count = count($a);

        if ($count !== count($b) || $count === 0) {
            return false;
        }

        $start = array_search($b[0], $a, true);

        if ($start === false) {
            return false;
        }

        $forward = true;
        $backward = true;

        for ($i = 0; $i < $count; $i++) {
            $forward = $forward && $a[($start + $i) % $count] === $b[$i];
            $backward = $backward && $a[($start - $i + $count) % $count] === $b[$i];
        }

        return $forward || $backward;
    }
}
