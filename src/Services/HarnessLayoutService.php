<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\Embedding;
use EugeneErg\Graphs\ValueObjects\Harness\Harness;
use EugeneErg\Graphs\ValueObjects\Harness\HarnessDrawing;
use EugeneErg\Graphs\ValueObjects\Harness\WirePiece;
use EugeneErg\Graphs\ValueObjects\Point2D;
use EugeneErg\Graphs\ValueObjects\Topology;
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
 */
final readonly class HarnessLayoutService
{
    private const float GAP = 60.0;

    public function __construct(
        private PlanarService $planar,
        private HarnessTopologyService $topology,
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
    ): HarnessDrawing {
        if (! ($force >= 0 && $force <= 1)) {
            throw new InvalidArgumentException(sprintf('Сила стягивания — от 0 до 1, а не %s.', $force));
        }

        $drawings = [];
        $single = $connections;

        foreach ($this->planar->connectionsToEmbeddings($connections, $slice, $outerFace) as $embedding) {
            $drawings[] = $this->drawComponent($embedding, $force);
            $single = array_diff_key($single, $embedding->rotation);
        }

        foreach (array_keys($single) as $vertex) {
            $drawings[] = new HarnessDrawing([$vertex => new Point2D()], [], [], [], 0.0, 0.0);
        }

        return $this->join($drawings);
    }

    /**
     * @param array<int, array<int, true>> $connections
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
    ): string {
        return $this->svg->render($this->connectionsToDrawing($connections, $slice, $force, $outerFace));
    }

    private function drawComponent(Embedding $embedding, float $force): HarnessDrawing
    {
        $harness = $this->topology->create($embedding, $force);

        return $this->geometry->draw($harness, $this->getPlaces($harness, $force));
    }

    /**
     * @return array<int, Point2D>
     */
    private function getPlaces(Harness $harness, float $force): array
    {
        [$outer, $faces] = $this->frame->wrap($this->embedding->fromRotation($harness->rotation, ...$harness->outer));
        $circle = $this->coordinate->getCoordinates(new Topology($outer, []), 100.0);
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
        $trench = 0.0;
        $wire = 0.0;
        $left = 0.0;

        foreach ($drawings as $drawing) {
            [$low, $high] = $drawing->bounds();
            $shift = static fn (Point2D $point): Point2D => new Point2D($point->x - $low->x + $left, $point->y - ($low->y + $high->y) / 2);
            $vertexes += array_map($shift, $drawing->vertexes);
            $wires += array_map(static fn (array $pieces): array => array_map(
                static fn (WirePiece $piece): WirePiece => new WirePiece($shift($piece->to), $piece->radius, $piece->clockwise),
                $pieces,
            ), $drawing->wires);
            array_push($ties, ...array_map(static fn (array $tie): array => [$shift($tie[0]), $shift($tie[1])], $drawing->ties));
            array_push($bundles, ...$drawing->bundles);
            $trench += $drawing->trench;
            $wire += $drawing->wire;
            $left += $high->x - $low->x + self::GAP;
        }

        ksort($vertexes);
        ksort($wires);

        return new HarnessDrawing($vertexes, $wires, $ties, $bundles, $trench, $wire);
    }
}
