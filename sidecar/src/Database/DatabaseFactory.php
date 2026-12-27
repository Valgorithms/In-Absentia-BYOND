<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Database;

use PDO;
use RuntimeException;

final class DatabaseFactory
{
    public static function connect(string $dsn, ?string $username = null, ?string $password = null): PDO
    {
        if (str_starts_with($dsn, 'sqlite:')) {
            $path = substr($dsn, strlen('sqlite:'));
            if ($path !== ':memory:' && !str_starts_with($path, 'file:')) {
                self::rejectSymlinks($path);
                $dir = dirname($path);
                if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
                    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
                        throw new RuntimeException("Unable to create SQLite directory: {$dir}");
                    }
                }
            }
        }

        $pdo = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
            if ($dsn !== 'sqlite::memory:') {
                $pdo->exec('PRAGMA journal_mode = WAL');
                $pdo->exec('PRAGMA synchronous = NORMAL');
            }
        }

        return $pdo;
    }

    public static function inMemorySqlite(): PDO
    {
        return self::connect('sqlite::memory:');
    }

    private static function rejectSymlinks(string $path): void
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new RuntimeException('SQLite path must not be empty or contain NUL bytes.');
        }

        $normalized = str_replace('\\', '/', $path);
        $cur = rtrim($normalized, '/');
        while ($cur !== '') {
            clearstatcache(true, $cur);
            if (is_link($cur)) {
                throw new RuntimeException("Refusing symlink path component: {$cur}");
            }
            $parent = dirname($cur);
            if ($parent === $cur || $parent === '.') {
                break;
            }
            $cur = $parent;
        }

        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            clearstatcache(true, $path . $suffix);
            if (is_link($path . $suffix)) {
                throw new RuntimeException("Refusing symlinked SQLite sidecar: {$path}{$suffix}");
            }
        }
    }
}
