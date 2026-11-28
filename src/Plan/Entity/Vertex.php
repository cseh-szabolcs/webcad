<?php

namespace App\Plan\Entity;

use App\Plan\Repository\VertexRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Point with its own identity in model space (mm, Y up); several elements may share it.
 */
#[ORM\Entity(repositoryClass: VertexRepository::class)]
#[ORM\Table(name: 'plan_vertex')]
class Vertex
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: UuidType::NAME, unique: true)]
        private Uuid $id,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private PlanVersion $planVersion,
        #[ORM\Column]
        private float $x,
        #[ORM\Column]
        private float $y,
    ) {
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getPlanVersion(): PlanVersion
    {
        return $this->planVersion;
    }

    public function getX(): float
    {
        return $this->x;
    }

    public function getY(): float
    {
        return $this->y;
    }

    public function moveTo(float $x, float $y): void
    {
        $this->x = $x;
        $this->y = $y;
    }
}
