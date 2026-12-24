<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Tests;

use Componenta\Stdlib\FileHashFailedException;
use Componenta\Stdlib\FileHasher;
use Componenta\Stdlib\FileNotFoundException;
use Componenta\Stdlib\FileNotReadableException;
use Componenta\Stdlib\Hash;
use Componenta\Stdlib\Hasher;
use ValueError;

final class FileHashFailureStream
{
    public mixed $context;

    public static bool $failOnOpen = true;

    public static bool $closed = false;

    public static bool $stall = false;

    private bool $readOnce = false;

    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0100644, 'size' => 8192];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return !self::$failOnOpen;
    }

    public function stream_read(int $count): string|false
    {
        if ($this->readOnce) {
            return self::$stall ? '' : false;
        }
        $this->readOnce = true;
        return str_repeat('a', $count);
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        self::$closed = true;
    }
}

it('returns the same hash value as the content hasher', function (): void {
    $filename = tempnam(sys_get_temp_dir(), 'componenta-file-hasher-');
    file_put_contents($filename, 'content');

    try {
        $hash = (new FileHasher())->hashFile($filename);
        expect($hash)->toBeInstanceOf(Hash::class)
            ->and($hash->algorithm)->toBe('sha256')
            ->and($hash->bytes)->toBe(hash_file('sha256', $filename, true))
            ->and($hash->equals((new Hasher())->hash('content')))->toBeTrue();
    } finally {
        @unlink($filename);
    }
});

it('exposes algorithm and returns changed copies', function (): void {
    $hasher = new FileHasher('sha256');
    $sha1 = $hasher->withAlgorithm('sha1');

    expect($hasher->algorithm)->toBe('sha256')
        ->and($sha1)->not->toBe($hasher)
        ->and($sha1->algorithm)->toBe('sha1');
});

it('fails for missing files', function (): void {
    $hasher = new FileHasher();

    $filename = tempnam(sys_get_temp_dir(), 'componenta-file-hasher-');
    unlink($filename);
    expect(fn () => $hasher->hashFile($filename))
        ->toThrow(FileNotFoundException::class, 'File "' . $filename . '" was not found.');
});

it('fails for non-file paths', function (): void {
    $hasher = new FileHasher();

    $directory = sys_get_temp_dir();
    expect(fn () => $hasher->hashFile($directory))
        ->toThrow(FileNotReadableException::class, 'File "' . $directory . '" is not readable.');
});

it('preserves lower-case hex digests for binary and empty content', function (): void {
    $filename = tempnam(sys_get_temp_dir(), 'componenta-file-hasher-');
    try {
        $hasher = new FileHasher();
        expect($hasher->hashFile($filename)->hex)->toBe(hash('sha256', ''));

        $content = str_repeat("binary\0\r\n", 2071);
        file_put_contents($filename, $content);
        $sha1 = $hasher->withAlgorithm('SHA1');
        $hash = $sha1->hashFile($filename);
        expect($hash->algorithm)->toBe('sha1')
            ->and((string) $hash)->toBe(hash('sha1', $content))
            ->and($hasher->hashFile($filename)->hex)->toBe(hash('sha256', $content))
            ->and($sha1->algorithm)->toBe('SHA1');
    } finally {
        unlink($filename);
    }
});

it('keeps native invalid-algorithm errors after file validation', function (): void {
    $filename = tempnam(sys_get_temp_dir(), 'componenta-file-hasher-');
    try {
        $hasher = new FileHasher('not-a-hashing-algorithm');
        expect(fn () => $hasher->hashFile($filename))->toThrow(ValueError::class);
    } finally {
        unlink($filename);
    }

    expect(fn () => $hasher->hashFile($filename))->toThrow(FileNotFoundException::class);
});

it('reports a file hash failure when a readable stream cannot be opened', function (): void {
    $scheme = 'componentafilehashopenfailure';
    FileHashFailureStream::$failOnOpen = true;
    expect(stream_wrapper_register($scheme, FileHashFailureStream::class))->toBeTrue();
    $reportedWarnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$reportedWarnings): bool {
        if ((error_reporting() & $severity) !== 0) {
            $reportedWarnings[] = $message;
        }
        return true;
    }, E_WARNING);

    try {
        $path = $scheme . '://fixture';
        expect(fn () => (new FileHasher())->hashFile($path))
            ->toThrow(FileHashFailedException::class, 'File "' . $path . '" could not be hashed.');
    } finally {
        restore_error_handler();
        stream_wrapper_unregister($scheme);
    }

    expect($reportedWarnings)->toBe([]);
});

it('closes the stream and reports failure instead of hashing only the readable prefix', function (): void {
    $scheme = 'componentafilehashreadfailure';
    FileHashFailureStream::$failOnOpen = false;
    FileHashFailureStream::$closed = false;
    expect(stream_wrapper_register($scheme, FileHashFailureStream::class))->toBeTrue();

    try {
        expect(fn () => (new FileHasher())->hashFile($scheme . '://fixture'))
            ->toThrow(FileHashFailedException::class);
        expect(FileHashFailureStream::$closed)->toBeTrue();
    } finally {
        stream_wrapper_unregister($scheme);
    }
});


it('rejects a stalled stream without returning a prefix digest and closes it', function (): void {
    $scheme = 'componentafilehashstall';
    FileHashFailureStream::$failOnOpen = false;
    FileHashFailureStream::$closed = false;
    FileHashFailureStream::$stall = true;
    expect(stream_wrapper_register($scheme, FileHashFailureStream::class))->toBeTrue();

    try {
        expect(fn () => (new FileHasher())->hashFile($scheme . '://fixture'))
            ->toThrow(FileHashFailedException::class);
        expect(FileHashFailureStream::$closed)->toBeTrue();
    } finally {
        FileHashFailureStream::$stall = false;
        stream_wrapper_unregister($scheme);
    }
});

it('matches the native hash for local files and file URIs at block boundaries', function (int $size): void {
    $filename = tempnam(sys_get_temp_dir(), 'componenta-file-hasher-');
    try {
        $bytes = substr(str_repeat("a\0\xff0", intdiv($size, 4) + 1), 0, $size);
        file_put_contents($filename, $bytes);
        foreach (['sha256', 'sha512', 'xxh3'] as $algorithm) {
            $hasher = new FileHasher($algorithm);
            $hash = $hasher->hashFile($filename);
            expect($hash->algorithm)->toBe($algorithm)
                ->and($hash->bytes)->toBe(hash($algorithm, $bytes, true));
            if (DIRECTORY_SEPARATOR === '/') {
                expect($hasher->hashFile('file://' . $filename)->equals($hash))->toBeTrue();
            }
        }
    } finally {
        unlink($filename);
    }
})->with([0, 1, 8191, 8192, 8193, 65535, 65536, 65537, 250000]);


final class MutableHashMetadataStream
{
    public mixed $context;
    public static ?int $mode = 0100644;
    public static int $opens = 0;
    public static string $bytes = 'first';
    private int $offset = 0;

    public function url_stat(string $path, int $flags): array|false
    {
        return self::$mode === null ? false : ['mode' => self::$mode, 'size' => strlen(self::$bytes)];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        ++self::$opens;
        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$bytes, $this->offset, $count);
        $this->offset += strlen($chunk);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->offset >= strlen(self::$bytes);
    }
}

it('revalidates cached wrapper metadata before each hash without opening missing or non-file objects', function (): void {
    $scheme = 'componentahashmutable';
    MutableHashMetadataStream::$mode = 0100644;
    MutableHashMetadataStream::$bytes = 'first';
    MutableHashMetadataStream::$opens = 0;
    expect(stream_wrapper_register($scheme, MutableHashMetadataStream::class))->toBeTrue();
    $path = $scheme . '://object';
    try {
        $hasher = new FileHasher();
        expect($hasher->hashFile($path)->hex)->toBe(hash('sha256', 'first'));
        expect(MutableHashMetadataStream::$opens)->toBe(1);

        // No external stat-cache invalidation between the operations.
        MutableHashMetadataStream::$mode = 0040755;
        expect(fn () => $hasher->hashFile($path))->toThrow(FileNotReadableException::class);
        expect(MutableHashMetadataStream::$opens)->toBe(1);
        MutableHashMetadataStream::$mode = null;
        expect(fn () => $hasher->hashFile($path))->toThrow(FileNotFoundException::class);
        expect(MutableHashMetadataStream::$opens)->toBe(1);

        MutableHashMetadataStream::$mode = 0100644;
        MutableHashMetadataStream::$bytes = 'second';
        expect($hasher->hashFile($path)->hex)->toBe(hash('sha256', 'second'));
        expect(MutableHashMetadataStream::$opens)->toBe(2);
    } finally {
        clearstatcache();
        stream_wrapper_unregister($scheme);
    }
});
