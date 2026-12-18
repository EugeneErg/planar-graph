<?php

declare(strict_types=1);

namespace Tests;

use DOMDocument;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\Services\RelaxationInterface;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Сквозные проверки: от списка связей до картинки.
 */
final class PlanarServiceTest extends AbstractTestCase
{
    /**
     * Кадры до распутывания: клубок на окружности, затем начальная догадка.
     * Всё, что идёт дальше, обязано быть плоским.
     */
    private const int FIRST_PLANAR_FRAME = 1;

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    #[DataProvider('getGraphs')]
    public function testLayoutIsPlanar(array $connections): void
    {
        $coordinates = $this->layout($connections);

        self::assertSame(0, self::countCrossings($connections, $coordinates));
    }

    /**
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphs')]
    public function testEveryVertexGetsCoordinates(array $connections): void
    {
        $coordinates = $this->layout($connections);

        self::assertSame(array_keys($connections), array_keys($coordinates));
    }

    /**
     * Ни одна пара вершин не должна оказаться в одной точке —
     * иначе рисунок нечитаем при любом масштабе.
     *
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphs')]
    public function testVertexesDoNotCollide(array $connections): void
    {
        $coordinates = $this->layout($connections);

        if (count($coordinates) < 2) {
            self::assertCount(1, $coordinates);

            return;
        }

        self::assertGreaterThan(1.0, self::getMinVertexDistance($coordinates));
    }

    /**
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphs')]
    public function testEveryFrameAfterUntanglingIsPlanar(array $connections): void
    {
        $frames = $this->frames($connections);

        self::assertGreaterThan(self::FIRST_PLANAR_FRAME, count($frames));

        foreach (array_slice($frames, self::FIRST_PLANAR_FRAME) as $number => $frame) {
            self::assertSame(
                0,
                self::countCrossings($connections, $frame),
                sprintf('Кадр %d потерял планарность.', $number + self::FIRST_PLANAR_FRAME),
            );
        }
    }

    /**
     * Нулевой кадр — тот самый клубок: все вершины на одной окружности.
     *
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphs')]
    public function testFirstFrameIsCircleOfAllVertexes(array $connections): void
    {
        $frames = $this->frames($connections);
        $geometry = $this->getGeometryService();
        $center = new Point2D();
        $distances = array_map(
            static fn (Point2D $point): float => round($geometry->distance($center, $point), 6),
            $frames[0],
        );

        self::assertSame(array_keys($connections), array_keys($frames[0]));
        self::assertCount(1, array_unique($distances), 'Вершины клубка должны лежать на одной окружности.');
    }

    /**
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphs')]
    public function testSvgIsValidXml(array $connections): void
    {
        $svg = self::factory()->animation()->connectionsToSvg($connections, new SliceAggregate(new ZeroSlice()));
        $document = new DOMDocument();

        self::assertTrue($document->loadXML($svg));
        self::assertSame('svg', $document->documentElement?->tagName);
    }

    public function testSvgWritesNothingToDisk(): void
    {
        $before = glob(getcwd().'/*.svg');

        self::factory()->animation()->connectionsToSvg(self::getBig1(), new SliceAggregate(new ZeroSlice()));

        self::assertSame($before, glob(getcwd().'/*.svg'));
    }

    public function testDisconnectedComponentsDoNotOverlap(): void
    {
        $connections = self::merge(self::getSimpleTriangle(), self::getSimpleRectangleCase());

        $coordinates = $this->layout($connections);

        self::assertSame(0, self::countCrossings($connections, $coordinates));
        self::assertSame(array_keys($connections), array_keys($coordinates));
        self::assertGreaterThan(1.0, self::getMinVertexDistance($coordinates));
    }

    /**
     * Дерево, на котором раньше падала укладка: точка сочленения с тремя
     * ветвями попадала в список сочленений трижды.
     */
    public function testTreeWithManyBranchesOnOneVertexIsLaidOut(): void
    {
        $connections = self::getStarWithTail();
        $layout = $this->layout($connections);

        $placed = array_keys($layout);
        sort($placed);

        self::assertSame(array_keys($connections), $placed, 'У каждой вершины должна быть координата.');
        self::assertSame(0, self::countCrossings($connections, $layout));
    }

    /**
     * Расслабление подменяется через RelaxationInterface: без него остаётся
     * укладка Татта — неровная, но такая же плоская.
     */
    public function testRelaxationCanBeReplaced(): void
    {
        $noRelaxation = new class () implements RelaxationInterface {
            public function relaxSteps(Edge $outerEdge, array $edges, array $coordinates): array
            {
                return [$coordinates];
            }
        };
        $connections = self::getBig1();

        $plain = self::factory()->create($noRelaxation)
            ->connectionsToCoordinates($connections, new SliceAggregate(new ZeroSlice()));

        self::assertSame(0, self::countCrossings($connections, $plain));
        self::assertNotEquals($this->layout($connections), $plain, 'Подменённое расслабление не сработало.');
    }

    public function testLayoutIsDeterministic(): void
    {
        $connections = self::getBig1();

        // Мимо кэша: построение должно повториться, а не вспомниться.
        $build = fn (): array => $this->getPlanarService()->connectionsToCoordinates($connections, new SliceAggregate(new ZeroSlice()));

        self::assertEquals($build(), $build());
        self::assertEquals($build(), $this->layout($connections), 'Кадры с журналом и без него разошлись.');
    }

    /**
     * Непланарный граф — ошибка входных данных. Раньше поиск пути в
     * EdgeService не отмечал пройденные вершины и, не найдя пути, гонял
     * обход в ширину по кругу, пока не кончалась память.
     *
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getNonPlanarGraphs')]
    public function testNonPlanarGraphIsRejected(array $connections): void
    {
        $this->expectException(NotPlanarGraphException::class);

        $this->layout($connections);
    }

    public function testNonPlanarGraphIsRejectedBeforeDrawing(): void
    {
        $this->expectException(NotPlanarGraphException::class);

        self::factory()->animation()->connectionsToSvg(self::getK5(), new SliceAggregate(new ZeroSlice()));
    }

    /**
     * @return array<string, array{array<int, array<int, true>>}>
     */
    public static function getNonPlanarGraphs(): array
    {
        return [
            'K5' => [self::getK5()],
            'K3,3' => [self::getK33()],
            'граф Петерсена' => [self::edgesToConnections([
                [0, 1], [1, 2], [2, 3], [3, 4], [4, 0],
                [0, 5], [1, 6], [2, 7], [3, 8], [4, 9],
                [5, 7], [7, 9], [9, 6], [6, 8], [8, 5],
            ])],
            // Подразбиение K3,3: каждое ребро разбито на два.
            'подразбиение K3,3' => [self::edgesToConnections(array_merge(...array_map(
                static fn (array $edge, int $index): array => [[$edge[0], 6 + $index], [6 + $index, $edge[1]]],
                self::getK33Edges(),
                array_keys(self::getK33Edges()),
            )))],
            // Непланарный кусок рядом с плоским: отказ не зависит от соседей.
            'K5 рядом с треугольником' => [self::merge(self::getSimpleTriangle(), self::getK5())],
        ];
    }

    /**
     * @return array<string, array{array<int, array<int, true>>}>
     */
    public static function getGraphs(): array
    {
        return [
            'точка' => [self::getDot()],
            'отрезок' => [self::getLine()],
            'три ребра' => [self::getThreeLines()],
            'треугольник' => [self::getSimpleTriangle()],
            'прямоугольник' => [self::getRectangle()],
            'треугольник в треугольнике' => [self::getTriangleInTriangle()],
            'три вложенных треугольника' => [self::getTriangleInTriangleInTriangle()],
            'дерево с циклом' => [self::getSmallTree()],
            'большой граф' => [self::getBig1()],
            'большой с перешейками' => [self::getBig2()],
            // Колёса: поля прилегают к границе одним ребром и откладываются,
            // а дуга, накрывшая отложенные, собирается из кусков. На ней
            // точка Безье уходила за конец дуги — за внешнюю грань.
            'колёса' => [self::getSevenFields()],
        ];
    }

    /**
     * @return array<int, array<int, true>>
     */
    private static function getSimpleRectangleCase(): array
    {
        return self::getRectangle();
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return array<int, Point2D>
     */
    private function layout(array $connections): array
    {
        $frames = $this->frames($connections);

        return $frames[count($frames) - 1];
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return array<int, array<int, Point2D>>
     */
    private function frames(array $connections): array
    {
        return $this->built($connections)[0];
    }

    /**
     * @return array<int, array<int, true>>
     */
    private static function getK5(): array
    {
        $edges = [];

        for ($a = 0; $a < 5; $a++) {
            for ($b = $a + 1; $b < 5; $b++) {
                $edges[] = [$a, $b];
            }
        }

        return self::edgesToConnections($edges);
    }

    /**
     * @return array<int, array<int, true>>
     */
    private static function getK33(): array
    {
        return self::edgesToConnections(self::getK33Edges());
    }

    /**
     * @return list<array{int, int}>
     */
    private static function getK33Edges(): array
    {
        $edges = [];

        foreach ([0, 1, 2] as $a) {
            foreach ([3, 4, 5] as $b) {
                $edges[] = [$a, $b];
            }
        }

        return $edges;
    }

    /**
     * Вершины нумеруются с нуля подряд: так их ждёт merge().
     *
     * @param array<array{int, int}> $edges
     *
     * @return array<int, array<int, true>>
     */
    private static function edgesToConnections(array $edges): array
    {
        $connections = [];

        foreach ($edges as [$a, $b]) {
            $connections[$a][$b] = true;
            $connections[$b][$a] = true;
        }

        return $connections;
    }
}
