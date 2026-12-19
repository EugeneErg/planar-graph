<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Exceptions\IncompatibleConstraintException;
use EugeneErg\Graphs\ValueObjects\Embedding;
use EugeneErg\Graphs\ValueObjects\Orthogonal\OrthogonalShape;

/**
 * Углы и изломы ортогонального рисунка с наименьшим числом изломов при
 * заданной укладке — сеть Тамассии и поток минимальной стоимости.
 *
 * Углы меряются прямыми: у вершины их в сумме 4, у внутренней грани из
 * k углов сумма 2k − 4, у внешней 2k + 4 (считая изломы как углы). Поток
 * идёт от вершин к граням — это углы, каждый не меньше одного прямого, —
 * и от грани к соседней через общее ребро — это изломы: единица потока
 * из f в g по ребру — излом, прямой со стороны f и развёрнутый на 270°
 * со стороны g. Изломы стоят по единице, углы бесплатны, поэтому
 * наименьший по стоимости поток — наименьшее число изломов.
 *
 * Задача решается точно и быстро именно потому, что укладка уже задана;
 * если перебирать и укладки, она NP-трудна.
 */
final readonly class OrthogonalShapeService
{
    public function __construct(private MinCostFlowService $flow)
    {
    }

    /**
     * @param list<int> $boxes грани, которые должны выйти прямоугольниками без
     *                         изломов на сторонах: так рисуется вершина, у которой рёбер больше
     *                         четырёх (`OrthogonalLayoutService`). Угол внутри такой грани — прямой
     *                         или развёрнутый, ничего больше; сумма углов сама даёт ровно
     *                         четыре прямых.
     *
     * @throws IncompatibleConstraintException
     */
    public function shape(Embedding $embedding, array $boxes = []): OrthogonalShape
    {
        $boxes = array_flip($boxes);

        foreach ($embedding->rotation as $vertex => $neighbours) {
            if (count($neighbours) > 4) {
                throw new IncompatibleConstraintException(sprintf(
                    'У вершины %d %d рёбер, а у точки на сетке сторон только четыре.',
                    $vertex,
                    count($neighbours),
                ));
            }
        }

        $vertexes = array_keys($embedding->rotation);
        $index = array_flip($vertexes);
        $vertexCount = count($vertexes);
        $supply = [];

        foreach ($vertexes as $number => $vertex) {
            $supply[$number] = 4;
        }

        $arcs = [];
        $corners = [];
        $owner = [];

        foreach ($embedding->faces as $face => $walk) {
            $size = count($walk);
            $node = $vertexCount + $face;
            $supply[$node] = -($face === $embedding->outer ? 2 * $size + 4 : 2 * $size - 4);

            foreach ($walk as $position => $vertex) {
                $corners[] = [$face, $position];
                $arcs[] = [$index[$vertex], $node, 1, isset($boxes[$face]) ? 2 : 4, 0];
            }

            foreach ($embedding->halfEdges($face) as [$from, $to]) {
                $owner[$from][$to] = $face;
            }
        }

        $angleArcs = count($arcs);
        $bendArcs = [];
        $bendIndex = [];

        foreach ($owner as $from => $targets) {
            foreach ($targets as $to => $face) {
                $other = $owner[$to][$from];

                if ($other === $face || isset($boxes[$face]) || isset($boxes[$other])) {
                    // Мост: обе стороны — одна грань, изломы ничего не дают.
                    // Сторона прямоугольника-вершины прямая по определению.
                    continue;
                }

                $bendIndex[$from][$to] = count($bendArcs);

                // Излом на полуребре from>to, прямой со стороны его грани.
                $bendArcs[] = [$from, $to];
                $arcs[] = [$vertexCount + $face, $vertexCount + $other, 0, 4 * count($owner) + 4, 1];
            }
        }

        $flow = $this->flow->solve($vertexCount + count($embedding->faces), $supply, $arcs);
        $angles = [];

        foreach ($corners as $number => [$face, $position]) {
            $angles[$face][$position] = $flow[$number];
        }

        $bends = [];

        foreach ($bendArcs as $number => [$from, $to]) {
            $convex = $flow[$angleArcs + $number];
            $reflex = $flow[$angleArcs + $bendIndex[$to][$from]];
            // Со стороны своей грани сначала свои прямые изломы, потом чужие:
            // с другой стороны то же правило даёт ту же цепочку задом наперёд.
            $bends[OrthogonalShape::halfEdge($from, $to)] = [
                ...array_fill(0, $convex, 1),
                ...array_fill(0, $reflex, -1),
            ];
        }

        foreach ($owner as $from => $targets) {
            foreach (array_keys($targets) as $to) {
                $bends[OrthogonalShape::halfEdge($from, $to)] ??= [];
            }
        }

        return new OrthogonalShape(array_map(array_values(...), $angles), $bends);
    }
}
