<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\ValueObjects\DirectionGraph;
use EugeneErg\Graphs\ValueObjects\Graph;
use PHPUnit\Framework\Attributes\DataProvider;

final class GraphServiceTest extends AbstractTestCase
{
    /**
     *  @throws InvalidConnectionException
     *  @throws InvalidVertexValueException
     *
     * @param array<int|string, string> $expected
     */
    #[DataProvider('getDirectData')]
    public function testDirect(DirectionGraph $branch, int $vertex, array $expected): void
    {
        $actual = $this->getGraphService()->direct($branch, $vertex);

        $this->assertEquals($expected, self::graphToMatrix($actual));
    }

    /**
     * @throws InvalidVertexValueException
     * @throws InvalidConnectionException
     */
    public function testCreateFromConnectionsFailVertexValue(): void
    {
        $this->expectException(InvalidVertexValueException::class);

        $this->getGraphService()->createFromConnections([
            'fail' => [],
        ]);
    }

    /**
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    public function testCreateFromConnectionsFailDirection(): void
    {
        $this->expectException(InvalidConnectionException::class);
        $this->expectExceptionMessage('Is direction graph.');

        $this->getGraphService()->createFromConnections([
            0 => [1 => true],
            1 => [],
        ]);
    }

    /**
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    public function testCreateFromConnectionsFailLoop(): void
    {
        $this->expectException(InvalidConnectionException::class);
        $this->expectExceptionMessage('Loop: vertex is connected to itself.');

        $this->getGraphService()->createFromConnections([
            0 => [0 => true],
        ]);
    }

    /**
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    public function testCreateFromConnectionsFailConnectionValue(): void
    {
        $this->expectException(InvalidConnectionException::class);
        $this->expectExceptionMessage('Invalid connection value.');

        $this->getGraphService()->createFromConnections([
            0 => [1 => false],
            1 => [0 => true],
        ]);
    }

    /**
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    public function testCreateFromConnectionsSuccess(): void
    {
        $connections = self::getSimpleTriangle();

        $actual = $this->getGraphService()->createFromConnections($connections);

        self::assertEquals(new Graph($connections, [0, 1, 2]), $actual);
    }

    /**
     *  @param bool[][] $connection
     *  @param Graph[] $expectedGraphs
     *  @throws InvalidConnectionException
     *  @throws InvalidVertexValueException
     *
     * @param array<int, array<int, true>> $connection
     * @param list<array<int, array<int, true>>> $expectedGraphs
     */
    #[DataProvider('getSplitGraphOnDisconnectedData')]
    public function testSplitGraphOnDisconnected(array $connection, array $expectedGraphs): void
    {
        $graphService = $this->getGraphService();
        $graph = $graphService->createFromConnections($connection);

        $actual = $graphService->splitGraphOnDisconnected($graph);

        self::assertEquals(
            array_map(fn (array $connections) => $this->graphToMatrix($graphService->createFromConnections($connections)), $expectedGraphs),
            array_map(fn (Graph $graph) => $this->graphToMatrix($graph), $actual),
        );
    }

    /**
     * @return list<array{DirectionGraph, int, array<int|string, string>}>
     */
    public static function getDirectData(): array
    {
        return [
            [
                new DirectionGraph([
                    0 => [1 => 4],
                    1 => [0 => 4, 2 => 5],
                    2 => [1 => 5, 3 => 6],
                    3 => [2 => 6],
                ], [0, 1, 2, 3]),
                0,
                [
                    ' ' => '0|1|2|3',
                    '0' => ' |4| | ',
                    '1' => ' | |5| ',
                    '2' => ' | | |6',
                    '3' => ' | | | ',
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{array<int, array<int, true>>, list<array<int, array<int, true>>>}>
     */
    public static function getSplitGraphOnDisconnectedData(): array
    {
        return [
            'simple triangle' => [
                self::getSimpleTriangle(),
                [
                    self::getSimpleTriangle(),
                ],
            ],
            'dot and line' => [
                self::merge(self::getDot(), self::getLine()),
                [
                    self::getDot(),
                    self::getLine(1),
                ],
            ],
            'rect and triangle' => [
                self::merge(self::getRectangle(), self::getSimpleTriangle()),
                [
                    self::getRectangle(),
                    self::getSimpleTriangle(4),
                ],
            ],
        ];
    }
}
