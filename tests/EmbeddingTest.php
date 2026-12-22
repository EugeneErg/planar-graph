<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Services\EmbeddingService;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\SeededSlice;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Укладка без координат — та же, что в рисунке с координатами.
 */
final class EmbeddingTest extends AbstractTestCase
{
    /**
     * Порядок вокруг каждой вершины сверяется с углами в рисунке, внешняя
     * грань — та единственная, что обходится по часовой стрелке.
     */
    #[DataProvider('getSeeds')]
    public function testEmbeddingIsTheOneInTheDrawing(int $seed): void
    {
        $connections = (new RandomGraphs($seed))->planar()[1];
        $planar = $this->getPlanarService();
        $layout = $planar->connectionsToCoordinates($connections, new SliceAggregate(new SeededSlice($seed)));
        $embeddings = $planar->connectionsToEmbeddings($connections, new SliceAggregate(new SeededSlice($seed)));
        $placed = [];

        foreach ($embeddings as $embedding) {
            foreach ($embedding->rotation as $vertex => $around) {
                $placed[] = $vertex;
                $byAngle = $around;
                usort($byAngle, static fn (int $a, int $b): int => self::angle($layout[$vertex], $layout[$a])
                    <=> self::angle($layout[$vertex], $layout[$b]));
                self::assertSame(self::fromSmallest($byAngle), self::fromSmallest($around));
            }

            foreach ($embedding->faces as $face => $walk) {
                if (count($embedding->faces) > 1) {
                    $points = array_map(static fn (int $vertex): Point2D => $layout[$vertex], $walk);
                    self::assertSame($face === $embedding->outer, $this->getGeometryService()->doubleArea($points) < 0);
                }
            }
        }

        sort($placed);
        self::assertSame(array_keys(array_filter($connections)), $placed);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function getSeeds(): iterable
    {
        for ($seed = 0; $seed < 60; $seed++) {
            yield 'seed '.$seed => [$seed];
        }
    }

    public function testChosenOuterFaceIsOuter(): void
    {
        [$embedding] = $this->getPlanarService()->connectionsToEmbeddings(
            self::getTriangleInTriangle(),
            new SliceAggregate(new SeededSlice(1)),
            new OuterFace([2, 0, 3, 5]),
        );
        $outer = $embedding->faces[$embedding->outer];
        sort($outer);

        self::assertSame([0, 2, 3, 5], $outer);
    }

    /**
     * Внешняя грань может состоять из одних связок: треугольник 1-2-3
     * вокруг звезды. Без связок звезда лежит в одной грани.
     */
    public function testTiesLeaveNoTrace(): void
    {
        $star = [0 => [1 => true, 2 => true, 3 => true], 1 => [0 => true], 2 => [0 => true], 3 => [0 => true]];
        $embedding = (new EmbeddingService())->fromFaces(
            new Edge([1, 2, 3]),
            [new Edge([0, 1, 2]), new Edge([3, 2, 0]), new Edge([0, 1, 3])],
            $star,
        );

        self::assertSame([[0, 1, 0, 3, 0, 2]], $embedding->faces);
        self::assertSame(0, $embedding->outer);
    }

    private static function angle(Point2D $from, Point2D $to): float
    {
        return atan2($to->y - $from->y, $to->x - $from->x);
    }

    /**
     * @param list<int> $around
     *
     * @return list<int>
     */
    private static function fromSmallest(array $around): array
    {
        $start = array_search(min([PHP_INT_MAX, ...$around]), $around, true);

        return [...array_slice($around, (int) $start), ...array_slice($around, 0, (int) $start)];
    }
}
