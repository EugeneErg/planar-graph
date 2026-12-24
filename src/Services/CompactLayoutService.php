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
use EugeneErg\Graphs\ValueObjects\Point2D;
use Exception;

/**
 * Прямые рёбра без пересечений, и рисунок без окружности.
 *
 * `PlanarService` ставит внешнее поле на окружность. Когда почти весь граф и есть
 * это поле — у дерева, цепочки, схемы с хвостами, — окружность растягивает рёбра
 * через весь рисунок, а середина пустует. Здесь край любой, а рёбра короткие.
 *
 * Непланарному графу пересечения закладываются в укладку невидимыми вершинами
 * (`CrossingService`). Если лишние рёбра чертить поверх готового рисунка, каждое
 * может пройти через всё: места выбирались без него.
 */
final readonly class CompactLayoutService
{
    /** Между несвязными кусками — столько просветов. */
    private const float GAP = 1.5;

    /**
     * Во сколько раз дороже длина ребра, у которого есть пересечения. Укладка ведёт его
     * через них ломаной, а чертится оно прямым: чем ломаная короче, тем меньше разницы.
     */
    private const float STRAIGHTNESS = 16.0;

    public function __construct(
        private PlanarService $planar,
        private CrossingService $crossing,
        private FramedPlaceService $place,
        private ClearanceService $clearance,
    ) {
    }

    /**
     * @param array<int, array<int, true>> $connections
     * @param bool $isCrossed рёбрам можно пересекаться, и граф может быть непланарным. Плоский граф
     *     от этого не меняется. С заданным внешним полем граф всё равно должен быть плоским
     *
     * @return array<int, Point2D> самый узкий просвет в каждом куске — единица; рёбра с пересечениями в счёт не идут
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws NotPlanarGraphException
     * @throws IncompatibleConstraintException
     * @throws Exception
     */
    public function connectionsToCoordinates(array $connections, SliceAggregate $sliceAggregate, ?OuterFace $outerFace = null, bool $isCrossed = false): array
    {
        $parts = array_map(
            $this->getPart(...),
            $isCrossed && $outerFace === null
                ? $this->crossing->cross($connections, $sliceAggregate)
                : array_map(Crossed::planar(...), $this->planar->connectionsToEmbeddings($connections, $sliceAggregate, $outerFace)),
        );

        // Вершина без рёбер — сама себе кусок.
        foreach (array_diff_key($connections, ...$parts) as $vertex => $none) {
            $parts[] = [$vertex => new Point2D()];
        }

        $result = $this->pack($parts);
        ksort($result);

        return $result;
    }

    /**
     * @return array<int, Point2D>
     */
    private function getPart(Crossed $crossed): array
    {
        $lines = $pieces = [];

        foreach ($crossed->chains as $chain) {
            $last = count($chain) - 1;

            if ($last === 1) {
                $lines[] = [$chain[0], $chain[1]];
            }

            for ($index = 1; $index <= $last; $index++) {
                $pieces[] = [$chain[$index - 1], $chain[$index], $last === 1 ? 1.0 : self::STRAIGHTNESS];
            }
        }

        $places = array_intersect_key($this->place->place($crossed->embedding, $pieces), $crossed->vertexes());
        $unit = $this->clearance->getScore($places, $lines)[0];

        return array_map(static fn (Point2D $point): Point2D => new Point2D($point->x / $unit, $point->y / $unit), $places);
    }

    /**
     * Куски — строками, крупные первыми; ширина строки такая, чтобы всё вместе вышло почти квадратным.
     *
     * @param list<array<int, Point2D>> $parts
     *
     * @return array<int, Point2D>
     */
    private function pack(array $parts): array
    {
        $boxes = [];

        foreach ($parts as $part) {
            $x = array_map(static fn (Point2D $point): float => $point->x, array_values($part));
            $y = array_map(static fn (Point2D $point): float => $point->y, array_values($part));
            [$left, $top] = [min([INF, ...$x]), min([INF, ...$y])];
            $boxes[] = [$part, $left, $top, max([-INF, ...$x]) - $left + self::GAP, max([-INF, ...$y]) - $top + self::GAP];
        }

        usort($boxes, static fn (array $a, array $b): int => $b[4] <=> $a[4]);
        $width = sqrt(array_sum(array_map(static fn (array $box): float => $box[3] * $box[4], $boxes)));
        $width = max($width, ...array_column($boxes, 3), ...[.0]);
        [$x, $y, $height] = [.0, .0, .0];
        $result = [];

        foreach ($boxes as [$part, $left, $top, $wide, $high]) {
            if ($x > .0 && $x + $wide > $width * (1 + GeometryService::EPSILON)) {
                [$x, $y, $height] = [.0, $y + $height, .0];
            }

            $result += array_map(static fn (Point2D $point): Point2D => new Point2D($x + $point->x - $left, $y + $point->y - $top), $part);
            $x += $wide;
            $height = max($height, $high);
        }

        return $result;
    }
}
