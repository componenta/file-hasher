<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Internal;

use RuntimeException;
use Throwable;

/** @internal */
final class FileHashCleanupException extends RuntimeException
{
    public function __construct(
        public readonly Throwable $hashFailure,
        Throwable $cleanupFailure,
    ) {
        parent::__construct('Closing the file stream also failed.', previous: $cleanupFailure);
    }
}
