<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use RuntimeException;

final class FileNotReadableException extends RuntimeException implements FileHasherExceptionInterface
{
    public static function forFile(string $filename): self
    {
        return new self(sprintf('File "%s" is not readable.', $filename));
    }
}
