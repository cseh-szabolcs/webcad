<?php

namespace App\Plan\Dto;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(description: 'A new or changed layer of a patch, and for a new one where it goes in the drawing order.', required: ['layer', 'after'])]
final readonly class PlacedLayerDto
{
    public function __construct(
        #[Assert\Valid]
        public LayerDto $layer,
        #[Assert\Uuid]
        #[OA\Property(description: 'Only for a new layer: the layer it follows in the drawing order, null for the first. A changed layer stays where it is.', format: 'uuid')]
        public ?string $after = null,
    ) {
    }
}
