<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects;

use LogicException;

/**
 * Кусок, висящий на запертом обходе. Сторона (внутри или снаружи)
 * решается позже, один раз: до этого она `null`.
 */
final class Intersection
{
    private ?bool $isOuter = null;

    /**
     * @param int[] $vertexes
     * @param array<int, bool> $connections
     */
    public function __construct(
        public readonly array $vertexes,
        public readonly array $connections,
        ?bool $isOuter = null,
    ) {
        if ($isOuter !== null) {
            $this->setIsOuter($isOuter);
        }
    }

    public function isOuter(): ?bool
    {
        return $this->isOuter;
    }

    public function setIsOuter(bool $isOuter): void
    {
        if ($this->isOuter !== null) {
            throw new LogicException('Сторона куска уже решена.');
        }

        $this->isOuter = $isOuter;
    }
}
