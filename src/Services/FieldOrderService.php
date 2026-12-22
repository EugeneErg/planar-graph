<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Edge;
use LogicException;

/**
 * В каком порядке поля ложатся на картинку: от внешнего внутрь.
 *
 * Поле ложится, если касается границы одним участком: этот участок уходит
 * под него, и границей становится другая его сторона. Поле, которое касается
 * границы в двух местах, что-то зажимает — оно ждёт, пока ляжет зажатое.
 * Поэтому неуложенное всегда одно целое, и хотя бы одно поле лечь может.
 *
 * Порядок нужен только рассказу: места вершин от него не зависят.
 */
final readonly class FieldOrderService
{
    /**
     * @param Edge[] $edges внутренние грани
     *
     * @return list<array{Edge, list<int>}> поле и его новая граница; у последнего она пуста
     */
    public function getOrder(Edge $outerEdge, array $edges): array
    {
        $border = array_values($outerEdge->vertexes);
        $waiting = array_values($edges);
        $result = [];

        // Круг за кругом: что ложится — ложится, остальное ждёт следующего.
        while ($waiting !== []) {
            $rest = [];

            foreach ($waiting as $face) {
                $touch = $this->getTouch($border, $face->vertexes);

                if ($touch === null || ($touch[1] === count($border) && count($result) < count($edges) - 1)) {
                    $rest[] = $face;

                    continue;
                }

                [$start, $length] = $touch;

                if ($length === count($border)) {
                    $result[] = [$face, []];

                    continue;
                }

                $path = $this->getPath($border, $face->vertexes, $start, $length);
                $result[] = [$face, $path];
                $border = [...$path, ...$this->turn($border, $start + $length + 1, count($border) - $length - 1)];
            }

            if (count($rest) === count($waiting)) {
                throw new LogicException('Поля не складываются в плоскую укладку: ни одно не ложится.');
            }

            $waiting = $rest;
        }

        return $result;
    }

    /**
     * Участок границы, который поле накроет: с какого места и сколько рёбер.
     *
     * @param list<int> $border
     * @param int[] $face
     *
     * @return array{int, int}|null null, если поле границы не касается или касается не одним участком
     */
    private function getTouch(array $border, array $face): ?array
    {
        $links = [];
        $previous = $face[array_key_last($face) ?? 0] ?? 0;

        foreach ($face as $vertex) {
            $links[$previous][$vertex] = true;
            $links[$vertex][$previous] = true;
            $previous = $vertex;
        }

        $count = count($border);
        $start = null;
        $length = 0;
        $vertexes = 0;

        foreach ($border as $place => $vertex) {
            if (! isset($links[$vertex])) {
                continue;
            }

            $vertexes++;

            if (isset($links[$vertex][$border[($place + 1) % $count]])) {
                $length++;

                if (! isset($links[$vertex][$border[($place - 1 + $count) % $count]])) {
                    $start = $place;
                }
            }
        }

        if ($length === $count) {
            return [0, $length];
        }

        // У одного участка вершин на одну больше, чем рёбер. Больше — значит,
        // касание не одно.
        return $start !== null && $vertexes === $length + 1 ? [$start, $length] : null;
    }

    /**
     * Сторона поля, которая станет границей: от начала накрытого участка
     * до его конца в обход него.
     *
     * @param list<int> $border
     * @param int[] $face
     *
     * @return non-empty-list<int>
     */
    private function getPath(array $border, array $face, int $start, int $length): array
    {
        $face = array_values($face);
        $covered = $this->turn($border, $start, $length + 1);
        $walk = $this->turn($face, (int) array_search($covered[0], $face, true), count($face));

        if (($walk[1] ?? null) === ($covered[1] ?? null)) {
            $walk = [$walk[0], ...array_reverse(array_slice($walk, 1))];
        }

        // Поле целиком — накрытое и новая сторона, концы у них общие.
        return [$walk[0], ...array_slice($walk, 1, count($face) - $length)];
    }

    /**
     * @param list<int> $walk
     *
     * @return list<int>
     */
    private function turn(array $walk, int $from, int $length): array
    {
        $result = [];

        for ($i = 0; $i < $length; $i++) {
            $result[] = $walk[($from + $i) % count($walk)];
        }

        return $result;
    }
}
