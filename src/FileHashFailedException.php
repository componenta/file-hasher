<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use RuntimeException;

final class FileHashFailedException extends RuntimeException implements FileHasherExceptionInterface
{
    public static function forFile(string $filename, ?\Throwable $previous = null): self
    {
        return new self(sprintf('File "%s" could not be hashed.', $filename), previous: $previous);
    }
}
