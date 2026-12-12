<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Exceptions;

use Exception;

/**
 * Граф нельзя уложить на плоскость без пересечений: в нём есть
 * подразбиение K5 или K3,3. Это ошибка входных данных, а не алгоритма.
 */
final class NotPlanarGraphException extends Exception
{
    public function __construct(string $message = 'Граф непланарный: его нельзя уложить без пересечений.')
    {
        parent::__construct($message);
    }
}
