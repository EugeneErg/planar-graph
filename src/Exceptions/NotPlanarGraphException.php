<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Exceptions;

use Exception;

/**
 * Граф нельзя уложить на плоскость без пересечений: в нём есть
 * подразбиение K5 или K3,3. Это ошибка входных данных, а не алгоритма.
 *
 * `$edge` — ребро, которому на собранной части не нашлось грани: поиск
 * начинал с него новую грань, и она не легла. Без этого ребра поиск
 * пошёл бы дальше; на нём держится разбор графа по слоям
 * (`LayerService`). Может не быть, если причина не сводится к одному ребру.
 */
final class NotPlanarGraphException extends Exception
{
    /**
     * @param array{int, int}|null $edge
     */
    public function __construct(
        string $message = 'Граф непланарный: его нельзя уложить без пересечений.',
        public readonly ?array $edge = null,
    ) {
        parent::__construct($message);
    }

    /**
     * @param array{int, int} $edge
     */
    public static function onEdge(array $edge): self
    {
        return new self(sprintf('Граф непланарный: ребру %d-%d не нашлось грани.', $edge[0], $edge[1]), $edge);
    }
}
