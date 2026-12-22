<?php

declare(strict_types=1);

namespace EugeneErg\Graphs\ValueObjects;

/**
 * Фигура, которую видит глаз: чаша из граней рисунка и шатёр над её краем
 * (`EyeFigureService`).
 *
 * Сверху, издалека, чаша выглядит ровно как плоский рисунок. Глаз
 * опускается к вершине шатра, проходит сквозь неё внутрь и доходит до
 * своего места, а по дороге его хрусталик понемногу растягивается. То, что
 * он видит, ложится на шар: сначала крошечным плоским пятном внизу,
 * в конце — вокруг всего шара.
 *
 * Каждую грань видно с нужной стороны со всего пути, поэтому рёбра
 * не пересекаются ни в одной его точке. Кадр — просто формула: искать
 * по дороге ничего не надо, и рывкам взяться неоткуда.
 */
final readonly class EyeFigure
{
    /** Как высоко над вершиной шатра глаз в начале; размах рисунка — единица. */
    private const float FAR = 2000.0;

    /** Как близко к вершине шатра он подходит снаружи. */
    private const float NEAR = 1e-5;

    /**
     * @param array<int, Point3D> $points вершины и точки граней, без вершины шатра
     * @param Point3D $apex вершина шатра
     * @param Point3D $eye где глаз останавливается
     * @param Matrix3D $lens хрусталик в конце пути; на диагонали — положительные числа, под ней — нули
     */
    public function __construct(
        public array $points,
        public Point3D $apex,
        public Point3D $eye,
        public Matrix3D $lens,
    ) {
    }

    /**
     * Что видно в этой точке пути: направления на вершины и точки граней.
     *
     * @param float $moment от 0 (издалека) через 1 (в вершине шатра) до 2 (на месте)
     *
     * @return array<int, Point3D>
     */
    public function view(float $moment): array
    {
        return $this->look($this->points, $moment);
    }

    /**
     * То же, но вершины на плоскости стоят по другому рисунку; высоты
     * остаются прежними.
     *
     * @param array<int, Point2D> $layout
     *
     * @return array<int, Point3D> только вершины рисунка
     */
    public function viewLayout(array $layout, float $moment): array
    {
        $points = [];

        foreach ($layout as $vertex => $point) {
            $points[$vertex] = new Point3D($point->x, $point->y, $this->points[$vertex]->z);
        }

        return $this->look($points, $moment);
    }

    /**
     * @param array<int, Point3D> $points
     *
     * @return array<int, Point3D>
     */
    private function look(array $points, float $moment): array
    {
        $inside = max($moment - 1, .0);
        $height = $moment < 1 ? self::FAR * (self::NEAR / self::FAR) ** $moment : .0;
        $eye = $this->apex->add(new Point3D(.0, .0, $height))->add($this->eye->add($this->apex, -1.0), $inside);
        $lens = Matrix3D::identity()->mix($this->lens, $inside);

        return array_map(static fn (Point3D $point): Point3D => $lens->apply($point->add($eye, -1.0))->unit(), $points);
    }

    /**
     * Куда с конечного места видна вершина шатра: это точка внутри дыры.
     */
    public function getHole(): Point3D
    {
        return $this->lens->apply($this->apex->add($this->eye, -1.0))->unit();
    }
}
