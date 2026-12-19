<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\ArticulationVertexesAggregate;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\PlanarServiceFactory;
use EugeneErg\Graphs\Aggregates\Trace;
use EugeneErg\Graphs\Services\ArcService;
use EugeneErg\Graphs\Services\CanvasService;
use EugeneErg\Graphs\Services\CoordinateService;
use EugeneErg\Graphs\Services\EdgeService;
use EugeneErg\Graphs\Services\GeometryService;
use EugeneErg\Graphs\Services\GraphService;
use EugeneErg\Graphs\Services\IntersectionService;
use EugeneErg\Graphs\Services\PlanarService;
use EugeneErg\Graphs\Services\SvgService;
use EugeneErg\Graphs\Services\TreeService;
use EugeneErg\Graphs\Services\VertexService;
use EugeneErg\Graphs\ValueObjects\DirectionGraph;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\GraphInterface;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;
use Exception;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionMethod;

abstract class AbstractTestCase extends TestCase
{
    /** @var array<string, array{array<int, array<int, Point2D>>, Trace}> */
    private static array $built = [];

    protected static function factory(): PlanarServiceFactory
    {
        return new PlanarServiceFactory();
    }

    /**
     * Кадры укладки вместе с журналом шагов. Построение детерминировано
     * и дорогое (на больших фикстурах — секунды), а почти каждый тест
     * начинает с него, поэтому один граф строится один раз за прогон.
     * Журнал после построения только читают. Тесты на детерминизм сюда
     * не ходят: они строят дважды сами.
     *
     * @param array<int, array<int, true>> $connections
     *
     * @return array{array<int, array<int, Point2D>>, Trace}
     */
    protected function built(array $connections): array
    {
        return self::$built[serialize($connections)] ??= $this->buildFresh($connections);
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return array{array<int, array<int, Point2D>>, Trace}
     */
    private function buildFresh(array $connections): array
    {
        $trace = new Trace();
        $frames = $this->getPlanarService()->connectionsToFrames($connections, new SliceAggregate(new ZeroSlice()), 100.0, $trace);

        return [$frames, $trace];
    }

    protected function getCanvasService(): CanvasService
    {
        return new CanvasService();
    }

    protected function getGraphService(?CanvasService $canvasService = null): GraphService
    {
        return new GraphService($canvasService ?? $this->getCanvasService());
    }

    protected function getTreeService(
        ?CanvasService $canvasService = null,
        ?GraphService $graphService = null,
    ): TreeService {
        $canvasService ??= $this->getCanvasService();

        return new TreeService(
            $canvasService,
            $graphService ?? $this->getGraphService($canvasService),
        );
    }

    protected function getVertexService(
        ?CanvasService $canvasService = null,
        ?GraphService $graphService = null,
        ?EdgeService $edgeService = null,
        ?IntersectionService $intersectionService = null,
    ): VertexService {
        $canvasService ??= $this->getCanvasService();
        $graphService ??= $this->getGraphService($canvasService);
        $intersectionService ??= $this->getIntersectService($canvasService);
        $edgeService ??= $this->getEdgeService($canvasService, $intersectionService, $graphService);

        return new VertexService($graphService, $edgeService);
    }

    protected function getArcService(): ArcService
    {
        return new ArcService();
    }

    protected function getGeometryService(): GeometryService
    {
        return new GeometryService();
    }

    protected function getCoordinateService(): CoordinateService
    {
        return self::factory()->coordinate();
    }

    protected function getSvgService(): SvgService
    {
        return self::factory()->svg();
    }

    /**
     * Сколько пар рёбер пересекается. У плоской укладки ноль.
     *
     * @param array<int, array<int, mixed>> $connections
     * @param array<int, Point2D> $coordinates
     */
    protected static function countCrossings(array $connections, array $coordinates): int
    {
        $geometry = new GeometryService();
        $edges = [];

        foreach ($connections as $vertexA => $connection) {
            foreach (array_keys($connection) as $vertexB) {
                if ($vertexA < $vertexB && isset($coordinates[$vertexA], $coordinates[$vertexB])) {
                    $edges[] = [$vertexA, $vertexB];
                }
            }
        }

        $count = count($edges);
        $result = 0;

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                [$a, $b] = $edges[$i];
                [$c, $d] = $edges[$j];

                if ($a === $c || $a === $d || $b === $c || $b === $d) {
                    continue;
                }

                if ($geometry->segmentsIntersect($coordinates[$a], $coordinates[$b], $coordinates[$c], $coordinates[$d])) {
                    $result++;
                }
            }
        }

        return $result;
    }

    /**
     * @param Edge[] $faces
     *
     * @return array<int, array<int, true>> связи, восстановленные по граням
     */
    protected static function facesToConnections(array $faces): array
    {
        $result = [];

        foreach ($faces as $face) {
            $vertexes = $face->vertexes;
            $count = count($vertexes);

            for ($i = 0; $i < $count; $i++) {
                $a = $vertexes[$i];
                $b = $vertexes[($i + 1) % $count];

                if ($a !== $b) {
                    $result[$a][$b] = true;
                    $result[$b][$a] = true;
                }
            }
        }

        return $result;
    }

    /**
     * @param array<int, Point2D> $coordinates
     */
    protected static function getMinVertexDistance(array $coordinates): float
    {
        $geometry = new GeometryService();
        $points = array_values($coordinates);
        $count = count($points);
        $result = INF;

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $result = min($result, $geometry->distance($points[$i], $points[$j]));
            }
        }

        return $result === INF ? .0 : $result;
    }

    /**
     * Насколько укладка читаема: ближайшее расстояние и между вершинами,
     * и между вершиной и чужим ребром. Разнести вершины мало — вершина,
     * налезшая на чужое ребро, читается как пересечение, которого нет.
     *
     * @param array<int, Point2D> $coordinates
     * @param array<int, array<int, true>> $connections
     */
    protected static function getReadability(array $coordinates, array $connections): float
    {
        $geometry = new GeometryService();
        $result = self::getMinVertexDistance($coordinates);

        foreach ($coordinates as $vertex => $point) {
            foreach ($connections as $vertexA => $row) {
                foreach (array_keys($row) as $vertexB) {
                    if ($vertexA < $vertexB
                        && $vertex !== $vertexA
                        && $vertex !== $vertexB
                        && isset($coordinates[$vertexA], $coordinates[$vertexB])
                    ) {
                        $result = min($result, $geometry->distanceToSegment($point, $coordinates[$vertexA], $coordinates[$vertexB]));
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Полный конвейер до граней: связи => [внешняя грань, внутренние грани].
     *
     * @param array<int, array<int, true>> $connections
     *
     * @return array{Edge, Edge[]}
     *
     * @throws Exception
     */
    protected function getFaces(array $connections, ?SliceAggregate $slice = null): array
    {
        $slice ??= new SliceAggregate(new ZeroSlice());
        $graphService = $this->getGraphService();
        $graph = $graphService->createFromConnections($connections);
        $subGraphs = $graphService->splitGraphOnDisconnected($graph);
        $tree = $this->getTreeService()->fromConnectionGraph(new ArticulationVertexesAggregate($subGraphs[0]));
        $edgeService = $this->getEdgeService();
        $cube = [];

        foreach ($tree->branches as $position => $branch) {
            $treeEdge = $edgeService->splitOnTreeEdges($branch, $slice);
            $list = [$treeEdge->edge];
            $parents = [$treeEdge];

            for ($i = 0; $i < count($parents); $i++) {
                foreach ($parents[$i]->children as $child) {
                    $child->children === [] ? $list[] = $child->edge : $parents[] = $child;
                }
            }

            $cube[$position] = $list;
        }

        $faces = $this->getVertexService()->mergeTree($cube, $tree->connections, $slice);
        uasort($faces, static fn (Edge $a, Edge $b): int => count($b->vertexes) <=> count($a->vertexes));
        /** @var int $outerKey */
        $outerKey = $slice->getKey($faces);
        $outerEdge = $faces[$outerKey];
        unset($faces[$outerKey]);

        return [$outerEdge, array_values($faces)];
    }

    protected function getPlanarService(): PlanarService
    {
        return self::factory()->create();
    }

    /**
     * Связи по списку рёбер; вершины перечисляются в порядке появления,
     * поэтому ключи сортируются.
     *
     * @param array<array{int, int}> $edges
     *
     * @return array<int, array<int, true>>
     */
    protected static function edgesToConnections(array $edges): array
    {
        $connections = [];

        foreach ($edges as [$a, $b]) {
            $connections[$a][$b] = true;
            $connections[$b][$a] = true;
        }

        ksort($connections);

        return $connections;
    }

    /**
     * @return array<int, array<int, true>>
     */
    protected static function getSimpleTriangle(int $shift = 0): array
    {
        return self::shiftVertexes($shift, self::loadGraph('SimpleTriangle'));
    }

    /**
     * @return array<int, array<int, true>>
     */
    protected static function getLine(int $shift = 0): array
    {
        return self::shiftVertexes($shift, self::loadGraph('Line'));
    }

    /**
     * @return array<int, array<int, true>>
     */
    protected static function getThreeLines(int $shift = 0): array
    {
        return self::shiftVertexes($shift, self::loadGraph('ThreeConnectedLInes'));
    }

    /**
     * @return array<int, array<int, true>>
     */
    protected static function getDot(int $shift = 0): array
    {
        return self::shiftVertexes($shift, self::loadGraph('Dot'));
    }

    /**
     * @return array<int, array<int, true>>
     */
    protected static function getRectangle(int $shift = 0): array
    {
        return self::shiftVertexes($shift, self::loadGraph('SimpleRectangle'));
    }

    /**
     * @return array<int, array<int, true>>
     */
    protected static function getTriangleInTriangle(int $shift = 0): array
    {
        return self::shiftVertexes($shift, self::loadGraph('TriangleInTriangle'));
    }

    /**
     * @return array<int, array<int, true>>
     */
    protected static function getK5(): array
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
    protected static function getK33(): array
    {
        return self::edgesToConnections(self::getK33Edges());
    }

    /**
     * @return list<array{int, int}>
     */
    protected static function getK33Edges(): array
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
     * @return array<int, array<int, true>>
     */
    protected static function getTriangleInTriangleInTriangle(int $shift = 0): array
    {
        return self::shiftVertexes($shift, self::loadGraph('TriangleInTriangleInTriangle'));
    }

    /**
     * Звезда с центром 5 и хвостом 5–3–0. Соседи вершины 5 идут по возрастанию:
     * в таком порядке точка 5 раньше попадала в список сочленений трижды,
     * TreeService вырезал несуществующую ветвь 5–1–3, и укладка падала.
     *
     * @return array<int, array<int, true>>
     */
    protected static function getStarWithTail(): array
    {
        return [
            0 => [3 => true],
            1 => [5 => true],
            2 => [5 => true],
            3 => [0 => true, 5 => true],
            4 => [5 => true],
            5 => [1 => true, 2 => true, 3 => true, 4 => true],
        ];
    }

    /**
     * Дерево на 7 вершинах: 5 держит 0, 1, 2; на 0 висит 6, на 2 — цепочка 2–4–3.
     * Раньше разрезание по точкам сочленения давало ветвь 5–0–6–2, которой
     * в графе нет: куски {0, 6} и {2, 4, 3} получали один цвет заливки.
     *
     * @return array<int, array<int, true>>
     */
    protected static function getForkedTree(): array
    {
        return [
            0 => [5 => true, 6 => true],
            1 => [5 => true],
            2 => [4 => true, 5 => true],
            3 => [4 => true],
            4 => [2 => true, 3 => true],
            5 => [0 => true, 1 => true, 2 => true],
            6 => [0 => true],
        ];
    }

    /**
     * @return array<int, array<int, true>>
     */
    protected static function getBig1(int $shift = 0): array
    {
        return self::shiftVertexes($shift, self::loadGraph('Big1'));
    }

    /**
     * Большой несвязный граф с перешейками: два куска, в каждом несколько
     * двусвязных блоков, висящие деревья и точки сочленения между ними.
     *
     * @return array<int, array<int, true>>
     */
    protected static function getBig2(int $shift = 0): array
    {
        return self::shiftVertexes($shift, self::loadGraph('Big2'));
    }

    /**
     * Семь несвязных кусков, в каждом семь двусвязных: цепочка из семи
     * треугольников на общих вершинах сочленения.
     *
     * @return array<int, array<int, true>>
     */
    protected static function getSevenBySeven(int $shift = 0): array
    {
        return self::shiftVertexes($shift, self::loadGraph('SevenBySeven'));
    }

    /**
     * Три несвязных куска, в каждом три двусвязных, и каждый двусвязный —
     * колесо с семью спицами, то есть семь полей внутри и обод снаружи.
     *
     * @return array<int, array<int, true>>
     */
    protected static function getSevenFields(int $shift = 0): array
    {
        return self::shiftVertexes($shift, self::loadGraph('SevenFields'));
    }

    /**
     * @return array<int, array<int, true>>
     */
    protected static function getSmallTree(int $shift = 0): array
    {
        return self::shiftVertexes($shift, self::loadGraph('SmallTree'));
    }

    /**
     * Граф-фикстура из tests/Cases/Graphs. Файл отдаёт что угодно,
     * поэтому форма проверяется здесь, а не принимается на веру.
     *
     * @return array<int, array<int, true>>
     */
    protected static function loadGraph(string $name): array
    {
        $connections = require __DIR__.'/Cases/Graphs/'.$name.'.php';

        if (! is_array($connections)) {
            throw new LogicException(sprintf('Фикстура %s — не массив.', $name));
        }

        $result = [];

        foreach ($connections as $vertexA => $connection) {
            if (! is_int($vertexA) || ! is_array($connection)) {
                throw new LogicException(sprintf('Фикстура %s: вершина %s задана неверно.', $name, $vertexA));
            }

            $result[$vertexA] = [];

            foreach ($connection as $vertexB => $value) {
                if (! is_int($vertexB) || $value !== true) {
                    throw new LogicException(sprintf('Фикстура %s: связь %d-%s задана неверно.', $name, $vertexA, $vertexB));
                }

                $result[$vertexA][$vertexB] = true;
            }
        }

        return $result;
    }

    /**
     * @param array<int, array<int, true>> $connections
     *
     * @return array<int, array<int, true>>
     */
    protected static function shiftVertexes(int $shift, array $connections): array
    {
        return $shift === 0
            ? $connections
            : self::setVertexes(array_map(static fn (int $vertex): int => $vertex + $shift, array_keys($connections)), $connections);
    }

    /**
     * @param int[] $vertexes новые номера вершин, по порядку ключей $connections
     * @param array<int, array<int, true>> $connections
     *
     * @return array<int, array<int, true>>
     */
    protected static function setVertexes(array $vertexes, array $connections): array
    {
        $result = [];
        $replayVertexes = array_combine(array_keys($connections), $vertexes);

        foreach ($connections as $vertexA => $connection) {
            foreach ($connection as $vertexB => $value) {
                $result[$replayVertexes[$vertexA]][$replayVertexes[$vertexB]] = $value;
            }
        }

        return $result;
    }

    /**
     * Несколько графов в одном: вершины каждого следующего сдвигаются
     * за вершины предыдущих. Вершины каждого графа — 0..n-1 подряд.
     *
     * @param array<int, array<int, true>> ...$allConnections
     *
     * @return array<int, array<int, true>>
     */
    protected static function merge(array ...$allConnections): array
    {
        $result = [];
        $shift = 0;

        foreach ($allConnections as $connections) {
            $count = count($connections);

            for ($vertexA = 0; $vertexA < $count; $vertexA++) {
                $result[$vertexA + $shift] = [];

                foreach ($connections[$vertexA] ?? throw new LogicException('Вершины графа должны идти 0..n-1.') as $vertexB => $value) {
                    $result[$vertexA + $shift][$vertexB + $shift] = $value;
                }
            }

            $shift += $count;
        }

        return $result;
    }

    /**
     * Матрица смежности строками: так расхождение видно глазами.
     * Ключ — вершина (числовой ключ PHP хранит как int), у шапки — пробелы.
     *
     * @return array<int|string, string>
     */
    protected static function graphToMatrix(GraphInterface $graph): array
    {
        $sizes = [];
        $maxSize = 0;
        $row = [];

        $vertexes = $graph->getVertexes();
        sort($vertexes);

        foreach ($vertexes as $vertex) {
            $row[] = $vertex;
            $size = strlen((string) $vertex);
            $sizes[] = $size;
            $maxSize = max($size, $maxSize);
        }

        $stringRow = implode('|', $row);
        $result = [str_pad('', $maxSize) => $stringRow];

        foreach ($vertexes as $vertexA) {
            $row = [];
            $key = str_pad((string) $vertexA, $maxSize);

            foreach ($vertexes as $pos => $vertexB) {
                $row[] = str_pad($graph->hasValue($vertexA, $vertexB) ? self::cell($graph->getValue($vertexA, $vertexB)) : '', $sizes[$pos]);
            }

            $result[$key] = implode('|', $row);
        }

        return $result;
    }

    /**
     * Значение связи так, как его пишет матрица: true — «1», false — пусто.
     */
    private static function cell(mixed $value): string
    {
        return match (true) {
            $value === true => '1',
            $value === false, $value === null => '',
            is_int($value) => (string) $value,
            default => throw new LogicException('Неожиданное значение связи: '.get_debug_type($value)),
        };
    }

    /**
     * @template TKey of array-key
     * @template TValue
     * @template TResult
     *
     * @param array<TKey, TValue> $list
     * @param callable(TValue): TResult $callback
     *
     * @return array<TKey, TResult>
     */
    protected static function changeValue(array $list, callable $callback): array
    {
        return array_map($callback, $list);
    }

    protected function getIntersectService(?CanvasService $canvasService = null): IntersectionService
    {
        return new IntersectionService($canvasService ?? $this->getCanvasService());
    }

    protected function getEdgeService(
        ?CanvasService $canvasService = null,
        ?IntersectionService $intersectionService = null,
        ?GraphService $graphService = null,
    ): EdgeService {
        $canvasService ??= $this->getCanvasService();

        return new EdgeService(
            $canvasService,
            $intersectionService ?? $this->getIntersectService($canvasService),
            $graphService ?? $this->getGraphService($canvasService),
        );
    }

    /**
     * @param array{object, string} $callback объект и имя его закрытого метода
     */
    protected function runPrivateMethod(array $callback, mixed &...$parameters): mixed
    {
        try {
            $method = new ReflectionMethod(...$callback);
            $method->setAccessible(true);

            return $method->invokeArgs($callback[0], $parameters);
        } catch (ReflectionException $exception) {
            throw new LogicException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * @param array<int, array<int, bool>> $branch
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    protected function arrayToDirectionGraph(array $branch): DirectionGraph
    {
        return $this->getGraphService()->graphToDirection($this->getGraphService()->createFromConnections($branch));
    }
}
