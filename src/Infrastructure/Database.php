<?php

declare(strict_types=1);

namespace Nongjing\Infrastructure;

use PDO;

/**
 * SQLite 持久化封装。生产环境可把 DSN 换成 MySQL/PostgreSQL，
 * 领域代码只依赖 PDO 预处理语句，不绑定具体数据库方言。
 */
final class Database
{
    private PDO $pdo;

    public function __construct(string $dsn)
    {
        $this->pdo = new PDO($dsn, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function query(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * @param array<string|int, mixed> $params
     * @return array<string, mixed>|null
     */
    public function queryOne(string $sql, array $params = []): ?array
    {
        $rows = $this->query($sql, $params);
        return $rows[0] ?? null;
    }

    /**
     * @param array<string|int, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * @param array<string|int, mixed> $params
     */
    public function insert(string $table, array $params): int
    {
        $columns = array_keys($params);
        $placeholders = array_map(static fn($c) => ':' . $c, $columns);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(',', $columns),
            implode(',', $placeholders)
        );
        $this->execute($sql, $params);
        return (int) $this->pdo->lastInsertId();
    }

    public function beginTransaction(): void
    {
        $this->pdo->beginTransaction();
    }

    public function commit(): void
    {
        $this->pdo->commit();
    }

    public function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /**
     * 建表（幂等）。
     */
    public function migrate(): void
    {
        $statements = [
            'CREATE TABLE IF NOT EXISTS villages (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                name            TEXT NOT NULL UNIQUE,
                charter_json    TEXT NOT NULL,
                frozen_at       TEXT,
                created_at      TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            'CREATE TABLE IF NOT EXISTS households (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id      INTEGER NOT NULL REFERENCES villages(id),
                household_no    TEXT NOT NULL,
                parent_household_id INTEGER REFERENCES households(id),
                status          TEXT NOT NULL DEFAULT "active",
                created_at      TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(village_id, household_no)
            )',
            'CREATE TABLE IF NOT EXISTS persons (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id      INTEGER NOT NULL REFERENCES villages(id),
                household_id    INTEGER NOT NULL REFERENCES households(id),
                name            TEXT NOT NULL,
                id_card         TEXT,
                gender          TEXT,
                birth_date      TEXT NOT NULL,
                relation        TEXT,
                hukou_status    TEXT NOT NULL DEFAULT "local",
                hukou_move_date TEXT,
                tags_json       TEXT NOT NULL DEFAULT "[]",
                spouse_id       INTEGER REFERENCES persons(id),
                has_land_contract INTEGER NOT NULL DEFAULT 1,
                collective_security INTEGER NOT NULL DEFAULT 1,
                external_shares INTEGER NOT NULL DEFAULT 0,
                legal_adoption_registered INTEGER NOT NULL DEFAULT 0,
                cohabitation_start_date TEXT,
                manual_approved INTEGER NOT NULL DEFAULT 0,
                status          TEXT NOT NULL DEFAULT "alive",
                death_date      TEXT,
                created_at      TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            'CREATE TABLE IF NOT EXISTS membership_determinations (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id      INTEGER NOT NULL REFERENCES villages(id),
                person_id       INTEGER NOT NULL REFERENCES persons(id),
                is_member       INTEGER NOT NULL,
                rule_code       TEXT NOT NULL,
                factors_json    TEXT NOT NULL,
                reason          TEXT NOT NULL,
                determined_at   TEXT NOT NULL
            )',
            'CREATE INDEX IF NOT EXISTS idx_determination_person_date
                ON membership_determinations(person_id, determined_at, id)',
            'CREATE TABLE IF NOT EXISTS share_balances (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id      INTEGER NOT NULL REFERENCES villages(id),
                person_id       INTEGER NOT NULL REFERENCES persons(id),
                population_shares INTEGER NOT NULL DEFAULT 0,
                farming_shares  INTEGER NOT NULL DEFAULT 0,
                total_shares    INTEGER NOT NULL DEFAULT 0,
                restricted      INTEGER NOT NULL DEFAULT 0,
                version         INTEGER NOT NULL DEFAULT 0,
                UNIQUE(person_id)
            )',
            'CREATE TABLE IF NOT EXISTS share_transactions (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id      INTEGER NOT NULL REFERENCES villages(id),
                transaction_no  TEXT NOT NULL UNIQUE,
                type            TEXT NOT NULL,
                person_id       INTEGER REFERENCES persons(id),
                from_person_id  INTEGER REFERENCES persons(id),
                to_person_id    INTEGER REFERENCES persons(id),
                from_household_id INTEGER REFERENCES households(id),
                to_household_id INTEGER REFERENCES households(id),
                population_delta INTEGER NOT NULL DEFAULT 0,
                farming_delta   INTEGER NOT NULL DEFAULT 0,
                total_delta     INTEGER NOT NULL DEFAULT 0,
                split_population_shares INTEGER NOT NULL DEFAULT 0,
                split_farming_shares    INTEGER NOT NULL DEFAULT 0,
                split_total_shares      INTEGER NOT NULL DEFAULT 0,
                status          TEXT NOT NULL DEFAULT "approved",
                related_case_id INTEGER,
                remark          TEXT,
                created_at      TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            'CREATE TABLE IF NOT EXISTS inheritance_cases (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id      INTEGER NOT NULL REFERENCES villages(id),
                deceased_id     INTEGER NOT NULL REFERENCES persons(id),
                heir_id         INTEGER NOT NULL REFERENCES persons(id),
                will_registered INTEGER NOT NULL DEFAULT 0,
                heir_is_member  INTEGER NOT NULL DEFAULT 1,
                status          TEXT NOT NULL DEFAULT "pending",
                decided_at      TEXT,
                remark          TEXT,
                created_at      TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            'CREATE TABLE IF NOT EXISTS transfer_requests (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id      INTEGER NOT NULL REFERENCES villages(id),
                from_person_id  INTEGER NOT NULL REFERENCES persons(id),
                to_person_id    INTEGER NOT NULL REFERENCES persons(id),
                total_shares    INTEGER NOT NULL,
                status          TEXT NOT NULL DEFAULT "pending",
                decided_at      TEXT,
                remark          TEXT,
                created_at      TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
            'CREATE TABLE IF NOT EXISTS household_split_requests (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                village_id      INTEGER NOT NULL REFERENCES villages(id),
                old_household_id INTEGER NOT NULL REFERENCES households(id),
                new_household_id INTEGER NOT NULL REFERENCES households(id),
                method          TEXT NOT NULL,
                allocation_json TEXT NOT NULL,
                status          TEXT NOT NULL DEFAULT "pending",
                decided_at      TEXT,
                remark          TEXT,
                created_at      TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        ];

        foreach ($statements as $statement) {
            $this->pdo->exec($statement);
        }
    }
}
