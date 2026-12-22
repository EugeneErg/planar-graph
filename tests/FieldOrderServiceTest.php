<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\Graphs\Aggregates\SliceAggregate;
use EugeneErg\Graphs\Services\FieldOrderService;
use EugeneErg\Graphs\ValueObjects\Edge;
use EugeneErg\Graphs\ValueObjects\ZeroSlice;

/**
 * Порядок полей: от внешнего внутрь, без дыр и островков.
 */
final class FieldOrderServiceTest extends AbstractTestCase
{
    /**
     * Внешним можно взять любое поле, и лягут все остальные, каждое ровно
     * раз. Новая граница поля начинается и кончается на уже уложенном,
     * а внутри неё — только новые вершины.
     */
    public function testAnyFaceCanBeOuter(): void
    {
        $checked = 0;

        for ($seed = 1; $seed <= 800; $seed++) {
            $random = new RandomGraphs($seed);
            $connections = $seed % 4 === 0 ? $random->nested(4 + $seed % 20) : $random->planar()[1];
            $model = $this->getPlanarService()->connectionsToModel($connections, new SliceAggregate(new ZeroSlice()));

            if ($model === null) {
                continue;
            }

            $faces = [...array_values($model['faces']), $model['outer']];

            foreach ($faces as $number => $outer) {
                $inner = $faces;
                unset($inner[$number]);
                $laid = array_fill_keys($outer->vertexes, true);
                $order = (new FieldOrderService())->getOrder($outer, array_values($inner));
                $message = sprintf('seed %d, внешнее %s', $seed, implode('-', $outer->vertexes));
                self::assertEqualsCanonicalizing(array_values($inner), array_column($order, 0), $message);

                foreach ($order as $step => [$face, $path]) {
                    self::assertSame($step === count($order) - 1, $path === [], $message);

                    if ($path === []) {
                        self::assertSame([], array_diff_key(array_flip($face->vertexes), $laid), $message);

                        continue;
                    }

                    $ends = [$path[0], $path[count($path) - 1]];
                    self::assertCount(2, array_intersect_key(array_flip($path), $laid), $message);
                    self::assertSame([], array_diff_key(array_flip($ends), $laid), $message);
                    self::assertSame([], array_diff($path, $face->vertexes), $message);
                    $laid += array_fill_keys($path, true);
                }

                $checked++;
            }
        }

        self::assertGreaterThan(5000, $checked);
    }

    /**
     * Поле, которое касается границы в двух местах, ждёт зажатое.
     */
    public function testSqueezedFieldGoesFirst(): void
    {
        // Шестиугольник касается квадрата сверху и снизу; по бокам зажаты
        // два треугольника.
        $wide = new Edge([0, 1, 5, 2, 3, 4]);
        [$right, $left] = [new Edge([1, 2, 5]), new Edge([3, 0, 4])];
        $order = (new FieldOrderService())->getOrder(new Edge([0, 1, 2, 3]), [$wide, $right, $left]);

        self::assertEquals([[$right, [1, 5, 2]], [$left, [3, 4, 0]], [$wide, []]], $order);
    }
}
