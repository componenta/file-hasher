<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function fopen(string $filename, string $mode): mixed
    {
        throw new \LogicException('The hasher opened a file before validating its native capabilities.');
    }
}

namespace {
    use Componenta\Stdlib\FileHasher;
    use Componenta\Stdlib\FileHashFailedException;

    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    $path = $argv[1];
    $function = $argv[2];
    if (function_exists($function)) {
        throw new LogicException('Native function was not disabled.');
    }
    $handler = static fn (): bool => true;
    if (function_exists('set_error_handler')) {
        set_error_handler($handler);
    }
    try {
        try {
            (new FileHasher())->hashFile($path);
            throw new LogicException('The disabled function was accepted.');
        } catch (FileHashFailedException $error) {
            if (!$error->getPrevious() instanceof RuntimeException
                || !str_contains($error->getPrevious()->getMessage(), $function)) {
                throw new LogicException('Missing native capability was not identified.', previous: $error);
            }
        }
        if (function_exists('set_error_handler')) {
            $previous = set_error_handler(static fn (): bool => false);
            if ($previous !== $handler) {
                throw new LogicException('Native error handler leaked.');
            }
        }
    } finally {
        if (function_exists('restore_error_handler') && function_exists('set_error_handler')) {
            restore_error_handler();
            restore_error_handler();
        }
    }
    echo "Missing native capability verified.\n";
}
