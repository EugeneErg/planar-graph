<?php

declare(strict_types=1);

namespace Tests;

use DOMDocument;
use DOMElement;
use DOMXPath;
use EugeneErg\Graphs\Aggregates\BallPull;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\Services\BallGeometryService;
use EugeneErg\Graphs\ValueObjects\BallFilm;
use EugeneErg\Graphs\ValueObjects\BallFrame;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\Point3D;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Выворачивание через шар.
 */
final class BallInsideOutTest extends AbstractTestCase
{
    private const array FACE = [2, 0, 3, 5];

    /** @var array<string, BallFilm> */
    private static array $films = [];

    /**
     * Ни в одном кадре и ни в одном переходе между ними рёбра не
     * пересекаются. Переход — прямая: так вершины ведёт картинка.
     *
     * @param array<int, array<int, true>> $connections
     * @param int[] $face
     */
    #[DataProvider('getCases')]
    public function testNothingEverCrosses(array $connections, array $face): void
    {
        $film = $this->film($connections, $face);
        $geometry = new BallGeometryService();

        foreach ($film->frames as $index => $frame) {
            self::assertSame(0, $geometry->countCrossings($frame->vertexes, $film->edges), sprintf('Кадр %d.', $index));

            if ($index === 0) {
                continue;
            }

            $middle = [];

            foreach ($frame->vertexes as $vertex => $point) {
                $middle[$vertex] = $point->add($film->frames[$index - 1]->vertexes[$vertex])->unit();
            }

            self::assertSame(0, $geometry->countCrossings($middle, $film->edges), sprintf('Переход к кадру %d.', $index));
        }
    }

    /**
     * Рывков нет: между соседними кадрами вершина проходит на картинке
     * малую часть её радиуса, и рисунок за край не выходит.
     *
     * @param array<int, array<int, true>> $connections
     * @param int[] $face
     */
    #[DataProvider('getCases')]
    public function testMotionIsSmoothAndStaysInTheFrame(array $connections, array $face): void
    {
        $previous = null;

        foreach ($this->film($connections, $face)->frames as $frame) {
            $places = self::project($frame);

            foreach ($places as $vertex => $place) {
                self::assertLessThan(1.01, hypot($place->x, $place->y));

                if ($previous !== null) {
                    self::assertLessThan(0.2, hypot($place->x - $previous[$vertex]->x, $place->y - $previous[$vertex]->y));
                }
            }

            $previous = $places;
        }
    }

    /**
     * Рисунок по дороге не сбивается в кучку. Пока ровность требовалась
     * только от готового шара, на больших графах одна вершина улетала
     * в сторону, а остальные сжимались вдвое. У крошечных ровный шар и
     * ровная дорога спорят, и побеждает шар: их тут нет.
     */
    public function testDrawingDoesNotShrinkOnTheWay(): void
    {
        foreach ([[self::getBig1(), [12, 13, 19, 18]], [(new RandomGraphs(3))->planar()[1], [0, 10, 7]]] as [$connections, $face]) {
            $spacings = array_map(self::getSpacing(...), $this->film($connections, $face)->frames);

            self::assertGreaterThan(0.85 * min($spacings[0], $spacings[count($spacings) - 1]), min($spacings));
        }
    }

    /**
     * @return iterable<string, array{array<int, array<int, true>>, int[]}>
     */
    public static function getCases(): iterable
    {
        yield 'треугольник в треугольнике' => [self::getTriangleInTriangle(), self::FACE];
        yield 'Big1' => [self::getBig1(), [12, 13, 19, 18]];
        // У внешнего поля хорда: ребро между двумя его вершинами.
        yield 'хорда' => [(new RandomGraphs(3))->planar()[1], [0, 10, 7]];
        // Крошечный граф: на нём хрусталик сплющивался в щель.
        yield 'четыре вершины' => [(new RandomGraphs(219))->planar()[1], [0, 3, 1]];
    }

    public function testStartsAndEndsWithTheUsualLayouts(): void
    {
        $connections = self::getBig1();
        $face = [12, 13, 19, 18];
        $frames = $this->film($connections, $face)->frames;
        $slice = static fn (): SliceAggregate => new SliceAggregate(new ZeroSlice());

        self::assertSame(.0, $frames[0]->moment);
        self::assertSame(1.0, $frames[count($frames) - 1]->moment);
        self::assertSameShape($this->getPlanarService()->connectionsToCoordinates($connections, $slice()), $frames[0]);
        self::assertSameShape(
            $this->getPlanarService()->connectionsToCoordinates($connections, $slice(), outerFace: new OuterFace($face)),
            $frames[count($frames) - 1],
        );
    }

    /**
     * Шар виден с первых же кадров и до последних. Раньше до свёртки
     * отдельным шагом отматывалась доводка, после развёртки проигрывалась
     * вперёд: вершины дрожали, а шар стоял.
     */
    public function testNothingShakesBeforeAndAfterTheBall(): void
    {
        $frames = $this->film(self::getBig1(), [12, 13, 19, 18])->frames;
        $last = count($frames) - 1;

        self::assertLessThan($frames[0]->radius / 10, $frames[8]->radius);
        self::assertLessThan($frames[$last]->radius / 10, $frames[$last - 8]->radius);
    }

    public function testMomentsOnlyGrow(): void
    {
        $previous = -1.0;

        foreach ($this->film(self::getTriangleInTriangle(), self::FACE)->frames as $frame) {
            self::assertGreaterThan($previous, $frame->moment);
            $previous = $frame->moment;
        }
    }

    public function testOuterFaceNeedsNoMotion(): void
    {
        $frames = $this->film(self::getTriangleInTriangle(), [1, 2, 5, 4])->frames;

        self::assertCount(2, $frames);
        self::assertEquals($frames[0]->vertexes, $frames[1]->vertexes);
    }

    public function testDisconnectedGraphIsRefused(): void
    {
        $this->expectException(IncompatibleConstraintException::class);

        $this->film(self::merge(self::getSimpleTriangle(), self::getSimpleTriangle()), [0, 1, 2]);
    }

    /**
     * Силы — производная энергии: подбор идёт по ним, и ошибка в пятом знаке
     * заставляет его остановиться раньше времени.
     */
    public function testForcesAreTheDerivativeOfTheEnergy(): void
    {
        $points = array_map(static fn (Point3D $point): Point3D => $point->unit(), [
            new Point3D(1.0, 0.1, 0.2),
            new Point3D(-0.3, 1.0, 0.1),
            new Point3D(-0.8, -0.7, 0.3),
            new Point3D(0.2, 0.3, 1.0),
            new Point3D(0.4, 0.5, -0.6),
        ]);
        $pull = static function (array $points): BallPull {
            /** @var list<Point3D> $points */
            $result = new BallPull(
                array_map(static fn (Point3D $point): float => $point->x, $points),
                array_map(static fn (Point3D $point): float => $point->y, $points),
                array_map(static fn (Point3D $point): float => $point->z, $points),
            );
            $result->spread(5, [[0, 1], [1, 2], [2, 0], [3, 4]], 1.0);
            $result->holdTriangles([[0, 1, 3], [1, 2, 3]], 0.1);

            return $result;
        };
        $forces = $pull($points);
        $step = 1e-6;

        foreach ($points as $index => $point) {
            // Вдоль шара: с него точки не сходят.
            $side = $point->cross(new Point3D(0.3, -0.5, 0.8))->unit();
            [$ahead, $behind] = [$points, $points];
            $ahead[$index] = $point->add($side, $step)->unit();
            $behind[$index] = $point->add($side, -$step)->unit();
            $force = new Point3D($forces->forceX[$index], $forces->forceY[$index], $forces->forceZ[$index]);

            self::assertEqualsWithDelta(($pull($ahead)->energy - $pull($behind)->energy) / (2 * $step), $force->dot($side), 1e-5);
        }
    }

    public function testSvgDrawsEveryVertexAndBothPartsOfEveryEdge(): void
    {
        $connections = self::getTriangleInTriangle();
        $svg = self::factory()->ballInsideOut()->connectionsToSvg($connections, new ZeroSlice(), new OuterFace(self::FACE));
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($svg));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('s', 'http://www.w3.org/2000/svg');
        $paths = $xpath->query('//s:path[contains(@class, "edge")]');
        self::assertNotFalse($paths);
        self::assertCount(2 * $this->countEdges($connections), $paths);
        self::assertCount(count($connections), $xpath->query('//s:g[contains(@class, "vertex")]') ?: []);

        foreach ($paths as $path) {
            self::assertInstanceOf(DOMElement::class, $path);
            // Рёбра — кривые, а не ломаные.
            self::assertMatchesRegularExpression('/^M[^L]*C[^L]*$/', $path->getAttribute('d'));
        }
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param int[] $face
     */
    private function film(array $connections, array $face): BallFilm
    {
        return self::$films[serialize([$connections, $face])] ??= self::factory()->ballInsideOutFrames()
            ->connectionsToFilm($connections, new ZeroSlice(), new OuterFace($face));
    }

    /**
     * @return array<int, Point2D>
     */
    private static function project(BallFrame $frame): array
    {
        return array_map(static fn (Point3D $point): Point2D => new Point2D($point->x * $frame->radius, $point->y * $frame->radius), $frame->vertexes);
    }

    /**
     * Среднее расстояние до ближайшей вершины, в радиусах картинки.
     */
    private static function getSpacing(BallFrame $frame): float
    {
        $sum = .0;

        foreach ($frame->vertexes as $vertex => $point) {
            $closest = INF;

            foreach ($frame->vertexes as $other => $otherPoint) {
                if ($other !== $vertex) {
                    $closest = min($closest, $point->distance($otherPoint));
                }
            }

            $sum += $closest * $frame->radius;
        }

        return $sum / count($frame->vertexes);
    }

    /**
     * Один и тот же рисунок с точностью до поворота, отражения и размера:
     * все расстояния между вершинами пропорциональны.
     *
     * @param array<int, Point2D> $layout
     */
    private static function assertSameShape(array $layout, BallFrame $frame): void
    {
        $places = self::project($frame);
        $expected = $actual = [];

        foreach ($layout as $a => $point) {
            foreach ($layout as $b => $other) {
                if ($a < $b) {
                    $expected[] = hypot($point->x - $other->x, $point->y - $other->y);
                    $actual[] = hypot($places[$a]->x - $places[$b]->x, $places[$a]->y - $places[$b]->y);
                }
            }
        }

        $scale = array_sum($expected) / array_sum($actual);

        foreach ($expected as $index => $distance) {
            self::assertEqualsWithDelta($distance, $actual[$index] * $scale, 0.005 * max($expected));
        }
    }

    /**
     * @param array<int, array<int, true>> $connections
     */
    private function countEdges(array $connections): int
    {
        return intdiv(array_sum(array_map(count(...), $connections)), 2);
    }
}
