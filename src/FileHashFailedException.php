<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use RuntimeException;
use Throwable;

final class FileHashFailedException extends RuntimeException implements FileHasherExceptionInterface
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?Throwable $hashFailure = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function forFile(
        string $filename,
        ?Throwable $previous = null,
        ?Throwable $hashFailure = null,
    ): self {
        return new self(sprintf('File "%s" could not be hashed.', $filename), previous: $previous, hashFailure: $hashFailure);
    }
}
