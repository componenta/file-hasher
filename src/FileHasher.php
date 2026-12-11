<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Stdlib\Internal\FileHashCleanupException;
use Throwable;

final readonly class FileHasher implements FileHasherInterface
{
    private const int READ_BYTES = 65536;

    public function __construct(
        private(set) string $algorithm = 'sha256',
    ) {}

    #[\Override]
    public function hashFile(string $filename): string
    {
        // Native function availability cannot change during a PHP process.
        static $capabilitiesChecked = false;
        if (!$capabilitiesChecked) {
            self::requireFunctions($filename, 'preg_match', 'strncasecmp', 'file_exists', 'is_file',
                'is_readable', 'clearstatcache', 'fopen', 'fread', 'feof', 'fclose', 'set_error_handler', 'restore_error_handler',
                'hash_init', 'hash_update', 'hash_final');
            $capabilitiesChecked = true;
        }

        $local = !preg_match('~\A[a-z0-9+.-]+://~i', $filename)
            || strncasecmp($filename, 'file://', 7) === 0;
        if ($local) {
            static $localCapabilitiesChecked = false;
            if (!$localCapabilitiesChecked) {
                self::requireFunctions($filename, 'stat', 'fstat');
                $localCapabilitiesChecked = true;
            }
        }
        // PHP caches url_stat() results as well as native stat results.
        // Revalidate the named object on each call, including custom wrappers.
        clearstatcache($local);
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
        if ($local) {
            if ($expected === false || ($expected['mode'] & 0170000) !== 0100000) {
                throw FileHashFailedException::forFile($filename);
            }
            if ($expected['ino'] === 0) {
                // Some filesystems provide identity only after a fresh stat.
                // The opened object must still be regular when identity is unavailable.
                clearstatcache(true);
                $expected = self::io($filename, static fn () => stat($filename));
                if ($expected === false || ($expected['mode'] & 0170000) !== 0100000) {
                    throw FileHashFailedException::forFile($filename);
                }
            }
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
                if ($opened === false || ($opened['mode'] & 0170000) !== 0100000) {
                    throw FileHashFailedException::forFile($filename);
                }
                if ($opened['ino'] === 0) {
                    $opened = self::io($filename, static fn () => fstat($stream));
                    if ($opened === false || ($opened['mode'] & 0170000) !== 0100000) {
                        throw FileHashFailedException::forFile($filename);
                    }
                }
                if ($opened['ino'] !== 0 && $expected['ino'] !== 0
                    && ($opened['dev'] !== $expected['dev'] || $opened['ino'] !== $expected['ino'])) {
                    throw FileHashFailedException::forFile($filename);
                }
            }
            // No user producer or yield is involved. Keep one diagnostic scope
            // for the synchronous read loop instead of allocating two closures
            // and changing the native error handler for every block.
            self::io($filename, static function () use ($filename, $stream, $context): void {
                StreamHashOperations::update(
                    $context,
                    self::READ_BYTES,
                    static function (int $length) use ($filename, $stream): string {
                        $bytes = fread($stream, $length);
                        if ($bytes === false) {
                            throw FileHashFailedException::forFile($filename);
                        }
                        return $bytes;
                    },
                    static fn (): bool => feof($stream),
                    static fn (string $message): FileHashFailedException => FileHashFailedException::forFile($filename),
                );
            });
            return hash_final($context);
        } catch (Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            try {
                if (!self::io($filename, static fn () => fclose($stream))) {
                    throw FileHashFailedException::forFile($filename);
                }
            } catch (Throwable $cleanup) {
                if ($failure === null) {
                    throw $cleanup;
                }
                throw self::failureWithCause($filename, new FileHashCleanupException($failure, $cleanup));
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
                throw self::failureWithCause(
                    $filename,
                    new \RuntimeException('Required native hash function is unavailable: ' . $function),
                );
            }
        }
    }

    private static function failureWithCause(string $filename, Throwable $cause): FileHashFailedException
    {
        return new FileHashFailedException(sprintf('File "%s" could not be hashed.', $filename), previous: $cause);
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
            throw self::failureWithCause($filename, $error);
        } finally {
            restore_error_handler();
        }
    }
}
