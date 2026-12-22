<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\Point2D;
use LogicException;

/**
 * Плоский рисунок на целой сетке, в котором ничего не слипается.
 *
 * Вершины ложатся по одной, а уложенное раздвигается, освобождая место:
 * метод сдвига де Фрейсекса, Паха и Поллака. Искать место в том, что
 * осталось, нельзя: каждое следующее теснее прошлого, и на второй десяток
 * вложений не хватает точности чисел. Здесь числа целые, а рисунок не шире
 * удвоенного числа вершин при любой вложенности.
 *
 * Рисунок некрасив, и внешнее поле в нём не круг: он нужен, чтобы взять из
 * него веса Татта (`TutteBaseService`).
 */
final readonly class ShiftService
{
    /**
     * @param Edge $outer внешнее поле, не меньше трёх вершин
     * @param array<int, non-empty-list<int>> $stars звезда => вершины её поля по обходу; звёзды — отрицательные номера
     *
     * @return array<int, Point2D> вершины и звёзды
     */
    public function draw(Edge $outer, array $stars): array
    {
        $walk = array_values($outer->vertexes);
        // Звезда есть и снаружи: с ней каждая грань — треугольник.
        $top = min([0, ...array_keys($stars)]) - 1;
        [$left, $right] = $walk;
        $rest = [...array_slice($walk, 1), $left];

        return $this->place($left, $right, $this->getOrder($left, $right, $top, $this->getLinks($stars + [$top => $rest], $top)));
    }

    /**
     * Кто стоит вокруг каждой вершины и кто там с кем рядом.
     *
     * @param array<int, non-empty-list<int>> $stars
     * @param int $top внешняя звезда; её последний треугольник — внешняя грань, он не в счёт
     *
     * @return array<int, array<int, list<int>>> вершина => сосед => соседи, с которыми они в одном треугольнике
     */
    private function getLinks(array $stars, int $top): array
    {
        $links = [];

        foreach ($stars as $star => $walk) {
            $count = count($walk);

            foreach ($walk as $index => $vertex) {
                $next = $walk[($index + 1) % $count];

                if ($star === $top && $index === $count - 1) {
                    continue;
                }

                foreach ([[$star, $vertex, $next], [$vertex, $next, $star], [$next, $star, $vertex]] as [$a, $b, $c]) {
                    $links[$a][$b][] = $c;
                    $links[$a][$c][] = $b;
                }
            }
        }

        return $links;
    }

    /**
     * В каком порядке класть: каждая вершина ложится на край уложенного,
     * а её соседи в нём стоят на краю подряд. Порядок ищется с конца —
     * с края снимается вершина, у которой на краю только два соседа.
     *
     * @param array<int, array<int, list<int>>> $links
     *
     * @return list<array{int, non-empty-list<int>}> вершина и её соседи на краю слева направо
     */
    private function getOrder(int $left, int $right, int $top, array $links): array
    {
        $next = [$left => $top, $top => $right];
        $previous = [$right => $top, $top => $left];
        $onEdge = [$left => true, $right => true, $top => true];
        $waiting = [$top];
        $removed = [];
        $result = [];

        for ($count = count($links) - 2; $count > 0; $count--) {
            $vertex = null;

            // Дольше ждавшие — раньше: край снимается ровными слоями.
            foreach ($waiting as $place => $candidate) {
                if (count(array_intersect_key($links[$candidate], $onEdge)) === 2) {
                    $vertex = $candidate;
                    unset($waiting[$place]);

                    break;
                }
            }

            if ($vertex === null) {
                throw new LogicException('Грани не складываются в плоскую укладку: с края нечего снять.');
            }

            $path = $this->getPath($links[$vertex], $previous[$vertex], $next[$vertex], $removed);
            $result[] = [$vertex, $path];
            $removed[$vertex] = true;
            unset($onEdge[$vertex]);

            for ($i = 1; $i < count($path); $i++) {
                $next[$path[$i - 1]] = $path[$i];
                $previous[$path[$i]] = $path[$i - 1];

                if ($i < count($path) - 1) {
                    $onEdge[$path[$i]] = true;
                    $waiting[] = $path[$i];
                }
            }
        }

        return array_reverse($result);
    }

    /**
     * Соседи вершины по порядку от левого до правого, кроме уже снятых.
     *
     * @param array<int, list<int>> $around
     * @param array<int, true> $removed
     *
     * @return non-empty-list<int>
     */
    private function getPath(array $around, int $from, int $to, array $removed): array
    {
        $result = [$from];
        $previous = null;

        while ($from !== $to) {
            $next = null;

            foreach ($around[$from] as $other) {
                if ($other !== $previous && ! isset($removed[$other])) {
                    $next = $other;
                }
            }

            if ($next === null || count($result) > count($around)) {
                throw new LogicException('Грани не складываются в плоскую укладку: соседи вершины не стоят подряд.');
            }

            [$previous, $from] = [$from, $next];
            $result[] = $next;
        }

        return $result;
    }

    /**
     * @param list<array{int, non-empty-list<int>}> $order
     *
     * @return array<int, Point2D>
     */
    private function place(int $left, int $right, array $order): array
    {
        $x = [$left => 0, $right => 0];
        $y = [$left => 0, $right => 0];
        // Что едет вместе с вершиной края: всё, что она накрыла.
        $under = [$left => [$left], $right => [$right]];
        $edge = [$left, $right];

        foreach ($order as [$vertex, $path]) {
            $from = (int) array_search($path[0], $edge, true);
            $to = (int) array_search($path[count($path) - 1], $edge, true);

            // Накрываемое — на шаг, всё правее — на два: стороны края
            // остаются с наклоном не круче единицы.
            foreach (array_slice($edge, $from + 1) as $place => $other) {
                foreach ($under[$other] as $moved) {
                    $x[$moved] += $place < $to - $from - 1 ? 1 : 2;
                }
            }

            [$a, $b] = [$edge[$from], $edge[$to]];
            $x[$vertex] = intdiv($x[$a] + $x[$b] + $y[$b] - $y[$a], 2);
            $y[$vertex] = $y[$a] + $x[$vertex] - $x[$a];
            $covered = array_splice($edge, $from + 1, $to - $from - 1, [$vertex]);
            $under[$vertex] = array_merge([$vertex], ...array_map(static fn (int $other): array => $under[$other], $covered));
        }

        $result = [];

        foreach ($x as $vertex => $place) {
            $result[$vertex] = new Point2D($place, $y[$vertex]);
        }

        return $result;
    }
}
