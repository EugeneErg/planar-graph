<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects\Orthogonal;

use InvalidArgumentException;

/**
 * Наименьший размер площадки в шагах дорожек: столько места нужно тому,
 * что на ней стоит или написано.
 */
final readonly class PadSize
{
    public function __construct(public float $width, public float $height)
    {
        if (! ($width > 0 && $height > 0 && $width < INF && $height < INF)) {
            throw new InvalidArgumentException('Ширина и высота площадки — положительные числа.');
        }
    }
}
