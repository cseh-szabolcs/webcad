<?php

namespace App\Plan\Repository;

use App\Plan\Entity\ArcElement;
use App\Plan\Entity\BezierElement;
use App\Plan\Entity\CircleElement;
use App\Plan\Entity\Element;
use App\Plan\Entity\EllipseElement;
use App\Plan\Entity\LineElement;
use App\Plan\Entity\PlanVersion;
use App\Plan\Entity\PolylineElement;
use App\Plan\Entity\PolylineVertex;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Element>
 */
class ElementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Element::class);
    }

    /**
     * The elements of a version in document order, polylines with their vertices loaded, so
     * reading them costs no query per polyline.
     *
     * @return list<Element>
     */
    public function findByPlanVersion(PlanVersion $version): array
    {
        // Fetch-joins the vertex lists first; the second query then finds the polylines with them
        // in the identity map
        $this->getEntityManager()->createQueryBuilder()
            ->select('p', 'pv')
            ->from(PolylineElement::class, 'p')
            ->leftJoin('p.vertices', 'pv')
            ->where('p.planVersion = :version')
            // An entity as parameter would not be bound as the binary UUID
            ->setParameter('version', $version->getId(), UuidType::NAME)
            ->getQuery()
            ->getResult();

        return $this->findBy(['planVersion' => $version], ['position' => 'ASC']);
    }

    /**
     * The named elements of a version, polylines with their vertices loaded (as findByPlanVersion).
     *
     * @param list<Uuid> $ids
     *
     * @return list<Element>
     */
    public function findByIds(PlanVersion $version, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $this->getEntityManager()->createQueryBuilder()
            ->select('p', 'pv')
            ->from(PolylineElement::class, 'p')
            ->leftJoin('p.vertices', 'pv')
            ->where('p.planVersion = :version')
            ->andWhere('p.id IN (:ids)')
            ->setParameter('version', $version->getId(), UuidType::NAME)
            ->setParameter('ids', self::binary($ids), ArrayParameterType::BINARY)
            ->getQuery()
            ->getResult();

        return $this->createQueryBuilder('e')
            ->where('e.planVersion = :version')
            ->andWhere('e.id IN (:ids)')
            ->setParameter('version', $version->getId(), UuidType::NAME)
            ->setParameter('ids', self::binary($ids), ArrayParameterType::BINARY)
            ->getQuery()
            ->getResult();
    }

    /**
     * The position of every element of a version, without loading the elements.
     *
     * @return array<string, int> RFC 4122 id => position
     */
    public function findPositions(PlanVersion $version): array
    {
        $rows = $this->createQueryBuilder('e')
            ->select('e.id', 'e.position')
            ->where('e.planVersion = :version')
            ->setParameter('version', $version->getId(), UuidType::NAME)
            ->getQuery()
            ->getScalarResult();

        $positions = [];
        foreach ($rows as ['id' => $id, 'position' => $position]) {
            $positions[($id instanceof Uuid ? $id : Uuid::fromBinary($id))->toRfc4122()] = (int) $position;
        }

        return $positions;
    }

    /**
     * Moves the elements of a version from a position on by some places, to make room in the
     * drawing order. Bypasses the entities: loaded ones keep their old position in memory.
     */
    public function shiftPositions(PlanVersion $version, int $from, int $by): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(Element::class, 'e')
            ->set('e.position', 'e.position + :by')
            ->where('e.planVersion = :version')
            ->andWhere('e.position >= :from')
            ->setParameter('by', $by)
            ->setParameter('from', $from)
            ->setParameter('version', $version->getId(), UuidType::NAME)
            ->getQuery()
            ->execute();
    }

    /**
     * Elements of a version on one of the layers, apart from those named in $except.
     *
     * @param list<Uuid> $layerIds
     * @param list<Uuid> $except
     *
     * @return list<Element>
     */
    public function findUsingLayers(PlanVersion $version, array $layerIds, array $except): array
    {
        return $this->findUsing($version, 'layer', $layerIds, $except);
    }

    /**
     * @param list<Uuid> $groupIds
     * @param list<Uuid> $except
     *
     * @return list<Element>
     */
    public function findUsingGroups(PlanVersion $version, array $groupIds, array $except): array
    {
        return $this->findUsing($version, 'group', $groupIds, $except);
    }

    /**
     * @param list<Uuid> $styleIds
     * @param list<Uuid> $except
     *
     * @return list<Element>
     */
    public function findUsingStyles(PlanVersion $version, array $styleIds, array $except): array
    {
        return $this->findUsing($version, 'style', $styleIds, $except);
    }

    /**
     * Elements of a version that use one of the vertices, apart from those named in $except: a
     * query per element type, as each keeps its vertices in columns of its own.
     *
     * @param list<Uuid> $vertexIds
     * @param list<Uuid> $except
     *
     * @return list<Element>
     */
    public function findUsingVertices(PlanVersion $version, array $vertexIds, array $except): array
    {
        if ([] === $vertexIds) {
            return [];
        }
        $columns = [
            LineElement::class => ['startVertex', 'endVertex'],
            ArcElement::class => ['centerVertex', 'startVertex', 'endVertex'],
            CircleElement::class => ['centerVertex'],
            EllipseElement::class => ['centerVertex'],
            BezierElement::class => ['startVertex', 'endVertex'],
        ];
        foreach ($columns as $class => $fields) {
            $qb = $this->getEntityManager()->createQueryBuilder()->select('e')->from($class, 'e');
            $qb->where($qb->expr()->orX(...array_map(static fn (string $field): string => "e.$field IN (:ids)", $fields)));
            $found = $this->limitTo($qb, $version, $vertexIds, $except)->getQuery()->getResult();
            if ([] !== $found) {
                return $found;
            }
        }

        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('p')
            ->from(PolylineElement::class, 'p')
            ->where(\sprintf('EXISTS (SELECT 1 FROM %s pv WHERE pv.polyline = p AND pv.vertex IN (:ids))', PolylineVertex::class));

        return $this->limitTo($qb, $version, $vertexIds, $except, 'p')->getQuery()->getResult();
    }

    /**
     * @param list<Uuid> $ids
     * @param list<Uuid> $except
     *
     * @return list<Element>
     */
    private function findUsing(PlanVersion $version, string $field, array $ids, array $except): array
    {
        if ([] === $ids) {
            return [];
        }
        $qb = $this->createQueryBuilder('e')->where("e.$field IN (:ids)");

        return $this->limitTo($qb, $version, $ids, $except)->getQuery()->getResult();
    }

    /**
     * The version, the ids, the elements left out, and one is enough to refuse.
     *
     * @param list<Uuid> $ids
     * @param list<Uuid> $except
     */
    private function limitTo(QueryBuilder $qb, PlanVersion $version, array $ids, array $except, string $alias = 'e'): QueryBuilder
    {
        $qb->andWhere("$alias.planVersion = :version")
            ->setParameter('version', $version->getId(), UuidType::NAME)
            ->setParameter('ids', self::binary($ids), ArrayParameterType::BINARY)
            ->setMaxResults(1);
        if ([] !== $except) {
            $qb->andWhere("$alias.id NOT IN (:except)")->setParameter('except', self::binary($except), ArrayParameterType::BINARY);
        }

        return $qb;
    }

    /**
     * A list of UUIDs as DQL parameter: UuidType::NAME does not apply to arrays.
     *
     * @param list<Uuid> $ids
     *
     * @return list<string>
     */
    private static function binary(array $ids): array
    {
        return array_map(static fn (Uuid $id): string => $id->toBinary(), $ids);
    }
}
