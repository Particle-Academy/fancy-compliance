<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use RuntimeException;

/**
 * A registrant asked for an identifier the host's key resolver did not give.
 * Thrown rather than returned as null, because `where('owner_id', null)` is
 * `owner_id IS NULL`: other people's rows. The message names the key only.
 */
final class MissingSubjectKey extends RuntimeException {}
