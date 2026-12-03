<?php

declare(strict_types=1);

namespace Nongjing\Infrastructure;

use Nongjing\Domain\DomainException;
use Nongjing\Domain\Membership\Person;

/**
 * 户与人员仓储。
 */
final class PersonRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function createHousehold(int $villageId, string $householdNo, ?int $parentId = null): int
    {
        return $this->db->insert('households', [
            'village_id' => $villageId,
            'household_no' => $householdNo,
            'parent_household_id' => $parentId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function requireHousehold(int $householdId): array
    {
        $row = $this->db->queryOne('SELECT * FROM households WHERE id = ?', [$householdId]);
        if ($row === null) {
            throw new DomainException("户不存在：{$householdId}");
        }
        return $row;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createPerson(int $villageId, int $householdId, array $data): int
    {
        $this->requireHousehold($householdId);

        // 领域硬规则：固化后"生不增"，新增人口可建档但不得再分配股权
        $village = $this->db->queryOne('SELECT frozen_at, charter_json FROM villages WHERE id = ?', [$villageId]);
        if ($village !== null && $village['frozen_at'] !== null) {
            /** @var array<string, mixed> $charter */
            $charter = json_decode((string) $village['charter_json'], true, 512, JSON_THROW_ON_ERROR);
            if (($charter['solidification']['no_increase_after'] ?? true) === true) {
                throw new DomainException(
                    '股权已固化，按章程"生不增"：新增人口不分配股权，可登记为户内人员待下一轮调整'
                );
            }
        }

        $tags = $data['tags'] ?? [];

        $params = [
            'village_id' => $villageId,
            'household_id' => $householdId,
            'name' => (string) $data['name'],
            'id_card' => $data['id_card'] ?? null,
            'gender' => $data['gender'] ?? null,
            'birth_date' => (string) $data['birth_date'],
            'relation' => $data['relation'] ?? null,
            'hukou_status' => (string) ($data['hukou_status'] ?? 'local'),
            'hukou_move_date' => $data['hukou_move_date'] ?? null,
            'tags_json' => json_encode($tags, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'spouse_id' => $data['spouse_id'] ?? null,
            'has_land_contract' => (int) ($data['has_land_contract'] ?? true),
            'collective_security' => (int) ($data['collective_security'] ?? true),
            'external_shares' => (int) ($data['external_shares'] ?? false),
            'legal_adoption_registered' => (int) ($data['legal_adoption_registered'] ?? false),
            'cohabitation_start_date' => $data['cohabitation_start_date'] ?? null,
            'manual_approved' => (int) ($data['manual_approved'] ?? false),
            'status' => (string) ($data['status'] ?? 'alive'),
            'death_date' => $data['death_date'] ?? null,
        ];

        return $this->db->insert('persons', $params);
    }

    public function findPerson(int $personId): ?Person
    {
        $row = $this->db->queryOne('SELECT * FROM persons WHERE id = ?', [$personId]);
        return $row === null ? null : Person::fromRow($row);
    }

    public function requirePerson(int $personId): Person
    {
        $person = $this->findPerson($personId);
        if ($person === null) {
            throw new DomainException("人员不存在：{$personId}");
        }
        return $person;
    }

    /**
     * @return array<int, Person>
     */
    public function byVillage(int $villageId): array
    {
        $rows = $this->db->query('SELECT * FROM persons WHERE village_id = ? ORDER BY id', [$villageId]);
        return array_map(Person::fromRow(...), $rows);
    }

    /**
     * @return array<int, Person>
     */
    public function byHousehold(int $householdId): array
    {
        $rows = $this->db->query('SELECT * FROM persons WHERE household_id = ? ORDER BY id', [$householdId]);
        return array_map(Person::fromRow(...), $rows);
    }

    public function markDeceased(int $personId, string $deathDate): void
    {
        $this->db->execute(
            "UPDATE persons SET status = 'deceased', death_date = ? WHERE id = ?",
            [$deathDate, $personId]
        );
    }

    public function moveHousehold(int $personId, int $newHouseholdId): void
    {
        $this->db->execute(
            'UPDATE persons SET household_id = ? WHERE id = ?',
            [$newHouseholdId, $personId]
        );
    }

    /**
     * 取该人员在固化基准日时点的最新一条认定结论。
     */
    public function latestDetermination(int $personId, string $atDate): ?array
    {
        return $this->db->queryOne(
            'SELECT * FROM membership_determinations
             WHERE person_id = ? AND determined_at <= ?
             ORDER BY determined_at DESC, id DESC LIMIT 1',
            [$personId, $atDate]
        );
    }
}
