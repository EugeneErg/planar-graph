<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects\Harness;

use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Кусок провода от прошлой точки до этой: отрезок или дуга окружности.
 */
final readonly class WirePiece
{
    /**
     * @param float|null $radius null — отрезок
     * @param bool $clockwise куда идёт дуга в осях SVG (y вниз)
     */
    public function __construct(
        public Point2D $to,
        public ?float $radius = null,
        public bool $clockwise = false,
    ) {
    }
}
