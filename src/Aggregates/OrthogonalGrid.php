<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

use LogicException;

/**
 * Ортогональный рисунок, пока у него есть только направления, а длин нет:
 * у каждого полуребра — куда оно смотрит (0 — восток, 1 — север, 2 —
 * запад, 3 — юг), у каждой грани — обход, грань слева.
 *
 * Сюда добавляются вспомогательные вершины и рёбра: изломы, рамка вокруг
 * рисунка, перегородки, режущие грани на прямоугольники. Каждое ребро
 * помнит, частью какого исходного ребра оно стало, — вспомогательные
 * не помнят ничего и в итоговый рисунок не попадают.
 */
final class OrthogonalGrid
{
    /** @var array<int, array<int, int>> откуда => куда => направление */
    public array $directions = [];

    /** @var array<int, list<int>> */
    public array $faces = [];

    /** @var array<string, int> полуребро «u>v» => грань слева */
    private array $faceOf = [];

    /** @var array<string, string> ребро «u-v» => исходное ребро */
    public array $owners = [];

    private int $next;

    public function __construct(int $firstFree)
    {
        $this->next = $firstFree;
    }

    public function newVertex(): int
    {
        return $this->next++;
    }

    public function connect(int $from, int $to, int $direction, ?string $owner): void
    {
        $this->directions[$from][$to] = $direction;
        $this->directions[$to][$from] = ($direction + 2) % 4;

        if ($owner !== null) {
            $this->owners[self::edgeKey($from, $to)] = $owner;
        }
    }

    /**
     * @param list<int> $walk
     */
    public function setFace(int $face, array $walk): void
    {
        $this->faces[$face] = $walk;
        $count = count($walk);

        for ($i = 0; $i < $count; $i++) {
            $this->faceOf[$walk[$i].'>'.$walk[($i + 1) % $count]] = $face;
        }
    }

    /**
     * @param list<int> $walk
     */
    public function addFace(array $walk): int
    {
        $face = count($this->faces);
        $this->setFace($face, $walk);

        return $face;
    }

    public function faceOf(int $from, int $to): int
    {
        return $this->faceOf[$from.'>'.$to] ?? throw new LogicException(sprintf('Нет полуребра %d>%d.', $from, $to));
    }

    /**
     * Поставить вершину посреди ребра. Направление у обеих половин то же,
     * что у ребра; в обходах обеих граней вершина встаёт между концами.
     */
    public function split(int $from, int $to): int
    {
        $middle = $this->newVertex();
        $direction = $this->directions[$from][$to];
        $owner = $this->owners[self::edgeKey($from, $to)] ?? null;
        unset($this->directions[$from][$to], $this->directions[$to][$from], $this->owners[self::edgeKey($from, $to)]);
        $this->connect($from, $middle, $direction, $owner);
        $this->connect($middle, $to, $direction, $owner);

        foreach ([[$from, $to], [$to, $from]] as [$a, $b]) {
            $face = $this->faceOf($a, $b);
            unset($this->faceOf[$a.'>'.$b]);
            $walk = $this->faces[$face];
            $count = count($walk);

            for ($i = 0; $i < $count; $i++) {
                if ($walk[$i] === $a && $walk[($i + 1) % $count] === $b) {
                    array_splice($walk, $i + 1, 0, [$middle]);

                    break;
                }
            }

            $this->setFace($face, $walk);
        }

        return $middle;
    }

    /**
     * Поворот в вершине обхода: +1 — налево, 0 — прямо, −1 — направо,
     * −2 — разворот на месте (висячая вершина: угол в 360°).
     *
     * @param list<int> $walk
     */
    public function turn(array $walk, int $position): int
    {
        $count = count($walk);
        $previous = $walk[($position - 1 + $count) % $count];
        $vertex = $walk[$position];
        $next = $walk[($position + 1) % $count];
        $turn = (($this->directions[$vertex][$next] - $this->directions[$previous][$vertex] + 5) % 4) - 1;

        // Угол меньше прямого не бывает, поэтому разворот — всегда 360°.
        return $turn === 2 ? -2 : $turn;
    }

    /**
     * Куда проводить перегородку из вогнутого угла: из угла в 270° —
     * прямо, по ходу обхода; из разворота висячей вершины — направо от
     * хода: прямо там торчит сама вершина.
     *
     * @param list<int> $walk
     */
    public function heading(array $walk, int $position): int
    {
        $count = count($walk);
        $incoming = $this->directions[$walk[($position - 1 + $count) % $count]][$walk[$position]];

        return $this->turn($walk, $position) === -2 ? ($incoming + 3) % 4 : $incoming;
    }

    public static function edgeKey(int $a, int $b): string
    {
        return min($a, $b).'-'.max($a, $b);
    }
}
