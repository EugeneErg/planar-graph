<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\ValueObjects\GraphInterface;
use EugeneErg\Graphs\ValueObjects\Intersection;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use PHPUnit\Framework\Attributes\DataProvider;

final class IntersectionServiceTest extends AbstractTestCase
{
    /**
     * @param array<int, array<int, true>> $branch
     * @param int[] $path
     * @param array<int, bool> $outerVertexes
     * @param Intersection[] $expected
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws \Exception
     */
    #[DataProvider('getGetInnerIntersectionsData')]
    public function testGetInnerIntersections(array $branch, array $path, array $outerVertexes, array $expected): void
    {
        $graph = $this->getGraphService()->graphToDirection($this->getGraphService()->createFromConnections($branch));

        $actual = $this->getIntersectService()->getInnerIntersections($graph, $path, $outerVertexes, new SliceAggregate(new ZeroSlice()));

        self::assertEquals($expected, $actual);
    }

    /**
     * @param int[] $path
     * @param list<Intersection> $intersections
     * @param array<int|string, string> $expected
     */
    #[DataProvider('getGetIntersectionMatrixData')]
    public function testGetIntersectionMatrix(array $path, array $intersections, array $expected): void
    {
        $actual = $this->runPrivateMethod([$this->getIntersectService(), 'getIntersectionMatrix'], $path, $intersections);

        self::assertInstanceOf(GraphInterface::class, $actual);
        self::assertEquals($expected, self::graphToMatrix($actual));
    }

    /**
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     *
     * @param array<int, array<int, true>> $branch
     * @param int[] $path
     * @param array<int, bool> $outerVertexes
     * @param list<array{vertexes: int[], connections: array<int, bool>, is_outer: ?bool}> $expected
     */
    #[DataProvider('getGetIntersectionsData')]
    public function testGetIntersections(array $branch, array $path, array $outerVertexes, array $expected): void
    {
        $graph = $this->arrayToDirectionGraph($branch);

        $actual = $this->runPrivateMethod([$this->getIntersectService(), 'getIntersections'], $graph, $path, $outerVertexes);

        self::assertIsArray($actual);
        $this->assertEquals(
            $expected,
            array_map(static function (mixed $intersection): array {
                self::assertInstanceOf(Intersection::class, $intersection);

                return self::printIntersect($intersection);
            }, $actual),
        );
    }

    /**
     * @param int[] $path
     * @param array<int, bool> $connectionsA
     * @param array<int, bool> $connectionsB
     */
    #[DataProvider('getIsConflictedData')]
    public function testIsConflicted(array $path, array $connectionsA, array $connectionsB, bool $expected): void
    {
        $actual = $this->runPrivateMethod([$this->getIntersectService(), 'isConflicted'], $connectionsA, $connectionsB, $path);

        $this->assertEquals($expected, $actual);
    }

    /**
     * @return list<array{array<int, array<int, true>>, int[], array<int, bool>, Intersection[]}>
     */
    public static function getGetInnerIntersectionsData(): array
    {
        return [
            [
                self::getTriangleInTriangleInTriangle(),
                [3, 4, 5],
                [0 => true],
                [
                    new Intersection(
                        vertexes: [6, 7, 8],
                        connections: [3 => true, 4 => true, 5 => true],
                        isOuter: false,
                    ),
                ],
            ],
        ];
    }

    /**
     * @return list<array{int[], list<Intersection>, array<int|string, string>}>
     */
    public static function getGetIntersectionMatrixData(): array
    {
        return [
            [
                [3, 4, 5],
                [
                    new Intersection(
                        vertexes: [0, 1, 2],
                        connections: [3 => true, 4 => true, 5 => true],
                        isOuter: true,
                    ),
                    new Intersection(
                        vertexes: [6, 7, 8],
                        connections: [3 => true, 4 => true, 5 => true],
                        isOuter: null,
                    ),
                ],
                // Ключ строки — вершина, значение — её строка матрицы;
                // первая строка с ключом-пробелом это шапка со списком вершин.
                [
                    ' ' => '0|1',
                    0 => ' |1',
                    1 => '1| ',
                ],
            ],
        ];
    }

    /**
     * @return list<array{array<int, array<int, true>>, int[], array<int, bool>, list<array{vertexes: int[], connections: array<int, bool>, is_outer: ?bool}>}>
     */
    public static function getGetIntersectionsData(): array
    {
        return [
            [
                self::getTriangleInTriangle(),
                [0, 1, 2],
                [4 => true],
                [
                    [
                        'vertexes' => [3, 4, 5],
                        'connections' => [0 => true, 1 => true, 2 => true],
                        'is_outer' => true,
                    ],
                ],
            ],
            [
                self::getTriangleInTriangleInTriangle(),
                [3, 4, 5],
                [0 => true],
                [
                    [
                        'vertexes' => [0, 1, 2],
                        'connections' => [3 => true, 4 => true, 5 => true],
                        'is_outer' => true,
                    ],
                    [
                        'vertexes' => [6, 7, 8],
                        'connections' => [3 => true, 4 => true, 5 => true],
                        'is_outer' => null,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return list<array{int[], array<int, bool>, array<int, bool>, bool}>
     */
    public static function getIsConflictedData(): array
    {
        return [
            [
                [0, 1, 2],
                [0 => true, 1 => true, 2 => true],
                [0 => true, 1 => true, 2 => true],
                true,
            ],
            [
                [6, 0, 4, 1, 5, 2, 7],
                [0 => true, 1 => true, 2 => true],
                [0 => true, 1 => true, 2 => true],
                true,
            ],
            [
                [0, 1, 2],
                [0 => true, 1 => true, 2 => true],
                [0 => true, 1 => true, 2 => false],
                false,
            ],
            [
                [0, 1, 2],
                [0 => true, 1 => true, 2 => true],
                [0 => true, 1 => false, 2 => true],
                false,
            ],
            [
                [0, 1, 2],
                [0 => true, 1 => true, 2 => true],
                [0 => false, 1 => true, 2 => true],
                false,
            ],
            // Обход начинается с общей точки, и B целиком лежит на дуге 2…0
            // куска A. Раньше это считалось конфликтом, и планарный граф
            // объявлялся непланарным.
            [
                [0, 1, 2, 3, 4, 5],
                [0 => true, 1 => true, 2 => true],
                [0 => true, 3 => true],
                false,
            ],
            [
                [0, 1, 2, 3, 4, 5],
                [0 => true, 3 => true],
                [0 => true, 1 => true, 2 => true],
                false,
            ],
            // Тот же случай, обход повёрнут.
            [
                [3, 4, 5, 0, 1, 2],
                [0 => true, 1 => true, 2 => true],
                [0 => true, 3 => true],
                false,
            ],
            // Чередуются: A, B, A, B.
            [
                [0, 1, 2, 3, 4, 5],
                [0 => true, 2 => true],
                [1 => true, 3 => true],
                true,
            ],
            // Две общие точки и больше ничего: оба по одну сторону помещаются.
            [
                [0, 1, 2, 3, 4, 5],
                [0 => true, 3 => true],
                [0 => true, 3 => true],
                false,
            ],
            // Каждый на своей дуге другого, общие точки на стыках.
            [
                [0, 1, 2, 3, 4, 5],
                [0 => true, 1 => true, 3 => true],
                [1 => true, 2 => true, 3 => true],
                false,
            ],
        ];
    }

    /**
     * @return array{vertexes: int[], connections: array<int, bool>, is_outer: ?bool}
     */
    private static function printIntersect(Intersection $intersection): array
    {
        return [
            'vertexes' => $intersection->vertexes,
            'connections' => $intersection->connections,
            'is_outer' => $intersection->isOuter(),
        ];
    }
}
