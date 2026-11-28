<?php

namespace App\Tests\Plan;

use App\Core\Tenancy\TenantSwitcher;
use App\Plan\Entity\ArcElement;
use App\Plan\Entity\BezierElement;
use App\Plan\Entity\CircleElement;
use App\Plan\Entity\Element;
use App\Plan\Entity\ElementStyle;
use App\Plan\Entity\EllipseElement;
use App\Plan\Entity\Floor;
use App\Plan\Entity\Group;
use App\Plan\Entity\Layer;
use App\Plan\Entity\LineElement;
use App\Plan\Entity\Plan;
use App\Plan\Entity\PlanVersion;
use App\Plan\Entity\PolylineElement;
use App\Plan\Entity\Vector2;
use App\Plan\Entity\Vertex;
use App\Plan\Enum\Linetype;
use App\Plan\Enum\PlanUnit;
use App\Project\Entity\Project;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class PlanEntityTest extends KernelTestCase
{
    protected function setUp(): void
    {
        // Without a request or console command, nothing selects the tenant (see .env.test)
        static::getContainer()->get(TenantSwitcher::class)->switchTo($_ENV['DEFAULT_TENANT']);
    }

    public function testPlanWithEveryElementTypeIsStoredAndLoaded(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);

        $project = new Project(Uuid::v7(), 'Einfamilienhaus');
        $plan = new Plan(Uuid::v7(), $project, 'Erdgeschoss', PlanUnit::Centimetre);
        $draft = $plan->getDraft();
        $floor = new Floor(Uuid::v7(), $draft, 0, 'Erdgeschoss');
        $walls = new Layer(Uuid::v7(), $draft, $floor, 0, 'Walls');
        $hidden = new Layer(Uuid::v7(), $draft, $floor, 1, 'Hidden', visible: false, locked: true, color: '#dc2626', linetype: Linetype::DashDot, transparency: 40, lineweight: 50, description: 'Hilfslinien');
        $door = new Group(Uuid::v7(), $draft, 'Door D1');
        $dashed = new ElementStyle(Uuid::v7(), $draft, 'Dashed', '#374151', Linetype::Dashed, 50, fillColor: '#f3f4f6');
        $a = new Vertex(Uuid::v7(), $draft, 0.0, 0.0);
        $b = new Vertex(Uuid::v7(), $draft, 6000.0, 0.0);
        $c = new Vertex(Uuid::v7(), $draft, 6000.0, 4000.5);

        $elements = [
            $polyline = new PolylineElement(Uuid::v7(), $draft, 0, [$a, $b, $c, $a], false, $walls, name: 'Wall', bulges: [0.0, 0.5, -1.0, 0.0]),
            $line = new LineElement(Uuid::v7(), $draft, 1, $a, $c, $walls, style: $dashed),
            $arc = new ArcElement(Uuid::v7(), $draft, 2, $a, $b, $c, true, $hidden, $door),
            $circle = new CircleElement(Uuid::v7(), $draft, 3, $b, 600.0, $walls),
            $ellipse = new EllipseElement(Uuid::v7(), $draft, 4, $b, 1000.0, 700.0, 0.5, $walls),
            $bezier = new BezierElement(Uuid::v7(), $draft, 5, $a, $b, new Vector2(500.0, -200.0), new Vector2(-500.0, -200.0), $walls),
        ];

        foreach ([$project, $plan, $floor, $walls, $hidden, $door, $dashed, $a, $b, $c, ...$elements] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $em->clear();

        $loaded = $em->find(Plan::class, $plan->getId());
        self::assertSame('Erdgeschoss', $loaded->getName());
        self::assertSame(0, $loaded->getVersion());
        self::assertNull($loaded->getHead());
        self::assertSame(PlanUnit::Centimetre, $loaded->getDraft()->getUnit());
        self::assertSame(1, $loaded->getDraft()->getRevision());
        self::assertNull($loaded->getDraft()->getNumber());
        self::assertNull($loaded->getDraft()->getName());
        self::assertSame($loaded, $loaded->getDraft()->getPlan());

        $stored = $em->getRepository(Element::class)->findBy(['planVersion' => $loaded->getDraft()], ['position' => 'ASC']);
        self::assertSame(
            [PolylineElement::class, LineElement::class, ArcElement::class, CircleElement::class, EllipseElement::class, BezierElement::class],
            array_map(static fn (Element $e): string => $e::class, $stored),
        );
        [$polyline, $line, $arc, $circle, $ellipse, $bezier] = $stored;

        // The polyline keeps its order and the vertex it repeats; the line shares two of its vertices
        self::assertEquals([$a->getId(), $b->getId(), $c->getId(), $a->getId()], array_map(static fn (Vertex $v): Uuid => $v->getId(), $polyline->getVertices()));
        self::assertSame($polyline->getVertices()[0], $line->getStartVertex());
        self::assertSame('Wall', $polyline->getName());
        self::assertSame('Walls', $polyline->getLayer()->getName());
        self::assertSame('Erdgeschoss', $polyline->getLayer()->getFloor()->getName());
        // A layer starts with the defaults of a new one
        self::assertSame(['#000000', Linetype::Continuous, 0, 25, ''], [$polyline->getLayer()->getColor(), $polyline->getLayer()->getLinetype(), $polyline->getLayer()->getTransparency(), $polyline->getLayer()->getLineweight(), $polyline->getLayer()->getDescription()]);
        self::assertFalse($polyline->isClosed());
        self::assertSame([0.0, 0.5, -1.0, 0.0], $polyline->getBulges());

        self::assertSame($polyline->getLayer(), $line->getLayer());
        self::assertSame(['#374151', Linetype::Dashed, 50, null], [$line->getStyle()->getColor(), $line->getStyle()->getLinetype(), $line->getStyle()->getLineweight(), $line->getStyle()->getTransparency()]);
        self::assertSame('#f3f4f6', $line->getStyle()->getFillColor());
        self::assertSame(4000.5, $line->getEndVertex()->getY());

        self::assertTrue($arc->isClockwise());
        self::assertSame('Door D1', $arc->getGroup()->getName());
        self::assertFalse($arc->getLayer()->isVisible());
        self::assertTrue($arc->getLayer()->isLocked());
        self::assertSame(['#dc2626', Linetype::DashDot, 40, 50, 'Hilfslinien'], [$arc->getLayer()->getColor(), $arc->getLayer()->getLinetype(), $arc->getLayer()->getTransparency(), $arc->getLayer()->getLineweight(), $arc->getLayer()->getDescription()]);

        self::assertSame(600.0, $circle->getRadius());
        self::assertSame([1000.0, 700.0, 0.5], [$ellipse->getRadiusX(), $ellipse->getRadiusY(), $ellipse->getRotation()]);
        self::assertEquals(new Vector2(500.0, -200.0), $bezier->getStartControl());
        self::assertEquals(new Vector2(-500.0, -200.0), $bezier->getEndControl());

        // Stored as columns of the shared table, the control vectors with the prefix of their property
        self::assertEquals(
            ['radius_x' => 1000.0, 'radius_y' => 700.0, 'rotation' => 0.5, 'start_control_x' => null],
            $em->getConnection()->fetchAssociative('SELECT radius_x, radius_y, rotation, start_control_x FROM element WHERE id = ?', [$ellipse->getId()->toBinary()]),
        );
        self::assertEquals(
            ['start_control_x' => 500.0, 'start_control_y' => -200.0, 'end_control_x' => -500.0, 'end_control_y' => -200.0],
            $em->getConnection()->fetchAssociative('SELECT start_control_x, start_control_y, end_control_x, end_control_y FROM element WHERE id = ?', [$bezier->getId()->toBinary()]),
        );
    }

    public function testPolylineNeedsTwoVertices(): void
    {
        $draft = $this->newPlan()->getDraft();

        $this->expectException(\InvalidArgumentException::class);

        new PolylineElement(Uuid::v7(), $draft, 0, [new Vertex(Uuid::v7(), $draft, 0.0, 0.0)], false, $this->newLayer($draft));
    }

    public function testPolylineNeedsABulgePerVertexOrNone(): void
    {
        $draft = $this->newPlan()->getDraft();
        $a = new Vertex(Uuid::v7(), $draft, 0.0, 0.0);
        $b = new Vertex(Uuid::v7(), $draft, 100.0, 0.0);

        $layer = $this->newLayer($draft);

        self::assertSame([0.0, 0.0], new PolylineElement(Uuid::v7(), $draft, 0, [$a, $b], false, $layer)->getBulges());

        $this->expectException(\InvalidArgumentException::class);

        new PolylineElement(Uuid::v7(), $draft, 1, [$a, $b], false, $layer, bulges: [0.5]);
    }

    public function testPublishMakesTheCopyTheNumberedHead(): void
    {
        $plan = $this->newPlan();
        $first = new PlanVersion(Uuid::v7(), $plan, PlanUnit::Millimetre);
        $second = new PlanVersion(Uuid::v7(), $plan, PlanUnit::Millimetre);

        $plan->publish($first, 'Baueingabe');
        $plan->publish($second);

        self::assertSame(2, $plan->getVersion());
        self::assertSame($second, $plan->getHead());
        self::assertSame(2, $second->getNumber());
        self::assertSame(1, $first->getNumber());
        self::assertSame('Baueingabe', $first->getName());
        self::assertNull($second->getName());
        self::assertNull($plan->getDraft()->getNumber());
        self::assertNull($plan->getDraft()->getName());
    }

    public function testDraftCannotBePublishedItself(): void
    {
        $plan = $this->newPlan();

        $this->expectException(\InvalidArgumentException::class);

        $plan->publish($plan->getDraft());
    }

    public function testVersionOfAnotherPlanCannotBePublished(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->newPlan()->publish($this->newPlan()->getDraft());
    }

    public function testVersionCannotBePublishedTwice(): void
    {
        $plan = $this->newPlan();
        $copy = new PlanVersion(Uuid::v7(), $plan, PlanUnit::Millimetre);
        $plan->publish($copy);

        try {
            $plan->publish($copy);
            self::fail('Published twice.');
        } catch (\InvalidArgumentException) {
            self::assertSame(1, $plan->getVersion());
        }
    }

    /**
     * The rows of the positions that stay are changed in place, so growing and shrinking survive a flush.
     */
    public function testReshapedPolylineIsStored(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $plan = $this->newPlan();
        $draft = $plan->getDraft();
        $layer = $this->newLayer($draft);
        [$a, $b, $c, $d] = array_map(static fn (float $x): Vertex => new Vertex(Uuid::v7(), $draft, $x, 0.0), [0.0, 1.0, 2.0, 3.0]);
        $polyline = new PolylineElement(Uuid::v7(), $draft, 0, [$a, $b], false, $layer);
        foreach ([$plan->getProject(), $plan, $layer->getFloor(), $layer, $a, $b, $c, $d, $polyline] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $polyline->reshape([$b, $c, $d, $a], true, [0.0, 0.5, 0.0, 0.0]);
        $em->flush();
        $em->clear();
        $loaded = $em->find(PolylineElement::class, $polyline->getId());
        self::assertEquals([$b->getId(), $c->getId(), $d->getId(), $a->getId()], array_map(static fn (Vertex $v): Uuid => $v->getId(), $loaded->getVertices()));
        self::assertSame([0.0, 0.5, 0.0, 0.0], $loaded->getBulges());
        self::assertTrue($loaded->isClosed());

        $loaded->reshape([$em->find(Vertex::class, $d->getId()), $em->find(Vertex::class, $a->getId())], false);
        $em->flush();
        $em->clear();
        $loaded = $em->find(PolylineElement::class, $polyline->getId());
        self::assertEquals([$d->getId(), $a->getId()], array_map(static fn (Vertex $v): Uuid => $v->getId(), $loaded->getVertices()));
        self::assertSame([0.0, 0.0], $loaded->getBulges());
        self::assertFalse($loaded->isClosed());
    }

    public function testChangedContentsAreStored(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $plan = $this->newPlan();
        $draft = $plan->getDraft();
        $layer = $this->newLayer($draft);
        $other = new Layer(Uuid::v7(), $draft, $layer->getFloor(), 1, 'Walls');
        $group = new Group(Uuid::v7(), $draft, 'G');
        $style = new ElementStyle(Uuid::v7(), $draft, 'S');
        $a = new Vertex(Uuid::v7(), $draft, 0.0, 0.0);
        $b = new Vertex(Uuid::v7(), $draft, 1.0, 1.0);
        $line = new LineElement(Uuid::v7(), $draft, 0, $a, $b, $layer);
        $circle = new CircleElement(Uuid::v7(), $draft, 1, $a, 5.0, $layer);
        foreach ([$plan->getProject(), $plan, $layer->getFloor(), $layer, $other, $group, $style, $a, $b, $line, $circle] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $a->moveTo(10.0, -20.0);
        $group->rename('Door');
        $style->change('Hatch', '#111111', Linetype::Dashed, 50, 30, '#eeeeee');
        $other->change('Doors', false, true, '#dc2626', Linetype::Hidden, 20, 35, 'Türen');
        $other->reorder(0);
        $layer->reorder(1);
        $line->place($other, $group, $style, 'Edge')->setAppearance('#00ff00', null, 18, null);
        $line->reshape($b, $a);
        $line->reorder(1);
        $circle->reshape($b, 7.5);
        $circle->reorder(0);
        $draft->bumpRevision();
        $em->flush();
        $em->clear();

        self::assertSame([10.0, -20.0], [$em->find(Vertex::class, $a->getId())->getX(), $em->find(Vertex::class, $a->getId())->getY()]);
        self::assertSame('Door', $em->find(Group::class, $group->getId())->getName());
        $s = $em->find(ElementStyle::class, $style->getId());
        self::assertSame(['Hatch', '#111111', Linetype::Dashed, 50, 30, '#eeeeee'], [$s->getName(), $s->getColor(), $s->getLinetype(), $s->getLineweight(), $s->getTransparency(), $s->getFillColor()]);
        $l = $em->find(Layer::class, $other->getId());
        self::assertSame(['Doors', false, true, '#dc2626', Linetype::Hidden, 20, 35, 'Türen', 0], [$l->getName(), $l->isVisible(), $l->isLocked(), $l->getColor(), $l->getLinetype(), $l->getTransparency(), $l->getLineweight(), $l->getDescription(), $l->getPosition()]);
        $storedLine = $em->find(LineElement::class, $line->getId());
        self::assertEquals([$other->getId(), $group->getId(), $style->getId(), 'Edge', '#00ff00', 18, 1], [$storedLine->getLayer()->getId(), $storedLine->getGroup()->getId(), $storedLine->getStyle()->getId(), $storedLine->getName(), $storedLine->getColor(), $storedLine->getLineweight(), $storedLine->getPosition()]);
        self::assertEquals([$b->getId(), $a->getId()], [$storedLine->getStartVertex()->getId(), $storedLine->getEndVertex()->getId()]);
        $storedCircle = $em->find(CircleElement::class, $circle->getId());
        self::assertEquals([$b->getId(), 7.5, 0], [$storedCircle->getCenterVertex()->getId(), $storedCircle->getRadius(), $storedCircle->getPosition()]);
        self::assertSame(2, $em->find(PlanVersion::class, $draft->getId())->getRevision());
    }

    /**
     * Plan and version refer to each other; deleting the project must still remove everything.
     */
    public function testDeletingTheProjectRemovesPlanVersionsAndContents(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $plan = $this->newPlan();
        $draft = $plan->getDraft();
        $head = new PlanVersion(Uuid::v7(), $plan, PlanUnit::Millimetre);
        $vertex = new Vertex(Uuid::v7(), $draft, 0.0, 0.0);
        $layer = $this->newLayer($head);
        $line = new LineElement(Uuid::v7(), $head, 0, $headVertex = new Vertex(Uuid::v7(), $head, 0.0, 0.0), $headVertex, $layer);
        $plan->publish($head);
        foreach ([$plan->getProject(), $plan, $head, $vertex, $headVertex, $layer->getFloor(), $layer, $line] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $em->clear();

        $connection = $em->getConnection();
        $connection->executeStatement('DELETE FROM project WHERE id = ?', [$plan->getProject()->getId()->toBinary()]);

        $versions = [$draft->getId()->toBinary(), $head->getId()->toBinary()];
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM plan WHERE id = ?', [$plan->getId()->toBinary()]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM plan_version WHERE id IN (?, ?)', $versions));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM plan_vertex WHERE plan_version_id IN (?, ?)', $versions));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM element WHERE plan_version_id IN (?, ?)', $versions));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM plan_layer WHERE plan_version_id IN (?, ?)', $versions));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM plan_floor WHERE plan_version_id IN (?, ?)', $versions));
    }

    /**
     * Layer "0" on a floor of its own.
     */
    private function newLayer(PlanVersion $version): Layer
    {
        return new Layer(Uuid::v7(), $version, new Floor(Uuid::v7(), $version, 0, 'Floor'), 0, '0');
    }

    private function newPlan(): Plan
    {
        return new Plan(Uuid::v7(), new Project(Uuid::v7(), 'P'), 'Plan', PlanUnit::Millimetre);
    }
}
