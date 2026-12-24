<?php

declare(strict_types=1);

use Componenta\Stdlib\FileHasher;
use PHPUnit\Framework\TestCase;

/** Only an AST discovery seed. The physical runner scores the full Pest suite. */
final class SeedTest extends TestCase
{
    public function testDiscoverySeed(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'file-hasher-mutation-seed-');
        self::assertIsString($path);
        try {
            file_put_contents($path, "a\0b");
            self::assertSame(hash('sha256', "a\0b"), (new FileHasher())->hashFile($path)->hex);
        } finally {
            unlink($path);
        }
    }
}
