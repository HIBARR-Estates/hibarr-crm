<?php

namespace App\Services\Wrapped;

use Illuminate\Database\QueryException;
use RuntimeException;
use Throwable;

/** Says which count of a Wrapped answer failed. Carries no query and no record: those stay in our own log. */
class WrappedCountFailed extends RuntimeException
{
    public function __construct(public readonly string $part, Throwable $cause)
    {
        parent::__construct("Counting {$part} for Wrapped failed.", 0, $cause);
    }

    /** The database's error code, for example 42S22 for a column that is not there. */
    public static function codeOf(Throwable $cause): ?string
    {
        return $cause instanceof QueryException ? (string) $cause->getCode() : null;
    }
}
