<?php

declare(strict_types=1);

namespace Nongjing\Domain\Equity;

use Nongjing\Domain\Charter;
use Nongjing\Domain\DomainException;
use Nongjing\Infrastructure\Database;
use Nongjing\Infrastructure\PersonRepository;
use Nongjing\Infrastructure\VillageRepository;

/**
 * 一户内分户拆股服务。
 *
 * 背景：股权固化到"人"、以"户"发证（股权证/成员证），户内子辈成家分立新户时，
 * 需要把原户股权拆到新户，个人名下持股总量不变，只变更户归属与户内分布。
 *
 * 三种章程可选方式（household_split.method）：
 *  - follow_person 按人头随人走（常见默认）：
 *      迁入新户成员的个人股权整体带到新户，留在原户成员的股权不动；
 *  - declaration 协商申报：
 *      户内全体成员签字确认 allocation，逐人指定拆入新户的股数，服务校验守恒；
 *  - auto_equal 均分兜底：
 *      不申报时按新户户内人口均分原户划出的股权。
 *
 * 全程只产生户间划转流水（HOUSEHOLD_SPLIT），个人余额合计严格守恒。
 */
final class HouseholdSplitService
{
    public function __construct(
        private readonly Database $db,
        private readonly VillageRepository $villages,
        private readonly PersonRepository $persons,
        private readonly ShareLedger $ledger
    ) {
    }

    /**
     * 分户预演。
     *
     * @param array<int, int> $movingPersonIds 迁入新户的成员ID
     * @param array<int, array{person_id: int, population_shares: int, farming_shares: int}>|null $declaration
     *        declaration 方式下的户内协商申报
     * @return array<string, mixed>
     */
    public function preview(int $oldHouseholdId, int $newHouseholdId,
                            array $movingPersonIds, ?array $declaration = null): array
    {
        $old = $this->persons->requireHousehold($oldHouseholdId);
        $new = $this->persons->requireHousehold($newHouseholdId);
        $villageId = (int) $old['village_id'];
        $this->assertSameVillage($old, $new);

        $charter = $this->villages->charter($villageId);
        $method = $declaration !== null
            ? 'declaration'
            : (string) $charter->get('household_split.method', 'follow_person');

        $movingPersons = $this->resolveMovingPersons($villageId, $oldHouseholdId, $movingPersonIds);
        $oldHouseholdTotal = $this->householdTotal($oldHouseholdId);
        if ($oldHouseholdTotal['total'] === 0) {
            throw new DomainException('原户无股权，无需分户拆股');
        }

        $plan = match ($method) {
            'follow_person' => $this->planFollowPerson($movingPersons),
            'declaration' => $this->planDeclaration($movingPersons, $declaration, $oldHouseholdTotal),
            'auto_equal' => $this->planAutoEqual($movingPersons, $oldHouseholdTotal),
            default => throw new DomainException("不支持的分户拆股方式：{$method}"),
        };

        $this->assertConservation($plan, $oldHouseholdTotal, $method);

        return [
            'method' => $method,
            'old_household_id' => $oldHouseholdId,
            'new_household_id' => $newHouseholdId,
            'old_household_total' => $oldHouseholdTotal,
            'moving' => $movingPersonIds,
            'plan' => $plan,
        ];
    }

    /**
     * 正式办理分户：登记申请（须审批时 pending），通过后划转股权并迁移人员户籍关系。
     *
     * @param array<int, int> $movingPersonIds
     * @param array<int, array<string, int>>|null $declaration
     * @return array{request_id: int|null, status: string, transaction_nos: array<int, string>}
     */
    public function split(int $oldHouseholdId, int $newHouseholdId,
                          array $movingPersonIds, ?array $declaration = null,
                          ?string $remark = null): array
    {
        $preview = $this->preview($oldHouseholdId, $newHouseholdId, $movingPersonIds, $declaration);
        $villageId = (int) $this->persons->requireHousehold($oldHouseholdId)['village_id'];
        $charter = $this->villages->charter($villageId);

        if ($charter->get('household_split.require_approval', true)) {
            $requestId = $this->db->insert('household_split_requests', [
                'village_id' => $villageId,
                'old_household_id' => $oldHouseholdId,
                'new_household_id' => $newHouseholdId,
                'method' => $preview['method'],
                'allocation_json' => json_encode($preview['plan'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'remark' => $remark,
            ]);
            return ['request_id' => $requestId, 'status' => 'pending', 'transaction_nos' => []];
        }

        $txNos = $this->executeSplit($villageId, $oldHouseholdId, $newHouseholdId,
            $movingPersonIds, $preview['plan'], null, $remark);
        return ['request_id' => null, 'status' => 'approved', 'transaction_nos' => $txNos];
    }

    /**
     * 审批分户申请。
     *
     * @return array<string, mixed>
     */
    public function approve(int $requestId, bool $pass, ?string $remark = null): array
    {
        $request = $this->db->queryOne('SELECT * FROM household_split_requests WHERE id = ?', [$requestId]);
        if ($request === null) {
            throw new DomainException("分户申请不存在：{$requestId}");
        }
        if ($request['status'] !== 'pending') {
            throw new DomainException('该分户申请已处理，不能重复审批');
        }

        if (!$pass) {
            $this->db->execute(
                "UPDATE household_split_requests SET status = 'rejected', decided_at = datetime('now'), remark = ? WHERE id = ?",
                [$remark, $requestId]
            );
            return ['request_id' => $requestId, 'status' => 'rejected'];
        }

        /** @var array<int, array<string, int>> $plan */
        $plan = json_decode((string) $request['allocation_json'], true, 512, JSON_THROW_ON_ERROR);
        $movingPersonIds = array_column($plan, 'person_id');

        $txNos = $this->executeSplit(
            (int) $request['village_id'],
            (int) $request['old_household_id'],
            (int) $request['new_household_id'],
            $movingPersonIds,
            $plan,
            $requestId,
            $remark ?? $request['remark']
        );

        $this->db->execute(
            "UPDATE household_split_requests SET status = 'approved', decided_at = datetime('now') WHERE id = ?",
            [$requestId]
        );

        return ['request_id' => $requestId, 'status' => 'approved', 'transaction_nos' => $txNos];
    }

    // ---- 三种拆股方式 ----------------------------------------------------

    /**
     * 随人走：迁出人员个人名下股权整体带入新户。
     *
     * @param array<int, \Nongjing\Domain\Membership\Person> $moving
     * @return array<int, array<string, int>>
     */
    private function planFollowPerson(array $moving): array
    {
        $plan = [];
        foreach ($moving as $person) {
            $balance = $this->ledger->requireBalance($person->id);
            $plan[] = [
                'person_id' => $person->id,
                'population_shares' => (int) $balance['population_shares'],
                'farming_shares' => (int) $balance['farming_shares'],
                'total_shares' => (int) $balance['total_shares'],
            ];
        }
        return $plan;
    }

    /**
     * 协商申报：逐人申报拆入新户的股数，不得超过本人持股，汇总不得超过原户总额。
     *
     * @param array<int, \Nongjing\Domain\Membership\Person> $moving
     * @param array<int, array<string, int>> $declaration
     * @param array{population: int, farming: int, total: int} $oldTotal
     * @return array<int, array<string, int>>
     */
    private function planDeclaration(array $moving, ?array $declaration, array $oldTotal): array
    {
        if ($declaration === null || $declaration === []) {
            throw new DomainException('申报方式须提供户内协商分配明细');
        }

        $movingIds = array_map(static fn($p) => $p->id, $moving);
        $plan = [];
        foreach ($declaration as $line) {
            $personId = (int) $line['person_id'];
            if (!in_array($personId, $movingIds, true)) {
                throw new DomainException("申报人员不在分户迁移名单内：{$personId}");
            }
            $balance = $this->ledger->requireBalance($personId);
            $pop = (int) $line['population_shares'];
            $farm = (int) $line['farming_shares'];
            if ($pop < 0 || $farm < 0) {
                throw new DomainException('申报股数不能为负');
            }
            if ($pop > (int) $balance['population_shares'] || $farm > (int) $balance['farming_shares']) {
                throw new DomainException('申报拆出股数超过本人持股', ['person_id' => $personId]);
            }
            $plan[] = [
                'person_id' => $personId,
                'population_shares' => $pop,
                'farming_shares' => $farm,
                'total_shares' => $pop + $farm,
            ];
        }
        return $plan;
    }

    /**
     * 均分兜底：原户划出的股权按迁移人数均分（最大余数法，尾差挂最后一人）。
     *
     * @param array<int, \Nongjing\Domain\Membership\Person> $moving
     * @param array{population: int, farming: int, total: int} $oldTotal
     * @return array<int, array<string, int>>
     */
    private function planAutoEqual(array $moving, array $oldTotal): array
    {
        $count = count($moving);
        $popBase = intdiv($oldTotal['population'], $count);
        $farmBase = intdiv($oldTotal['farming'], $count);
        $popRemainder = $oldTotal['population'] % $count;
        $farmRemainder = $oldTotal['farming'] % $count;

        $plan = [];
        $i = 0;
        foreach ($moving as $person) {
            $pop = $popBase + ($i < $popRemainder ? 1 : 0);
            $farm = $farmBase + ($i < $farmRemainder ? 1 : 0);

            // 不能超过本人实际持股（户内持股不均时），超出部分留给原户
            $balance = $this->ledger->requireBalance($person->id);
            $pop = min($pop, (int) $balance['population_shares']);
            $farm = min($farm, (int) $balance['farming_shares']);

            $plan[] = [
                'person_id' => $person->id,
                'population_shares' => $pop,
                'farming_shares' => $farm,
                'total_shares' => $pop + $farm,
            ];
            $i++;
        }
        return $plan;
    }

    // ---- 公共校验与执行 --------------------------------------------------

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     */
    private function assertSameVillage(array $old, array $new): void
    {
        if ((int) $old['village_id'] !== (int) $new['village_id']) {
            throw new DomainException('分户必须在同一集体经济组织内部办理');
        }
        if ((int) $new['parent_household_id'] !== (int) $old['id']) {
            throw new DomainException('新户须挂靠原户（parent_household_id 指向原户）');
        }
    }

    /**
     * @param array<int, int> $movingPersonIds
     * @return array<int, \Nongjing\Domain\Membership\Person>
     */
    private function resolveMovingPersons(int $villageId, int $oldHouseholdId, array $movingPersonIds): array
    {
        if ($movingPersonIds === []) {
            throw new DomainException('分户迁移人员名单不能为空');
        }
        $result = [];
        foreach (array_unique($movingPersonIds) as $personId) {
            $person = $this->persons->requirePerson((int) $personId);
            if ($person->villageId !== $villageId || $person->householdId !== $oldHouseholdId) {
                throw new DomainException("人员不属于原户，不能随本次分户迁出：{$personId}");
            }
            $result[] = $person;
        }
        return $result;
    }

    /**
     * @return array{population: int, farming: int, total: int}
     */
    private function householdTotal(int $householdId): array
    {
        $row = $this->db->queryOne(
            'SELECT COALESCE(SUM(b.population_shares),0) AS pop,
                    COALESCE(SUM(b.farming_shares),0) AS farm,
                    COALESCE(SUM(b.total_shares),0) AS total
             FROM share_balances b JOIN persons p ON p.id = b.person_id
             WHERE p.household_id = ?',
            [$householdId]
        );
        return [
            'population' => (int) $row['pop'],
            'farming' => (int) $row['farm'],
            'total' => (int) $row['total'],
        ];
    }

    /**
     * 守恒校验：拆出合计不得超过原户持股；个人维度不得超过本人持股。
     *
     * @param array<int, array<string, int>> $plan
     * @param array{population: int, farming: int, total: int} $oldTotal
     */
    private function assertConservation(array $plan, array $oldTotal, string $method): void
    {
        $sumPop = array_sum(array_column($plan, 'population_shares'));
        $sumFarm = array_sum(array_column($plan, 'farming_shares'));
        $sumTotal = array_sum(array_column($plan, 'total_shares'));

        if ($sumPop > $oldTotal['population'] || $sumFarm > $oldTotal['farming']
            || $sumTotal > $oldTotal['total']) {
            throw new DomainException('分户拆股总数超过原户持股，违反股权守恒', [
                'plan_total' => $sumTotal,
                'household_total' => $oldTotal['total'],
            ]);
        }
    }

    /**
     * @param array<int, array<string, int>> $plan
     * @return array<int, string>
     */
    private function executeSplit(int $villageId, int $oldHouseholdId, int $newHouseholdId,
                                  array $movingPersonIds, array $plan,
                                  ?int $requestId, ?string $remark): array
    {
        $this->db->beginTransaction();
        try {
            $txNos = [];
            foreach ($plan as $line) {
                if ($line['total_shares'] === 0) {
                    continue;
                }
                $txNo = $this->ledger->nextTransactionNo('SPL', $villageId);
                // 分户：持有人不变（from/to 同一人），个人余额 delta 为 0；
                // 随户划转的股数记入 split_* 字段，作为户维度台账的变动依据
                $this->ledger->postTransaction([
                    'village_id' => $villageId,
                    'transaction_no' => $txNo,
                    'type' => 'HOUSEHOLD_SPLIT',
                    'from_person_id' => $line['person_id'],
                    'to_person_id' => $line['person_id'],
                    'from_household_id' => $oldHouseholdId,
                    'to_household_id' => $newHouseholdId,
                    'population_delta' => 0,
                    'farming_delta' => 0,
                    'total_delta' => 0,
                    'split_population_shares' => $line['population_shares'],
                    'split_farming_shares' => $line['farming_shares'],
                    'split_total_shares' => $line['total_shares'],
                    'related_case_id' => $requestId,
                    'remark' => ($remark ?? '分户拆股')
                        . sprintf('（人口股 %d、农龄股 %d 划入新户）',
                            $line['population_shares'], $line['farming_shares']),
                ]);
                $txNos[] = $txNo;
            }

            // 迁移人员户归属
            foreach ($movingPersonIds as $personId) {
                $this->persons->moveHousehold((int) $personId, $newHouseholdId);
            }

            $this->db->commit();
            return $txNos;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
