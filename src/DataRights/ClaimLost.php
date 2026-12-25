<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use RuntimeException;

/** @internal another worker took this erasure over; the current registrant's work is rolled back. */
final class ClaimLost extends RuntimeException {}
