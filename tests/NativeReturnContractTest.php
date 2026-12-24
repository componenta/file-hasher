<?php

declare(strict_types=1);

it('checks native hash return values, diagnostics, mode selection and cached capabilities', function (string $scenario): void {
    if (!function_exists('proc_open') || (in_array($scenario, ['file-uri', 'stat-refresh'], true) && DIRECTORY_SEPARATOR !== '/')) {
        $this->markTestSkipped('Required subprocess or file URI semantics unavailable.');
    }
    $path = tempnam(sys_get_temp_dir(), 'componenta-hash-return-');
    expect($path)->toBeString();
    try {
        expect(file_put_contents($path, 'original'))->toBe(8);
        if ($scenario === 'stat-refresh') {
            expect(file_put_contents($path . '.replacement', 'replacement'))->toBe(11);
        }
        $command = [PHP_BINARY];
        if (getenv('COMPONENTA_FILE_HASHER_COVERAGE_DIR') !== false) {
            $command = [...$command, '-d', 'auto_prepend_file=' . __DIR__ . '/Support/CollectCoverage.php'];
        }
        $process = proc_open([...$command, __DIR__ . '/fixtures/native-return-contracts.php', $path, $scenario],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        expect(is_resource($process))->toBeTrue();
        fclose($pipes[0]);
        try {
            $deadline = microtime(true) + 5;
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            if ($status['running']) {
                proc_terminate($process, 9);
                throw new LogicException('Native hash fixture timed out.');
            }
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            expect($status['exitcode'])->toBe(0, $error . $output);
            expect($output)->toBe("Native hash return contracts verified.\n");
            expect($error)->toBe('');
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    } finally {
        if (is_file($path . '.replacement')) {
            unlink($path . '.replacement');
        }
        unlink($path);
    }
})->with([
    'stat-false', 'stat-directory', 'open-false', 'open-warning', 'open-value-error',
    'fstat-false', 'fstat-directory', 'fstat-device', 'fstat-inode', 'read-warning',
    'close-false', 'ordinary', 'regular-executable', 'file-uri', 'wrapper', 'wrapper-low-pcre',
    'stat-zero', 'stat-transient', 'stat-retry-false', 'stat-retry-directory',
    'fstat-zero', 'fstat-transient', 'fstat-retry-false', 'fstat-retry-directory', 'metadata-zero',
    'stat-transient-executable', 'fstat-transient-executable', 'stat-refresh',
]);
