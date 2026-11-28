<?php

namespace App\Plan\Command;

use App\Plan\Exception\PlanNotFoundException;
use App\Plan\PlanDocumentPatcher;
use App\Plan\Repository\PlanRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Applies the patches to the draft in their order. The draft's row is locked first, so two
 * editors saving the same plan wait for each other instead of interleaving. The patcher flushes
 * after each patch; the doctrine_transaction middleware commits all of them or none.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class UpdatePlanDocumentHandler
{
    public function __construct(
        private PlanRepository $plans,
        private PlanDocumentPatcher $patcher,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(UpdatePlanDocumentCommand $command): void
    {
        $draft = $this->plans->find($command->planId)?->getDraft() ?? throw new PlanNotFoundException($command->planId);
        $this->entityManager->lock($draft, LockMode::PESSIMISTIC_WRITE);

        foreach ($command->changes->patches as $patch) {
            $this->patcher->apply($draft, $patch);
        }
    }
}
