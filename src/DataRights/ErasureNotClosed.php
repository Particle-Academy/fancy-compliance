<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use RuntimeException;

/** An erasure request that was not closed, and why. Nothing was changed. */
final class ErasureNotClosed extends RuntimeException {}
