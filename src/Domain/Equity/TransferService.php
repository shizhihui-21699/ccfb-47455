<?php

declare(strict_types=1);

namespace Nongjing\Domain\Equity;

use Nongjing\Domain\DomainException;
use Nongjing\Infrastructure\Database;
use Nongjing\Infrastructure\PersonRepository;
use Nongjing\Infrastructure\VillageRepository;

/**
 * 股权内部转让服务。
 *
 * 章程约束（可配置）：
 *  - internal_only：仅允许本集体经济组织内部转让，不得到本组织之外；
 *  - transferee_must_be_member：受让人须为基准日成员；
 *  - 受限股权（非成员继承所得，restricted=1）不得转让（章程可另行放开）；
 *  - max_holding_ratio：受让人持股比例上限，防止股权集中；
 *  - require_approval：转让须审批，先登记 pending 申请，批准后才记流水。
 *
 * 转让的是整份额（人口股+农龄股按出让人两股结构同比例划转）。
 */
final class TransferService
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
     * 发起转让申请。需审批时落 pending 记录，免审批时直接成交。
     *
     * @return array{request_id: int|null, transaction_no: string|null, status: string}
     */
    public function request(int $fromPersonId, int $toPersonId, int $totalShares, ?string $remark = null): array
    {
        $from = $this->persons->requirePerson($fromPersonId);
        $to = $this->persons->requirePerson($toPersonId);
        $villageId = $from->villageId;
        $charter = $this->villages->charter($villageId);

        $this->guard($charter, $from, $to, $totalShares);

        if (!$charter->get('transfer.require_approval', true)) {
            $txNo = $this->execute($fromPersonId, $toPersonId, $totalShares, null, $remark);
            return ['request_id' => null, 'transaction_no' => $txNo, 'status' => 'approved'];
        }

        $requestId = $this->db->insert('transfer_requests', [
            'village_id' => $villageId,
            'from_person_id' => $fromPersonId,
            'to_person_id' => $toPersonId,
            'total_shares' => $totalShares,
            'status' => 'pending',
            'remark' => $remark,
        ]);

        return ['request_id' => $requestId, 'transaction_no' => null, 'status' => 'pending'];
    }

    /**
     * 审批转让申请。
     */
    public function approve(int $requestId, bool $pass, ?string $remark = null): array
    {
        $request = $this->db->queryOne('SELECT * FROM transfer_requests WHERE id = ?', [$requestId]);
        if ($request === null) {
            throw new DomainException("转让申请不存在：{$requestId}");
        }
        if ($request['status'] !== 'pending') {
            throw new DomainException('该申请已处理，不能重复审批', ['status' => $request['status']]);
        }

        if (!$pass) {
            $this->db->execute(
                "UPDATE transfer_requests SET status = 'rejected', decided_at = datetime('now'), remark = ? WHERE id = ?",
                [$remark, $requestId]
            );
            return ['request_id' => $requestId, 'status' => 'rejected', 'transaction_no' => null];
        }

        // 审批通过前重新校验（期间余额可能变化）
        $from = $this->persons->requirePerson((int) $request['from_person_id']);
        $to = $this->persons->requirePerson((int) $request['to_person_id']);
        $this->guard($this->villages->charter($from->villageId), $from, $to, (int) $request['total_shares']);

        $txNo = $this->execute(
            (int) $request['from_person_id'],
            (int) $request['to_person_id'],
            (int) $request['total_shares'],
            $requestId,
            $remark ?? $request['remark']
        );

        $this->db->execute(
            "UPDATE transfer_requests SET status = 'approved', decided_at = datetime('now') WHERE id = ?",
            [$requestId]
        );

        return ['request_id' => $requestId, 'status' => 'approved', 'transaction_no' => $txNo];
    }

    /**
     * 规则校验（发起与审批两个时点都要过）。
     */
    private function guard(\Nongjing\Domain\Charter $charter, \Nongjing\Domain\Membership\Person $from,
                           \Nongjing\Domain\Membership\Person $to, int $totalShares): void
    {
        if (!$charter->get('transfer.enabled', true)) {
            throw new DomainException('本村章程未开放股权转让');
        }
        if ($totalShares <= 0) {
            throw new DomainException('转让股数必须大于 0');
        }
        if ($from->id === $to->id) {
            throw new DomainException('不能向本人转让股权');
        }
        if ($charter->get('transfer.internal_only', true) && $to->villageId !== $from->villageId) {
            throw new DomainException('股权仅限本集体经济组织内部转让');
        }
        if ($charter->get('transfer.transferee_must_be_member', true)
            && !$this->membership->isMemberAtBaseDate($to->id)) {
            throw new DomainException('受让人不具备本组织成员资格', ['to_person_id' => $to->id]);
        }

        $fromBalance = $this->ledger->requireBalance($from->id);
        if ((int) $fromBalance['total_shares'] < $totalShares) {
            throw new DomainException('出让股权超过持股余额', [
                'balance' => (int) $fromBalance['total_shares'],
                'requested' => $totalShares,
            ]);
        }
        if ((bool) $fromBalance['restricted'] && !$charter->get('inheritance.non_member_can_transfer', false)) {
            throw new DomainException('该股权为继承取得的受限股权（仅收益权），按章程不得转让');
        }

        // 持股上限
        $maxRatio = $charter->get('transfer.max_holding_ratio');
        if ($maxRatio !== null) {
            $villageTotal = $this->ledger->villageTotalShares($from->villageId);
            $toBalance = $this->ledger->balance($to->id);
            $toCurrent = $toBalance !== null ? (int) $toBalance['total_shares'] : 0;
            if (($toCurrent + $totalShares) / $villageTotal > (float) $maxRatio) {
                throw new DomainException(
                    '转让后受让人持股将超过章程规定的持股上限',
                    [
                        'max_ratio' => $maxRatio,
                        'after_ratio' => round(($toCurrent + $totalShares) / $villageTotal, 4),
                    ]
                );
            }
        }
    }

    private function execute(int $fromPersonId, int $toPersonId, int $totalShares,
                             ?int $requestId, ?string $remark): string
    {
        $from = $this->persons->requirePerson($fromPersonId);
        $villageId = $from->villageId;
        $fromBalance = $this->ledger->requireBalance($fromPersonId);
        $toBalance = $this->ledger->requireBalance($toPersonId);

        // 按出让人两股结构同比例划转，尾差由农龄股承接
        $ratio = $totalShares / (int) $fromBalance['total_shares'];
        $popDelta = (int) round((int) $fromBalance['population_shares'] * $ratio);
        $farmDelta = $totalShares - $popDelta;

        $this->db->beginTransaction();
        try {
            $txNo = $this->ledger->nextTransactionNo('TRF', $villageId);
            $this->ledger->postTransaction([
                'village_id' => $villageId,
                'transaction_no' => $txNo,
                'type' => 'TRANSFER',
                'from_person_id' => $fromPersonId,
                'to_person_id' => $toPersonId,
                'population_delta' => $popDelta,
                'farming_delta' => $farmDelta,
                'total_delta' => $totalShares,
                'related_case_id' => $requestId,
                'remark' => $remark ?? '组织内部股权转让',
            ]);
            $this->db->commit();
            return $txNo;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function pendingRequests(int $villageId): array
    {
        return $this->db->query(
            "SELECT * FROM transfer_requests WHERE village_id = ? AND status = 'pending' ORDER BY id",
            [$villageId]
        );
    }
}
