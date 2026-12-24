<?php

declare(strict_types=1);

namespace Componenta\Stdlib {
    function function_exists(string $function): bool
    {
        $GLOBALS['capabilities'][$function] = ($GLOBALS['capabilities'][$function] ?? 0) + 1;
        return \function_exists($function);
    }

    function stat(string $filename): array|false
    {
        ++$GLOBALS['namedStats'];
        if ($GLOBALS['scenario'] === 'stat-false'
            || ($GLOBALS['scenario'] === 'stat-retry-false' && $GLOBALS['namedStats'] === 2)) {
            return false;
        }
        $stat = \stat($filename);
        if ($stat !== false) {
            if ($GLOBALS['scenario'] === 'stat-refresh' && $GLOBALS['namedStats'] === 1) {
                // Model an unavailable initial inode while retaining PHP's real
                // cached stat result. An ordinary publication by another process
                // changes the named file without clearing this process's cache.
                $stat['ino'] = 0;
                $child = \proc_open(
                    [PHP_BINARY, '-r', 'exit(rename($argv[1], $argv[2]) ? 0 : 1);',
                        $filename . '.replacement', $filename],
                    [],
                    $pipes,
                );
                if (!is_resource($child) || \proc_close($child) !== 0) {
                    throw new \LogicException('Cannot publish the replacement metadata fixture.');
                }
            } elseif (in_array($GLOBALS['scenario'], ['stat-zero', 'metadata-zero'], true)
                || (in_array($GLOBALS['scenario'], ['stat-transient', 'stat-transient-executable', 'stat-retry-false', 'stat-retry-directory'], true)
                    && $GLOBALS['namedStats'] === 1)) {
                $stat['ino'] = 0;
            } elseif ($GLOBALS['scenario'] === 'stat-directory'
                || ($GLOBALS['scenario'] === 'stat-retry-directory' && $GLOBALS['namedStats'] === 2)) {
                $stat['mode'] = 0040700;
            } elseif (in_array($GLOBALS['scenario'], ['regular-executable', 'stat-transient-executable'], true)) {
                $stat['mode'] = 0100601;
            }
        }
        return $stat;
    }

    function fopen(string $filename, string $mode): mixed
    {
        ++$GLOBALS['opens'];
        $GLOBALS['modes'][] = $mode;
        if ($GLOBALS['scenario'] === 'open-false') {
            return false;
        }
        if ($GLOBALS['scenario'] === 'open-warning') {
            // An actual native warning, not a user-level E_USER_WARNING.
            return \fopen($filename . '.missing', 'rb');
        }
        if ($GLOBALS['scenario'] === 'open-value-error') {
            throw $GLOBALS['valueError'];
        }
        return \fopen($filename, $mode);
    }

    function fstat($handle): array|false
    {
        ++$GLOBALS['openedStats'];
        if ($GLOBALS['scenario'] === 'fstat-false'
            || ($GLOBALS['scenario'] === 'fstat-retry-false' && $GLOBALS['openedStats'] === 2)) {
            return false;
        }
        $stat = \fstat($handle);
        if ($stat !== false) {
            if (in_array($GLOBALS['scenario'], ['fstat-zero', 'metadata-zero'], true)
                || (in_array($GLOBALS['scenario'], ['fstat-transient', 'fstat-transient-executable', 'fstat-retry-false', 'fstat-retry-directory'], true)
                    && $GLOBALS['openedStats'] === 1)) {
                $stat['ino'] = 0;
            } elseif ($GLOBALS['scenario'] === 'fstat-retry-directory' && $GLOBALS['openedStats'] === 2) {
                $stat['mode'] = 0040700;
            }
            switch ($GLOBALS['scenario']) {
                case 'fstat-directory':
                    $stat['mode'] = 0040700;
                    break;
                case 'fstat-device':
                    $stat['dev'] ^= 1;
                    break;
                case 'fstat-inode':
                    $stat['ino'] ^= 1;
                    break;
                case 'regular-executable':
                case 'fstat-transient-executable':
                    $stat['mode'] = 0100601;
                    break;
            }
        }
        return $stat;
    }

    function fread($handle, int $length): string|false
    {
        ++$GLOBALS['reads'];
        $GLOBALS['requests'][] = $length;
        if ($GLOBALS['scenario'] === 'read-warning') {
            // Use a real native operation that emits E_WARNING.
            \fopen($GLOBALS['path'] . '.missing', 'rb');
            return false;
        }
        return \fread($handle, $length);
    }

    function fclose($handle): bool
    {
        ++$GLOBALS['closes'];
        $result = \fclose($handle);
        return $GLOBALS['scenario'] === 'close-false' ? false : $result;
    }
}

namespace {
    use Componenta\Stdlib\FileHasher;
    use Componenta\Stdlib\FileHashFailedException;

    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    function checkHashContract(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new LogicException($message);
        }
    }

    final class HashModeFixture
    {
        public mixed $context;
        private int $position = 0;

        public function url_stat(string $path, int $flags): array
        {
            return ['mode' => 0100644, 'size' => 8];
        }

        public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
        {
            checkHashContract($mode === 'rb', 'Wrapper received native-only open flags.');
            return true;
        }

        public function stream_read(int $count): string
        {
            $bytes = substr('original', $this->position, $count);
            $this->position += strlen($bytes);
            return $bytes;
        }

        public function stream_eof(): bool
        {
            return $this->position === 8;
        }
    }

    $path = $GLOBALS['path'] = $argv[1];
    $scenario = $GLOBALS['scenario'] = $argv[2];
    $GLOBALS['capabilities'] = [];
    $GLOBALS['namedStats'] = $GLOBALS['openedStats'] = $GLOBALS['opens'] = $GLOBALS['reads'] = $GLOBALS['closes'] = 0;
    $GLOBALS['modes'] = $GLOBALS['requests'] = [];
    $GLOBALS['valueError'] = new ValueError('injected native argument failure');
    $warnings = [];
    $handler = static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = [$severity, $message];
        return true;
    };
    set_error_handler($handler);
    $scheme = $scenario === 'wrapper-low-pcre' ? 'h2' : 'ahashcontract';
    $registered = false;
    try {
        $checkWarning = in_array($scenario, ['open-warning', 'read-warning'], true);
        if ($checkWarning) {
            // PHP versions differ in whether fopen() includes the path in its warning.
            fopen($path . '.missing', 'rb');
            checkHashContract(count($warnings) === 1 && $warnings[0][0] === E_WARNING, 'Expected a native warning.');
            [, $expectedMessage] = array_pop($warnings);
        }
        $hasher = new FileHasher();
        if ($scenario === 'wrapper' || $scenario === 'wrapper-low-pcre') {
            $registered = stream_wrapper_register($scheme, HashModeFixture::class);
            checkHashContract($registered, 'Cannot register wrapper fixture.');
            if ($scenario === 'wrapper-low-pcre') {
                ini_set('pcre.jit', '0');
                ini_set('pcre.backtrack_limit', '1');
            }
            foreach ([$scheme, strtoupper($scheme)] as $spelling) {
                checkHashContract($hasher->hashFile($spelling . '://object')->hex === hash('sha256', 'original'), 'Wrapper digest differs.');
            }
            checkHashContract($GLOBALS['namedStats'] === 0 && $GLOBALS['openedStats'] === 0, 'Nonlocal wrapper used native metadata.');
            checkHashContract($GLOBALS['modes'] === ['rb', 'rb'], 'Wrong wrapper open mode.');
        } elseif ($scenario === 'stat-refresh') {
            checkHashContract($hasher->hashFile($path)->hex === hash('sha256', 'replacement'),
                'Hash must use refreshed named-file identity.');
            checkHashContract($GLOBALS['namedStats'] === 2, 'Expected one metadata retry.');
            checkHashContract($GLOBALS['openedStats'] === 1 && $GLOBALS['opens'] === 1
                && $GLOBALS['closes'] === 1, 'Expected a single owned file lifecycle.');
            checkHashContract(file_get_contents($path) === 'replacement', 'Hashing changed the replacement bytes.');
        } elseif (in_array($scenario, [
            'ordinary', 'regular-executable', 'file-uri',
            'stat-transient', 'fstat-transient', 'stat-zero', 'fstat-zero', 'metadata-zero',
            'stat-transient-executable', 'fstat-transient-executable',
        ], true)) {
            $filename = $scenario === 'file-uri' ? 'FILE://' . $path : $path;
            if ($scenario === 'ordinary' && DIRECTORY_SEPARATOR === '\\' && $path[1] === ':') {
                // A drive followed by two separators is still a native Windows path.
                $filename = substr($path, 0, 2) . '//' . substr($path, 3);
            }
            $expected = hash('sha256', 'original');
            checkHashContract($hasher->hashFile($filename)->hex === $expected, 'Wrong first digest.');
            checkHashContract((new FileHasher())->hashFile($filename)->hex === $expected, 'Wrong second digest.');
            $namedStats = match ($scenario) {
                'stat-zero', 'metadata-zero' => 4,
                'stat-transient', 'stat-transient-executable' => 3,
                default => 2,
            };
            $openedStats = match ($scenario) {
                'fstat-zero', 'metadata-zero' => 4,
                'fstat-transient', 'fstat-transient-executable' => 3,
                default => 2,
            };
            checkHashContract($GLOBALS['namedStats'] === $namedStats
                && $GLOBALS['openedStats'] === $openedStats, 'Local metadata not verified.');
            $mode = DIRECTORY_SEPARATOR === '/' ? 'rbne' : 'rb';
            checkHashContract($GLOBALS['modes'] === [$mode, $mode], 'Wrong local open mode.');
            checkHashContract($GLOBALS['closes'] === 2, 'Owned descriptors not closed.');
            foreach ($GLOBALS['capabilities'] as $name => $count) {
                checkHashContract($count === 1, 'Capability validation not cached: ' . $name);
            }
            checkHashContract(($GLOBALS['capabilities']['fstat'] ?? 0) === 1, 'Local capability not checked.');
            checkHashContract(($GLOBALS['capabilities']['fread'] ?? 0) === 1, 'Read capability not checked.');
            checkHashContract($GLOBALS['requests'] !== [] && array_unique($GLOBALS['requests']) === [65536], 'Wrong read request size.');
        } else {
            $failure = null;
            try {
                $hasher->hashFile($path);
            } catch (FileHashFailedException $error) {
                $failure = $error;
            }
            checkHashContract($failure !== null, 'Expected a classified native hash failure: ' . $scenario);
            checkHashContract($failure->getCode() === 0, 'Wrong standalone exception metadata.');
            $beforeOpen = in_array($scenario, ['stat-false', 'stat-directory', 'stat-retry-false', 'stat-retry-directory'], true);
            $openFailure = in_array($scenario, ['open-false', 'open-warning', 'open-value-error'], true);
            checkHashContract($GLOBALS['opens'] === ($beforeOpen ? 0 : 1), 'Wrong open count.');
            checkHashContract($GLOBALS['closes'] === ($beforeOpen || $openFailure ? 0 : 1), 'Wrong descriptor cleanup count.');
            checkHashContract(($GLOBALS['reads'] > 0) === in_array($scenario, ['close-false', 'read-warning'], true), 'Read occurred at wrong stage.');
            if ($checkWarning) {
                $cause = $failure->getPrevious();
                checkHashContract($cause instanceof ErrorException && $cause->getCode() === 0
                    && $cause->getSeverity() === E_WARNING
                    && $cause->getFile() === __FILE__ && $cause->getLine() > 0
                    && $cause->getMessage() === $expectedMessage, 'Native diagnostic was lost.');
            } elseif ($scenario === 'open-value-error') {
                checkHashContract($failure->getPrevious() === $GLOBALS['valueError'], 'ValueError cause was lost.');
            } else {
                checkHashContract($failure->getPrevious() === null, 'Unexpected cause for a plain native false return.');
            }
        }

        checkHashContract($warnings === [], 'Native warning leaked into the caller.');
        $installed = set_error_handler(static fn (): bool => false);
        restore_error_handler();
        checkHashContract($installed === $handler, 'Caller diagnostic handler not restored.');
    } finally {
        restore_error_handler();
        if ($registered) {
            stream_wrapper_unregister($scheme);
        }
    }
    echo "Native hash return contracts verified.\n";
}
