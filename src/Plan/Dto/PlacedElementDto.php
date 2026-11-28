<?php

namespace App\Plan\Dto;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(description: 'A new or changed element of a patch, and for a new one where it goes in the drawing order.', required: ['element', 'after'])]
final readonly class PlacedElementDto
{
    public function __construct(
        #[Assert\Valid]
        public ElementDtoInterface $element,
        #[Assert\Uuid]
        #[OA\Property(description: 'Only for a new element: the element it follows in the drawing order, null for the first. A changed element stays where it is.', format: 'uuid')]
        public ?string $after = null,
    ) {
    }
}
