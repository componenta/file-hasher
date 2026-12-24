<?php

declare(strict_types=1);

use Componenta\Stdlib\FileHasher;

// Pass a checkout path (with its Composer autoloader) to benchmark a specific
// version using the same script and PHP process configuration.
$root = $argv[1] ?? dirname(__DIR__);
require $root . '/vendor/autoload.php';

$path = tempnam(sys_get_temp_dir(), 'componenta-hash-bench-');
if ($path === false) {
    throw new RuntimeException('Cannot create benchmark file.');
}

function medianMicros(array $samples): float
{
    sort($samples, SORT_NUMERIC);
    return $samples[intdiv(count($samples), 2)];
}

try {
    printf("PHP %s, integer size %d, OS %s\n", PHP_VERSION, PHP_INT_SIZE, PHP_OS_FAMILY);
    foreach ([[0, 1500], [64, 1500], [4096, 1000], [65536, 300],
        [4194304, 10], [33554432, 2]] as [$size, $repetitions]) {
        $bytes = str_repeat('abcd', intdiv($size, 4));
        if (file_put_contents($path, $bytes) !== $size) {
            throw new RuntimeException('Cannot prepare benchmark data.');
        }
        foreach (['sha256', 'xxh3'] as $algorithm) {
            $hasher = new FileHasher($algorithm);
            $expected = hash($algorithm, $bytes);
            $operations = [
                'checked' => static fn () => $hasher->hashFile($path)->hex,
                'native' => static fn () => hash_file($algorithm, $path),
            ];
            $samples = ['checked' => [], 'native' => []];
            foreach ($operations as $operation) {
                if ($operation() !== $expected) {
                    throw new RuntimeException('Benchmark digest mismatch.');
                }
            }
            for ($round = 0; $round < 7; ++$round) {
                foreach ($round % 2 === 0 ? $operations : array_reverse($operations, true) as $name => $operation) {
                    $start = hrtime(true);
                    for ($i = 0; $i < $repetitions; ++$i) {
                        if ($operation() !== $expected) {
                            throw new RuntimeException('Benchmark digest mismatch.');
                        }
                    }
                    $samples[$name][] = (hrtime(true) - $start) / $repetitions / 1000;
                }
            }
            printf("%9d %-6s checked %10.2f us native %10.2f us\n", $size, $algorithm,
                medianMicros($samples['checked']), medianMicros($samples['native']));
        }
    }
} finally {
    unlink($path);
}
