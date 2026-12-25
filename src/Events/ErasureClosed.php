<?php

declare(strict_types=1);

namespace FancyCompliance\Events;

use FancyCompliance\DataRights\DataSubject;

/**
 * An operator ended an erasure request that did not finish. It is NOT executed:
 * a registrant that is not `done` in `$results` erased nothing. Tell the person
 * if they should know; `$subject` is null when it can no longer be decrypted.
 * `$reason` is the operator's own, and is written for the audit trail.
 */
final readonly class ErasureClosed
{
    /** @param list<array<string, mixed>> $results the protocol's `registrants`: what was done before it was closed */
    public function __construct(public ?DataSubject $subject, public string $requestId, public string $pseudonym, public string $reason, public array $results = []) {}
}
