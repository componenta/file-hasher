# Componenta File Hasher

File hashing contract and default implementation.

Use this package when a service needs to hash a file by filename and receive file-specific exceptions for invalid paths.

## Installation

```bash
composer require componenta/file-hasher
```

## Usage

```php
use Componenta\Stdlib\FileHasher;

$hasher = new FileHasher('sha256');

$hash = $hasher->hashFile(__DIR__ . '/document.pdf');
$sha1 = $hasher->withAlgorithm('sha1');
```

`FileHasher` exposes the selected algorithm as read-only public state:

```php
$hasher->algorithm; // sha256
```

`withAlgorithm()` returns a new immutable instance.

`hashFile()` returns the lower-case hexadecimal digest of all bytes read through a single opened stream. Reading proceeds in bounded blocks; a failed read or empty read before EOF raises `FileHashFailedException` rather than returning a prefix digest. The owned stream is closed on success or failure. If both hashing and closing fail, `FileHashFailedException::$hashFailure` retains the primary failure and `getPrevious()` retains the cleanup failure. Required native functions are checked before opening a file or installing a temporary warning handler. Native diagnostics are translated to `FileHashFailedException`, with the cause preserved. Custom wrapper and filter callbacks must not suspend in a native call or leave changes to PHP's error-handler stack. Local paths require a usable native device/inode identity. A zero identifier is retried once on the same named path or opened descriptor; a still-unavailable identifier fails before reading. This can reject filesystems without reliable identifiers, including truncated zero identifiers on narrow PHP builds. Custom wrappers remain governed by their own metadata contract. These checks are not an authorization boundary. Supported custom wrappers must implement honest read and EOF semantics. The caller coordinates writes when the digest must describe a stable file. Unsupported algorithms raise PHP's `ValueError` during hashing after the path check.

## Contract

```php
interface FileHasherInterface
{
    public function hashFile(string $filename): string;
}
```

## Exceptions

All package exceptions are named with a `File*` prefix and implement `FileHasherExceptionInterface`.

| Exception | When it is thrown |
|---|---|
| `FileNotFoundException` | The path does not exist. |
| `FileNotReadableException` | The path exists but is not a readable regular file. |
| `FileHashFailedException` | PHP failed to compute the file hash. |

## Related Packages

| Package | Why it matters here |
|---|---|
| `componenta/hasher` | Hashes strings and PSR-7 streams. |
| `componenta/password` | Hashes passwords with PHP's dedicated password API. |

Native local descriptors are opened close-on-exec on POSIX. Custom wrappers remain responsible for their own underlying descriptors.

## Benchmarks

Run `php benchmarks/hash.php` after installing the development dependencies. The script compares checked streaming hashing against native `hash_file()` using identical bytes and algorithms, verifies every digest, alternates measurement order and reports median microseconds across seven rounds. Pass the path to another checkout as the first argument to measure that version under the same PHP configuration. Native `hash_file()` is a performance reference, not a substitute for the checked read/EOF contract.

Each operation invalidates PHP's stat cache before validating its path, including the metadata cached from custom stream wrappers. Native local paths also clear the realpath cache. This does not invalidate a custom wrapper's own caches or eliminate concurrent changes.

## Process-aware quality gates

Linux CI enforces 90% full-source coverage with Xdebug and Python 3 (`composer coverage:processes`). The report merges actual child hits with Pest's complete executable-line denominator. The separate physical mutation audit uses Infection's default-profile AST mutants and the full Pest suite, including native-fault subprocesses. Only actual JUnit failures count as kills; invalid mutations, timeouts and infrastructure failures remain in the denominator. Windows re-evaluates Linux survivors. The strict combined floor is 90%. To run locally, install the generator in a development checkout (`composer config allow-plugins.infection/extension-installer true`, `composer require --dev infection/infection:^0.35.14`) and execute `composer mutation` on Linux with Xdebug and Python 3.
