<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

interface FileHasherInterface
{
    public function hashFile(string $filename): string;
}
