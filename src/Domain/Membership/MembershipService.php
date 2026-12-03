<?php

declare(strict_types=1);

namespace Nongjing\Domain\Membership;

use Nongjing\Infrastructure\Database;
use Nongjing\Infrastructure\PersonRepository;
use Nongjing\Infrastructure\VillageRepository;

/**
 * 成员资格认定应用服务：
 *  - 单人认定 / 全村批量认定
 *  - 认定结论与因子快照持久化（公示、异议复核、审计留痕）
 *  - 固化基准日时点成员查询
 */
final class MembershipService
{
    private MembershipEngine $engine;

    public function __construct(
        private readonly Database $db,
        private readonly VillageRepository $villages,
        private readonly PersonRepository $persons
    ) {
        $this->engine = new MembershipEngine();
    }

    /**
     * 认定单个人员并留痕。
     *
     * @return array<string, mixed> 认定记录
     */
    public function determine(int $personId, ?string $determinedAt = null): array
    {
        $person = $this->persons->requirePerson($personId);
        $charter = $this->villages->charter($person->villageId);
        $at = $determinedAt ?? $charter->get('solidification.base_date');

        $context = new RuleContext(
            fn(int $id): ?Person => $this->persons->findPerson($id),
            function (int $id) use ($at): bool {
                $record = $this->persons->latestDetermination($id, (string) $at);
                if ($record !== null) {
                    return (bool) $record['is_member'];
                }
                // 配偶尚未认定时即时认定（例如入赘与配偶同批导入）
                $spouse = $this->persons->findPerson($id);
                if ($spouse === null) {
                    return false;
                }
                return $this->determine($id, (string) $at)['is_member'];
            }
        );

        $result = $this->engine->determine($person, $charter, $context);

        $id = $this->db->insert('membership_determinations', [
            'village_id' => $person->villageId,
            'person_id' => $person->id,
            'is_member' => (int) $result->isMember,
            'rule_code' => $result->ruleCode,
            'factors_json' => json_encode($result->factors, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'reason' => $result->reason,
            'determined_at' => $at,
        ]);

        return [
            'id' => $id,
            'person_id' => $person->id,
            'person_name' => $person->name,
            'is_member' => $result->isMember,
            'rule_code' => $result->ruleCode,
            'factors' => $result->factors,
            'reason' => $result->reason,
            'determined_at' => $at,
        ];
    }

    /**
     * 全村批量认定（固化确权前的清人界定环节）。
     *
     * @return array{members: int, non_members: int, items: array<int, array<string, mixed>>}
     */
    public function determineAll(int $villageId, ?string $determinedAt = null): array
    {
        $items = [];
        $members = 0;
        $nonMembers = 0;
        foreach ($this->persons->byVillage($villageId) as $person) {
            $item = $this->determine($person->id, $determinedAt);
            $items[] = $item;
            $item['is_member'] ? $members++ : $nonMembers++;
        }
        return ['members' => $members, 'non_members' => $nonMembers, 'items' => $items];
    }

    public function isMemberAtBaseDate(int $personId): bool
    {
        $person = $this->persons->requirePerson($personId);
        $baseDate = $this->villages->baseDate($person->villageId);
        $record = $this->persons->latestDetermination($personId, $baseDate);
        if ($record === null) {
            $record = $this->determine($personId, $baseDate);
            return (bool) $record['is_member'];
        }
        return (bool) $record['is_member'];
    }

    /**
     * 基准日时点成员名单（公示用）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function memberRoster(int $villageId): array
    {
        $baseDate = $this->villages->baseDate($villageId);
        return $this->db->query(
            'SELECT d.person_id, p.name, p.household_id, d.rule_code, d.factors_json, d.reason
             FROM membership_determinations d
             JOIN persons p ON p.id = d.person_id
             WHERE d.village_id = ? AND d.is_member = 1
               AND d.id = (
                   SELECT id FROM membership_determinations d2
                   WHERE d2.person_id = d.person_id AND d2.determined_at <= ?
                   ORDER BY d2.determined_at DESC, d2.id DESC LIMIT 1
               )
             ORDER BY p.household_id, p.id',
            [$villageId, $baseDate]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function determinations(int $personId): array
    {
        $rows = $this->db->query(
            'SELECT * FROM membership_determinations WHERE person_id = ? ORDER BY id DESC',
            [$personId]
        );
        foreach ($rows as &$row) {
            $row['factors'] = json_decode((string) $row['factors_json'], true, 512, JSON_THROW_ON_ERROR);
            unset($row['factors_json']);
        }
        return $rows;
    }
}
