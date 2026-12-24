<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use RuntimeException;

/**
 * Поток минимальной стоимости: последовательные кратчайшие пути
 * с потенциалами (Дейкстра по приведённым стоимостям).
 *
 * Узлы — числа от 0 до count − 1. У дуги может быть нижняя граница: она
 * сразу вычитается из запасов концов, и дальше ищется обычный поток.
 * Стоимости неотрицательные — других здесь не бывает.
 */
final readonly class MinCostFlowService
{
    private const int INFINITE = PHP_INT_MAX >> 2;

    /**
     * @param array<int, int> $supply узел => запас (больше нуля — отдаёт, меньше — забирает)
     * @param list<array{int, int, int, int, int}> $arcs откуда, куда, нижняя граница, ёмкость, стоимость
     *
     * @return list<int> поток по каждой дуге в том же порядке
     *
     * @throws RuntimeException если запасы не сходятся с потребностями
     */
    public function solve(int $count, array $supply, array $arcs): array
    {
        return $this->run($count, $supply, $arcs)[0];
    }

    /**
     * Двойственная задача: сдвиги узлов, при которых сумма «вес × сдвиг»
     * наименьшая, а узел `откуда` не уезжает от узла `куда` за их запас:
     * сдвиг[откуда] − сдвиг[куда] ≤ запас. Нулевые сдвиги условиям удовлетворяют.
     *
     * @param array<int, int> $weights узел => вес; в сумме по каждому связному куску ноль
     * @param list<array{0: int, 1: int, 2: int, 3?: int}> $arcs откуда, куда, запас (не меньше нуля) и цена
     *                                                           единицы сверх него; без цены выйти за запас нельзя
     *
     * @return array<int, int>
     *
     * @throws RuntimeException
     */
    public function getPotentials(int $count, array $weights, array $arcs): array
    {
        return array_slice($this->run($count, $weights, array_map(
            static fn (array $arc): array => [$arc[1], $arc[0], 0, $arc[3] ?? self::INFINITE, $arc[2]],
            $arcs,
        ))[1], 0, $count);
    }

    /**
     * @param array<int, int> $supply
     * @param list<array{int, int, int, int, int}> $arcs
     *
     * @return array{list<int>, array<int, int>} потоки по дугам и потенциалы узлов
     */
    private function run(int $count, array $supply, array $arcs): array
    {
        $balance = array_fill(0, $count, 0);

        foreach ($supply as $node => $amount) {
            $balance[$node] += $amount;
        }

        $source = $count;
        $sink = $count + 1;
        /** @var array<int, array{int, int, int}> $edges куда, остаток, стоимость; обратная — по индексу ^ 1 */
        $edges = [];
        /** @var array<int, list<int>> $adjacent */
        $adjacent = array_fill(0, $count + 2, []);
        $add = static function (int $from, int $to, int $capacity, int $cost) use (&$edges, &$adjacent): int {
            $index = count($edges);
            $edges[] = [$to, $capacity, $cost];
            $adjacent[$from][] = $index;
            $edges[] = [$from, 0, -$cost];
            $adjacent[$to][] = $index + 1;

            return $index;
        };
        $handles = [];

        foreach ($arcs as [$from, $to, $lower, $capacity, $cost]) {
            $balance[$from] -= $lower;
            $balance[$to] += $lower;
            $handles[] = $add($from, $to, $capacity - $lower, $cost);
        }

        $required = 0;

        foreach ($balance as $node => $amount) {
            if ($amount > 0) {
                $add($source, $node, $amount, 0);
                $required += $amount;
            } elseif ($amount < 0) {
                $add($node, $sink, -$amount, 0);
            }
        }

        $potential = array_fill(0, $count + 2, 0);
        $sent = 0;

        while ($sent < $required) {
            [$distance, $through] = $this->shortest($source, $sink, $edges, $adjacent, $potential);

            if ($distance[$sink] >= self::INFINITE) {
                throw new RuntimeException('Поток не сходится: запасы больше, чем может забрать сеть.');
            }

            // Кто дальше стока, того искать незачем: ему хватает расстояния до стока.
            foreach ($distance as $node => $value) {
                $potential[$node] += min($value, $distance[$sink]);
            }

            $amount = $required - $sent;

            for ($node = $sink; $node !== $source; $node = $edges[$through[$node] ^ 1][0]) {
                $amount = min($amount, $edges[$through[$node]][1]);
            }

            for ($node = $sink; $node !== $source; $node = $edges[$through[$node] ^ 1][0]) {
                [$to, $residual, $cost] = $edges[$through[$node]];
                $edges[$through[$node]] = [$to, $residual - $amount, $cost];
                [$back, $reverse, $price] = $edges[$through[$node] ^ 1];
                $edges[$through[$node] ^ 1] = [$back, $reverse + $amount, $price];
            }

            $sent += $amount;
        }

        return [array_map(
            static fn (int $handle, array $arc): int => $arc[2] + $edges[$handle ^ 1][1],
            $handles,
            $arcs,
        ), $potential];
    }

    /**
     * @param array<int, array{int, int, int}> $edges
     * @param array<int, list<int>> $adjacent
     * @param array<int, int> $potential
     *
     * @return array{array<int, int>, array<int, int>} расстояния и дуга, по которой пришли
     */
    private function shortest(int $source, int $sink, array $edges, array $adjacent, array $potential): array
    {
        $distance = array_fill(0, count($adjacent), self::INFINITE);
        $through = [];
        $distance[$source] = 0;
        $queue = new \SplPriorityQueue();
        $queue->setExtractFlags(\SplPriorityQueue::EXTR_BOTH);
        $queue->insert($source, 0);

        while (! $queue->isEmpty()) {
            /** @var array{data: int, priority: int} $top */
            $top = $queue->extract();
            $node = $top['data'];

            if (-$top['priority'] > $distance[$node]) {
                continue;
            }

            if ($node === $sink) {
                break;
            }

            foreach ($adjacent[$node] as $index) {
                [$to, $residual, $cost] = $edges[$index];

                if ($residual <= 0) {
                    continue;
                }

                $candidate = $distance[$node] + $cost + $potential[$node] - $potential[$to];

                if ($candidate < $distance[$to]) {
                    $distance[$to] = $candidate;
                    $through[$to] = $index;
                    $queue->insert($to, -$candidate);
                }
            }
        }

        return [$distance, $through];
    }
}
