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
use EugeneErg\Graphs\ValueObjects\Graph;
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
     * Набор граней — это укладка на сфере: граней ровно E − V + 2, и каждое
     * ребро лежит ровно в двух. Рёбра считаются по самим граням, то есть
     * вместе со связками склейки.
     *
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getFaceInvariantGraphs')]
    public function testEveryEdgeLiesInExactlyTwoFaces(array $connections): void
    {
        $graphService = $this->getGraphService();
        $component = $graphService->splitGraphOnDisconnected($graphService->createFromConnections($connections))[0] ?? null;
        self::assertInstanceOf(Graph::class, $component);
        // До вызова: параметры уходят по ссылке, и тип после него теряется.
        $vertexCount = count($component->vertexes);
        $slice = new SliceAggregate(new ZeroSlice());
        $result = $this->runPrivateMethod([$this->getPlanarService(), 'getComponentFaces'], $component, $slice);
        self::assertIsArray($result);
        [$outer, $faces] = $result;
        self::assertInstanceOf(Edge::class, $outer);
        self::assertIsArray($faces);

        $uses = [];

        foreach ([$outer, ...$faces] as $face) {
            self::assertInstanceOf(Edge::class, $face);
            $walk = $face->vertexes;
            $count = count($walk);

            for ($i = 0; $i < $count; $i++) {
                $a = $walk[$i];
                $b = $walk[($i + 1) % $count];
                $key = min($a, $b).'-'.max($a, $b);
                $uses[$key] = ($uses[$key] ?? 0) + 1;
            }
        }

        self::assertSame([], array_filter($uses, static fn (int $times): bool => $times !== 2), 'Рёбра не ровно в двух гранях.');
        self::assertCount(count($uses) - $vertexCount + 2, [$outer, ...$faces]);
    }

    /**
     * @return array<string, array{array<int, array<int, true>>}>
     */
    public static function getFaceInvariantGraphs(): array
    {
        return [
            // Последняя грань 1-3-4 целиком из рёбер, уже бывших границей
            // соседей: раньше она пропадала.
            'K5 без ребра' => [self::edgesToConnections([[0, 1], [0, 2], [0, 3], [0, 4], [1, 2], [1, 3], [1, 4], [2, 4], [3, 4]])],
            // Теряла три грани, и укладка падала с TypeError.
            'триангуляция на 13 вершинах' => [self::edgesToConnections([[0, 3], [0, 5], [0, 6], [0, 9], [1, 2], [1, 5], [1, 7], [1, 9], [2, 7], [2, 9], [3, 4], [3, 5], [3, 6], [3, 9], [3, 10], [3, 11], [3, 12], [4, 5], [4, 7], [4, 9], [4, 10], [4, 12], [5, 6], [5, 7], [5, 9], [7, 9], [8, 10], [8, 11], [8, 12], [9, 12], [10, 11], [10, 12], [11, 12]])],
            'звезда с хвостом' => [self::getStarWithTail()],
            'развилка' => [self::getForkedTree()],
            'общая точка в начале обхода' => [self::edgesToConnections([[0, 1], [0, 2], [0, 3], [0, 4], [0, 8], [1, 3], [1, 6], [2, 4], [2, 6], [3, 5], [3, 6], [3, 7], [4, 5], [4, 6], [4, 7], [6, 8]])],
            'Big1' => [self::getBig1()],
            'Big2' => [self::getBig2()],
            'семь на семь' => [self::getSevenBySeven()],
            'треугольник в треугольнике в треугольнике' => [self::getTriangleInTriangleInTriangle()],
        ];
    }

    /**
     * Графы, на которых раньше падала укладка.
     *
     * @param array<int, array<int, true>> $connections
     */
    #[DataProvider('getGraphsThatUsedToFail')]
    public function testGraphThatUsedToFailIsLaidOut(array $connections): void
    {
        $layout = $this->layout($connections);

        $placed = array_keys($layout);
        sort($placed);
        $vertexes = array_keys($connections);
        sort($vertexes);

        self::assertSame($vertexes, $placed, 'У каждой вершины должна быть координата.');
        self::assertSame(0, self::countCrossings($connections, $layout));
    }

    /**
     * @return array<string, array{array<int, array<int, true>>}>
     */
    public static function getGraphsThatUsedToFail(): array
    {
        return [
            // Точка сочленения с тремя ветвями попадала в список трижды.
            'звезда с хвостом' => [self::getStarWithTail()],
            // Соседние куски при разрезании получали один цвет заливки.
            'развилка' => [self::getForkedTree()],
            // Двусвязный и планарный, но объявлялся непланарным: два куска
            // с общей точкой в начале обхода считались несовместимыми.
            'общая точка в начале обхода' => [self::edgesToConnections([[0, 1], [0, 2], [0, 3], [0, 4], [0, 8], [1, 3], [1, 6], [2, 4], [2, 6], [3, 5], [3, 6], [3, 7], [4, 5], [4, 6], [4, 7], [6, 8]])],
        ];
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
            // Порядок соседей важен: в другом порядке эти графы отвергались
            // и раньше. Здесь же грани сходились у каждой вершины и на каждом
            // ребре, но склеивались в проективную плоскость: две грани
            // проходили общее ребро в одну сторону. Первый граф принимался
            // и рисовался с пересечениями, второй падал в `ArcService`.
            'триангуляция и лишнее ребро: проективная плоскость' => [[
                0 => [1 => true, 2 => true, 4 => true, 5 => true, 3 => true],
                1 => [0 => true, 2 => true, 5 => true, 4 => true],
                2 => [0 => true, 1 => true, 5 => true, 4 => true],
                3 => [0 => true, 5 => true, 4 => true],
                4 => [0 => true, 1 => true, 2 => true, 5 => true, 3 => true],
                5 => [0 => true, 1 => true, 2 => true, 4 => true, 3 => true],
            ]],
            'подразбиение K5: проективная плоскость' => [[
                0 => [1 => true, 2 => true, 4 => true, 5 => true],
                1 => [0 => true, 2 => true, 3 => true, 4 => true],
                2 => [0 => true, 1 => true, 3 => true, 4 => true],
                3 => [1 => true, 2 => true, 4 => true, 5 => true],
                4 => [0 => true, 1 => true, 2 => true, 3 => true],
                5 => [0 => true, 3 => true],
            ]],
            // Грани ориентируются, у каждой вершины смыкаются в кольцо — и
            // всё же склеиваются в тор. Это видно только по формуле Эйлера.
            'триангуляция и лишнее ребро: тор' => [[
                0 => [11 => true, 1 => true, 9 => true, 4 => true, 5 => true, 3 => true],
                1 => [7 => true, 9 => true, 0 => true, 4 => true, 10 => true, 2 => true, 3 => true],
                2 => [7 => true, 1 => true, 4 => true, 5 => true, 6 => true],
                3 => [11 => true, 1 => true, 0 => true, 5 => true, 6 => true],
                4 => [1 => true, 0 => true, 5 => true, 2 => true],
                5 => [0 => true, 4 => true, 2 => true, 6 => true, 3 => true],
                6 => [7 => true, 11 => true, 5 => true, 2 => true, 3 => true],
                7 => [11 => true, 8 => true, 6 => true, 2 => true, 10 => true, 1 => true],
                8 => [7 => true, 11 => true, 9 => true, 10 => true],
                9 => [11 => true, 8 => true, 1 => true, 0 => true, 10 => true],
                10 => [7 => true, 8 => true, 1 => true, 9 => true],
                11 => [7 => true, 8 => true, 9 => true, 0 => true, 6 => true, 3 => true],
            ]],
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
}
