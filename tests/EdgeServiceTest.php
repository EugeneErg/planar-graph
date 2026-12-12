<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\TreeEdge;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;

final class EdgeServiceTest extends AbstractTestCase
{
    /**
     * @param int[] $expected
     */
    #[DataProvider('getGetPartEdgeData')]
    public function testGetPartEdge(int $offset, bool $count, array $expected): void
    {
        $actual = $this->getEdgeService()->getPartEdge(new Edge([1, 2, 3, 4, 5]), $offset, $count ? 3 : -3);

        $this->assertEquals($expected, $actual);
    }

    /**
     * @param array<int, array<int, true>> $branch
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws Exception
     */
    #[DataProvider('getSplitOnTreeEdgesData')]
    public function testSplitOnTreeEdges(array $branch, TreeEdge $expected): void
    {
        $graph = $this->getGraphService()->graphToDirection($this->getGraphService()->createFromConnections($branch));

        $actual = $this->getEdgeService()->splitOnTreeEdges($graph, new SliceAggregate(new ZeroSlice()));

        $this->assertEquals($expected, $actual);
    }

    /**
     * @param array<int, array<int, true>> $branch
     * @param int[] $expected
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    #[DataProvider('getFindShortEdgeData')]
    public function testFindShortEdge(array $branch, int $vertexA, int $vertexB, array $expected): void
    {
        $graph = $this->getGraphService()->graphToDirection($this->getGraphService()->createFromConnections($branch));
        $true = true;

        $actual = $this->runPrivateMethod([$this->getEdgeService(), 'findShortEdge'], $graph, $vertexA, $vertexB, $true);

        self::assertEquals($expected, $actual);
    }

    /**
     * @param array<int, array<int, true>> $branch
     * @param int[] $expected
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    #[DataProvider('getFindShortPathData')]
    public function testFindShortPath(array $branch, int $vertexA, int $vertexB, array $expected): void
    {
        $graph = $this->getGraphService()->graphToDirection($this->getGraphService()->createFromConnections($branch));

        $actual = $this->runPrivateMethod([$this->getEdgeService(), 'findShortPath'], $graph, $vertexA, $vertexB);

        self::assertEquals($expected, $actual);
    }

    /**
     * @param array<int, array<int, true>> $branch
     * @param int[] $path
     * @param array<int, bool> $outerVertexes
     * @param int[] $expected
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    #[DataProvider('getGetInnerVertexesData')]
    public function testGetInnerVertexes(array $branch, array $path, array $outerVertexes, array $expected): void
    {
        $graph = $this->getGraphService()->graphToDirection($this->getGraphService()->createFromConnections($branch));
        $slice = new SliceAggregate(new ZeroSlice());

        $actual = $this->runPrivateMethod(
            [$this->getEdgeService(), 'getInnerVertexes'],
            $graph,
            $path,
            $outerVertexes,
            $slice,
        );

        self::assertEquals($expected, $actual);
    }

    /**
     * @param int[] $path
     * @param array<int, array<int, int>> $expected
     */
    #[DataProvider('getPathToConnectionsData')]
    public function testPathToConnections(array $path, array $expected): void
    {
        $actual = $this->runPrivateMethod([$this->getEdgeService(), 'pathToConnections'], $path);

        self::assertEquals($expected, $actual);
    }

    /**
     * @param int[] $path
     * @param array<int, array<int, true>> $branch
     * @param array<int, array<int, int>> $expected
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    #[DataProvider('getPathToOuterConnectionData')]
    public function testPathToOuterConnection(array $path, array $branch, array $expected): void
    {
        $graph = $this->getGraphService()->graphToDirection($this->getGraphService()->createFromConnections($branch));

        $actual = $this->runPrivateMethod([$this->getEdgeService(), 'pathToOuterConnection'], $path, $graph);

        self::assertEquals($expected, $actual);
    }

    /**
     * @param int[] $vertexes
     * @param array<int, array<int, true>> $branch
     * @param array<int, array<int, null>> $expected
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    #[DataProvider('getDisconnectVertexesData')]
    public function testDisconnectVertexes(array $vertexes, array $branch, array $expected): void
    {
        $graph = $this->getGraphService()->graphToDirection($this->getGraphService()->createFromConnections($branch));

        $actual = $this->runPrivateMethod([$this->getEdgeService(), 'disconnectVertexes'], $vertexes, $graph);

        self::assertEquals($expected, $actual);
    }

    /**
     * @return list<array{array<int, array<int, true>>, TreeEdge}>
     */
    public static function getSplitOnTreeEdgesData(): array
    {
        return [
            [
                self::getRectangle(),
                new TreeEdge(new Edge([0, 3, 2, 1]), [
                    new TreeEdge(new Edge([0, 3, 2, 1])),
                ]),
            ],
            [
                self::getTriangleInTriangle(),
                new TreeEdge(new Edge([1, 4, 5, 2]), [
                    new TreeEdge(new Edge([0, 2, 1])),
                    new TreeEdge(new Edge([0, 1, 4, 3])),
                    new TreeEdge(new Edge([2, 0, 3, 5])),
                    new TreeEdge(new Edge([4, 3, 5])),
                ]),
            ],
            [
                self::getTriangleInTriangleInTriangle(),
                new TreeEdge(new Edge([1, 4, 5, 2]), [
                    new TreeEdge(new Edge([0, 2, 1])),
                    new TreeEdge(new Edge([0, 1, 4, 3])),
                    new TreeEdge(new Edge([2, 0, 3, 5])),
                    new TreeEdge(new Edge([4, 3, 5]), [
                        new TreeEdge(new Edge([4, 3, 6, 7])),
                        new TreeEdge(new Edge([5, 4, 7, 8])),
                        new TreeEdge(new Edge([6, 7, 8])),
                        new TreeEdge(new Edge([3, 6, 8, 5])),
                    ]),
                ]),
            ],
        ];
    }

    /**
     * @return list<array{array<int, array<int, true>>, int, int, int[]}>
     */
    public static function getFindShortEdgeData(): array
    {
        return [
            [
                self::getTriangleInTriangle(),
                0,
                1,
                [0, 2, 1],
            ],
            [
                self::getTriangleInTriangleInTriangle(),
                2,
                5,
                [2, 0, 3, 5],
            ],
        ];
    }

    /**
     * @return list<array{array<int, array<int, true>>, int, int, int[]}>
     */
    public static function getFindShortPathData(): array
    {
        return [
            [
                self::getTriangleInTriangle(),
                0,
                4,
                [0, 3, 4],
            ],
            [
                self::getTriangleInTriangleInTriangle(),
                2,
                8,
                [2, 5, 8],
            ],
        ];
    }

    /**
     * @return list<array{array<int, array<int, true>>, int[], array<int, bool>, int[]}>
     */
    public static function getGetInnerVertexesData(): array
    {
        return [
            [
                self::getTriangleInTriangleInTriangle(),
                [3, 4, 5],
                [0 => true],
                [6, 7, 8],
            ],
        ];
    }

    /**
     * @return list<array{int[], array<int, array<int, int>>}>
     */
    public static function getPathToConnectionsData(): array
    {
        return [
            [
                [0, 1, 2],
                [
                    0 => [2 => 2],
                    1 => [0 => 2],
                    2 => [1 => 2],
                ],
            ],
        ];
    }

    /**
     * @return list<array{int[], array<int, array<int, true>>, array<int, array<int, int>>}>
     */
    public static function getPathToOuterConnectionData(): array
    {
        return [
            [
                [0, 1, 2],
                self::getTriangleInTriangle(),
                [
                    0 => [2 => 2],
                    1 => [0 => 2],
                    2 => [1 => 2],
                ],
            ],
        ];
    }

    /**
     * @return list<array{int[], array<int, array<int, true>>, array<int, array<int, null>>}>
     */
    public static function getDisconnectVertexesData(): array
    {
        return [
            [
                [1],
                self::getRectangle(),
                [
                    1 => [0 => null, 2 => null],
                ],
            ],
            [
                [1, 2],
                self::getRectangle(),
                [
                    1 => [0 => null, 2 => null],
                    2 => [1 => null, 3 => null],
                ],
            ],
            [
                [0, 1, 2],
                self::getTriangleInTriangle(),
                [
                    0 => [1 => null, 2 => null, 3 => null],
                    1 => [0 => null, 2 => null, 4 => null],
                    2 => [0 => null, 1 => null, 5 => null],
                ],
            ],
        ];
    }

    /**
     * @return list<array{int, bool, int[]}>
     */
    public static function getGetPartEdgeData(): array
    {
        return [
            [
                0,
                true,
                [1, 2, 3],
            ],
            [
                1,
                true,
                [2, 3, 4],
            ],
            [
                2,
                true,
                [3, 4, 5],
            ],
            [
                3,
                true,
                [4, 5, 1],
            ],
            [
                4,
                true,
                [5, 1, 2],
            ],
            [
                0,
                false,
                [1, 5, 4],
            ],
            [
                1,
                false,
                [2, 1, 5],
            ],
            [
                2,
                false,
                [3, 2, 1],
            ],
            [
                3,
                false,
                [4, 3, 2],
            ],
            [
                4,
                false,
                [5, 4, 3],
            ],
        ];
    }
}
