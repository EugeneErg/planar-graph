<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\Holes;

/**
 * Дыры собранной части: грань ложится в одну и делит её.
 */
final class HolesTest extends AbstractTestCase
{
    /**
     * Дыра — шестиугольник 0…5. Грань 0-1-2 + хорда 2-0 идёт по краю
     * 0-1, 1-2 и хордой обратно: от дыры остаётся 0-2-3-4-5.
     */
    public function testChordCutsOffTheRest(): void
    {
        $holes = new Holes();
        $holes->add([0, 1, 2, 3, 4, 5]);

        self::assertTrue($holes->place([0, 1, 2], array_fill_keys(range(0, 5), true), self::border([0, 1, 2, 3, 4, 5])));
        self::assertSame([[2, 3, 4, 5, 0]], $holes->all());
    }

    /**
     * Новый путь через новую вершину 6 от 1 до 4 делит дыру на две.
     */
    public function testNewPathSplitsTheHoleInTwo(): void
    {
        $holes = new Holes();
        $holes->add([0, 1, 2, 3, 4, 5]);

        self::assertTrue($holes->place([1, 2, 3, 4, 6], array_fill_keys(range(0, 5), true), self::border([0, 1, 2, 3, 4, 5])));
        self::assertSame([[4, 5, 0, 1, 6]], $holes->all());
    }

    /**
     * Грань, вершины которой идут по краю не в его порядке, легла бы
     * поперёк собранного.
     */
    public function testFaceAcrossTheHoleDoesNotFit(): void
    {
        $holes = new Holes();
        $holes->add([0, 1, 2, 3, 4, 5]);

        self::assertFalse($holes->place([0, 3, 1, 4], array_fill_keys(range(0, 5), true), self::border([0, 1, 2, 3, 4, 5])));
        self::assertSame([[0, 1, 2, 3, 4, 5]], $holes->all());
    }

    /**
     * Две дыры с общими вершинами 0 и 3: грань от вершины одной дыры
     * к вершине другой не ложится ни в одну.
     */
    public function testFaceCannotJoinTwoHoles(): void
    {
        $holes = new Holes();
        $holes->add([0, 1, 2, 3]);
        $holes->add([3, 4, 5, 0]);

        self::assertFalse($holes->place([1, 6, 4], array_fill_keys(range(0, 5), true), self::border([0, 1, 2, 3, 4, 5])));
    }

    public function testLastFaceClosesTheHole(): void
    {
        $holes = new Holes();
        $holes->add([0, 1, 2, 3]);

        self::assertFalse($holes->close([0, 2, 1, 3]));
        self::assertTrue($holes->close([2, 1, 0, 3]));
        self::assertTrue($holes->isEmpty());
    }

    /**
     * @param int[] $cycle
     *
     * @return \Closure(int, int): bool
     */
    private static function border(array $cycle): \Closure
    {
        $edges = [];
        $count = count($cycle);

        foreach ($cycle as $index => $vertex) {
            $next = $cycle[($index + 1) % $count];
            $edges[min($vertex, $next).'-'.max($vertex, $next)] = true;
        }

        return static fn (int $a, int $b): bool => isset($edges[min($a, $b).'-'.max($a, $b)]);
    }
}
