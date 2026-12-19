<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Exceptions;

use Exception;

/**
 * Условие пользователя нельзя выполнить: оно противоречит графу или
 * другому условию. Сообщение говорит, почему именно, — «нельзя» без
 * причины ничего не даёт тому, кто ставил условие.
 */
final class IncompatibleConstraintException extends Exception
{
}
