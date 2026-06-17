<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use RuntimeException;

final class FileHashFailedException extends RuntimeException implements FileHasherExceptionInterface
{
    public static function forFile(string $filename): self
    {
        return new self(sprintf('File "%s" could not be hashed.', $filename));
    }
}
