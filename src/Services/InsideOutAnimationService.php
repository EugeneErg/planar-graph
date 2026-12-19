<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\Exceptions\NotPlanarGraphException;
use EugeneErg\Graphs\ValueObjects\Constraint\OuterFace;
use EugeneErg\Graphs\ValueObjects\SliceInterface;
use Exception;

/**
 * Выворачивание целиком: от связей до картинки.
 */
final readonly class InsideOutAnimationService
{
    public function __construct(
        private InsideOutService $insideOut,
        private InsideOutSvgService $svg,
    ) {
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
    public function connectionsToSvg(array $connections, SliceInterface $slice, OuterFace $outerFace): string
    {
        return $this->svg->animate($this->insideOut->connectionsToFrames($connections, $slice, $outerFace), $outerFace);
    }
}
