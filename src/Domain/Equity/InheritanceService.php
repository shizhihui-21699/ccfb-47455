<?php

declare(strict_types=1);

namespace Nongjing\Domain\Equity;

use Nongjing\Domain\DomainException;
use Nongjing\Infrastructure\Database;
use Nongjing\Infrastructure\PersonRepository;
use Nongjing\Infrastructure\VillageRepository;

/**
 * 股权继承服务。
 *
 * 章程要点（可配置）：
 *  - 固化后成员死亡，股权不注销（"死不减"），由继承人继承收益权与份额；
 *  - heir_scope = member_only 时仅本组织成员可继承；
 *    family_first 时法定继承人范围可继承，但非本组织成员的继承人所持股权
 *    标记 restricted：只享分红收益权，不得表决、不得对外转让（部分章程允许内部转让）；
 *  - 遗嘱继承须已备案（will_registered）；
 *  - 多个继承人按份额拆分，调用方在 allocation 中给出每人受让股数，
 *    服务负责校验份额合计与被继承人遗产完全一致（不多不少）。
 */
final class InheritanceService
{
    public function __construct(
        private readonly Database $db,
        private readonly VillageRepository $villages,
        private readonly PersonRepository $persons,
        private readonly MembershipServiceGateway $membership,
        private readonly ShareLedger $ledger
    ) {
    }

    /**
     * 继承预演：校验规则并返回将发生的流水，不落库。
     *
     * @param array<int, array{heir_id: int, total_shares: int, will_registered?: bool}> $allocation
     * @return array<string, mixed>
     */
    public function preview(int $deceasedId, array $allocation): array
    {
        $deceased = $this->persons->requirePerson($deceasedId);
        $villageId = $deceased->villageId;
        $charter = $this->villages->charter($villageId);

        if (!$charter->get('inheritance.enabled', true)) {
            throw new DomainException('本村章程未开放股权继承');
        }
        if ($deceased->status !== 'deceased') {
            throw new DomainException('被继承人尚未登记死亡，不能办理继承', ['person_id' => $deceasedId]);
        }

        $estate = $this->ledger->requireBalance($deceasedId);
        $estateTotal = (int) $estate['total_shares'];
        $allocatedTotal = array_sum(array_column($allocation, 'total_shares'));
        if ($allocatedTotal !== $estateTotal) {
            throw new DomainException(
                '继承分配股数与遗产股权不一致，须全额继承且不得超额',
                ['estate_total' => $estateTotal, 'allocated_total' => $allocatedTotal]
            );
        }

        $heirScope = $charter->get('inheritance.heir_scope', 'family_first');
        $plan = [];
        foreach ($allocation as $line) {
            $heir = $this->persons->requirePerson((int) $line['heir_id']);
            if ($heir->villageId !== $villageId) {
                throw new DomainException('继承人必须与被继承人属同一集体经济组织', ['heir_id' => $heir->id]);
            }

            $heirIsMember = $this->membership->isMemberAtBaseDate($heir->id);
            if (!$heirIsMember && $heirScope === 'member_only') {
                throw new DomainException(
                    '本村章程规定仅本组织成员可继承股权',
                    ['heir_id' => $heir->id, 'heir_name' => $heir->name]
                );
            }

            $plan[] = [
                'heir_id' => $heir->id,
                'heir_name' => $heir->name,
                'heir_is_member' => $heirIsMember,
                'total_shares' => (int) $line['total_shares'],
                'will_registered' => (bool) ($line['will_registered'] ?? false),
                'restricted' => !$heirIsMember && (bool) $charter->get('inheritance.restrict_non_member', true),
            ];
        }

        return [
            'deceased_id' => $deceasedId,
            'deceased_name' => $deceased->name,
            'estate_total' => $estateTotal,
            'estate_population' => (int) $estate['population_shares'],
            'estate_farming' => (int) $estate['farming_shares'],
            'heir_scope' => $heirScope,
            'plan' => $plan,
        ];
    }

    /**
     * 正式办理继承：登记案件、按比例拆分人口股/农龄股、逐笔记流水。
     *
     * @param array<int, array{heir_id: int, total_shares: int, will_registered?: bool}> $allocation
     * @return array{case_ids: array<int, int>, transaction_nos: array<int, string>}
     */
    public function inherit(int $deceasedId, array $allocation, ?string $remark = null): array
    {
        $plan = $this->preview($deceasedId, $allocation);
        $deceased = $this->persons->requirePerson($deceasedId);
        $villageId = $deceased->villageId;
        $charter = $this->villages->charter($villageId);

        $this->db->beginTransaction();
        try {
            $caseIds = [];
            $txNos = [];
            foreach ($plan['plan'] as $line) {
                $ratio = $line['total_shares'] / $plan['estate_total'];
                // 按遗产比例拆分两类股权，最后一个继承人承接取整尾差，保证守恒
                $popDelta = (int) round($plan['estate_population'] * $ratio);
                $farmDelta = (int) round($plan['estate_farming'] * $ratio);

                // 非成员继承人在固化时没有股权账户，继承时自动开立（随后标记受限）
                if ($this->ledger->balance($line['heir_id']) === null) {
                    $this->ledger->openBalance($villageId, (int) $line['heir_id']);
                }

                $caseId = $this->db->insert('inheritance_cases', [
                    'village_id' => $villageId,
                    'deceased_id' => $deceasedId,
                    'heir_id' => $line['heir_id'],
                    'will_registered' => (int) $line['will_registered'],
                    'heir_is_member' => (int) $line['heir_is_member'],
                    'status' => 'approved',
                    'decided_at' => $charter->get('solidification.base_date'),
                    'remark' => $remark,
                ]);
                $caseIds[] = $caseId;

                $txNo = $this->ledger->nextTransactionNo('INH', $villageId);
                $this->ledger->postTransaction([
                    'village_id' => $villageId,
                    'transaction_no' => $txNo,
                    'type' => 'INHERIT',
                    'from_person_id' => $deceasedId,
                    'to_person_id' => $line['heir_id'],
                    'population_delta' => $popDelta,
                    'farming_delta' => $farmDelta,
                    'total_delta' => $line['total_shares'],
                    'related_case_id' => $caseId,
                    'remark' => $remark ?? "继承自 {$deceased->name}",
                ]);
                $txNos[] = $txNo;

                if ($line['restricted']) {
                    $this->ledger->setRestricted($line['heir_id'], true);
                }
            }

            // 尾差校正：保证被继承人余额归零、两类股分别守恒
            $this->reconcileEstate($deceasedId, $plan, $caseIds);

            $this->db->commit();
            return ['case_ids' => $caseIds, 'transaction_nos' => $txNos];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * 取整尾差校正：若按比例四舍五入后被继承人尚有余额，并入最后一名继承人。
     *
     * @param array<string, mixed> $plan
     * @param array<int, int> $caseIds
     */
    private function reconcileEstate(int $deceasedId, array $plan, array $caseIds): void
    {
        $left = $this->ledger->requireBalance($deceasedId);
        $leftPop = (int) $left['population_shares'];
        $leftFarm = (int) $left['farming_shares'];
        $leftTotal = (int) $left['total_shares'];
        if ($leftPop === 0 && $leftFarm === 0 && $leftTotal === 0) {
            return;
        }

        $lastHeir = $plan['plan'][array_key_last($plan['plan'])];
        $txNo = $this->ledger->nextTransactionNo('INH', $left['village_id']);
        $this->ledger->postTransaction([
            'village_id' => (int) $left['village_id'],
            'transaction_no' => $txNo,
            'type' => 'INHERIT_ADJUST',
            'from_person_id' => $deceasedId,
            'to_person_id' => $lastHeir['heir_id'],
            'population_delta' => $leftPop,
            'farming_delta' => $leftFarm,
            'total_delta' => $leftTotal,
            'related_case_id' => $caseIds[array_key_last($caseIds)],
            'remark' => '继承取整尾差校正',
        ]);
    }
}
