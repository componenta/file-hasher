<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

final readonly class FileHasher implements FileHasherInterface
{
    public function __construct(
        private(set) string $algorithm = 'sha256',
    ) {}

    #[\Override]
    public function hashFile(string $filename): string
    {
        if (!file_exists($filename)) {
            throw FileNotFoundException::forFile($filename);
        }

        if (!is_file($filename) || !is_readable($filename)) {
            throw FileNotReadableException::forFile($filename);
        }

        $hash = @hash_file($this->algorithm, $filename);

        if ($hash === false) {
            throw FileHashFailedException::forFile($filename);
        }

        return $hash;
    }

    public function withAlgorithm(string $algorithm): self
    {
        return new self($algorithm);
    }
}
