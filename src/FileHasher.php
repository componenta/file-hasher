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
        self::requireFunctions($filename, 'preg_match', 'strncasecmp', 'file_exists', 'is_file',
            'is_readable', 'fopen', 'fread', 'feof', 'fclose', 'set_error_handler', 'restore_error_handler',
            'hash_init', 'hash_update', 'hash_final');

        $local = !preg_match('~\A[a-z0-9+.-]+://~i', $filename)
            || strncasecmp($filename, 'file://', 7) === 0;
        if ($local) {
            self::requireFunctions($filename, 'clearstatcache', 'stat', 'fstat');
            clearstatcache(true);
        }
        if (!self::io($filename, static fn () => file_exists($filename))) {
            throw FileNotFoundException::forFile($filename);
        }
        if (!self::io($filename, static fn () => is_file($filename))
            || !self::io($filename, static fn () => is_readable($filename))) {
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
                throw FileHashFailedException::forFile($filename, $cleanup, $failure);
            }
        }
    }

    public function withAlgorithm(string $algorithm): self
    {
        return new self($algorithm);
    }

    private static function requireFunctions(string $filename, string ...$functions): void
    {
        foreach ($functions as $function) {
            if (!function_exists($function)) {
                throw FileHashFailedException::forFile(
                    $filename,
                    new \RuntimeException('Required native hash function is unavailable: ' . $function),
                );
            }
        }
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
        } catch (\ErrorException|\ValueError $error) {
            throw FileHashFailedException::forFile($filename, $error);
        } finally {
            restore_error_handler();
        }
    }
}
