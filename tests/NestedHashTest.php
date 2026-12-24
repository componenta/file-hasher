<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Tests;

use Componenta\Stdlib\FileHasher;
use LogicException;

final class NestedHashStream
{
    public mixed $context;
    public static string $file;
    public static string $content;
    public static int $nestedCalls = 0;
    private int $offset = 0;

    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0100644, 'size' => strlen(self::$content)];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        $handler = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        if ((new FileHasher())->hashFile(self::$file)->hex !== hash('sha256', 'nested')) {
            throw new LogicException('Nested hash changed the digest.');
        }
        $installed = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        if ($installed !== $handler) {
            throw new LogicException('Nested hash changed the enclosing diagnostic handler.');
        }
        ++self::$nestedCalls;
        $bytes = substr(self::$content, $this->offset, $count);
        $this->offset += strlen($bytes);
        return $bytes;
    }

    public function stream_eof(): bool
    {
        return $this->offset >= strlen(self::$content);
    }
}

it('restores nested and caller error handlers while hashing several blocks synchronously', function (): void {
    $filename = tempnam(sys_get_temp_dir(), 'componenta-hash-nested-');
    expect($filename)->toBeString();
    $scheme = 'componentahashnested';
    NestedHashStream::$file = $filename;
    NestedHashStream::$content = str_repeat("a\0\xffb", 40001);
    NestedHashStream::$nestedCalls = 0;
    file_put_contents($filename, 'nested');
    expect(stream_wrapper_register($scheme, NestedHashStream::class))->toBeTrue();
    $caller = static fn (): bool => true;
    set_error_handler($caller);
    try {
        $hasher = new FileHasher();
        for ($i = 0; $i < 2; ++$i) {
            expect($hasher->hashFile($scheme . '://data')->hex)->toBe(hash('sha256', NestedHashStream::$content));
            $installed = set_error_handler(static fn (): bool => false);
            restore_error_handler();
            expect($installed)->toBe($caller);
        }
        expect(NestedHashStream::$nestedCalls)->toBeGreaterThan(2);
    } finally {
        restore_error_handler();
        stream_wrapper_unregister($scheme);
        unlink($filename);
    }
});
