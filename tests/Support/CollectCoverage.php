<?php

declare(strict_types=1);

// Explicitly loaded only in children that execute FileHasher's own source.
// Do not depend on functions deliberately disabled by the fault fixtures.
$directory = getenv('COMPONENTA_FILE_HASHER_COVERAGE_DIR');
if ($directory === false || !function_exists('xdebug_start_code_coverage')) {
    throw new RuntimeException('Child-process coverage requires Xdebug and a report directory.');
}

$source = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [$source]);
xdebug_start_code_coverage();

register_shutdown_function(static function () use ($directory): void {
    $data = json_encode(xdebug_get_code_coverage(), JSON_THROW_ON_ERROR);
    $name = $directory . DIRECTORY_SEPARATOR . getmypid() . '.json';
    // The capability checks also run with strlen() disabled.
    if (file_put_contents($name, $data) === false || file_get_contents($name) !== $data) {
        throw new RuntimeException('Cannot write child-process coverage.');
    }
});
