<?php

namespace App\Plan\Command;

use App\Plan\Dto\PlanDocumentChangesDto;
use Symfony\Component\Uid\Uuid;

/**
 * Saves changes an editor made to the draft of a plan.
 */
final readonly class UpdatePlanDocumentCommand
{
    public function __construct(
        public Uuid $planId,
        public PlanDocumentChangesDto $changes,
    ) {
    }
}
