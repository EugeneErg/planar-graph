<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects\Constraint;

use EugeneErg\Graphs\ValueObjects\Edge;
use InvalidArgumentException;

/**
 * Условие пользователя: это поле должно быть внешним.
 *
 * Поле задаётся обходом — вершинами по порядку, с любой вершины и в любую
 * сторону. Обход может проходить вершину дважды, как и грань
 * (`Edge`): у односвязного графа так выглядит любое поле вокруг точки
 * сочленения.
 */
final readonly class OuterFace
{
    /** @var list<int> */
    public array $vertexes;

    /**
     * @param int[] $vertexes
     */
    public function __construct(array $vertexes)
    {
        if (count($vertexes) < 3) {
            throw new InvalidArgumentException('Поле — это обход хотя бы из трёх вершин.');
        }

        $this->vertexes = array_values($vertexes);
    }

    /**
     * Совпадает ли обход грани с обходом поля — с точностью до начала
     * и направления.
     */
    public function matches(Edge $face): bool
    {
        $walk = array_values($face->vertexes);
        $count = count($walk);

        if ($count !== count($this->vertexes)) {
            return false;
        }

        foreach ([$walk, array_reverse($walk)] as $candidate) {
            for ($shift = 0; $shift < $count; $shift++) {
                if (array_merge(array_slice($candidate, $shift), array_slice($candidate, 0, $shift)) === $this->vertexes) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param int[] $vertexes вершины связного куска
     */
    public function isWithin(array $vertexes): bool
    {
        return array_diff($this->vertexes, $vertexes) === [];
    }

    /**
     * @param int[] $vertexes вершины связного куска
     */
    public function touches(array $vertexes): bool
    {
        return array_intersect($this->vertexes, $vertexes) !== [];
    }

    public function describe(): string
    {
        return implode('-', $this->vertexes);
    }
}
