<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

/**
 * Система Татта: каждая вершина — взвешенное среднее соседей.
 *
 * Решается точно, разложением на треугольные множители. У плоского графа
 * оно почти не заполняется, если исключать вершины, начиная с тех, у кого
 * соседей меньше. Порядок считается один раз, веса потом меняются сколько
 * угодно, а одно разложение служит и обеим осям, и сопряжённой системе.
 */
final class TutteSystem
{
    /** @var list<array{int, list<int>}> кого исключаем и кто из соседей ещё остался */
    private readonly array $order;

    /** @var array<int, float> */
    private array $pivots = [];

    /** @var array<int, list<float>> доли строки, которые вычитаются из строк оставшихся соседей */
    private array $lower = [];

    /** @var array<int, list<float>> строка исключённой вершины: коэффициенты оставшихся соседей */
    private array $upper = [];

    /**
     * @param list<list<int>> $around свободные вершины => свободные соседи
     */
    public function __construct(array $around)
    {
        $links = array_map(static fn (array $others): array => array_fill_keys($others, true), $around);
        $order = [];

        while ($links !== []) {
            $best = array_key_first($links);

            foreach ($links as $vertex => $others) {
                if (count($others) < count($links[$best])) {
                    $best = $vertex;
                }
            }

            $rest = array_keys($links[$best]);
            unset($links[$best]);

            foreach ($rest as $a) {
                unset($links[$a][$best]);

                foreach ($rest as $b) {
                    if ($a !== $b) {
                        $links[$a][$b] = true;
                    }
                }
            }

            $order[] = [$best, $rest];
        }

        $this->order = $order;
    }

    /**
     * @param array<int, float> $diagonal
     * @param array<int, array<int, float>> $weights вершина => свободный сосед => его вес
     */
    public function factor(array $diagonal, array $weights): void
    {
        $rows = [];

        foreach ($weights as $vertex => $others) {
            foreach ($others as $other => $weight) {
                $rows[$vertex][$other] = -$weight;
            }
        }

        foreach ($this->order as [$vertex, $rest]) {
            $pivot = $diagonal[$vertex];
            $upper = [];

            foreach ($rest as $other) {
                $upper[] = $rows[$vertex][$other] ?? 0.0;
            }

            $lower = [];

            foreach ($rest as $place => $other) {
                $share = ($rows[$other][$vertex] ?? 0.0) / $pivot;
                $lower[] = $share;

                foreach ($rest as $index => $target) {
                    if ($index === $place) {
                        $diagonal[$other] -= $share * $upper[$index];
                    } else {
                        $rows[$other][$target] = ($rows[$other][$target] ?? 0.0) - $share * $upper[$index];
                    }
                }
            }

            $this->pivots[$vertex] = $pivot;
            $this->upper[$vertex] = $upper;
            $this->lower[$vertex] = $lower;
        }
    }

    /**
     * @param array<int, float> $right
     *
     * @return array<int, float>
     */
    public function solve(array $right): array
    {
        foreach ($this->order as [$vertex, $rest]) {
            foreach ($rest as $place => $other) {
                $right[$other] -= $this->lower[$vertex][$place] * $right[$vertex];
            }
        }

        for ($step = count($this->order) - 1; $step >= 0; $step--) {
            [$vertex, $rest] = $this->order[$step];
            $value = $right[$vertex];

            foreach ($rest as $place => $other) {
                $value -= $this->upper[$vertex][$place] * $right[$other];
            }

            $right[$vertex] = $value / $this->pivots[$vertex];
        }

        return $right;
    }

    /**
     * Та же система, но строки и столбцы поменялись местами: по ней
     * считается, как рисунок отвечает на перемену весов.
     *
     * @param array<int, float> $right
     *
     * @return array<int, float>
     */
    public function solveTransposed(array $right): array
    {
        foreach ($this->order as [$vertex, $rest]) {
            $value = $right[$vertex] / $this->pivots[$vertex];

            foreach ($rest as $place => $other) {
                $right[$other] -= $this->upper[$vertex][$place] * $value;
            }

            $right[$vertex] = $value;
        }

        for ($step = count($this->order) - 1; $step >= 0; $step--) {
            [$vertex, $rest] = $this->order[$step];

            foreach ($rest as $place => $other) {
                $right[$vertex] -= $this->lower[$vertex][$place] * $right[$other];
            }
        }

        return $right;
    }
}
