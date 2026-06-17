<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use RuntimeException;

final class FileNotFoundException extends RuntimeException implements FileHasherExceptionInterface
{
    public static function forFile(string $filename): self
    {
        return new self(sprintf('File "%s" was not found.', $filename));
    }
}
