<?php

declare(strict_types=1);

namespace Nongjing\Infrastructure;

use Nongjing\Domain\Charter;
use Nongjing\Domain\DomainException;

/**
 * 村（股份经济合作社）仓储。
 */
final class VillageRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed>|null $charterOverrides
     */
    public function create(string $name, ?array $charterOverrides = null): int
    {
        $charter = new Charter($charterOverrides);
        return $this->db->insert('villages', [
            'name' => $name,
            'charter_json' => json_encode($charter->all(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function requireRow(int $villageId): array
    {
        $row = $this->db->queryOne('SELECT * FROM villages WHERE id = ?', [$villageId]);
        if ($row === null) {
            throw new DomainException("村不存在：{$villageId}");
        }
        return $row;
    }

    public function charter(int $villageId): Charter
    {
        $row = $this->requireRow($villageId);
        /** @var array<string, mixed> $config */
        $config = json_decode((string) $row['charter_json'], true, 512, JSON_THROW_ON_ERROR);
        return new Charter($config);
    }

    public function baseDate(int $villageId): string
    {
        return (string) $this->charter($villageId)->get('solidification.base_date');
    }

    public function isFrozen(int $villageId): bool
    {
        return $this->requireRow($villageId)['frozen_at'] !== null;
    }

    public function markFrozen(int $villageId, string $frozenAt): void
    {
        $this->db->execute(
            'UPDATE villages SET frozen_at = ? WHERE id = ?',
            [$frozenAt, $villageId]
        );
    }

    /**
     * @param array<string, mixed> $patch 章程覆盖项（与现有章程深度合并）
     */
    public function updateCharter(int $villageId, array $patch): Charter
    {
        $row = $this->requireRow($villageId);
        /** @var array<string, mixed> $current */
        $current = json_decode((string) $row['charter_json'], true, 512, JSON_THROW_ON_ERROR);
        $merged = Charter::merge($current, $patch);
        $this->db->execute(
            'UPDATE villages SET charter_json = ? WHERE id = ?',
            [json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $villageId]
        );
        return new Charter($merged);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        return $this->db->query('SELECT id, name, frozen_at, created_at FROM villages ORDER BY id');
    }
}
