<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Непланарный граф отвергается, а не рисуется с пересечениями и не падает
 * где-то в построении (`RandomGraphs::nonPlanar`).
 *
 * Поиск граней ловил непланарность только тогда, когда упирался в тупик.
 * Часть графов проходила: грани сходились у каждой вершины и на каждом
 * ребре, но склеивались в проективную плоскость или тор: грань ложилась
 * поперёк уже собранной части (`Holes`).
 */
final class RandomNonPlanarGraphTest extends AbstractTestCase
{
    private const int COUNT = 400;

    /**
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphs')]
    public function testGraphIsRejected(array $connections): void
    {
        $this->expectException(NotPlanarGraphException::class);

        $this->getPlanarService()->connectionsToCoordinates($connections, new SliceAggregate(new ZeroSlice()));
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>}>
     */
    public static function getGraphs(): iterable
    {
        for ($seed = 0; $seed < self::COUNT; $seed++) {
            [$kind, $connections] = (new RandomGraphs($seed))->nonPlanar();

            yield sprintf('seed %d, %s, %d вершин', $seed, $kind, count($connections)) => [$connections];
        }
    }
}
