<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

/**
 * Минимум гладкой функции: L-BFGS с делением шага пополам.
 *
 * Функция отдаёт значение и градиент, а в запрещённой точке — null вместо
 * градиента: туда поиск не заходит, шаг просто делится. Поэтому из
 * допустимой точки поиск идёт только по допустимым.
 */
final readonly class MinimizerService
{
    /** Сколько прошлых шагов помнит поиск. */
    private const int MEMORY = 20;

    /** Самый первый шаг, пока кривизна неизвестна. */
    private const float FIRST_STEP = 1e-3;

    /** Доля обещанного склоном спуска, которой достаточно. */
    private const float DECREASE = 1e-4;

    private const float SHORTEST_STEP = 1e-14;

    /** По стольким шагам судят, что спуск кончился: один короткий шаг ещё ничего не значит. */
    private const int PATIENCE = 10;

    /**
     * @param callable(list<float>): array{float, list<float>|null} $function
     * @param list<float> $point допустимая точка
     * @param float $tolerance поиск кончается, когда шаг в среднем даёт меньше
     *
     * @return list<float>
     */
    public function minimize(callable $function, array $point, float $tolerance, int $iterations): array
    {
        [$value, $gradient] = $function($point);

        if ($gradient === null) {
            return $point;
        }

        $history = [];
        $values = [$value];

        for ($iteration = 0; $iteration < $iterations; $iteration++) {
            $step = $this->getStep($gradient, $history);
            $slope = self::dot($gradient, $step);

            if ($slope >= 0) {
                $history = [];
                $step = $this->getStep($gradient, []);
                $slope = self::dot($gradient, $step);
            }

            $next = $this->search($function, $point, $value, $step, $slope);

            if ($next === null) {
                break;
            }

            [$nextPoint, $nextValue, $nextGradient] = $next;
            $change = $turn = [];

            foreach ($point as $index => $coordinate) {
                $change[] = $nextPoint[$index] - $coordinate;
                $turn[] = $nextGradient[$index] - $gradient[$index];
            }

            $curvature = self::dot($change, $turn);

            if ($curvature > 1e-300) {
                $history[] = [$change, $turn, 1 / $curvature];
                $history = array_slice($history, -self::MEMORY);
            }

            [$point, $value, $gradient] = [$nextPoint, $nextValue, $nextGradient];
            $values[] = $value;
            $before = $values[$iteration + 1 - self::PATIENCE] ?? INF;

            if ($before - $value < self::PATIENCE * $tolerance * max(1.0, abs($value))) {
                break;
            }
        }

        return $point;
    }

    /**
     * @param list<float> $gradient
     * @param list<array{list<float>, list<float>, float}> $history
     *
     * @return list<float>
     */
    private function getStep(array $gradient, array $history): array
    {
        $step = $gradient;
        $shares = [];

        foreach (array_reverse($history, true) as $number => [$change, $turn, $inverse]) {
            $share = $inverse * self::dot($change, $step);
            $shares[$number] = $share;

            foreach ($turn as $index => $value) {
                $step[$index] -= $share * $value;
            }
        }

        $last = $history === [] ? null : $history[count($history) - 1];
        $factor = $last === null
            ? self::FIRST_STEP / max(sqrt(self::dot($gradient, $gradient)), 1e-300)
            : 1 / ($last[2] * self::dot($last[1], $last[1]));

        foreach ($step as $index => $value) {
            $step[$index] = $value * $factor;
        }

        foreach ($history as $number => [$change, $turn, $inverse]) {
            $share = $shares[$number] - $inverse * self::dot($turn, $step);

            foreach ($change as $index => $value) {
                $step[$index] += $share * $value;
            }
        }

        $result = [];

        foreach ($step as $value) {
            $result[] = -$value;
        }

        return $result;
    }

    /**
     * @param callable(list<float>): array{float, list<float>|null} $function
     * @param list<float> $point
     * @param list<float> $step
     *
     * @return array{list<float>, float, list<float>}|null
     */
    private function search(callable $function, array $point, float $value, array $step, float $slope): ?array
    {
        for ($length = 1.0; $length > self::SHORTEST_STEP; $length /= 2) {
            $next = [];

            foreach ($point as $index => $coordinate) {
                $next[] = $coordinate + $length * $step[$index];
            }

            [$nextValue, $gradient] = $function($next);

            if ($gradient !== null && $nextValue <= $value + self::DECREASE * $length * $slope) {
                return [$next, $nextValue, $gradient];
            }
        }

        return null;
    }

    /**
     * @param array<int, float> $a
     * @param array<int, float> $b
     */
    private static function dot(array $a, array $b): float
    {
        $result = .0;

        foreach ($a as $index => $value) {
            $result += $value * $b[$index];
        }

        return $result;
    }
}
