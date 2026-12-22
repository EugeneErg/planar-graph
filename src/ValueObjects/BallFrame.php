<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects;

/**
 * Кадр выворачивания на шаре: направления на вершины и размер шара.
 *
 * Смотрят на шар снаружи, сверху вдоль оси z. Рисунок лежит на дальней
 * стороне, и видно его сквозь шар — так же, как глаз видит его изнутри.
 * Рёбра — дуги больших кругов, поэтому хватает мест вершин. Пока рисунок
 * плоский, шар огромный, и на картинку попадает его почти плоский кусок.
 */
final readonly class BallFrame
{
    /**
     * @param float $moment доля всего выворачивания, от 0 до 1
     * @param float $radius радиус шара; рисунок не выходит за единицу от середины картинки
     * @param array<int, Point3D> $vertexes точки единичного шара
     */
    public function __construct(public float $moment, public float $radius, public array $vertexes)
    {
    }
}
