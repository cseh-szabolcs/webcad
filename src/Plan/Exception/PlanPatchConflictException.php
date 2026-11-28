<?php

namespace App\Plan\Exception;

/**
 * A patch does not fit the stored plan: it refers to what is not there, or would leave something
 * referring to what it removes. The editor's copy and the stored one have drifted apart.
 */
final class PlanPatchConflictException extends \RuntimeException
{
}
