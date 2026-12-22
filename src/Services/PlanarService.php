<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\ArticulationVertexesAggregate;
use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\Aggregates\Trace;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Embedding;
use EugeneErg\Graphs\ValueObjects\Graph;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\StageKind;
use EugeneErg\Graphs\ValueObjects\Tree;
use EugeneErg\Graphs\ValueObjects\TreeEdge;
use Exception;

/**
 * Собирает плоскую укладку графа: от списка связей до координат вершин
 * и всех промежуточных кадров. Картинку из них рисует
 * `PlanarAnimationService`; здесь ни рассказа, ни SVG нет.
 *
 * Граф разбивается на связные куски, каждый кусок — на двусвязные ветви,
 * ветви — на грани. Грани склеиваются в единую плоскую укладку, по ней
 * расставляются координаты, и укладка расслабляется до читаемого вида.
 */
readonly class PlanarService
{
    /** На этом шаге вершины едут, поэтому к нему привязаны кадры укладки. */
    public const string RELAX_CAPTION = 'Расслабление: вершины расходятся, не теряя планарности';

    public function __construct(
        private GraphService $graphService,
        private TreeService $treeService,
        private EdgeService $edgeService,
        private VertexService $vertexService,
        private FieldOrderService $fieldOrder,
        private CoordinateService $coordinateService,
        private RelaxationInterface $relaxation,
        private GeometryService $geometry,
        private EmbeddingService $embedding,
    ) {
    }

    /**
     * Итоговая укладка: вершина => координата.
     *
     * @param array<int, array<int, true>> $connections
     *
     * @return array<int, Point2D>
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws NotPlanarGraphException
     * @throws IncompatibleConstraintException
     * @throws Exception
     */
    public function connectionsToCoordinates(
        array $connections,
        SliceAggregate $sliceAggregate,
        float $radius = 100.0,
        ?OuterFace $outerFace = null,
    ): array {
        $frames = $this->connectionsToFrames($connections, $sliceAggregate, $radius, outerFace: $outerFace);

        return $frames[count($frames) - 1];
    }

    /**
     * Проверить, что граф плоский, не строя координат: найти грани каждого
     * куска.
     *
     * @param array<int, array<int, true>> $connections
     *
     * @throws NotPlanarGraphException с ребром, которому не нашлось грани
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws Exception
     */
    public function assertPlanar(array $connections, SliceAggregate $sliceAggregate): void
    {
        $graph = $this->graphService->createFromConnections($connections);

        foreach ($this->graphService->splitGraphOnDisconnected($graph) as $subGraph) {
            $this->getComponentFaces($subGraph, $sliceAggregate);
        }
    }

    /**
     * Укладка без координат: порядок рёбер вокруг вершин и грани, по одной
     * на связный кусок. Та же укладка, что у `connectionsToCoordinates()`
     * с тем же срезом, но без Татта и расслабления, а это почти всё время
     * построения. Вершины без рёбер в ответ не попадают: порядка у них нет.
     *
     * @param array<int, array<int, true>> $connections
     *
     * @return list<Embedding>
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws NotPlanarGraphException
     * @throws IncompatibleConstraintException
     * @throws Exception
     */
    public function connectionsToEmbeddings(
        array $connections,
        SliceAggregate $sliceAggregate,
        ?OuterFace $outerFace = null,
    ): array {
        $subGraphs = $this->graphService->splitGraphOnDisconnected($this->graphService->createFromConnections($connections));
        $this->checkOuterFaceComponent($outerFace, $subGraphs);
        $result = [];

        foreach ($subGraphs as $subGraph) {
            $part = $this->getComponentFaces(
                $subGraph,
                $sliceAggregate,
                null,
                $outerFace?->isWithin($subGraph->vertexes) === true ? $outerFace : null,
            );

            if ($part !== null && count($subGraph->vertexes) > 1) {
                $result[] = $this->embedding->fromFaces(
                    $part[0],
                    $part[1],
                    array_intersect_key($connections, array_flip($subGraph->vertexes)),
                );
            }
        }

        return $result;
    }

    /**
     * Все состояния укладки по порядку. Нулевой кадр — исходный клубок:
     * все вершины на одной окружности в порядке номеров.
     *
     * @param array<int, array<int, true>> $connections
     *
     * @return array<int, array<int, Point2D>>
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws NotPlanarGraphException
     * @throws IncompatibleConstraintException
     * @throws Exception
     */
    public function connectionsToFrames(
        array $connections,
        SliceAggregate $sliceAggregate,
        float $radius = 100.0,
        ?Trace $trace = null,
        ?OuterFace $outerFace = null,
    ): array {
        $graph = $this->graphService->createFromConnections($connections);
        $trace?->add(StageKind::Graph, sprintf('Граф: вершин — %d, рёбер — %d', count($connections), $this->countEdges($connections)));

        // Сжимать двусвязные группы вершин не нужно: дальше между ними ищется расстояние.

        // Сначала разбираем весь граф на поля, и только потом строим: иначе
        // рассказ скачет между разбором одного куска и сборкой другого.
        $parts = [];

        $subGraphs = $this->graphService->splitGraphOnDisconnected($graph, $trace);
        $this->checkOuterFaceComponent($outerFace, $subGraphs);

        foreach ($subGraphs as $subGraph) {
            $parts[] = $this->getComponentFaces(
                $subGraph,
                $sliceAggregate,
                $trace,
                $outerFace?->isWithin($subGraph->vertexes) === true ? $outerFace : null,
            );
        }

        $components = [];

        foreach ($parts as $part) {
            $components[] = $part === null
                ? [[]]
                : $this->getComponentFrames($part[0], $part[1], $radius, $trace);
        }

        // Вершина без связей не попадает ни в один кусок, но на картинке быть обязана.
        foreach ($this->getPlacedVertexes($components) as $vertex => $placed) {
            unset($connections[$vertex]);
        }

        foreach (array_keys($connections) as $vertex) {
            $components[] = [[$vertex => new Point2D()]];
        }

        if ($components === []) {
            return [[]];
        }

        $trace?->add(StageKind::Relax, self::RELAX_CAPTION);

        $frames = $this->mergeComponents($this->shiftComponents($components, $radius));
        $tangled = $this->coordinateService->getTangledCoordinates(
            array_keys($frames[0]),
            $this->getTangledRadius($frames[count($frames) - 1], $radius),
        );

        array_unshift($frames, $tangled);

        return $frames;
    }

    /**
     * Связный граф без расслабления: склеенные грани, внешняя грань и
     * начальный Татт — то, с чего расслабление начинает. Нужно выворачиванию:
     * ему мало итоговых координат, ему нужны звёзды граней.
     *
     * @param array<int, array<int, true>> $connections
     *
     * @return array{outer: Edge, faces: array<array-key, Edge>, start: array<int, Point2D>}|null null, если граней нет
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws NotPlanarGraphException
     * @throws IncompatibleConstraintException
     * @throws Exception
     */
    public function connectionsToModel(
        array $connections,
        SliceAggregate $sliceAggregate,
        float $radius = 100.0,
        ?OuterFace $outerFace = null,
    ): ?array {
        $graph = $this->graphService->createFromConnections($connections);
        $subGraphs = $this->graphService->splitGraphOnDisconnected($graph);

        if (count($subGraphs) !== 1) {
            return null;
        }

        $part = $this->getComponentFaces($subGraphs[array_key_first($subGraphs)], $sliceAggregate, null, $outerFace);

        if ($part === null) {
            return null;
        }

        [$outerEdge, $faces] = $part;
        $coordinates = $this->coordinateService->getOuterCoordinates($outerEdge, $radius);

        return [
            'outer' => $outerEdge,
            'faces' => $faces,
            'start' => $this->coordinateService->getBarycentricCoordinates($outerEdge, $faces, $coordinates),
        ];
    }

    /**
     * @param array<int, array<int, mixed>> $connections
     */
    private function countEdges(array $connections): int
    {
        $result = 0;

        foreach ($connections as $vertexA => $connection) {
            foreach (array_keys($connection) as $vertexB) {
                if ($vertexA < $vertexB) {
                    $result++;
                }
            }
        }

        return $result;
    }

    /**
     * @param array<int, array<int, array<int, Point2D>>> $components
     *
     * @return array<int, true>
     */
    private function getPlacedVertexes(array $components): array
    {
        $result = [];

        foreach ($components as $frames) {
            foreach ($frames as $frame) {
                foreach (array_keys($frame) as $vertex) {
                    $result[$vertex] = true;
                }
            }
        }

        return $result;
    }

    /**
     * Разбор одного связного куска: ветви, поля, внешняя грань.
     *
     * @return array{Edge, Edge[]}|null null, если граней не нашлось
     *
     * @throws Exception
     */
    private function getComponentFaces(
        Graph $subGraph,
        SliceAggregate $sliceAggregate,
        ?Trace $trace = null,
        ?OuterFace $outerFace = null,
    ): ?array {
        $tree = $this->treeService->fromConnectionGraph(new ArticulationVertexesAggregate($subGraph), $trace);
        $faces = $this->treeToFaces($tree, $sliceAggregate, $trace);

        // Срез выбирает внешнюю грань по позиции, поэтому кандидаты ставятся
        // в порядке предпочтения: чем грань крупнее, тем больше места внутри
        // остаётся остальным вершинам.
        uasort($faces, static fn (Edge $a, Edge $b): int => count($b->vertexes) <=> count($a->vertexes));

        $outerKey = $outerFace === null
            ? $sliceAggregate->getKey($faces)
            : $this->getOuterFaceKey($outerFace, $faces);

        if ($outerKey === null) {
            return null;
        }

        $outerEdge = $faces[$outerKey];
        unset($faces[$outerKey]);

        $trace?->add(
            StageKind::Faces,
            sprintf('Граней плоской укладки: %d', count($faces) + 1),
            array_map(static fn (Edge $face): array => array_values(array_unique($face->vertexes)), array_values($faces)),
        );
        $trace?->add(
            StageKind::OuterFace,
            sprintf('Внешняя грань: %s', implode(' - ', $outerEdge->vertexes)),
            [],
            $outerEdge->vertexes,
        );

        return [$outerEdge, $faces];
    }

    /**
     * Поле, заданное пользователем, должно лежать в одном связном куске:
     * у каждого куска своя плоскость, и общего поля у них нет.
     *
     * @param Graph[] $subGraphs
     *
     * @throws IncompatibleConstraintException
     */
    private function checkOuterFaceComponent(?OuterFace $outerFace, array $subGraphs): void
    {
        if ($outerFace === null) {
            return;
        }

        foreach ($subGraphs as $subGraph) {
            if ($outerFace->isWithin($subGraph->vertexes)) {
                return;
            }
        }

        $touched = array_filter($subGraphs, static fn (Graph $graph): bool => $outerFace->touches($graph->vertexes));

        throw new IncompatibleConstraintException(match (count($touched)) {
            0 => sprintf('Поле %s: таких вершин в графе нет.', $outerFace->describe()),
            1 => sprintf('Поле %s: не все его вершины есть в графе.', $outerFace->describe()),
            default => sprintf(
                'Поле %s: его вершины лежат в разных несвязных кусках графа, а у каждого куска своя плоскость.',
                $outerFace->describe(),
            ),
        });
    }

    /**
     * Грань, совпадающая с полем пользователя. Если такой нет, сообщение
     * перечисляет грани, которые есть: из них и можно выбирать.
     *
     * @param Edge[] $faces
     *
     * @throws IncompatibleConstraintException
     */
    private function getOuterFaceKey(OuterFace $outerFace, array $faces): int|string
    {
        foreach ($faces as $key => $face) {
            if ($outerFace->matches($face)) {
                return $key;
            }
        }

        throw new IncompatibleConstraintException(sprintf(
            'Поле %s не грань укладки. Грани: %s.',
            $outerFace->describe(),
            implode('; ', array_map(static fn (Edge $face): string => implode('-', $face->vertexes), $faces)),
        ));
    }

    /**
     * Кадры укладки одного связного куска: построение по полям и расслабление.
     *
     * @param Edge[] $faces
     *
     * @return array<int, array<int, Point2D>>
     */
    private function getComponentFrames(Edge $outerEdge, array $faces, float $radius, ?Trace $trace = null): array
    {
        if ($trace !== null) {
            $this->traceBuild($trace, $outerEdge, $faces);
        }

        $coordinates = $this->coordinateService->getOuterCoordinates($outerEdge, $radius);
        $barycentric = $this->coordinateService->getBarycentricCoordinates($outerEdge, $faces, $coordinates);

        return $this->relaxation->relaxSteps($outerEdge, $faces, $barycentric);
    }

    /**
     * Журнал: внешняя грань, потом поля по одному. У каждого шага — все
     * уложенные вершины, обход, который он прокладывает (по нему видно, какие
     * рёбра уже легли), и само поле.
     *
     * @param Edge[] $faces
     */
    private function traceBuild(Trace $trace, Edge $outerEdge, array $faces): void
    {
        $order = $this->fieldOrder->getOrder($outerEdge, $faces);
        $walk = array_values($outerEdge->vertexes);
        $laid = array_fill_keys($walk, true);
        $trace->add(StageKind::Order, sprintf('Порядок полей определён: полей — %d', count($order)));
        // Внешняя грань — замкнутый обход, первая вершина повторяется.
        $trace->add(
            StageKind::Build,
            sprintf('Кладём внешнюю грань на окружность: %s', implode(' - ', $walk)),
            [array_keys($laid), [...$walk, ...array_slice($walk, 0, 1)], $walk],
        );

        foreach ($order as $number => [$face, $path]) {
            $added = array_keys(array_diff_key(array_flip($path), $laid));
            $laid += array_fill_keys($added, true);
            $trace->add(
                StageKind::Build,
                sprintf('Добавляем поле %d: %s', $number + 1, implode(' - ', $face->vertexes)),
                [array_keys($laid), $path, $face->vertexes],
                $added,
            );
        }
    }

    /**
     * Разносит связные куски по горизонтали, чтобы они не наезжали друг на друга.
     *
     * @param array<int, array<int, array<int, Point2D>>> $components
     *
     * @return array<int, array<int, array<int, Point2D>>>
     */
    private function shiftComponents(array $components, float $radius): array
    {
        if (count($components) < 2) {
            return $components;
        }

        $gap = $radius / 2;
        $offset = .0;
        $result = [];

        foreach ($components as $frames) {
            [$minX, $maxX] = $this->getHorizontalBounds($frames);
            $shift = $offset - $minX;
            $result[] = array_map(
                static fn (array $frame): array => array_map(
                    static fn (Point2D $point): Point2D => new Point2D($point->x + $shift, $point->y),
                    $frame,
                ),
                $frames,
            );
            $offset += $maxX - $minX + $gap;
        }

        return $result;
    }

    /**
     * @param array<int, array<int, Point2D>> $frames
     *
     * @return array{float, float}
     */
    private function getHorizontalBounds(array $frames): array
    {
        $min = INF;
        $max = -INF;

        foreach ($frames as $frame) {
            foreach ($frame as $point) {
                $min = min($min, $point->x);
                $max = max($max, $point->x);
            }
        }

        return $min === INF ? [.0, .0] : [$min, $max];
    }

    /**
     * Куски расслабляются одновременно, поэтому короткие последовательности
     * кадров продлеваются последним состоянием.
     *
     * @param array<int, array<int, array<int, Point2D>>> $components
     *
     * @return array<int, array<int, Point2D>>
     */
    private function mergeComponents(array $components): array
    {
        if ($components === []) {
            return [];
        }

        $length = max(array_map(count(...), $components));
        $result = [];

        for ($i = 0; $i < $length; $i++) {
            $frame = [];

            foreach ($components as $frames) {
                $frame += $frames[min($i, count($frames) - 1)];
            }

            ksort($frame);
            $result[] = $frame;
        }

        return $result;
    }

    /**
     * Радиус исходного клубка.
     *
     * Вершины на окружности должны стоять не теснее, чем в итоговой укладке,
     * иначе клубок слипается в кашу и разглядеть в нём нечего.
     *
     * @param array<int, Point2D> $frame итоговая укладка
     */
    private function getTangledRadius(array $frame, float $radius): float
    {
        $count = count($frame);

        if ($count < 2) {
            return $radius;
        }

        $spacing = max($this->getMinVertexDistance($frame), $radius / 4);

        return max($radius, $spacing / (2 * sin(M_PI / $count)));
    }

    /**
     * @param array<int, Point2D> $frame
     */
    private function getMinVertexDistance(array $frame): float
    {
        $points = array_values($frame);
        $count = count($points);
        $result = INF;

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $result = min($result, $this->geometry->distance($points[$i], $points[$j]));
            }
        }

        return $result === INF ? .0 : $result;
    }

    /**
     * @return Edge[]
     */
    private function edgeToList(TreeEdge $tree): array
    {
        $parents = [$tree];
        $result = [$tree->edge];

        for ($i = 0; $i < count($parents); $i++) {
            $parent = $parents[$i];

            foreach ($parent->children as $child) {
                $child->children === [] ? $result[] = $child->edge : $parents[] = $child;
            }
        }

        return $result;
    }

    /**
     * @return Edge[]
     *
     * @throws Exception
     */
    private function treeToFaces(Tree $tree, SliceAggregate $sliceAggregate, ?Trace $trace = null): array
    {
        /** @var Edge[][] $edgesCube */
        $edgesCube = [];

        foreach ($tree->branches as $branchPos => $branch) {
            $edgesCube[$branchPos] = $this->edgeToList(
                $this->edgeService->splitOnTreeEdges($branch, $sliceAggregate, trace: $trace),
            );
        }

        return $this->vertexService->mergeTree($edgesCube, $tree->connections, $sliceAggregate, $trace);
    }
}
