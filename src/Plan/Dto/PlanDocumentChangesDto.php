<?php

namespace App\Plan\Dto;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(description: 'Changes of one editor to the draft of a plan, applied in their order and all or none.')]
final readonly class PlanDocumentChangesDto
{
    /**
     * @param list<PlanDocumentPatchDto> $patches
     */
    public function __construct(
        #[Assert\Valid]
        #[Assert\Count(min: 1)]
        public array $patches,
    ) {
    }
}
