<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Aggregates;

/**
 * Укладка слоя, в которой закреплено только то, что закреплено графом.
 *
 * Слой держится на двусвязных ветвях. Порядок рёбер внутри ветви задан
 * укладкой — с точностью до зеркала. А как ветви стоят вокруг общей
 * вершины, не задано ничем: любую можно переставить или отразить, лишь бы
 * они не переплетались. Если закрепить и это заранее, дорожки идут
 * в обход ради порядка, который никому не нужен.
 *
 * Здесь копится, что уже нарисовано, и по нему решается, через какие щели
 * края площадки может выйти следующая дорожка.
 */
final class LooseEmbedding
{
    /** @var array<int, bool> ветвь => отражена ли; пока не решено — нет в списке */
    private array $mirrored = [];

    /** @var array<int, array<int, int>> площадка => пересечение-выход => сосед */
    private array $exits = [];

    /**
     * @param array<int, list<int>> $rotation укладка слоя: соседи против часовой стрелки
     * @param array<int, array<int, int>> $branches ребро в обе стороны => его двусвязная ветвь
     */
    public function __construct(private readonly array $rotation, private readonly array $branches)
    {
    }

    public function fix(int $branch, bool $mirrored): void
    {
        $this->mirrored[$branch] = $mirrored;
    }

    /**
     * Из одной ли ветви два ребра: положение у них общее.
     *
     * @param array{int, int} $first
     * @param array{int, int} $second
     */
    public function isSameBranch(array $first, array $second): bool
    {
        return $this->branches[$first[0]][$first[1]] === $this->branches[$second[0]][$second[1]];
    }

    /**
     * Решено ли уже зеркало ветви этого ребра.
     */
    public function isSettled(int $a, int $b): bool
    {
        return isset($this->mirrored[$this->branches[$a][$b]]);
    }

    /**
     * Какие положения ветви стоит пробовать для этого ребра. Пока у обоих
     * концов нарисовано не больше одного ребра ветви, зеркало ничего не
     * меняет, и решать рано: null.
     *
     * @return non-empty-list<bool|null>
     */
    public function getSides(int $a, int $b): array
    {
        $branch = $this->branches[$a][$b];

        if (isset($this->mirrored[$branch])) {
            return [$this->mirrored[$branch]];
        }

        return max($this->countDrawn($a, $branch), $this->countDrawn($b, $branch)) > 1 ? [false, true] : [null];
    }

    /**
     * Щели края площадки `$vertex`, через которые может выйти дорожка
     * к `$neighbour`: порядок внутри ветви цел, ветви не переплетены.
     *
     * @return array<string, true>
     */
    public function getGaps(RoutingSketch $sketch, int $vertex, int $neighbour, ?bool $mirrored): array
    {
        $drawn = [];
        $places = [];

        foreach ($sketch->padRim($vertex) as [$side, $forward]) {
            $crossings = $sketch->crossingsOf($side);
            $count = count($crossings);

            for ($step = 0; $step <= $count; $step++) {
                $index = $forward ? $step : $count - $step;
                $places[$side.':'.$index] = count($drawn);

                if ($step < $count) {
                    $drawn[] = $this->exits[$vertex][$crossings[$forward ? $index : $index - 1]];
                }
            }
        }

        $count = max(1, count($drawn));
        $allowed = [];

        for ($place = 0; $place < $count; $place++) {
            $around = $drawn;
            array_splice($around, $place, 0, [$neighbour]);
            $allowed[$place] = $this->isAllowed($vertex, $neighbour, $around, $mirrored ?? false);
        }

        // Край замкнут: после последнего выхода — то же место, что до первого.
        return array_fill_keys(array_keys(array_filter(
            $places,
            static fn (int $place): bool => $allowed[$place % $count],
        )), true);
    }

    public function draw(int $a, int $b, int $exitA, int $exitB, ?bool $mirrored): void
    {
        $this->exits[$a][$exitA] = $b;
        $this->exits[$b][$exitB] = $a;

        if ($mirrored !== null) {
            $this->fix($this->branches[$a][$b], $mirrored);
        }
    }

    public function erase(int $a, int $b, int $exitA, int $exitB): void
    {
        unset($this->exits[$a][$exitA], $this->exits[$b][$exitB]);
    }

    private function countDrawn(int $vertex, int $branch): int
    {
        return count(array_filter(
            $this->exits[$vertex] ?? [],
            fn (int $neighbour): bool => $this->branches[$vertex][$neighbour] === $branch,
        ));
    }

    /**
     * @param list<int> $around соседи по краю вместе с новым
     */
    private function isAllowed(int $vertex, int $neighbour, array $around, bool $mirrored): bool
    {
        $branches = $this->branches[$vertex];
        $isOwn = static fn (int $other): bool => $branches[$other] === $branches[$neighbour];
        $own = array_values(array_filter($around, $isOwn));
        $count = count($own);

        if ($count > 2) {
            // Обход своих соседей обязан занять ровно один оборот укладки.
            $order = array_values(array_filter($this->rotation[$vertex], $isOwn));
            $position = array_flip($mirrored ? array_reverse($order) : $order);
            $turn = 0;

            foreach ($own as $index => $other) {
                $turn += ($position[$own[($index + 1) % $count]] - $position[$other] + count($order)) % count($order);
            }

            if ($turn !== count($order)) {
                return false;
            }
        }

        // Чужая ветвь целиком лежит между двумя соседними своими рёбрами.
        $sector = 0;
        $sectors = [];

        foreach ($around as $other) {
            if ($isOwn($other)) {
                $sector = ($sector + 1) % $count;
            } elseif (($sectors[$branches[$other]] ??= $sector) !== $sector) {
                return false;
            }
        }

        return true;
    }
}
