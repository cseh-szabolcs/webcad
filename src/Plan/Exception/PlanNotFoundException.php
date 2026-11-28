<?php

namespace App\Plan\Exception;

use Symfony\Component\Uid\Uuid;

final class PlanNotFoundException extends \RuntimeException
{
    public function __construct(Uuid $planId)
    {
        parent::__construct(\sprintf('Plan "%s" not found.', $planId->toRfc4122()));
    }
}
