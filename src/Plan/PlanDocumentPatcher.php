<?php

namespace App\Plan;

use App\Plan\Dto\ArcElementDto;
use App\Plan\Dto\BezierElementDto;
use App\Plan\Dto\CircleElementDto;
use App\Plan\Dto\ElementDtoInterface;
use App\Plan\Dto\EllipseElementDto;
use App\Plan\Dto\LineElementDto;
use App\Plan\Dto\PlacedElementDto;
use App\Plan\Dto\PlanDocumentPatchDto;
use App\Plan\Dto\PolylineElementDto;
use App\Plan\Dto\Vector2Dto;
use App\Plan\Entity\Element;
use App\Plan\Entity\PlanVersion;
use App\Plan\Exception\PlanPatchConflictException;
use App\Plan\Repository\ElementRepository;
use App\Plan\Repository\ElementStyleRepository;
use App\Plan\Repository\FloorRepository;
use App\Plan\Repository\GroupRepository;
use App\Plan\Repository\LayerRepository;
use App\Plan\Repository\VertexRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Applies a patch of the editor (`DocumentPatch`) to a plan version: adds and changes what it
 * names, with the ids the editor gave, and removes what it removed. Refuses a patch after which
 * something would refer to what is not there, as the editor's applyDocumentPatch does, instead of
 * letting the foreign keys delete or unlink elements. Flushes, so the next patch of a batch sees
 * this one; the caller's transaction makes the batch all or nothing.
 */
final readonly class PlanDocumentPatcher
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private VertexRepository $vertices,
        private ElementRepository $elements,
        private FloorRepository $floors,
        private LayerRepository $layers,
        private GroupRepository $groups,
        private ElementStyleRepository $styles,
    ) {
    }

    /**
     * @throws PlanPatchConflictException when the patch does not fit the version
     */
    public function apply(PlanVersion $version, PlanDocumentPatchDto $patch): void
    {
        $removedVertices = self::idSet($patch->removedVertexIds);
        $removedGroups = self::idSet($patch->removedGroupIds);
        $removedStyles = self::idSet($patch->removedStyleIds);
        $removedLayers = self::idSet($patch->removedLayerIds);
        $removedElements = self::idSet($patch->removedElementIds);
        $patchElements = array_map(static fn (PlacedElementDto $placed): ElementDtoInterface => $placed->element, $patch->elements);

        // What the patch names or its elements use, one query per kind
        $vertexIds = [...array_map(static fn ($v): string => $v->id, $patch->vertices), ...$patch->removedVertexIds];
        $groupIds = [...array_map(static fn ($g): string => $g->id, $patch->groups), ...$patch->removedGroupIds];
        $styleIds = [...array_map(static fn ($s): string => $s->id, $patch->styles), ...$patch->removedStyleIds];
        foreach ($patchElements as $element) {
            array_push($vertexIds, ...self::vertexRefs($element));
            if (null !== $element->groupId) {
                $groupIds[] = $element->groupId;
            }
            if (null !== $element->styleId) {
                $styleIds[] = $element->styleId;
            }
        }
        $vertices = $this->find($this->vertices, $version, $vertexIds);
        $groups = $this->find($this->groups, $version, $groupIds);
        $styles = $this->find($this->styles, $version, $styleIds);
        $elements = $this->findElements($version, [...array_map(static fn ($e): string => $e->id, $patchElements), ...$patch->removedElementIds]);
        $floors = self::byId($this->floors->findByPlanVersion($version));
        $layerList = $this->layers->findByPlanVersion($version);
        $layers = self::byId($layerList);

        foreach ($patch->vertices as $dto) {
            $key = self::key($dto->id);
            if (isset($vertices[$key])) {
                $vertices[$key]->moveTo($dto->x, $dto->y);
            } else {
                $vertices[$key] = $this->persist(new Entity\Vertex(Uuid::fromString($dto->id), $version, $dto->x, $dto->y));
            }
        }
        foreach ($patch->groups as $dto) {
            $key = self::key($dto->id);
            if (isset($groups[$key])) {
                $groups[$key]->rename($dto->name);
            } else {
                $groups[$key] = $this->persist(new Entity\Group(Uuid::fromString($dto->id), $version, $dto->name));
            }
        }
        foreach ($patch->styles as $dto) {
            $key = self::key($dto->id);
            if (isset($styles[$key])) {
                $styles[$key]->change($dto->name, $dto->color, $dto->linetype, $dto->lineweight, $dto->transparency, $dto->fillColor);
            } else {
                $styles[$key] = $this->persist(new Entity\ElementStyle(Uuid::fromString($dto->id), $version, $dto->name, $dto->color, $dto->linetype, $dto->lineweight, $dto->transparency, $dto->fillColor));
            }
        }

        // Layers: few, so their order is kept in PHP and written where it changed
        $order = array_map(static fn (Entity\Layer $l): string => self::key($l->getId()->toRfc4122()), $layerList);
        foreach ($patch->layers as $placed) {
            $dto = $placed->layer;
            $key = self::key($dto->id);
            $floor = $floors[self::key($dto->floorId)] ?? throw new PlanPatchConflictException(\sprintf('Layer "%s" refers to unknown floor "%s".', $dto->id, $dto->floorId));
            if (isset($layers[$key])) {
                if ($layers[$key]->getFloor() !== $floor) {
                    throw new PlanPatchConflictException(\sprintf('Layer "%s" cannot move to another floor.', $dto->id));
                }
                $layers[$key]->change($dto->name, $dto->visible, $dto->locked, $dto->color, $dto->linetype, $dto->transparency, $dto->lineweight, $dto->description);
                continue;
            }
            $layers[$key] = $this->persist(new Entity\Layer(Uuid::fromString($dto->id), $version, $floor, 0, $dto->name, $dto->visible, $dto->locked, $dto->color, $dto->linetype, $dto->transparency, $dto->lineweight, $dto->description));
            $index = \count($order);
            if (null === $placed->after) {
                $index = 0;
            } else {
                $found = array_search(self::key($placed->after), $order, true);
                if (false !== $found) {
                    $index = $found + 1;
                }
            }
            array_splice($order, $index, 0, [$key]);
        }
        $order = array_values(array_filter($order, static fn (string $key): bool => !isset($removedLayers[$key])));
        foreach ($order as $position => $key) {
            if ($layers[$key]->getPosition() !== $position) {
                $layers[$key]->reorder($position);
            }
        }

        // What an element of the patch uses must be there afterwards
        $vertex = static fn (string $id, string $elementId): Entity\Vertex => !isset($removedVertices[self::key($id)]) && isset($vertices[self::key($id)]) ? $vertices[self::key($id)] : throw self::unknown('vertex', $id, $elementId);
        $positions = null;
        $added = [];
        foreach ($patch->elements as $placed) {
            $dto = $placed->element;
            $key = self::key($dto->id);
            if (isset($removedElements[$key])) {
                throw new PlanPatchConflictException(\sprintf('Element "%s" is both changed and removed.', $dto->id));
            }
            $layer = !isset($removedLayers[self::key($dto->layerId)]) && isset($layers[self::key($dto->layerId)]) ? $layers[self::key($dto->layerId)] : throw self::unknown('layer', $dto->layerId, $dto->id);
            $group = null === $dto->groupId ? null : (!isset($removedGroups[self::key($dto->groupId)]) && isset($groups[self::key($dto->groupId)]) ? $groups[self::key($dto->groupId)] : throw self::unknown('group', $dto->groupId, $dto->id));
            $style = null === $dto->styleId ? null : (!isset($removedStyles[self::key($dto->styleId)]) && isset($styles[self::key($dto->styleId)]) ? $styles[self::key($dto->styleId)] : throw self::unknown('style', $dto->styleId, $dto->id));
            $v = static fn (string $id): Entity\Vertex => $vertex($id, $dto->id);
            $vector = static fn (Vector2Dto $vec): Entity\Vector2 => new Entity\Vector2($vec->x, $vec->y);

            $entity = $elements[$key] ?? null;
            if (null !== $entity) {
                if ($entity::TYPE !== $dto::TYPE) {
                    throw new PlanPatchConflictException(\sprintf('Element "%s" cannot change its type from %s to %s.', $dto->id, $entity::TYPE, $dto::TYPE));
                }
                match (true) {
                    $dto instanceof LineElementDto && $entity instanceof Entity\LineElement => $entity->reshape($v($dto->startVertexId), $v($dto->endVertexId)),
                    $dto instanceof PolylineElementDto && $entity instanceof Entity\PolylineElement => $entity->reshape(array_map($v, $dto->vertexIds), $dto->closed, array_map(floatval(...), $dto->bulges)),
                    $dto instanceof ArcElementDto && $entity instanceof Entity\ArcElement => $entity->reshape($v($dto->centerVertexId), $v($dto->startVertexId), $v($dto->endVertexId), $dto->clockwise),
                    $dto instanceof CircleElementDto && $entity instanceof Entity\CircleElement => $entity->reshape($v($dto->centerVertexId), $dto->radius),
                    $dto instanceof EllipseElementDto && $entity instanceof Entity\EllipseElement => $entity->reshape($v($dto->centerVertexId), $dto->radiusX, $dto->radiusY, $dto->rotation),
                    $dto instanceof BezierElementDto && $entity instanceof Entity\BezierElement => $entity->reshape($v($dto->startVertexId), $v($dto->endVertexId), $vector($dto->startControl), $vector($dto->endControl)),
                    default => throw new \LogicException(\sprintf('No entity for element type %s.', $dto::class)),
                };
                $entity->place($layer, $group, $style, $dto->name)->setAppearance($dto->color, $dto->linetype, $dto->lineweight, $dto->transparency);
                continue;
            }

            $positions ??= $this->elementPositions($version, $removedElements);
            $position = $this->placeNew($version, $positions, $added, $placed->after);
            $id = Uuid::fromString($dto->id);
            $entity = match (true) {
                $dto instanceof LineElementDto => new Entity\LineElement($id, $version, $position, $v($dto->startVertexId), $v($dto->endVertexId), $layer, $group, $style, $dto->name),
                $dto instanceof PolylineElementDto => new Entity\PolylineElement($id, $version, $position, array_map($v, $dto->vertexIds), $dto->closed, $layer, $group, $style, $dto->name, array_map(floatval(...), $dto->bulges)),
                $dto instanceof ArcElementDto => new Entity\ArcElement($id, $version, $position, $v($dto->centerVertexId), $v($dto->startVertexId), $v($dto->endVertexId), $dto->clockwise, $layer, $group, $style, $dto->name),
                $dto instanceof CircleElementDto => new Entity\CircleElement($id, $version, $position, $v($dto->centerVertexId), $dto->radius, $layer, $group, $style, $dto->name),
                $dto instanceof EllipseElementDto => new Entity\EllipseElement($id, $version, $position, $v($dto->centerVertexId), $dto->radiusX, $dto->radiusY, $dto->rotation, $layer, $group, $style, $dto->name),
                $dto instanceof BezierElementDto => new Entity\BezierElement($id, $version, $position, $v($dto->startVertexId), $v($dto->endVertexId), $vector($dto->startControl), $vector($dto->endControl), $layer, $group, $style, $dto->name),
                default => throw new \LogicException(\sprintf('No entity for element type %s.', $dto::class)),
            };
            $positions[$key] = $position;
            $elements[$key] = $added[$key] = $this->persist($entity->setAppearance($dto->color, $dto->linetype, $dto->lineweight, $dto->transparency));
        }

        // Elements not in the patch must not use what it removes
        $handled = array_map(Uuid::fromString(...), [...array_map(static fn ($e): string => $e->id, $patchElements), ...$patch->removedElementIds]);
        $this->checkUnused('layer', $this->elements->findUsingLayers($version, self::uuids($removedLayers), $handled));
        $this->checkUnused('group', $this->elements->findUsingGroups($version, self::uuids($removedGroups), $handled));
        $this->checkUnused('style', $this->elements->findUsingStyles($version, self::uuids($removedStyles), $handled));
        $this->checkUnused('vertex', $this->elements->findUsingVertices($version, self::uuids($removedVertices), $handled));

        foreach ([[$removedElements, $elements], [$removedLayers, $layers], [$removedGroups, $groups], [$removedStyles, $styles], [$removedVertices, $vertices]] as [$removed, $entities]) {
            foreach (array_keys($removed) as $key) {
                // Already gone is fine: the editor ignores what it cannot remove too
                if (isset($entities[$key])) {
                    $this->entityManager->remove($entities[$key]);
                }
            }
        }

        $version->bumpRevision();
        $this->entityManager->flush();
    }

    /**
     * The position of a new element behind `after` (null: before all, unknown: behind all). Makes
     * room by moving the elements behind it on where that position is taken.
     *
     * @param array<string, int>     $positions element id => position, kept up to date
     * @param array<string, Element> $added     the elements this patch added so far
     */
    private function placeNew(PlanVersion $version, array &$positions, array $added, ?string $after): int
    {
        if ([] === $positions) {
            return 0;
        }
        if (null === $after) {
            return min($positions) - 1;
        }
        $previous = $positions[self::key($after)] ?? null;
        if (null === $previous) {
            return max($positions) + 1;
        }
        $position = $previous + 1;
        if (\in_array($position, $positions, true)) {
            $this->elements->shiftPositions($version, $position, 1);
            foreach ($positions as $key => $p) {
                if ($p >= $position) {
                    $positions[$key] = $p + 1;
                    // New ones are not in the database yet, so the update does not reach them
                    ($added[$key] ?? null)?->reorder($p + 1);
                }
            }
        }

        return $position;
    }

    /**
     * @param array<string, true> $removed
     *
     * @return array<string, int>
     */
    private function elementPositions(PlanVersion $version, array $removed): array
    {
        $positions = [];
        foreach ($this->elements->findPositions($version) as $id => $position) {
            $key = self::key($id);
            if (!isset($removed[$key])) {
                $positions[$key] = $position;
            }
        }

        return $positions;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, Element>
     */
    private function findElements(PlanVersion $version, array $ids): array
    {
        return self::byId($this->elements->findByIds($version, array_map(Uuid::fromString(...), array_values(array_unique($ids)))));
    }

    /**
     * @template T of object
     *
     * @param VertexRepository|GroupRepository|ElementStyleRepository $repository
     * @param list<string>                                            $ids
     *
     * @return array<string, T>
     */
    private function find(object $repository, PlanVersion $version, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return self::byId($repository->findBy(['planVersion' => $version, 'id' => array_map(Uuid::fromString(...), array_values(array_unique($ids)))]));
    }

    /**
     * @param list<Element> $users
     */
    private function checkUnused(string $kind, array $users): void
    {
        if ([] !== $users) {
            throw new PlanPatchConflictException(\sprintf('Element "%s" still uses a %s the patch removes.', $users[0]->getId()->toRfc4122(), $kind));
        }
    }

    /**
     * @return list<string>
     */
    private static function vertexRefs(ElementDtoInterface $element): array
    {
        return match (true) {
            $element instanceof LineElementDto, $element instanceof BezierElementDto => [$element->startVertexId, $element->endVertexId],
            $element instanceof PolylineElementDto => $element->vertexIds,
            $element instanceof ArcElementDto => [$element->centerVertexId, $element->startVertexId, $element->endVertexId],
            $element instanceof CircleElementDto, $element instanceof EllipseElementDto => [$element->centerVertexId],
            default => [],
        };
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function persist(object $entity): object
    {
        $this->entityManager->persist($entity);

        return $entity;
    }

    /** The same id however the client wrote it. */
    private static function key(string $id): string
    {
        return Uuid::fromString($id)->toRfc4122();
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, true>
     */
    private static function idSet(array $ids): array
    {
        return array_fill_keys(array_map(self::key(...), $ids), true);
    }

    /**
     * @param array<string, true> $set
     *
     * @return list<Uuid>
     */
    private static function uuids(array $set): array
    {
        return array_map(Uuid::fromString(...), array_keys($set));
    }

    /**
     * @template T of object
     *
     * @param iterable<T> $entities
     *
     * @return array<string, T>
     */
    private static function byId(iterable $entities): array
    {
        $result = [];
        foreach ($entities as $entity) {
            $result[$entity->getId()->toRfc4122()] = $entity;
        }

        return $result;
    }

    private static function unknown(string $kind, string $id, string $elementId): PlanPatchConflictException
    {
        return new PlanPatchConflictException(\sprintf('Element "%s" refers to unknown %s "%s".', $elementId, $kind, $id));
    }
}
