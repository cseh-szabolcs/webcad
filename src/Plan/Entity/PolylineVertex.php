<?php

namespace App\Plan\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * The vertex at one position of a polyline, and how the segment that starts there runs. A row of
 * its own because the order matters and the same vertex may appear more than once.
 */
#[ORM\Entity]
#[ORM\Table(name: 'plan_polyline_vertex')]
class PolylineVertex
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(inversedBy: 'vertices')]
        #[ORM\JoinColumn(onDelete: 'CASCADE')]
        private PolylineElement $polyline,
        #[ORM\Id]
        #[ORM\Column]
        private int $position,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Vertex $vertex,
        /**
         * Bulge of the segment from this vertex to the next, like DXF: the tangent of a quarter
         * of the angle its arc spans, 0 for a straight one, positive counter-clockwise (Y up).
         */
        #[ORM\Column(options: ['default' => 0])]
        private float $bulge = 0.0,
    ) {
    }

    public function getPolyline(): PolylineElement
    {
        return $this->polyline;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getVertex(): Vertex
    {
        return $this->vertex;
    }

    public function getBulge(): float
    {
        return $this->bulge;
    }

    /** Only for PolylineElement::reshape(), which keeps the rows of the positions that stay. */
    public function change(Vertex $vertex, float $bulge): void
    {
        $this->vertex = $vertex;
        $this->bulge = $bulge;
    }
}
