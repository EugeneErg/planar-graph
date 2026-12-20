<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Point2D;

/**
 * Расслабление: разводит вершины готовой плоской укладки, не теряя
 * планарности ни в кадрах, ни между ними. Вершины внешней грани
 * остаются на своей окружности и в своём порядке.
 */
interface RelaxationInterface
{
    /**
     * Все промежуточные состояния расслабления, начиная с исходного.
     * Нужны для анимации: каждый элемент — кадр.
     *
     * @param Edge[] $edges внутренние грани
     * @param array<int, Point2D> $coordinates
     *
     * @return array<int, array<int, Point2D>>
     */
    public function relaxSteps(Edge $outerEdge, array $edges, array $coordinates): array;
}
