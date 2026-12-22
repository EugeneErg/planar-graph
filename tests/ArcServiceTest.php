<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\ValueObjects\Arc;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;

/**
 * Раскладка полей по дугам от внешнего.
 */
final class ArcServiceTest extends AbstractTestCase
{
    /**
     * Внешним можно взять любое поле, и лягут все остальные. Раньше это
     * ломалось: список накрытых полей хранил номера с дырами, срез по
     * номеру промахивался, и поле терялось — иногда молча, иногда с ошибкой
     * «грани не ложатся». Теперь потеря поля — всегда ошибка.
     */
    public function testAnyFaceCanBeOuter(): void
    {
        $checked = 0;

        for ($seed = 1; $seed <= 800; $seed++) {
            [, $connections] = (new RandomGraphs($seed))->planar();
            $model = $this->getPlanarService()->connectionsToModel($connections, new SliceAggregate(new ZeroSlice()));

            if ($model === null) {
                continue;
            }

            $faces = [...array_values($model['faces']), $model['outer']];
            $vertexes = array_merge(...array_map(static fn (Edge $face): array => $face->vertexes, $faces));

            foreach ($faces as $number => $outer) {
                $inner = $faces;
                unset($inner[$number]);
                $placed = array_map(
                    static fn (Arc $arc): array => array_merge(...$arc->vertexes),
                    $this->getArcService()->createArcs(array_values($inner), $outer),
                );
                self::assertSame(
                    [],
                    array_values(array_diff($vertexes, $outer->vertexes, ...$placed)),
                    sprintf('seed %d, внешнее %s: легли не все вершины.', $seed, implode('-', $outer->vertexes)),
                );
                $checked++;
            }
        }

        self::assertGreaterThan(5000, $checked);
    }
}
