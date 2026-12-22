<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Embedding;

/**
 * Невидимые связи и рама вокруг готовой укладки.
 *
 * Татту нужен двусвязный граф и выпуклая граница. Связки, как в
 * `VertexService::mergeTree`, делают край каждого поля простым циклом:
 * где он касается вершины дважды, от неё отмеряют по половине обеих петель
 * и соединяют то, куда дошли. Но `mergeTree` ставит их, пока укладка ещё
 * выбирается, и сам решает, в каком порядке куски стоят вокруг вершины,
 * а здесь порядок уже задан.
 *
 * Окружность занимает рама — невидимые вершины вокруг рисунка, поэтому его
 * внешний край не обязан быть выпуклым и рисунок может сжаться.
 */
final readonly class FrameService
{
    /**
     * @return array{Edge, list<Edge>} рама и внутренние грани
     */
    public function wrap(Embedding $embedding): array
    {
        $faces = [];

        foreach ($embedding->faces as $face => $walk) {
            if ($face !== $embedding->outer) {
                array_push($faces, ...array_map(
                    static fn (array $part): Edge => new Edge($part),
                    $this->split($walk),
                ));
            }
        }

        // Окружность держится хотя бы на трёх вершинах, поэтому у одинокого
        // ребра на каждый конец их по две.
        $corners = $embedding->faces[$embedding->outer];

        if (count($corners) < 3) {
            $corners = array_merge(...array_map(static fn (int $corner): array => [$corner, $corner], $corners));
        }

        $first = max([0, ...array_keys($embedding->rotation)]) + 1;
        $count = count($corners);

        foreach ($corners as $index => $corner) {
            $next = $corners[($index + 1) % $count];

            if ($corner !== $next) {
                $faces[] = new Edge([$first + $index, $corner, $next]);
            }

            $faces[] = new Edge([$first + $index, $next, $first + ($index + 1) % $count]);
        }

        // Внешняя грань обходится по часовой стрелке, а на окружность вершины
        // ложатся против — иначе рисунок вышел бы зеркальным.
        return [new Edge(range($first + $count - 1, $first)), $faces];
    }

    /**
     * Разрезать обход связками на простые циклы. Связка соединяет две петли,
     * которые держатся только на общей вершине, поэтому такого ребра ещё
     * точно нет.
     *
     * @param list<int> $walk
     *
     * @return list<list<int>>
     */
    private function split(array $walk): array
    {
        $count = count($walk);
        $best = null;

        foreach ($walk as $from => $vertex) {
            for ($first = 1; $first < $count && $walk[($from + $first) % $count] !== $vertex; $first++) {
            }

            if ($first === $count) {
                continue;
            }

            for ($second = 1; $walk[($from + $first + $second) % $count] !== $vertex; $second++) {
            }

            if ($best === null || min($first, $second) > $best[0]) {
                $best = [min($first, $second), $from + intdiv($first, 2), $from + $first + intdiv($second, 2)];
            }
        }

        if ($best === null) {
            return [$walk];
        }

        [, $from, $to] = $best;
        $part = static function (int $from, int $to) use ($walk, $count): array {
            $result = [];

            for ($index = $from; $index <= $to; $index++) {
                $result[] = $walk[$index % $count];
            }

            return $result;
        };

        return [...$this->split($part($from, $to)), ...$this->split($part($to, $from + $count))];
    }
}
