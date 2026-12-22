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
 * Выворачивание через шар целиком: от связей до картинки.
 */
final readonly class BallInsideOutAnimationService
{
    public function __construct(private BallInsideOutService $insideOut, private BallSvgService $svg)
    {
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
        $film = $this->insideOut->connectionsToFilm($connections, $slice, $outerFace);

        return $this->svg->animate($film->frames, $film->edges, $outerFace->vertexes, $film->outer);
    }
}
