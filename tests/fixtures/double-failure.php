<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function fread($handle, int $length): string|false
    {
        if ($GLOBALS['readFails']) {
            throw $GLOBALS['readFailure'];
        }
        return \fread($handle, $length);
    }

    function fclose($handle): bool
    {
        ++$GLOBALS['closed'];
        \fclose($handle);
        throw $GLOBALS['closeFailure'];
    }
}

namespace {
    use Componenta\Stdlib\FileHasher;
    use Componenta\Stdlib\FileHashFailedException;
    use Componenta\Stdlib\Internal\FileHashCleanupException;

    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    $GLOBALS['readFails'] = $argv[2] === 'double';
    $GLOBALS['readFailure'] = new ErrorException('native read fault');
    $GLOBALS['closeFailure'] = new ErrorException('native close fault');
    $GLOBALS['closed'] = 0;
    $handler = static fn (): bool => true;
    set_error_handler($handler);
    try {
        try {
            (new FileHasher())->hashFile($argv[1]);
            throw new LogicException('A close fault was ignored.');
        } catch (FileHashFailedException $error) {
            if ($GLOBALS['readFails']) {
                $diagnostic = $error->getPrevious();
                if (!$diagnostic instanceof FileHashCleanupException
                    || !$diagnostic->hashFailure instanceof FileHashFailedException
                    || $diagnostic->hashFailure->getPrevious() !== $GLOBALS['readFailure']
                    || !$diagnostic->getPrevious() instanceof FileHashFailedException
                    || $diagnostic->getPrevious()->getPrevious() !== $GLOBALS['closeFailure']) {
                    throw new LogicException('The combined failures lost their original causes.', previous: $error);
                }
            } elseif ($error->getPrevious() !== $GLOBALS['closeFailure']) {
                throw new LogicException('A standalone close failure lost its cause.', previous: $error);
            }
        }
        $installed = set_error_handler(static fn (): bool => false);
        restore_error_handler();
        if ($installed !== $handler || $GLOBALS['closed'] !== 1) {
            throw new LogicException('Handler or descriptor ownership was not restored.');
        }
    } finally {
        restore_error_handler();
    }
    echo "Hash cleanup contract verified.\n";
}
