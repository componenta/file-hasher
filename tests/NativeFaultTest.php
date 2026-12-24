<?php

declare(strict_types=1);

function runHashFaultFixture(string $name, string $scenario, ?string $disabled = null): void
{
    $path = tempnam(sys_get_temp_dir(), 'componenta-hash-fault-');
    expect($path)->toBeString();
    try {
        file_put_contents($path, 'original');
        $command = [PHP_BINARY];
        if (getenv('COMPONENTA_FILE_HASHER_COVERAGE_DIR') !== false) {
            $command = [...$command, '-d', 'auto_prepend_file=' . __DIR__ . '/Support/CollectCoverage.php'];
        }
        if ($disabled !== null) {
            $command = [...$command, '-d', 'disable_functions=' . $disabled];
        }
        $process = proc_open([...$command, __DIR__ . '/fixtures/' . $name . '.php', $path, $scenario],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        expect(is_resource($process))->toBeTrue();
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $scenario . ': ' . $err . $out);
        expect($err)->toBe('');
        expect($out)->toBe($disabled === null
            ? "Hash cleanup contract verified.\n"
            : "Missing native capability verified.\n");
    } finally {
        unlink($path);
    }
}

it('fails before opening a file or changing its error handler when a native function is disabled', function (string $function): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support is required.');
    }
    runHashFaultFixture('native-capabilities', $function, $function);
})->with(['strspn', 'substr', 'strncasecmp', 'file_exists', 'is_file', 'is_readable',
    'fopen', 'fread', 'feof', 'fclose', 'fstat', 'stat', 'clearstatcache', 'hash_init',
    'hash_update', 'hash_final', 'hash', 'hash_algos', 'strtolower', 'in_array', 'strlen',
    'set_error_handler', 'restore_error_handler']);

it('reports close failures and retains the original read error when cleanup fails as well', function (string $scenario): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Subprocess support is required.');
    }
    runHashFaultFixture('double-failure', $scenario);
})->with(['close', 'double']);
