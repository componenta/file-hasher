<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

final readonly class FileHasher implements FileHasherInterface
{
    private const int READ_BYTES = 65536;

    public function __construct(
        private(set) string $algorithm = 'sha256',
    ) {}

    #[\Override]
    public function hashFile(string $filename): string
    {
        $local = !preg_match('~\A[a-z0-9+.-]+://~i', $filename)
            || strncasecmp($filename, 'file://', 7) === 0;
        if ($local) {
            clearstatcache(true);
        }
        if (!file_exists($filename)) {
            throw FileNotFoundException::forFile($filename);
        }
        if (!is_file($filename) || !is_readable($filename)) {
            throw FileNotReadableException::forFile($filename);
        }

        // Validate the algorithm before opening the stream, as hash_file does.
        $context = hash_init($this->algorithm);
        $expected = $local ? self::io($filename, static fn () => stat($filename)) : null;
        if ($local && ($expected === false || ($expected['mode'] & 0170000) !== 0100000)) {
            throw FileHashFailedException::forFile($filename);
        }
        // Native local descriptors must not leak into exec'd children.
        $mode = $local && DIRECTORY_SEPARATOR === '/' ? 'rbne' : 'rb';
        $stream = self::io($filename, static fn () => fopen($filename, $mode));
        if ($stream === false) {
            throw FileHashFailedException::forFile($filename);
        }
        $failure = null;
        try {
            if ($local) {
                $opened = self::io($filename, static fn () => fstat($stream));
                if ($opened === false || ($opened['mode'] & 0170000) !== 0100000
                    || $opened['dev'] !== $expected['dev'] || $opened['ino'] !== $expected['ino']) {
                    throw FileHashFailedException::forFile($filename);
                }
            }
            while (!self::io($filename, static fn () => feof($stream))) {
                $bytes = self::io($filename, static fn () => fread($stream, self::READ_BYTES));
                if ($bytes === false || strlen($bytes) > self::READ_BYTES) {
                    throw FileHashFailedException::forFile($filename);
                }
                if ($bytes === '') {
                    if (!self::io($filename, static fn () => feof($stream))) {
                        throw FileHashFailedException::forFile($filename);
                    }
                    break;
                }
                hash_update($context, $bytes);
            }
            return hash_final($context);
        } catch (\Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            try {
                if (!self::io($filename, static fn () => fclose($stream))) {
                    throw FileHashFailedException::forFile($filename);
                }
            } catch (\Throwable $cleanup) {
                if ($failure === null) {
                    throw $cleanup;
                }
            }
        }
    }

    public function withAlgorithm(string $algorithm): self
    {
        return new self($algorithm);
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function io(string $filename, callable $operation): mixed
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        }, E_WARNING | E_NOTICE);
        try {
            return $operation();
        } catch (\ErrorException $error) {
            throw FileHashFailedException::forFile($filename, $error);
        } finally {
            restore_error_handler();
        }
    }
}
