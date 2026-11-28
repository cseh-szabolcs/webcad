<?php

namespace App\Tests\Plan;

use App\Core\Tenancy\TenantSwitcher;
use App\Fixtures\Console\FixtureCreateCommand;
use App\Plan\Dto\PlanDocumentDto;
use App\Plan\Dto\PlanDocumentPatchDto;
use App\Plan\Entity\Plan;
use App\Plan\Entity\PlanVersion;
use App\Plan\Exception\PlanPatchConflictException;
use App\Plan\PlanDocumentPatcher;
use App\Plan\PlanDocumentReader;
use App\Plan\PlanFactory;
use App\Project\Entity\Project;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;

final class PlanDocumentPatcherTest extends KernelTestCase
{
    private Uuid $planId;

    protected function setUp(): void
    {
        // Without a request or console command, nothing selects the tenant (see .env.test)
        static::getContainer()->get(TenantSwitcher::class)->switchTo($_ENV['DEFAULT_TENANT']);
        $this->planId = $this->storeSamplePlan();
    }

    public function testAddsChangesAndRemovesElements(): void
    {
        $doc = $this->document();
        [$first, $second, $third] = $doc['elements'];
        $moved = $doc['vertices'][0];
        $a = (string) Uuid::v4();
        $b = (string) Uuid::v4();
        $line = (string) Uuid::v4();

        $this->apply([
            'vertices' => [['id' => $a, 'x' => 1.5, 'y' => 2.5], ['id' => $b, 'x' => 3.0, 'y' => 4.0], ['id' => $moved['id'], 'x' => -7.0, 'y' => 8.0]],
            'elements' => [
                ['element' => ['name' => 'New', 'color' => '#ff0000'] + self::line($line, $a, $b, $first['layerId']), 'after' => $first['id']],
                ['element' => ['layerId' => $doc['layers'][1]['id'], 'name' => 'Renamed'] + $second, 'after' => null],
            ],
            'removedElementIds' => [$third['id']],
        ]);

        $after = $this->document();
        self::assertSame([$first['id'], $line, $second['id']], array_slice(array_column($after['elements'], 'id'), 0, 3));
        self::assertNotContains($third['id'], array_column($after['elements'], 'id'));
        self::assertCount(\count($doc['elements']), $after['elements']);
        self::assertEquals(['name' => 'New', 'color' => '#ff0000', 'startVertexId' => $a, 'endVertexId' => $b], array_intersect_key($after['elements'][1], ['name' => 0, 'color' => 0, 'startVertexId' => 0, 'endVertexId' => 0]));
        self::assertSame(['Renamed', $doc['layers'][1]['id']], [$after['elements'][2]['name'], $after['elements'][2]['layerId']]);
        $vertices = array_column($after['vertices'], null, 'id');
        self::assertEquals(['id' => $moved['id'], 'x' => -7.0, 'y' => 8.0], $vertices[$moved['id']]);
        self::assertEquals(['id' => $a, 'x' => 1.5, 'y' => 2.5], $vertices[$a]);
        self::assertSame(2, $this->draft()->getRevision());
    }

    public function testNewElementsGoWhereTheyFollow(): void
    {
        $doc = $this->document();
        $ids = array_column($doc['elements'], 'id');
        $vertex = $doc['vertices'][0]['id'];
        [$x, $y, $z] = [(string) Uuid::v4(), (string) Uuid::v4(), (string) Uuid::v4()];
        $layer = $doc['layers'][0]['id'];

        $this->apply(['elements' => [
            ['element' => self::line($x, $vertex, $vertex, $layer), 'after' => $ids[3]],
            ['element' => self::line($y, $vertex, $vertex, $layer), 'after' => $x],
            ['element' => self::line($z, $vertex, $vertex, $layer), 'after' => null],
        ]]);
        $this->apply(['elements' => [['element' => self::line($w = (string) Uuid::v4(), $vertex, $vertex, $layer), 'after' => end($ids)]]]);

        self::assertSame([$z, ...array_slice($ids, 0, 4), $x, $y, ...array_slice($ids, 4), $w], array_column($this->document()['elements'], 'id'));
    }

    public function testReshapesAPolyline(): void
    {
        $doc = $this->document();
        $polyline = $doc['elements'][0];
        self::assertSame('polyline', $polyline['type']);
        $vertexIds = array_slice($polyline['vertexIds'], 0, 3);

        $this->apply(['elements' => [['element' => ['vertexIds' => $vertexIds, 'bulges' => [0.5, 0, 0], 'closed' => false] + $polyline, 'after' => null]]]);

        $after = $this->document()['elements'][0];
        self::assertSame([$vertexIds, [0.5, 0.0, 0.0], false], [$after['vertexIds'], $after['bulges'], $after['closed']]);
    }

    public function testChangesLayersGroupsAndStyles(): void
    {
        $doc = $this->document();
        $layer = (string) Uuid::v4();
        $style = (string) Uuid::v4();
        $group = (string) Uuid::v4();
        $changed = ['name' => 'Renamed', 'visible' => false] + $doc['layers'][2];

        $this->apply([
            'layers' => [
                ['layer' => ['id' => $layer, 'name' => 'Doors'] + $doc['layers'][0], 'after' => $doc['layers'][0]['id']],
                ['layer' => $changed, 'after' => null],
            ],
            'styles' => [['id' => $style, 'name' => 'Hatch', 'color' => null, 'linetype' => null, 'lineweight' => null, 'transparency' => null, 'fillColor' => '#dbeafe']],
            'groups' => [['id' => $group, 'name' => 'G'], ['name' => 'Door 1'] + $doc['groups'][0]],
        ]);

        $after = $this->document();
        $layerIds = array_column($doc['layers'], 'id');
        self::assertSame([$layerIds[0], $layer, ...array_slice($layerIds, 1)], array_column($after['layers'], 'id'));
        self::assertEquals($changed, $after['layers'][3]);
        self::assertContains(['id' => $style, 'name' => 'Hatch', 'color' => null, 'linetype' => null, 'lineweight' => null, 'transparency' => null, 'fillColor' => '#dbeafe'], $after['styles']);
        self::assertContains(['id' => $doc['groups'][0]['id'], 'name' => 'Door 1'], $after['groups']);

        $this->apply(['removedLayerIds' => [$layer], 'removedStyleIds' => [$style], 'removedGroupIds' => [$group]]);

        $removed = $this->document();
        self::assertSame($layerIds, array_column($removed['layers'], 'id'));
        self::assertNotContains($style, array_column($removed['styles'], 'id'));
        self::assertNotContains($group, array_column($removed['groups'], 'id'));
    }

    public function testRemovesAnElementWithItsVertices(): void
    {
        $doc = $this->document();
        $vertex = $doc['vertices'][0]['id'];
        $users = array_values(array_filter($doc['elements'], static fn (array $e): bool => \in_array($vertex, $e['vertexIds'] ?? [$e['startVertexId'] ?? null, $e['endVertexId'] ?? null, $e['centerVertexId'] ?? null], true)));

        $this->apply(['removedElementIds' => array_column($users, 'id'), 'removedVertexIds' => [$vertex]]);

        self::assertNotContains($vertex, array_column($this->document()['vertices'], 'id'));
    }

    /**
     * @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>}>
     */
    public static function conflicts(): iterable
    {
        yield 'unknown vertex' => [static fn (array $doc): array => ['elements' => [['element' => self::line((string) Uuid::v4(), (string) Uuid::v4(), $doc['vertices'][0]['id'], $doc['layers'][0]['id']), 'after' => null]]]];
        yield 'unknown layer' => [static fn (array $doc): array => ['elements' => [['element' => ['layerId' => (string) Uuid::v4()] + $doc['elements'][0], 'after' => null]]]];
        yield 'removed vertex still used' => [static fn (array $doc): array => ['removedVertexIds' => [$doc['vertices'][0]['id']]]];
        yield 'removed vertex still used by a polyline' => [static function (array $doc): array {
            $vertex = $doc['elements'][0]['vertexIds'][0];
            $others = array_filter($doc['elements'], static fn (array $e): bool => 'polyline' !== $e['type'] && \in_array($vertex, [$e['startVertexId'] ?? null, $e['endVertexId'] ?? null, $e['centerVertexId'] ?? null], true));

            return ['removedVertexIds' => [$vertex], 'removedElementIds' => array_values(array_column($others, 'id'))];
        }];
        yield 'removed layer still used' => [static fn (array $doc): array => ['removedLayerIds' => [$doc['elements'][0]['layerId']]]];
        yield 'removed style still used' => [static fn (array $doc): array => ['removedStyleIds' => [$doc['elements'][0]['styleId']]]];
        yield 'element on a removed layer' => [static fn (array $doc): array => ['elements' => [['element' => $doc['elements'][0], 'after' => null]], 'removedLayerIds' => [$doc['elements'][0]['layerId']]]];
        yield 'type changed' => [static fn (array $doc): array => ['elements' => [['element' => self::line($doc['elements'][0]['id'], $doc['vertices'][0]['id'], $doc['vertices'][1]['id'], $doc['layers'][0]['id']), 'after' => null]]]];
        yield 'unknown floor' => [static fn (array $doc): array => ['layers' => [['layer' => ['id' => (string) Uuid::v4(), 'floorId' => (string) Uuid::v4()] + $doc['layers'][0], 'after' => null]]]];
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $patch
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('conflicts')]
    public function testRefusesWhatDoesNotFit(callable $patch): void
    {
        $this->expectException(PlanPatchConflictException::class);

        $this->apply($patch($this->document()));
    }

    /**
     * @return array<string, mixed>
     */
    private static function line(string $id, string $start, string $end, string $layerId): array
    {
        return ['type' => 'line', 'id' => $id, 'layerId' => $layerId, 'groupId' => null, 'styleId' => null, 'name' => null, 'color' => null, 'linetype' => null, 'lineweight' => null, 'transparency' => null, 'startVertexId' => $start, 'endVertexId' => $end];
    }

    /**
     * Applies a patch given as the editor sends it; lists left out are empty.
     *
     * @param array<string, mixed> $patch
     */
    private function apply(array $patch): void
    {
        $patch += ['vertices' => [], 'removedVertexIds' => [], 'elements' => [], 'removedElementIds' => [], 'groups' => [], 'removedGroupIds' => [], 'layers' => [], 'removedLayerIds' => [], 'styles' => [], 'removedStyleIds' => []];
        $dto = static::getContainer()->get(SerializerInterface::class)->deserialize(json_encode($patch, \JSON_THROW_ON_ERROR), PlanDocumentPatchDto::class, 'json');
        static::getContainer()->get(PlanDocumentPatcher::class)->apply($this->draft(), $dto);
        static::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    /**
     * The stored draft as the API sends it.
     *
     * @return array<string, mixed>
     */
    private function document(): array
    {
        $container = static::getContainer();
        $container->get(EntityManagerInterface::class)->clear();

        return $container->get(NormalizerInterface::class)->normalize($container->get(PlanDocumentReader::class)->read($this->draft()), 'json');
    }

    private function draft(): PlanVersion
    {
        return static::getContainer()->get(EntityManagerInterface::class)->find(Plan::class, $this->planId)->getDraft();
    }

    private function storeSamplePlan(): Uuid
    {
        $container = static::getContainer();
        $json = file_get_contents($container->getParameter('kernel.project_dir').FixtureCreateCommand::SAMPLE_PLAN);
        $document = $container->get(SerializerInterface::class)->deserialize($json, PlanDocumentDto::class, 'json');
        $em = $container->get(EntityManagerInterface::class);
        $project = new Project(Uuid::v7(), 'Beispielprojekt');
        $em->persist($project);
        $plan = $container->get(PlanFactory::class)->create($project, $document);
        $em->flush();
        $em->clear();

        return $plan->getId();
    }
}
