<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Aggregates\Trace;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use Exception;

/**
 * Картинка укладки: берёт у `PlanarService` кадры вместе с журналом шагов,
 * превращает их в рассказ (`StoryService`) и рисует его в SVG (`SvgService`).
 */
final readonly class PlanarAnimationService
{
    public function __construct(
        private PlanarService $planar,
        private StoryService $story,
        private SvgService $svg,
    ) {
    }

    /**
     * Анимированная картинка: клубок вершин на окружности распутывается
     * в плоскую укладку и расходится до читаемого вида.
     *
     * @param array<int, array<int, true>> $connections
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     * @throws NotPlanarGraphException
     * @throws IncompatibleConstraintException
     * @throws Exception
     */
    public function connectionsToSvg(
        array $connections,
        SliceAggregate $sliceAggregate,
        float $radius = 100.0,
        ?OuterFace $outerFace = null,
    ): string {
        $trace = new Trace();
        $frames = $this->planar->connectionsToFrames($connections, $sliceAggregate, $radius, $trace, $outerFace);

        return $this->svg->animate($this->story->build($trace, $frames, $connections));
    }
}
