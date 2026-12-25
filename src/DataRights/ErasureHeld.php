<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use RuntimeException;

/**
 * A due erasure that was not started: the erasure key is missing, or is not
 * the one the request was made with, or the person has made a newer request
 * since. The request stays as it was and nothing was touched.
 */
final class ErasureHeld extends RuntimeException {}
