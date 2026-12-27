<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Database;

use PDO;
use RuntimeException;

final class MigrationRunner
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $migrationsDir,
    ) {
    }

    /**
     * @return list<string> Applied migration filenames in this run.
     */
    public function runPending(): array
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->ensureMigrationsTable($driver);

        $files = glob(rtrim($this->migrationsDir, '/\\') . DIRECTORY_SEPARATOR . '*.sql');
        if ($files === false) {
            throw new RuntimeException("Unable to read migrations directory: {$this->migrationsDir}");
        }
        sort($files, SORT_STRING);

        $applied = [];
        foreach ($files as $file) {
            $id = basename($file);
            $stmt = $this->pdo->prepare('SELECT 1 FROM schema_migrations WHERE id = :id');
            $stmt->execute(['id' => $id]);
            if ($stmt->fetchColumn() !== false) {
                continue;
            }

            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException("Unable to read migration file: {$file}");
            }

            if ($driver === 'sqlite') {
                $sql = self::translatePostgresToSqlite($sql);
            }

            $this->pdo->beginTransaction();
            try {
                foreach (self::splitStatements($sql) as $statement) {
                    $this->pdo->exec($statement);
                }

                $ins = $this->pdo->prepare('INSERT INTO schema_migrations (id) VALUES (:id)');
                $ins->execute(['id' => $id]);
                $this->pdo->commit();
                $applied[] = $id;
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw new RuntimeException("Migration {$id} failed: {$e->getMessage()}", 0, $e);
            }
        }

        return $applied;
    }

    private function ensureMigrationsTable(string $driver): void
    {
        if ($driver === 'sqlite') {
            $this->pdo->exec(
                "CREATE TABLE IF NOT EXISTS schema_migrations (id TEXT PRIMARY KEY, applied_at TEXT NOT NULL DEFAULT (datetime('now')))"
            );
        } else {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS schema_migrations (id TEXT PRIMARY KEY, applied_at TIMESTAMPTZ NOT NULL DEFAULT now())'
            );
        }
    }

    public static function translatePostgresToSqlite(string $sql): string
    {
        $replacements = [
            '/\bUUID\b/i' => 'TEXT',
            '/\bTIMESTAMPTZ\b/i' => 'TEXT',
            '/\bJSONB\b/i' => 'TEXT',
            '/\bNUMERIC\b/i' => 'REAL',
            '/\bDECIMAL\b/i' => 'REAL',
            '/\bBOOLEAN\b/i' => 'INTEGER',
            '/\bDEFAULT\s+now\(\)/i' => "DEFAULT (datetime('now'))",
        ];

        $translated = $sql;
        foreach ($replacements as $pattern => $replacement) {
            $translated = (string) preg_replace($pattern, $replacement, $translated);
        }

        return $translated;
    }

    /**
     * @return list<string>
     */
    private static function splitStatements(string $sql): array
    {
        $lines = preg_split('/\R/', $sql) ?: [];
        $cleanLines = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, '--')) {
                continue;
            }
            $cleanLines[] = $line;
        }
        $clean = implode("\n", $cleanLines);

        $parts = explode(';', $clean);
        $statements = [];
        foreach ($parts as $part) {
            $stmt = trim($part);
            if ($stmt !== '') {
                $statements[] = $stmt;
            }
        }

        return $statements;
    }
}
