<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Embedding;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Места вершин готовой укладки, при которых линии короче всего, если мерить их
 * просветами. Окружность занимает невидимая рама (`FrameService`), поэтому
 * внешний край не обязан быть ни круглым, ни выпуклым.
 */
final readonly class FramedPlaceService
{
    private const float RADIUS = 100.0;

    public function __construct(
        private FrameService $frame,
        private CoordinateService $coordinate,
        private TutteWeightsRelaxation $relaxation,
    ) {
    }

    /**
     * @param list<array{int, int, float}> $lines линии: концы и вес длины
     *
     * @return array<int, Point2D> масштаб произвольный
     */
    public function place(Embedding $embedding, array $lines): array
    {
        [$outer, $faces] = $this->frame->wrap($embedding);
        $circle = $this->coordinate->getOuterCoordinates($outer, self::RADIUS);
        $start = $circle + array_map(static fn (): Point2D => new Point2D(), $embedding->rotation);
        $places = $this->coordinate->getBarycentricCoordinates($outer, $faces, $start);

        if ($lines !== []) {
            $places = $this->relaxation->relaxWires($outer, $faces, $places, $lines);
        }

        return array_intersect_key($places, $embedding->rotation);
    }
}
