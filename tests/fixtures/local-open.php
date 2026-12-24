<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function fopen(string $filename, string $mode): mixed
    {
        if ($GLOBALS['scenario'] === 'replace') {
            if (!\rename($GLOBALS['replacement'], $filename)) {
                throw new \LogicException('Cannot replace the test file.');
            }
        } elseif ($GLOBALS['scenario'] === 'fifo') {
            if (!\unlink($filename) || !\posix_mkfifo($filename, 0600)) {
                throw new \LogicException('Cannot substitute a FIFO.');
            }
        }

        $handle = \fopen($filename, $mode);
        if ($GLOBALS['scenario'] === 'exec') {
            if (!is_resource($handle)) {
                throw new \LogicException('Cannot open test file.');
            }
            $probe = <<<'PHP'
foreach (glob('/proc/self/fd/*') as $fd) {
    if (@readlink($fd) === $argv[1]) {
        echo "inherited\n";
    }
}
PHP;
            $child = proc_open([PHP_BINARY, '-r', $probe, $filename],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($child)) {
                \fclose($handle);
                throw new \LogicException('Cannot open child.');
            }
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            \fclose($pipes[1]);
            \fclose($pipes[2]);
            if (proc_close($child) !== 0 || $out !== '' || $err !== '') {
                \fclose($handle);
                throw new \LogicException('Hasher descriptor was inherited or the probe failed.');
            }
        }
        return $handle;
    }

    function fread($handle, int $length): string|false
    {
        if (in_array($GLOBALS['scenario'], ['replace', 'fifo'], true)) {
            throw new \LogicException('The replacement file must not be read.');
        }
        return \fread($handle, $length);
    }

    function fclose($handle): bool
    {
        ++$GLOBALS['closed'];
        return \fclose($handle);
    }
}

namespace {
    use Componenta\Stdlib\FileHasher;
    use Componenta\Stdlib\FileHashFailedException;

    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    $path = $argv[1];
    $GLOBALS['scenario'] = $argv[2];
    $GLOBALS['replacement'] = $argv[3];
    $GLOBALS['closed'] = 0;
    $hasher = new FileHasher();
    if (in_array($GLOBALS['scenario'], ['replace', 'fifo'], true)) {
        try {
            $hasher->hashFile($path);
            throw new LogicException('A replaced file was accepted.');
        } catch (FileHashFailedException) {
        }
    } elseif ($hasher->hashFile($path)->hex !== hash('sha256', 'original')) {
        throw new LogicException('The descriptor probe changed the digest.');
    }
    if ($GLOBALS['closed'] !== 1) {
        throw new LogicException('Owned descriptor was not closed exactly once.');
    }
    echo "Local open contract verified.\n";
}
