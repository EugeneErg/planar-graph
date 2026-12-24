<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects\Orthogonal;

use InvalidArgumentException;

/**
 * Размер вершины: столько места нужно тому, что на ней стоит или написано.
 * У платы — в шагах дорожек и не меньше, у жгута — в единицах мест.
 */
final readonly class PadSize
{
    /**
     * @param float $taper какая доля стороны от угла срезана: 0 — прямоугольник, 0,5 — ромб.
     *     Схемы из блоков (`BlockDiagramService`, `FlowDiagramService`) по возможности ведут туда меньше линий
     */
    public function __construct(public float $width, public float $height, public float $taper = 0.0)
    {
        if (! ($taper >= 0 && $taper <= 0.5)) {
            throw new InvalidArgumentException('Срезанная доля стороны — от 0 до 0,5.');
        }

        if (! ($width > 0 && $height > 0 && $width < INF && $height < INF)) {
            throw new InvalidArgumentException('Ширина и высота площадки — положительные числа.');
        }
    }
}
