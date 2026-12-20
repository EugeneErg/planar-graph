<?php

declare(strict_types=1);

namespace Tests;

use DOMDocument;
use DOMElement;
use DOMXPath;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\Services\InsideOutService;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\InsideOutFrame;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;

/**
 * Выворачивание через выбранное поле.
 *
 * Пересечения в кадрах тут не проверяются: сменить внешнее поле движением
 * по плоскости без пересечения нельзя, и ребро, через которое проходит
 * полюс, на это время бледнеет. Проверяется другое: начинается
 * выворачивание с обычной укладки, кончается укладкой с выбранным полем
 * снаружи, и все вершины и рёбра есть в каждом кадре.
 */
final class InsideOutTest extends AbstractTestCase
{
    /** Поле треугольника в треугольнике между внутренним и внешним. */
    private const array FACE = [2, 0, 3, 5];

    /** @var array<string, list<InsideOutFrame>> */
    private static array $frames = [];

    public function testStartsFromTheUsualLayout(): void
    {
        $connections = self::getTriangleInTriangle();
        $layout = $this->getPlanarService()->connectionsToCoordinates($connections, new SliceAggregate(new ZeroSlice()));

        self::assertSimilar($layout, $this->frames()[0]->vertexes, false);
    }

    public function testEndsWithChosenFaceOutside(): void
    {
        $connections = self::getTriangleInTriangle();
        $layout = $this->getPlanarService()->connectionsToCoordinates(
            $connections,
            new SliceAggregate(new ZeroSlice()),
            outerFace: new OuterFace(self::FACE),
        );
        $frames = $this->frames();
        $last = $frames[count($frames) - 1];

        self::assertSimilar($layout, $last->vertexes, true);
        $polygon = array_map(static fn (int $vertex): Point2D => $last->vertexes[$vertex], self::FACE);

        foreach (array_diff(array_keys($last->vertexes), self::FACE) as $vertex) {
            self::assertTrue($this->getGeometryService()->isPointInPolygon($last->vertexes[$vertex], $polygon));
        }
    }

    /**
     * Ничего не появляется и не пропадает: у каждого кадра те же вершины,
     * те же рёбра и то же число точек в каждом — иначе путь не перетечёт.
     */
    public function testEveryFrameHasTheSameShape(): void
    {
        $frames = $this->frames();
        $first = $frames[0];
        $shape = static fn (InsideOutFrame $frame): array => array_map(
            static fn (array $parts): array => array_map(count(...), $parts),
            $frame->edges,
        );

        self::assertGreaterThan(10, count($frames));
        self::assertSame(0.0, $first->moment);
        self::assertSame(1.0, $frames[count($frames) - 1]->moment);

        foreach ($frames as $index => $frame) {
            self::assertSame(array_keys($first->vertexes), array_keys($frame->vertexes));
            self::assertSame($shape($first), $shape($frame));

            if ($index > 0) {
                self::assertGreaterThan($frames[$index - 1]->moment, $frame->moment);
            }

            foreach ($frame->edges as $key => $parts) {
                [$a, $b] = array_map(intval(...), explode('-', $key));
                $from = $parts[0][0];
                $last = $parts[count($parts) - 1];
                $to = $last[count($last) - 1];
                // Ребро начинается и кончается в своих вершинах.
                self::assertEquals($frame->vertexes[$a], $from);
                self::assertEqualsWithDelta($frame->vertexes[$b]->x, $to->x, 1e-9);
                self::assertEqualsWithDelta($frame->vertexes[$b]->y, $to->y, 1e-9);
            }
        }
    }

    /**
     * Бледнеют только на повороте, и бледнеет не всё сразу.
     */
    public function testOnlyFewEdgesFadeAndOnlyWhileTurning(): void
    {
        $frames = $this->frames();
        $count = count($frames[0]->edges);
        $faded = 0;

        foreach ($frames as $frame) {
            if ($frame->faded !== []) {
                $faded++;
                self::assertLessThan(1.0, $frame->moment);
                self::assertLessThan($count, count($frame->faded));
            }
        }

        self::assertGreaterThan(0, $faded);
    }

    /**
     * Поле и так внешнее: поворачивать нечего, и бледнеть тоже.
     */
    public function testOuterFaceNeedsNoTurn(): void
    {
        $frames = $this->getInsideOutService()->connectionsToFrames(
            self::getTriangleInTriangle(),
            new ZeroSlice(),
            new OuterFace([1, 2, 5, 4]),
        );

        foreach ($frames as $frame) {
            self::assertSame([], $frame->faded);
        }
    }

    /**
     * Пересечений нет ни в одном кадре, ни в переходах между ними — кроме
     * бледного ребра, через которое проходит полюс. Раньше выпрямление
     * смешивало повёрнутый рисунок с итоговым по точкам, и в этой смеси
     * рёбра на Nested пересекались сотнями.
     */
    public function testFramesAndTransitionsStayPlanar(): void
    {
        $frames = $this->frames();

        foreach ($frames as $index => $frame) {
            [$points, $edges] = self::toGraph($frame, $frames[$index + 1] ?? $frame);
            $next = isset($frames[$index + 1]) ? self::toGraph($frames[$index + 1], $frame)[0] : $points;

            self::assertTrue(
                self::factory()->motion()->isTransitionPlanar($points, $next, $edges),
                sprintf('Переход из кадра %d (%.4f) не плоский.', $index, $frame->moment),
            );
        }
    }

    /**
     * Выпрямление идёт на сфере, пока она доворачивается, а не отдельным
     * шагом после: рисунок не замирает ни на конце поворота, ни между
     * выпрямлением и доводкой. Раньше поворот тормозил до нуля, и потом
     * с места трогались ещё два шага.
     */
    public function testStraighteningHappensWhileTurning(): void
    {
        $frames = $this->frames();
        $speeds = [];

        foreach ($frames as $index => $frame) {
            $next = $frames[$index + 1] ?? null;

            if ($next === null || $frame->moment < 0.1 || $next->moment > 0.98) {
                continue;
            }

            $shift = 0.0;

            foreach ($frame->vertexes as $vertex => $point) {
                $shift = max($shift, hypot($next->vertexes[$vertex]->x - $point->x, $next->vertexes[$vertex]->y - $point->y));
            }

            $speeds[] = $shift / ($next->moment - $frame->moment);
        }

        if ($speeds === []) {
            self::fail('Нет кадров посередине.');
        }

        $sorted = $speeds;
        sort($sorted);
        $median = $sorted[intdiv(count($sorted), 2)];

        self::assertGreaterThan(0.1 * $median, min($speeds));
    }

    /**
     * Первый кадр — исходный рисунок как есть: рёбра прямые. Ребро, которое
     * проходит возле полюса, поворот растягивает на полкруга, и ломаная по
     * равномерным долям рисовала его с петлями.
     */
    public function testFirstFrameHasStraightEdges(): void
    {
        foreach ([[3, 16, 15, 12]] as $face) {
            $frames = self::factory()->insideOutFrames()->connectionsToFrames(
                self::loadGraph('Nested'),
                new ZeroSlice(),
                new OuterFace($face),
            );

            foreach ($frames[0]->edges as $key => $parts) {
                $points = array_merge(...$parts);
                $from = $points[0];
                $to = $points[count($points) - 1];
                $length = hypot($to->x - $from->x, $to->y - $from->y);

                foreach ($points as $point) {
                    $off = abs(($to->x - $from->x) * ($point->y - $from->y) - ($to->y - $from->y) * ($point->x - $from->x)) / $length;
                    self::assertLessThan(0.01 * $length + 0.05, $off, sprintf('Ребро %s в первом кадре не прямое.', $key));
                }
            }
        }
    }

    /**
     * На Nested поле 3-16-15-12 огибает висящее кольцо, и смесь давала
     * больше двухсот пересечений. Теперь после поворота все кадры плоские.
     */
    public function testNestedTurnsWithoutCrossings(): void
    {
        $frames = self::factory()->insideOutFrames()->connectionsToFrames(
            self::loadGraph('Nested'),
            new ZeroSlice(),
            new OuterFace([3, 16, 15, 12]),
        );
        $checked = 0;

        foreach ($frames as $frame) {
            if ($frame->faded !== [] || $frame->moment < 0.6) {
                continue;
            }

            [$points, $edges] = self::toGraph($frame, $frame);
            self::assertTrue(
                self::factory()->motion()->isTransitionPlanar($points, $points, $edges),
                sprintf('Кадр %.4f не плоский.', $frame->moment),
            );
            $checked++;
        }

        self::assertGreaterThan(10, $checked);
    }

    /**
     * Кадр как граф: точки ломаных — вершины, куски — рёбра. Бледные рёбра
     * (в этом кадре или в соседнем) не считаются.
     *
     * @return array{array<int, Point2D>, list<array{int, int}>}
     */
    private static function toGraph(InsideOutFrame $frame, InsideOutFrame $neighbour): array
    {
        $points = $frame->vertexes;
        $edges = [];
        $id = 1_000_000;

        foreach ($frame->edges as $key => $parts) {
            [$a, $b] = array_map(intval(...), explode('-', $key));

            $lastPart = count($parts) - 1;

            foreach ($parts as $number => $part) {
                $previous = null;
                $last = count($part) - 1;

                foreach ($part as $k => $point) {
                    $current = match (true) {
                        $k === 0 && $number === 0 => $a,
                        $k === $last && $number === $lastPart => $b,
                        default => $id++,
                    };
                    $points[$current] = $point;

                    if ($previous !== null && ! isset($frame->faded[$key]) && ! isset($neighbour->faded[$key])) {
                        $edges[] = [$previous, $current];
                    }

                    $previous = $current;
                }
            }
        }

        return [$points, $edges];
    }

    public function testDisconnectedGraphIsExplained(): void
    {
        $this->expectException(IncompatibleConstraintException::class);
        $this->expectExceptionMessageMatches('/только связный граф/');

        $this->getInsideOutService()->connectionsToFrames(
            self::getSimpleTriangle() + self::getSimpleTriangle(3),
            new ZeroSlice(),
            new OuterFace([0, 1, 2]),
        );
    }

    public function testSvgDrawsEveryVertexAndEdge(): void
    {
        $svg = self::factory()->insideOut()->connectionsToSvg(self::getTriangleInTriangle(), new ZeroSlice(), new OuterFace(self::FACE));
        $document = new DOMDocument();

        self::assertTrue($document->loadXML($svg));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('s', 'http://www.w3.org/2000/svg');
        $frames = count($this->frames());

        $count = static fn (string $query): int => ($xpath->query($query) ?: new \DOMNodeList())->length;

        self::assertSame(9, $count('//s:path[contains(@class, "edge")]'));
        self::assertSame(6, $count('//s:g[@class="vertex"]'));
        self::assertSame(count(self::FACE), $count('//s:circle[@class="ring"]'));
        $animations = $xpath->query('//s:animate | //s:animateTransform');
        self::assertNotFalse($animations);
        self::assertGreaterThan(0, $animations->length);

        foreach ($animations as $animation) {
            self::assertInstanceOf(DOMElement::class, $animation);
            // Значений столько же, сколько моментов: иначе SMIL анимацию не проиграет.
            self::assertCount($frames, explode(';', $animation->getAttribute('values')));
            self::assertCount($frames, explode(';', $animation->getAttribute('keyTimes')));
        }
    }

    /**
     * @return list<InsideOutFrame>
     */
    private function frames(): array
    {
        return self::$frames['main'] ??= $this->getInsideOutService()->connectionsToFrames(
            self::getTriangleInTriangle(),
            new ZeroSlice(),
            new OuterFace(self::FACE),
        );
    }

    private function getInsideOutService(): InsideOutService
    {
        return self::factory()->insideOutFrames();
    }

    /**
     * Рисунки совпадают с точностью до сдвига и масштаба, а если разрешено,
     * то и поворота с отражением: все попарные расстояния пропорциональны.
     *
     * @param array<int, Point2D> $expected
     * @param array<int, Point2D> $actual
     */
    private static function assertSimilar(array $expected, array $actual, bool $turned): void
    {
        $keys = array_keys($expected);
        $ratio = null;

        foreach ($keys as $i => $a) {
            foreach (array_slice($keys, $i + 1) as $b) {
                $want = hypot($expected[$a]->x - $expected[$b]->x, $expected[$a]->y - $expected[$b]->y);
                $have = hypot($actual[$a]->x - $actual[$b]->x, $actual[$a]->y - $actual[$b]->y);
                $ratio ??= $have / $want;
                self::assertEqualsWithDelta($ratio, $have / $want, 1e-6 * $ratio, sprintf('Расстояние %d-%d не то.', $a, $b));

                if (! $turned) {
                    // Без поворота совпадают и направления.
                    $turn = atan2($actual[$b]->y - $actual[$a]->y, $actual[$b]->x - $actual[$a]->x)
                        - atan2($expected[$b]->y - $expected[$a]->y, $expected[$b]->x - $expected[$a]->x);
                    self::assertEqualsWithDelta(0.0, sin($turn), 1e-6);
                    self::assertGreaterThan(0.0, cos($turn));
                }
            }
        }
    }
}
