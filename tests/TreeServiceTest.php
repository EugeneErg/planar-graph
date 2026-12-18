<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\ArticulationVertexesAggregate;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\ValueObjects\DirectionGraph;
use EugeneErg\Graphs\ValueObjects\GraphInterface;
use PHPUnit\Framework\Attributes\DataProvider;

final class TreeServiceTest extends AbstractTestCase
{
    /**
     *  @throws InvalidConnectionException
     *  @throws InvalidVertexValueException
     *
     * @param array<int, array<int, true>> $connections
     * @param list<array<int, array<int, true>>> $expectedBranches
     */
    #[DataProvider('getFromConnectionGraphSuccessData')]
    public function testFromConnectionGraphSuccess(
        array $connections,
        array $expectedBranches,
        DirectionGraph $expectedTreeConnections,
    ): void {
        $graphService = $this->getGraphService();
        $graph = $graphService->createFromConnections($connections);
        $articulationVertexesAggregate = new ArticulationVertexesAggregate($graph);
        $expectedConnections = self::changeValue(
            $expectedBranches,
            fn (array $branch) => $graphService->createFromConnections($branch),
        );

        $actual = $this->getTreeService()->fromConnectionGraph($articulationVertexesAggregate);

        self::assertEquals($graph, $actual->graph);
        self::assertEquals(
            self::changeValue($expectedConnections, fn (GraphInterface $branch) => self::graphToMatrix($branch)),
            self::changeValue($actual->branches, fn (GraphInterface $branch) => self::graphToMatrix($branch)),
        );
        self::assertEquals($expectedTreeConnections, $actual->connections);
    }

    /**
     * @return list<array{array<int, array<int, true>>, list<array<int, array<int, true>>>, DirectionGraph}>
     */
    public static function getFromConnectionGraphSuccessData(): array
    {
        return [
            [
                self::getThreeLines(),
                [
                    [
                        0 => [1 => true],
                        1 => [0 => true],
                    ],
                    [
                        1 => [2 => true],
                        2 => [1 => true],
                    ],
                    [
                        2 => [3 => true],
                        3 => [2 => true],
                    ],
                ],
                new DirectionGraph([
                    0 => [1 => 1],
                    1 => [0 => 1, 2 => 2],
                    2 => [1 => 2],
                ], [0, 1, 2]),
            ],
        ];
    }

    /**
     * Ветви — ровно двусвязные компоненты графа: у дерева каждая ветвь —
     * одно ребро. Ни лишних вершин, ни ветвей, которых в графе нет.
     *
     * @param array<int, array<int, true>> $connections
     * @param list<list<int>> $expected вершины каждой ветви, по возрастанию
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    #[DataProvider('getBranchesData')]
    public function testBranchesAreBiconnectedComponents(array $connections, array $expected): void
    {
        $graph = $this->getGraphService()->createFromConnections($connections);
        $tree = $this->getTreeService()->fromConnectionGraph(new ArticulationVertexesAggregate($graph));
        $actual = [];

        foreach ($tree->branches as $branch) {
            $vertexes = $branch->getVertexes();
            sort($vertexes);
            $actual[] = $vertexes;
        }

        sort($actual);

        self::assertSame($expected, $actual);
    }

    /**
     * @return array<string, array{array<int, array<int, true>>, list<list<int>>}>
     */
    public static function getBranchesData(): array
    {
        return [
            'звезда с хвостом' => [self::getStarWithTail(), [[0, 3], [1, 5], [2, 5], [3, 5], [4, 5]]],
            'развилка' => [self::getForkedTree(), [[0, 5], [0, 6], [1, 5], [2, 4], [2, 5], [3, 4]]],
        ];
    }
}
