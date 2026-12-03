<?php

declare(strict_types=1);

namespace Nongjing\Domain\Equity;

use Nongjing\Domain\Charter;
use Nongjing\Domain\DomainException;
use Nongjing\Domain\Membership\MembershipService;
use Nongjing\Domain\Membership\Person;
use Nongjing\Infrastructure\Database;
use Nongjing\Infrastructure\PersonRepository;
use Nongjing\Infrastructure\VillageRepository;

/**
 * 股权固化服务（"生不增、死不减"的落地）。
 *
 * 流程（对应农村集体产权制度改革的清人界定 → 折股量化 → 固化确权）：
 *  1. 以章程固化基准日为准，对全村人员做成员资格认定；
 *  2. 仅对认定为成员的人员计算人口股、农龄股；
 *  3. 建立股权台账并逐人记 INITIAL 流水；
 *  4. 标记村庄已固化。固化后新人新户不分配股权，成员死亡股权不注销、走继承。
 *
 * 固化是一次性操作：已固化的村重复执行会被拒绝，防止重复确权。
 */
final class SolidificationService
{
    public function __construct(
        private readonly Database $db,
        private readonly VillageRepository $villages,
        private readonly PersonRepository $persons,
        private readonly MembershipService $membership,
        private readonly ShareCalculator $calculator,
        private readonly ShareLedger $ledger
    ) {
    }

    /**
     * 固化预演：不落库，返回认定与折股明细供成员大会审议、公示。
     *
     * @return array{base_date: string, members: int, allocations: array<int, array<string, int>>, totals: array{population: int, farming: int, total: int}}
     */
    public function preview(int $villageId): array
    {
        $charter = $this->villages->charter($villageId);
        $baseDate = (string) $charter->get('solidification.base_date');

        // 预演也先跑一遍清人界定（仅追加认定留痕，不建账、不固化），
        // 保证 preview 可独立调用，且与 freeze 看到的成员集合完全一致
        $this->membership->determineAll($villageId, $baseDate);

        $members = $this->resolveMembers($villageId, $baseDate);
        $allocations = $this->calculator->calculateAll($members, $charter);

        return [
            'base_date' => $baseDate,
            'members' => count($members),
            'allocations' => $allocations,
            'totals' => $this->sumTotals($allocations),
        ];
    }

    /**
     * 执行固化（事务内完成，失败整体回滚）。
     *
     * @return array{base_date: string, members: int, totals: array<string, int>, transaction_nos: array<int, string>}
     */
    public function freeze(int $villageId): array
    {
        if ($this->villages->isFrozen($villageId)) {
            throw new DomainException('本村已完成股权固化，不能重复确权');
        }

        $charter = $this->villages->charter($villageId);
        $baseDate = (string) $charter->get('solidification.base_date');

        $this->db->beginTransaction();
        try {
            // 1. 清人界定（已认定过的会重新留一版痕迹，确保以本次固化口径为准）
            $this->membership->determineAll($villageId, $baseDate);

            // 2. 取基准日成员并折股量化
            $members = $this->resolveMembers($villageId, $baseDate);
            if ($members === []) {
                throw new DomainException('基准日时点无具备成员资格的人员，无法固化');
            }
            $allocations = $this->calculator->calculateAll($members, $charter);

            // 3. 开立零余额账户 + INITIAL 流水贷记初始股权
            $txNos = [];
            foreach ($allocations as $allocation) {
                $this->ledger->openBalance($villageId, $allocation['person_id']);
                $txNo = $this->ledger->nextTransactionNo('INIT', $villageId);
                $this->ledger->postTransaction([
                    'village_id' => $villageId,
                    'transaction_no' => $txNo,
                    'type' => 'INITIAL',
                    'to_person_id' => $allocation['person_id'],
                    'population_delta' => $allocation['population_shares'],
                    'farming_delta' => $allocation['farming_shares'],
                    'total_delta' => $allocation['total_shares'],
                    'remark' => "固化确权（基准日 {$baseDate}）",
                ]);
                $txNos[] = $txNo;
            }

            // 4. 标记固化
            $this->villages->markFrozen($villageId, $baseDate);
            $this->db->commit();

            return [
                'base_date' => $baseDate,
                'members' => count($members),
                'totals' => $this->sumTotals($allocations),
                'transaction_nos' => $txNos,
            ];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * 固化后新增人口（出生/迁入）的统一处理口径：不分配股权。
     * 由 API/CLI 在新增人员后调用本方法给出明确结论，避免误增。
     */
    public function assertNoIncrease(int $villageId): void
    {
        if (
            $this->villages->isFrozen($villageId) &&
            (bool) $this->villages->charter($villageId)->get('solidification.no_increase_after', true)
        ) {
            throw new DomainException(
                '股权已固化，按章程"生不增"：新增人口不分配股权，可作为户内共有权人或待下一轮调整'
            );
        }
    }

    /**
     * 取基准日时点成员。
     *
     * 注意：只能读取已留痕的认定结论，不得在此重入认定引擎——
     * freeze() 已先执行 determineAll()，重入会在同批人员上递归触发认定，
     * 造成成员重复归集、股权翻倍。没有认定记录的人员直接视为非成员，
     * 由调用方（preview/freeze）保证先认定后取数。
     *
     * @return array<int, Person>
     */
    private function resolveMembers(int $villageId, string $baseDate): array
    {
        $members = [];
        foreach ($this->persons->byVillage($villageId) as $person) {
            $record = $this->persons->latestDetermination($person->id, $baseDate);
            if ($record !== null && (bool) $record['is_member']) {
                $members[] = $person;
            }
        }
        return $members;
    }

    /**
     * @param array<int, array<string, int>> $allocations
     * @return array{population: int, farming: int, total: int}
     */
    private function sumTotals(array $allocations): array
    {
        $population = array_sum(array_column($allocations, 'population_shares'));
        $farming = array_sum(array_column($allocations, 'farming_shares'));
        $total = array_sum(array_column($allocations, 'total_shares'));
        return ['population' => $population, 'farming' => $farming, 'total' => $total];
    }
}
