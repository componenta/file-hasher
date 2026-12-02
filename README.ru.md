# Componenta File Hasher

Контракт и стандартная реализация для хэширования файлов.

Пакет нужен, когда сервис должен хэшировать файл по имени и получать файловые исключения для невалидных путей.

## Установка

```bash
composer require componenta/file-hasher
```

## Использование

```php
use Componenta\Stdlib\FileHasher;

$hasher = new FileHasher('sha256');

$hash = $hasher->hashFile(__DIR__ . '/document.pdf');
$sha1 = $hasher->withAlgorithm('sha1');
```

`FileHasher` открывает выбранный алгоритм для чтения:

```php
$hasher->algorithm; // sha256
```

`withAlgorithm()` возвращает новый immutable-экземпляр.

`hashFile()` возвращает хэш в нижнем регистре hex из байтов, прочитанных потоковым механизмом PHP. Для хэша фиксированной версии файла вызывающая сторона координирует запись. Неподдерживаемый алгоритм вызывает нативный `ValueError` во время хэширования после проверки пути.

## Контракт

```php
interface FileHasherInterface
{
    public function hashFile(string $filename): string;
}
```

## Исключения

Все исключения пакета названы с префиксом `File*` и реализуют `FileHasherExceptionInterface`.

| Исключение | Когда выбрасывается |
|---|---|
| `FileNotFoundException` | Путь не существует. |
| `FileNotReadableException` | Путь существует, но не является читаемым обычным файлом. |
| `FileHashFailedException` | PHP не смог вычислить хэш файла. |

## Связанные пакеты

| Пакет | Зачем нужен здесь |
|---|---|
| `componenta/hasher` | Хэширует строки и PSR-7 stream. |
| `componenta/password` | Хэширует пароли через специальный password API PHP. |
