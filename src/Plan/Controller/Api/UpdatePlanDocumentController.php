<?php

namespace App\Plan\Controller\Api;

use App\Core\Http\ApiResponse;
use App\Plan\Command\UpdatePlanDocumentCommand;
use App\Plan\Dto\PlanDocumentChangesDto;
use App\Plan\Exception\PlanNotFoundException;
use App\Plan\Exception\PlanPatchConflictException;
use Nelmio\ApiDocBundle\Attribute\Areas;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * The editor saves its own changes to the draft as patches, the same it sends to the
 * collaborators. All of a request are saved or none.
 */
final class UpdatePlanDocumentController extends AbstractController
{
    public function __construct(
        #[Autowire(service: 'command.bus')]
        private readonly MessageBusInterface $commandBus,
    ) {
    }

    #[Route('/api/plans/{id}/document', name: 'api_plan_document_update', requirements: ['id' => Requirement::UUID], methods: ['PATCH'])]
    #[Areas(['default'])]
    #[OA\Tag(name: 'Plan')]
    #[OA\Patch(
        summary: 'Saves changes to the drawing of a plan.',
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: PlanDocumentChangesDto::class))),
        responses: [
            new OA\Response(response: 204, description: 'All changes are saved.'),
            new OA\Response(response: 404, description: 'Unknown plan.'),
            new OA\Response(response: 409, description: 'A change does not fit the stored drawing (it refers to something that is not there, or removes something still in use); nothing is saved.'),
            new OA\Response(response: 422, description: 'The changes are malformed; nothing is saved.'),
        ],
    )]
    public function __invoke(Uuid $id, #[MapRequestPayload] PlanDocumentChangesDto $changes): ApiResponse
    {
        try {
            $this->commandBus->dispatch(new UpdatePlanDocumentCommand($id, $changes));
        } catch (HandlerFailedException $e) {
            $cause = $e->getPrevious();
            throw match (true) {
                $cause instanceof PlanNotFoundException => $this->createNotFoundException($cause->getMessage(), $cause),
                $cause instanceof PlanPatchConflictException => new ConflictHttpException($cause->getMessage(), $cause),
                default => $e,
            };
        }

        return new ApiResponse(data: null, status: 204);
    }
}
