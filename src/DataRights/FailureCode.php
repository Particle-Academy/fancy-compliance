<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use PDOException;
use Throwable;

/**
 * What may be stored or printed about a failure: the exception's class and,
 * for a database error, its SQLSTATE. Never the message: a query exception's
 * message contains the bound values, which are the person's data. The full
 * exception goes to the host's error reporter.
 */
final class FailureCode
{
    public static function of(Throwable $e): string
    {
        // An anonymous class's name carries the file it was declared in, after a NUL.
        $code = explode(chr(0), $e::class)[0];
        if ($e instanceof PDOException) {
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());
            if (preg_match('/^[0-9A-Z]{5}$/', $state) === 1) {
                $code .= " SQLSTATE[{$state}]";
            }
        }

        return $code;
    }
}
