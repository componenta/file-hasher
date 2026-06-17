<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Tests;

use Componenta\Stdlib\FileHasher;
use Componenta\Stdlib\FileNotFoundException;
use Componenta\Stdlib\FileNotReadableException;

it('hashes files', function (): void {
    $filename = tempnam(sys_get_temp_dir(), 'componenta-file-hasher-');
    file_put_contents($filename, 'content');

    try {
        $hasher = new FileHasher();

        expect($hasher->hashFile($filename))->toBe(hash_file('sha256', $filename));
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

    $hasher->hashFile(sys_get_temp_dir() . '/missing-componenta-file-hasher.txt');
})->throws(FileNotFoundException::class);

it('fails for non-file paths', function (): void {
    $hasher = new FileHasher();

    $hasher->hashFile(sys_get_temp_dir());
})->throws(FileNotReadableException::class);
