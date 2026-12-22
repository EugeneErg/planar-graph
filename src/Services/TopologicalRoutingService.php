<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\ArticulationVertexesAggregate;
use EugeneErg\Graphs\Aggregates\LooseEmbedding;
use EugeneErg\Graphs\Aggregates\RoutingSketch;
use EugeneErg\Graphs\Exceptions\InvalidConnectionException;
use EugeneErg\Graphs\Exceptions\InvalidVertexValueException;
use EugeneErg\Graphs\ValueObjects\Point2D;
use LogicException;
use SplPriorityQueue;

/**
 * Топологическая трассировка верхнего слоя: сначала эскиз — с какой
 * стороны каких площадок идёт каждая дорожка, — и только потом геометрия.
 *
 * Приём из проектирования плат и микросхем (гомотопическая трассировка,
 * Лейзерсон и Мейли; эскиз из резинок в SURF, Дай и соавторы). Пока
 * дорожки искались сразу клетками сетки, решения «с какой стороны» и
 * «в какой клетке» принимались вместе, и дорожка, легшая вплотную,
 * перегораживала проход, который в плоскости есть. На эскизе места
 * не кончается (`RoutingSketch`), поэтому путь находится всегда, если он
 * есть топологически, — а топологически он есть всегда:
 *
 * - дорожка сходит с площадки на том участке края, который ей отводит
 *   укладка слоя (`LooseEmbedding`): порядок внутри двусвязной ветви цел,
 *   ветви не переплетены;
 * - сначала прокладывается остов слоя — он областей не замыкает;
 * - потом остальные рёбра: каждое по укладке лежит в одной грани уже
 *   проложенного, оба его участка края выходят в эту грань, и путь ищется
 *   по областям клеток внутри неё.
 *
 * Остов решает всё: когда он проложен, с какой стороны каких площадок
 * идут остальные дорожки, уже определено. Поэтому он растёт дорожка за
 * дорожкой, и каждый раз берётся та, чей настоящий путь — по эскизу,
 * в обход уже лежащего — короче всех. Пока остов выбирался по расстоянию
 * между площадками, близкая пара могла оказаться по разные стороны
 * дорожки, её крюк обходили все следующие, и слой выходил втрое длиннее.
 *
 * Любую укладку можно непрерывно перенести так, чтобы вершины встали в
 * заданные точки, поэтому нужный эскиз существует всегда. Найти его не
 * удалось — значит, ошибка в коде, а не нехватка места.
 */
final readonly class TopologicalRoutingService
{
    /**
     * Цена излома в длине: шаг сетки первого слоя, растянутой в
     * `LayeredLayoutService::SCALE` раз. Хорда из стороны клетки в
     * соседнюю — один излом, в ту же сторону — два, насквозь — ни одного.
     */
    private const float BEND = 4.0;

    public function __construct(private GraphService $graph, private TreeService $tree)
    {
    }

    /**
     * @param array<int, list<int>> $rotation укладка связного слоя: соседи против часовой стрелки
     * @param list<array{int, int}> $edges рёбра: в этом порядке ложатся те, что не вошли в остов
     * @param bool $mirrored отразить самую большую ветвь слоя
     * @param int $passes сколько раз переразводить все дорожки; переразводка
     *     удваивает время и на K8–K12 сокращает дорожки лишь на несколько
     *     процентов, поэтому по умолчанию её нет
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    public function route(RoutingSketch $sketch, array $rotation, array $edges, bool $mirrored = false, int $passes = 0): void
    {
        $branches = $this->getBranches($rotation);
        $embedding = new LooseEmbedding($rotation, $branches);
        // Мелкие ветви выбирают зеркало сами, по первой дорожке, которой оно
        // важно. У большой от зеркала зависит слишком много, чтобы решать
        // по одной дорожке, — её положение приходит снаружи.
        $embedding->fix($this->getLargestBranch($branches), $mirrored);

        foreach ($this->routeTree($sketch, $embedding, $edges) as [$a, $b]) {
            $path = $this->findRoute($sketch, $embedding, $a, $b)
                ?? throw new LogicException(sprintf('Эскиз: ребру %d-%d не нашлось пути внутри его грани.', $a, $b));
            $this->place($sketch, $embedding, $a, $b, $path);
        }

        // Переразводка: дорожка снимается и кладётся заново, когда все
        // остальные уже на месте. Снятая дорожка сливает две грани в одну;
        // новая делит её так же — укладка та же, а путь теперь выбран
        // с оглядкой на всех, а не только на тех, кто лёг раньше.
        for ($pass = 0; $pass < $passes; $pass++) {
            foreach ($edges as [$a, $b]) {
                $trace = $a.':'.$b;
                $ids = $sketch->traces()[$trace];
                $embedding->erase($a, $b, $ids[0], $ids[count($ids) - 1]);
                $sketch->removeTrace($trace);
                $path = $this->findRoute($sketch, $embedding, $a, $b)
                    ?? throw new LogicException(sprintf('Эскиз: ребро %d-%d не легло обратно в свою грань.', $a, $b));
                $this->place($sketch, $embedding, $a, $b, $path);
            }
        }
    }

    /**
     * Проложить остов, каждый раз беря самую короткую из возможных дорожек.
     *
     * Искать заново пути всех рёбер после каждой дорожки не нужно. Новая
     * дорожка только мешает остальным, поэтому прежняя цена пути — оценка
     * снизу, а сам путь верен, пока она его не задела. Ищется путь лишь
     * у того ребра, чья оценка сейчас наименьшая.
     *
     * @param list<array{int, int}> $edges
     *
     * @return array<int, array{int, int}> рёбра, не вошедшие в остов
     */
    private function routeTree(RoutingSketch $sketch, LooseEmbedding $embedding, array $edges): array
    {
        $part = [];
        $bounds = [];
        $routes = [];

        foreach ($edges as $key => [$a, $b]) {
            $part[$a] = $a;
            $part[$b] = $b;
            $bounds[$key] = $sketch->padDistance($a, $b);
        }

        while ($bounds !== []) {
            $key = array_search(min($bounds), $bounds, true);
            [$a, $b] = $edges[$key];

            if ($part[$a] === $part[$b]) {
                unset($bounds[$key], $routes[$key]);

                continue;
            }

            if (! isset($routes[$key])) {
                $route = $this->findRoute($sketch, $embedding, $a, $b);

                // Между кусками остова путь есть всегда: областей он не
                // замыкает.
                if ($route === null) {
                    throw new LogicException(sprintf('Эскиз: ребру остова %d-%d не нашлось пути.', $a, $b));
                }

                $routes[$key] = $route;
                $bounds[$key] = max($bounds[$key], $route['cost']);

                continue;
            }

            $route = $routes[$key];
            unset($edges[$key], $bounds[$key], $routes[$key]);
            $sides = $this->getCrossedSides($route['path']);
            $settles = $route['mirrored'] !== null && ! $embedding->isSettled($a, $b);
            $this->place($sketch, $embedding, $a, $b, $route);

            foreach ($routes as $other => $stale) {
                // Изменились выходы у общей площадки, решилось зеркало
                // общей ветви или задета клетка на пути.
                if (array_intersect([$a, $b], $edges[$other]) !== []
                    || ($settles && $embedding->isSameBranch([$a, $b], $edges[$other]))
                    || array_intersect_key($sides, $this->getCrossedSides($stale['path'], $sketch)) !== []
                ) {
                    unset($routes[$other]);
                }
            }

            [$from, $to] = [$part[$a], $part[$b]];
            $part = array_map(static fn (int $root): int => $root === $from ? $to : $root, $part);
        }

        return $edges;
    }

    /**
     * Стороны, которые путь пересекает, а с эскизом — все стороны клеток,
     * по которым он идёт: пересечение любой из них меняет эту клетку.
     *
     * @param list<array{string, array{int, int}|null}> $path
     *
     * @return array<string, true>
     */
    private function getCrossedSides(array $path, ?RoutingSketch $sketch = null): array
    {
        $result = [];

        foreach ($path as [$gap, $cell]) {
            $result[$this->sideOf($gap)] = true;

            foreach ($sketch !== null && $cell !== null ? $sketch->cellRim(...$cell) : [] as [$side]) {
                $result[$side] = true;
            }
        }

        return $result;
    }

    /**
     * Лучший путь ребра среди положений его ветви, если он дешевле `$limit`.
     *
     * @return array{cost: float, path: list<array{string, array{int, int}|null}>, mirrored: bool|null}|null
     */
    private function findRoute(RoutingSketch $sketch, LooseEmbedding $embedding, int $a, int $b, float $limit = INF): ?array
    {
        $best = null;

        foreach ($embedding->getSides($a, $b) as $mirrored) {
            $found = $this->findPath(
                $sketch,
                $a,
                $b,
                $embedding->getGaps($sketch, $a, $b, $mirrored),
                $embedding->getGaps($sketch, $b, $a, $mirrored),
                $best['cost'] ?? $limit,
            );
            $best = $found === null ? $best : [...$found, 'mirrored' => $mirrored];
        }

        return $best;
    }

    /**
     * @param array{cost: float, path: list<array{string, array{int, int}|null}>, mirrored: bool|null} $route
     */
    private function place(RoutingSketch $sketch, LooseEmbedding $embedding, int $a, int $b, array $route): void
    {
        $sketch->addTrace($a.':'.$b, $route['path']);
        $ids = $sketch->traces()[$a.':'.$b];
        $embedding->draw($a, $b, $ids[0], $ids[count($ids) - 1], $route['mirrored']);
    }

    /**
     * Двусвязная ветвь каждого ребра: у двух ветвей общая вершина не больше
     * чем одна, поэтому ветвь ребра — та, где лежат оба его конца.
     *
     * @param array<int, list<int>> $rotation
     *
     * @return array<int, array<int, int>>
     *
     * @throws InvalidConnectionException
     * @throws InvalidVertexValueException
     */
    private function getBranches(array $rotation): array
    {
        $connections = array_map(static fn (array $around): array => array_fill_keys($around, true), $rotation);
        $tree = $this->tree->fromConnectionGraph(
            new ArticulationVertexesAggregate($this->graph->createFromConnections($connections)),
        );
        $result = [];

        foreach (array_values($tree->branches) as $number => $branch) {
            foreach ($branch->getVertexes() as $a) {
                foreach ($branch->getVertexes() as $b) {
                    if (isset($connections[$a][$b])) {
                        $result[$a][$b] = $number;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param array<int, array<int, int>> $branches
     */
    private function getLargestBranch(array $branches): int
    {
        $sizes = array_count_values(array_merge(...array_map(array_values(...), array_values($branches))));

        return (int) array_search(max([0, ...$sizes]), $sizes, true);
    }

    /**
     * Путь по областям клеток от щели края одной площадки до щели края
     * другой. Состояние — щель и клетка, в которую через неё вошли; из
     * клетки можно выйти через любую щель её края в той же области.
     *
     * Цена — длина плюс изломы. Пока считалась одна длина, путь «наискосок»
     * через клетки стоил столько же, сколько по прямой с одним поворотом,
     * и дорожка выбирала лесенку: на эскизе она не длиннее, а в рисунке
     * каждая ступенька — два излома и место, которое раздвигает сетку.
     * С ценой излома на K12 дорожки втрое короче, рисунок вдвое меньше,
     * изломов на треть меньше.
     *
     * @param array<string, true> $from
     * @param array<string, true> $to
     * @param float $limit искать только дешевле этого
     *
     * @return array{cost: float, path: list<array{string, array{int, int}|null}>}|null
     */
    private function findPath(RoutingSketch $sketch, int $source, int $target, array $from, array $to, float $limit): ?array
    {
        $queue = new SplPriorityQueue();
        $queue->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        $cost = [];
        $previous = [];
        $order = 0;

        foreach (array_keys($from) as $gap) {
            $cell = $this->across($sketch, $gap, $source);

            if ($cell === null) {
                continue;
            }

            $key = $gap.'>'.$cell[0].':'.$cell[1];
            $cost[$key] = 0.0;
            $queue->insert([$gap, $cell, 0.0], [-$sketch->distanceToPad($sketch->gapPoint($gap), $target), $order--]);
        }

        $best = null;

        while (! $queue->isEmpty()) {
            /** @var array{string, array{int, int}, float} $item */
            $item = $queue->extract();
            [$gap, $cell, $spent] = $item;
            $key = $gap.'>'.$cell[0].':'.$cell[1];

            if ($spent > ($cost[$key] ?? INF)) {
                continue;
            }

            $regions = $sketch->getRegions(...$cell);
            [$region, $here] = $regions[$gap];

            // Очередь — по цене вместе с остатком пути до площадки напрямую:
            // дальше короче уже не будет.
            if ($spent + $sketch->distanceToPad($here, $target) >= $limit) {
                break;
            }

            foreach ($regions as $next => [$other, $there]) {
                if ($other !== $region || $next === $gap) {
                    continue;
                }

                $beyond = $this->beyond($sketch, $next, $cell);

                if ($beyond === null) {
                    continue;
                }

                $pad = $sketch->padOf(...$beyond);
                $step = $spent + $this->distance($here, $there) + self::BEND * $this->bends($gap, $next);

                if ($step >= $limit) {
                    continue;
                }

                if ($pad !== null) {
                    if ($pad === $target && isset($to[$next])) {
                        $limit = $step;
                        $best = [$key, $next];
                    }

                    continue;
                }

                $nextKey = $next.'>'.$beyond[0].':'.$beyond[1];

                if ($step >= ($cost[$nextKey] ?? INF)) {
                    continue;
                }

                $cost[$nextKey] = $step;
                $previous[$nextKey] = $key;
                $queue->insert([$next, $beyond, $step], [-$step - $sketch->distanceToPad($there, $target), $order--]);
            }
        }

        return $best === null
            ? null
            : ['cost' => $limit, 'path' => [...$this->unwind($best[0], $previous), [$best[1], null]]];
    }

    /**
     * Клетка за щелью края площадки — та, что не площадка.
     *
     * @return array{int, int}|null
     */
    private function across(RoutingSketch $sketch, string $gap, int $pad): ?array
    {
        foreach ($sketch->sideCells($this->sideOf($gap)) as $cell) {
            if ($cell !== null && $sketch->padOf(...$cell) !== $pad) {
                return $cell;
            }
        }

        return null;
    }

    /**
     * Клетка по ту сторону щели от `$cell`.
     *
     * @param array{int, int} $cell
     *
     * @return array{int, int}|null
     */
    private function beyond(RoutingSketch $sketch, string $gap, array $cell): ?array
    {
        [$low, $high] = $sketch->sideCells($this->sideOf($gap));

        return $low === $cell ? $high : $low;
    }

    /**
     * Сколько изломов у хорды клетки между двумя щелями её края.
     */
    private function bends(string $from, string $to): int
    {
        if ($from[0] !== $to[0]) {
            return 1;
        }

        return $this->sideOf($from) === $this->sideOf($to) ? 2 : 0;
    }

    private function sideOf(string $gap): string
    {
        return substr($gap, 0, (int) strrpos($gap, ':'));
    }

    /**
     * @param array<string, string> $previous
     *
     * @return list<array{string, array{int, int}}>
     */
    private function unwind(string $key, array $previous): array
    {
        $path = [];

        for ($current = $key; $current !== null; $current = $previous[$current] ?? null) {
            [$gap, $cell] = explode('>', $current);
            [$i, $j] = array_map(intval(...), explode(':', $cell));
            $path[] = [$gap, [$i, $j]];
        }

        return array_reverse($path);
    }

    private function distance(Point2D $a, Point2D $b): float
    {
        return hypot($a->x - $b->x, $a->y - $b->y);
    }
}
