<?php

namespace App\Tests\Plan\Controller\Api;

use App\Core\Tenancy\TenantSwitcher;
use App\Fixtures\Console\FixtureCreateCommand;
use App\Plan\Dto\PlanDocumentDto;
use App\Plan\PlanFactory;
use App\Project\Entity\Project;
use App\Tests\Security\LogsInTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;

final class UpdatePlanDocumentControllerTest extends WebTestCase
{
    use LogsInTrait;

    private KernelBrowser $client;
    private string $planId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        // The request selects the tenant itself (from the login); creating the plan beforehand needs it too
        $container->get(TenantSwitcher::class)->switchTo($_ENV['DEFAULT_TENANT']);
        $this->logIn($this->client, $this->createUser());

        $json = file_get_contents($container->getParameter('kernel.project_dir').FixtureCreateCommand::SAMPLE_PLAN);
        $document = $container->get(SerializerInterface::class)->deserialize($json, PlanDocumentDto::class, 'json');
        $em = $container->get(EntityManagerInterface::class);
        $project = new Project(Uuid::v7(), 'Beispielprojekt');
        $em->persist($project);
        $plan = $container->get(PlanFactory::class)->create($project, $document);
        $em->flush();
        $em->clear();

        $this->planId = $plan->getId()->toRfc4122();
    }

    public function testSavedChangesAreLoadedAgain(): void
    {
        $doc = $this->load();
        $moved = $doc['vertices'][0]['id'];
        $removed = $doc['elements'][1]['id'];
        $line = (string) Uuid::v4();
        $end = (string) Uuid::v4();

        $this->send([
            self::patch(vertices: [['id' => $moved, 'x' => 12.5, 'y' => -3.0]]),
            self::patch(
                vertices: [['id' => $end, 'x' => 100.0, 'y' => 100.0]],
                elements: [['element' => self::line($line, $moved, $end, $doc['layers'][0]['id']), 'after' => $doc['elements'][0]['id']]],
                removedElementIds: [$removed],
            ),
        ]);

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $this->client->getResponse()->getContent());
        $after = $this->load();
        // Two patches, two revisions
        self::assertResponseHeaderSame('ETag', '"3"');
        self::assertEquals(['id' => $moved, 'x' => 12.5, 'y' => -3.0], array_column($after['vertices'], null, 'id')[$moved]);
        self::assertSame([$doc['elements'][0]['id'], $line, ...array_column(array_slice($doc['elements'], 2), 'id')], array_column($after['elements'], 'id'));
    }

    public function testChangeThatDoesNotFitSavesNothing(): void
    {
        $doc = $this->load();

        $this->send([
            self::patch(vertices: [['id' => $doc['vertices'][0]['id'], 'x' => 1.0, 'y' => 1.0]]),
            self::patch(removedLayerIds: [$doc['elements'][0]['layerId']]),
        ]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame($doc, $this->load());
        self::assertResponseHeaderSame('ETag', '"1"');
    }

    public function testMalformedChangesAreRefused(): void
    {
        $this->send([self::patch(vertices: [['id' => 'not-a-uuid', 'x' => 1.0, 'y' => 1.0]])]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testNoChangesAreRefused(): void
    {
        $this->send([]);

        self::assertResponseStatusCodeSame(422);
    }

    public function testUnknownPlanReturns404(): void
    {
        $this->planId = Uuid::v7()->toRfc4122();
        $this->send([self::patch()]);

        self::assertResponseStatusCodeSame(404);
    }

    public function testGuestCannotSave(): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->restart();
        $this->send([self::patch()]);

        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @param list<array<string, mixed>> $patches
     */
    private function send(array $patches): void
    {
        $this->client->request('PATCH', '/api/plans/'.$this->planId.'/document', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['patches' => $patches], \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function load(): array
    {
        $this->client->request('GET', '/api/plans/'.$this->planId.'/document');
        self::assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * A patch as the editor sends it, every list present.
     *
     * @return array<string, list<mixed>>
     */
    private static function patch(array $vertices = [], array $removedVertexIds = [], array $elements = [], array $removedElementIds = [], array $removedLayerIds = []): array
    {
        return ['vertices' => $vertices, 'removedVertexIds' => $removedVertexIds, 'elements' => $elements, 'removedElementIds' => $removedElementIds, 'groups' => [], 'removedGroupIds' => [], 'layers' => [], 'removedLayerIds' => $removedLayerIds, 'styles' => [], 'removedStyleIds' => []];
    }

    /**
     * @return array<string, mixed>
     */
    private static function line(string $id, string $start, string $end, string $layerId): array
    {
        return ['type' => 'line', 'id' => $id, 'layerId' => $layerId, 'groupId' => null, 'styleId' => null, 'name' => null, 'color' => null, 'linetype' => null, 'lineweight' => null, 'transparency' => null, 'startVertexId' => $start, 'endVertexId' => $end];
    }
}
