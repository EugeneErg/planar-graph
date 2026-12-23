<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\Harness\Crossed;
use EugeneErg\Graphs\ValueObjects\Harness\Harness;
use EugeneErg\Graphs\ValueObjects\Harness\HarnessDrawing;
use EugeneErg\Graphs\ValueObjects\Harness\WirePiece;
use EugeneErg\Graphs\ValueObjects\Orthogonal\PadSize;
use EugeneErg\Graphs\ValueObjects\Point2D;
use Exception;
use InvalidArgumentException;

/**
 * Граф жгутом, как проводка в машине: рёбра — провода, которые собираются
 * в общие трассы и расходятся только у своих вершин.
 *
 * Сначала по полям графа выбирается каркас (`HarnessTopologyService`),
 * и места считаются сразу для него, тем же путём, что и для обычного
 * графа: невидимые связи (`FrameService`), Татт со звёздами, расслабление
 * подбором весов. Координат исходного графа здесь нет: прямым рёбрам и
 * жгуту нужны разные места. Потом по каркасу раскладываются провода
 * (`HarnessGeometryService`). Несвязные куски ставятся в ряд.
 *
 * Если вершины уже стоят, каркас ищется между ними (`HarnessPlaceService`);
 * так же правится и готовый рисунок.
 */
final readonly class HarnessLayoutService
{
    private const float GAP = 60.0;

    public function __construct(
        private PlanarService $planar,
        private CrossingService $crossing,
        private HarnessTopologyService $topology,
        private HarnessPlaceService $place,
        private FrameService $frame,
        private EmbeddingService $embedding,
        private CoordinateService $coordinate,
        private TutteWeightsRelaxation $relaxation,
        private HarnessGeometryService $geometry,
        private HarnessSvgService $svg,
    ) {
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param float $force сила стягивания от 0 (прямые рёбра) до 1 (один
     *     ствол со всем, что можно в него собрать). Чем она больше, тем
     *     короче трассы и длиннее сами провода
     * @param bool $insulated провода в изоляции: им можно пересекаться,
     *     и граф может быть непланарным. Плоский граф от этого не меняется.
     *     С заданным внешним полем граф всё равно должен быть плоским
     * @param array<int, Point2D>|null $places места всех вершин, ось y вниз.
     *     Рисунок выходит в другом масштабе, но вершины стоят так же.
     *     Без пересечений при заданных местах не обойтись, поэтому только
     *     вместе с `$insulated`
     * @param array<int, PadSize> $sizes размеры вершин в тех же единицах, что и места: чужие провода
     *     их обходят. Вершина без размера — точка. Без мест не действует
     * @param float|null $scale во сколько раз растянуть места. Где тесно, провода лягут плотнее, но только там.
     *     null — сколько понадобится, чтобы везде лежали одинаково. Без мест не действует
     *
     * @throws IncompatibleConstraintException
     * @throws NotPlanarGraphException
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws Exception
     */
    public function connectionsToDrawing(
        array $connections,
        SliceAggregate $slice,
        float $force = 0.8,
        ?OuterFace $outerFace = null,
        bool $insulated = false,
        ?array $places = null,
        array $sizes = [],
        ?float $scale = null,
    ): HarnessDrawing {
        if (! ($force >= 0 && $force <= 1)) {
            throw new InvalidArgumentException(sprintf('Сила стягивания — от 0 до 1, а не %s.', $force));
        }

        if ($places !== null) {
            if (! $insulated || $outerFace !== null) {
                throw new InvalidArgumentException('Места вершин задаются только проводам в изоляции (insulated: true) и без внешнего поля.');
            }

            if ($scale !== null && ! ($scale > 0 && $scale < INF)) {
                throw new InvalidArgumentException('Растяжка — положительное число.');
            }

            return $this->drawAt($connections, $places, $force, $sizes, scale: $scale);
        }

        $drawings = [];
        $single = $connections;

        // С внешним полем граф обязан быть плоским: у непланарного полей нет.
        $parts = $insulated && $outerFace === null
            ? $this->crossing->cross($connections, $slice)
            : array_map(Crossed::planar(...), $this->planar->connectionsToEmbeddings($connections, $slice, $outerFace));

        foreach ($parts as $part) {
            $drawings[] = $this->drawComponent($part, $force);
            $single = array_diff_key($single, $part->vertexes());
        }

        foreach (array_keys($single) as $vertex) {
            $drawings[] = new HarnessDrawing([$vertex => new Point2D()], [], [], [], 0.0, 0.0);
        }

        return $this->join($drawings);
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D>|null $places
     *
     * @throws IncompatibleConstraintException
     * @throws NotPlanarGraphException
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws Exception
     */
    public function connectionsToSvg(
        array $connections,
        SliceAggregate $slice,
        float $force = 0.8,
        ?OuterFace $outerFace = null,
        bool $insulated = false,
        ?array $places = null,
    ): string {
        return $this->svg->render($this->connectionsToDrawing($connections, $slice, $force, $outerFace, $insulated, $places));
    }

    /**
     * Поправить готовый рисунок: незадетое остаётся на месте и того же
     * размера, а где стало тесно, провода лягут плотнее. Провода в изоляции,
     * как и при заданных местах.
     *
     * @param HarnessDrawing $before хватит `vertexes`, `hubs` и `routes`
     * @param array<int, array<int, true>> $connections новый граф; чего в нём нет, то из рисунка уходит
     * @param array<int, Point2D> $places места новых и сдвинутых вершин в единицах прежнего рисунка
     * @param array<int, PadSize> $sizes размеры вершин в единицах прежнего рисунка
     */
    public function patch(HarnessDrawing $before, array $connections, array $places, float $force = 0.8, array $sizes = []): HarnessDrawing
    {
        return $this->drawAt($connections, $places + array_intersect_key($before->vertexes, $connections), $force, $sizes, $before, 1.0);
    }

    /**
     * Все куски графа — одной проводкой: места у них общие.
     *
     * @param array<int, array<int, true>> $connections
     * @param array<int, Point2D> $places
     * @param array<int, PadSize> $sizes
     */
    private function drawAt(array $connections, array $places, float $force, array $sizes, ?HarnessDrawing $before = null, ?float $scale = null): HarnessDrawing
    {
        if (array_diff_key($connections, $places) !== [] || array_diff_key($places, $connections) !== []) {
            throw new InvalidArgumentException('Места нужны всем вершинам графа и только им.');
        }

        if (count(array_unique(array_map(static fn (Point2D $place): string => $place->x.':'.$place->y, $places))) < count($places)) {
            throw new InvalidArgumentException('Две вершины стоят на одном месте.');
        }

        ksort($places);

        $boxes = [];

        foreach (array_intersect_key($sizes, $places) as $vertex => $size) {
            [$x, $y] = [$places[$vertex]->x, $places[$vertex]->y];
            $boxes[$vertex] = [$x - $size->width / 2, $y - $size->height / 2, $x + $size->width / 2, $y + $size->height / 2];
        }

        [$harness, $points, $boxes] = $this->place->create($connections, $places, $force, $boxes, $before);

        return $this->join([$this->geometry->draw($harness, $points, $boxes, true, $scale)]);
    }

    private function drawComponent(Crossed $crossed, float $force): HarnessDrawing
    {
        $harness = $this->topology->create($crossed, $force);

        return $this->geometry->draw($harness, $this->getPlaces($harness, $force));
    }

    /**
     * @return array<int, Point2D>
     */
    private function getPlaces(Harness $harness, float $force): array
    {
        [$outer, $faces] = $this->frame->wrap($this->embedding->fromRotation($harness->rotation, ...$harness->outer));
        $circle = $this->coordinate->getOuterCoordinates($outer, 100.0);
        $start = $circle + array_map(static fn (): Point2D => new Point2D(), $harness->rotation);
        $wires = [];

        foreach ($harness->widths() as $trunk => $width) {
            [$a, $b] = array_map(intval(...), explode('-', $trunk));
            $wires[] = [$a, $b, $force + (1 - $force) * $width];
        }

        $places = $this->coordinate->getBarycentricCoordinates($outer, $faces, $start);

        if ($wires !== []) {
            $places = $this->relaxation->relaxWires($outer, $faces, $places, $wires);
        }

        return array_intersect_key($places, $harness->rotation);
    }

    /**
     * @param list<HarnessDrawing> $drawings
     */
    private function join(array $drawings): HarnessDrawing
    {
        $vertexes = [];
        $wires = [];
        $ties = [];
        $bundles = [];
        $bridges = [];
        $trench = 0.0;
        $wire = 0.0;
        $left = 0.0;
        $hubs = $routes = [];
        $next = max([0, ...array_merge(...array_map(static fn (HarnessDrawing $drawing): array => array_keys($drawing->vertexes), $drawings))]) + 1;

        foreach ($drawings as $drawing) {
            [$low, $high] = $drawing->bounds();
            $shift = static fn (Point2D $point): Point2D => new Point2D($point->x - $low->x + $left, $point->y - ($low->y + $high->y) / 2);
            $vertexes += array_map($shift, $drawing->vertexes);
            $wires += array_map(static fn (array $pieces): array => array_map(
                static fn (WirePiece $piece): WirePiece => new WirePiece($shift($piece->to), $piece->radius, $piece->clockwise),
                $pieces,
            ), $drawing->wires);
            array_push($ties, ...self::shift($drawing->ties, $shift));
            $bridges += array_map(static fn (array $lines): array => self::shift($lines, $shift), $drawing->bridges);
            array_push($bundles, ...$drawing->bundles);
            // У каждого куска свои номера развилок, вместе они бы совпали.
            $numbers = [];

            foreach (array_map($shift, $drawing->hubs) as $hub => $point) {
                $numbers[$hub] = $next;
                $hubs[$next++] = $point;
            }

            $routes += array_map(static fn (array $route): array => array_map(static fn (int $node): int => $numbers[$node] ?? $node, $route), $drawing->routes);
            $trench += $drawing->trench;
            $wire += $drawing->wire;
            $left += $high->x - $low->x + self::GAP;
        }

        ksort($vertexes);
        ksort($wires);
        ksort($routes);

        return new HarnessDrawing($vertexes, $wires, $ties, $bundles, $trench, $wire, $bridges, $hubs, $routes);
    }

    /**
     * @param list<array{Point2D, Point2D}> $lines
     * @param callable(Point2D): Point2D $shift
     *
     * @return list<array{Point2D, Point2D}>
     */
    private static function shift(array $lines, callable $shift): array
    {
        return array_map(static fn (array $line): array => [$shift($line[0]), $shift($line[1])], $lines);
    }
}
