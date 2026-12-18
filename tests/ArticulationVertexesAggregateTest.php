<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\ArticulationVertexesAggregate;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use PHPUnit\Framework\Attributes\DataProvider;

final class ArticulationVertexesAggregateTest extends AbstractTestCase
{
    /**
     *  @throws InvalidConnectionException
     *  @throws InvalidVertexValueException
     *
     * @param array<int, array<int, true>> $connections
     * @param int[] $expected
     */
    #[DataProvider('getArticulationVertexesSuccessData')]
    public function testGetArticulationVertexesSuccess(array $connections, array $expected): void
    {
        $graph = $this->getGraphService()->createFromConnections($connections);

        $actual = (new ArticulationVertexesAggregate($graph))->articulationVertexes;
        sort($actual);

        self::assertEquals($expected, $actual);
    }

    /**
     * @return array<string, array{array<int, array<int, true>>, int[]}>
     */
    public static function getArticulationVertexesSuccessData(): array
    {
        return [
            'triangle' => [
                self::getSimpleTriangle(),
                [],
            ],
            'line' => [
                self::getLine(),
                [],
            ],
            'three connected lines' => [
                self::getThreeLines(),
                [1, 2],
            ],
            // На вершине 5 висят три ветви: условие Тарьяна срабатывает
            // трижды, а записать её надо один раз.
            'star with a tail' => [
                self::getStarWithTail(),
                [3, 5],
            ],
        ];
    }
}
