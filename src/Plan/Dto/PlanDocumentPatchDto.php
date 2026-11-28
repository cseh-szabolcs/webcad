<?php

namespace App\Plan\Dto;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(description: 'One change of a plan document as data: the vertices, elements, groups, layers and styles it added or changed, as they are afterwards, and the ids of those it removed. Floors are not in it.')]
final readonly class PlanDocumentPatchDto
{
    /**
     * @param list<VertexDto>        $vertices
     * @param list<string>           $removedVertexIds
     * @param list<PlacedElementDto> $elements
     * @param list<string>           $removedElementIds
     * @param list<GroupDto>         $groups
     * @param list<string>           $removedGroupIds
     * @param list<PlacedLayerDto>   $layers
     * @param list<string>           $removedLayerIds
     * @param list<ElementStyleDto>  $styles
     * @param list<string>           $removedStyleIds
     */
    public function __construct(
        #[Assert\Valid]
        public array $vertices,
        #[Assert\All([new Assert\Uuid()])]
        public array $removedVertexIds,
        #[Assert\Valid]
        public array $elements,
        #[Assert\All([new Assert\Uuid()])]
        public array $removedElementIds,
        #[Assert\Valid]
        public array $groups,
        #[Assert\All([new Assert\Uuid()])]
        public array $removedGroupIds,
        #[Assert\Valid]
        public array $layers,
        #[Assert\All([new Assert\Uuid()])]
        public array $removedLayerIds,
        #[Assert\Valid]
        public array $styles,
        #[Assert\All([new Assert\Uuid()])]
        public array $removedStyleIds,
    ) {
    }
}
