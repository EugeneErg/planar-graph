<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\Services;

use EugeneErg\Graphs\Aggregates\HarnessDraft;
use EugeneErg\Graphs\ValueObjects\Embedding;
use EugeneErg\Graphs\ValueObjects\Harness\Crossed;
use EugeneErg\Graphs\ValueObjects\Harness\Harness;

/**
 * Выбор каркаса жгута по полям графа, без координат.
 *
 * Чем больше полей захлопнуто, тем толще жгут, но не все можно: каждая
 * вершина должна стоять хотя бы у одного открытого. Поэтому жгут-дерево
 * без пересечений бывает только у графа, который рисуется со всеми
 * вершинами на внешнем краю; у остальных в жгуте обязательно есть кольца.
 */
final readonly class HarnessTopologyService
{
    /**
     * Поля захлопываются и открываются по одному, каждый раз — то, что
     * выгоднее всего. Цена — длина трасс и длина проводов, `$force` делит
     * вес между ними: 0 — важны только провода, и все остаются прямыми.
     *
     * При 1 захлопывается всё, что можно, даже если трасса от этого уже
     * не короче: просят ствол, а не экономию. Потом захлопнутое поле
     * открывается снова, если вместо него можно захлопнуть два других.
     * Наименьшее ли число полей останется открытым, не гарантируется: эта
     * задача NP-трудна.
     *
     * У проводов в изоляции открытые поля ничего не решают: провод может
     * сменить дорогу, и лишние трассы убираются прямо (`HarnessDraft::thin`).
     *
     * @param float $force от 0 до 1
     */
    public function create(Crossed $crossed, float $force): Harness
    {
        $embedding = $crossed->embedding;
        $draft = new HarnessDraft($crossed, $force);

        while (($next = $this->getBest($draft, $embedding, false)) !== null) {
            $draft = $next;
        }

        if ($force >= 1) {
            $draft = $this->close($draft, $embedding);

            while ($crossed->crossings() === 0 && ($next = $this->exchange($draft, $embedding)) !== null) {
                $draft = $next;
            }
        }

        if ($crossed->crossings() > 0) {
            $draft->thin();
        }

        return $draft->toHarness();
    }

    /**
     * Захлопнуть всё, что ещё можно.
     */
    private function close(HarnessDraft $draft, Embedding $embedding): HarnessDraft
    {
        while (($next = $this->getBest($draft, $embedding, true)) !== null) {
            $draft = $next;
        }

        return $draft;
    }

    /**
     * Открыть одно поле, чтобы захлопнуть хотя бы два.
     */
    private function exchange(HarnessDraft $draft, Embedding $embedding): ?HarnessDraft
    {
        foreach (array_keys($embedding->faces) as $face) {
            if ($draft->isOpen($face)) {
                continue;
            }

            $opened = clone $draft;
            $opened->toggle($face);
            $opened->settle();

            foreach (array_keys($embedding->faces) as $first) {
                if ($first === $face || ! $opened->canClose($first)) {
                    continue;
                }

                $candidate = clone $opened;
                $candidate->toggle($first);
                $second = $candidate->isValid() ? $this->getBest($candidate, $embedding, true) : null;

                if ($second !== null) {
                    $closed = $this->close($second, $embedding);

                    if ($closed->countOpen() < $draft->countOpen()) {
                        return $closed;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param bool $anyway захлопывать и тогда, когда это не выгодно
     */
    private function getBest(HarnessDraft $draft, Embedding $embedding, bool $anyway): ?HarnessDraft
    {
        $best = null;
        // Равные выгоды отличаются последними знаками: из равных берётся первое.
        $limit = $anyway ? INF : 0.0;

        foreach (array_keys($embedding->faces) as $face) {
            if (! $draft->canClose($face) && ($anyway || $draft->isOpen($face))) {
                continue;
            }

            $gain = $draft->getGain($face);

            if ($gain < $limit - 1e-9 && $draft->isValidAfter($gain)) {
                [$limit, $best] = [$gain, $face];
            }
        }

        if ($best === null) {
            return null;
        }

        $next = clone $draft;
        $next->toggle($best);
        $next->settle();

        return $next;
    }
}
