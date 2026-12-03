<?php

declare(strict_types=1);

namespace Nongjing\Domain\Equity;

use Nongjing\Domain\DomainException;
use Nongjing\Infrastructure\Database;

/**
 * 股权台账：成员余额表 + 股权交易流水。
 *
 * 设计约束：
 *  - 余额只允许通过记流水（postTransaction）变动，禁止直接 UPDATE 余额，
 *    保证每一股的来龙去脉可审计；
 *  - 所有变动在数据库事务内完成，流出/流入必须守恒；
 *  - version 字段做乐观锁，防止并发记账。
 */
final class ShareLedger
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * 固化确权时为成员开立股权账户（零余额）。
     *
     * 开账只建账户、不计股：初始股权统一由随后的 INITIAL 流水贷记，
     * 保证"任何余额都能在流水里找到来源"这一审计不变量。
     */
    public function openBalance(int $villageId, int $personId): void
    {
        $exists = $this->db->queryOne(
            'SELECT id FROM share_balances WHERE person_id = ?',
            [$personId]
        );
        if ($exists !== null) {
            throw new DomainException(
                '股权台账已建立，不能重复确权',
                ['person_id' => $personId]
            );
        }

        $this->db->insert('share_balances', [
            'village_id' => $villageId,
            'person_id' => $personId,
            'population_shares' => 0,
            'farming_shares' => 0,
            'total_shares' => 0,
            'restricted' => 0,
            'version' => 1,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function balance(int $personId): ?array
    {
        return $this->db->queryOne(
            'SELECT * FROM share_balances WHERE person_id = ?',
            [$personId]
        );
    }

    public function requireBalance(int $personId): array
    {
        $balance = $this->balance($personId);
        if ($balance === null) {
            throw new DomainException("该人员无股权台账记录：{$personId}");
        }
        return $balance;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function villageBalances(int $villageId): array
    {
        return $this->db->query(
            'SELECT b.*, p.name, p.household_id, p.status AS person_status
             FROM share_balances b JOIN persons p ON p.id = b.person_id
             WHERE b.village_id = ? ORDER BY p.household_id, b.person_id',
            [$villageId]
        );
    }

    public function villageTotalShares(int $villageId): int
    {
        $row = $this->db->queryOne(
            'SELECT COALESCE(SUM(total_shares), 0) AS total FROM share_balances WHERE village_id = ?',
            [$villageId]
        );
        return (int) $row['total'];
    }

    /**
     * 户维度股权汇总（股权证发证、分户核对用）。
     *
     * @return array<int, array{household_id: int, household_no: string, population_shares: int, farming_shares: int, total_shares: int, member_count: int}>
     */
    public function householdHoldings(int $villageId): array
    {
        return $this->db->query(
            'SELECT p.household_id, h.household_no,
                    SUM(b.population_shares) AS population_shares,
                    SUM(b.farming_shares)    AS farming_shares,
                    SUM(b.total_shares)      AS total_shares,
                    COUNT(*)                 AS member_count
             FROM share_balances b
             JOIN persons p ON p.id = b.person_id
             JOIN households h ON h.id = p.household_id
             WHERE b.village_id = ?
             GROUP BY p.household_id
             ORDER BY h.household_no',
            [$villageId]
        );
    }

    /**
     * 记一笔股权变动流水并同步余额（须在外层事务中调用）。
     *
     * @param array<string, mixed> $entry
     */
    public function postTransaction(array $entry): int
    {
        $entry += [
            'population_delta' => 0,
            'farming_delta' => 0,
            'total_delta' => 0,
            'split_population_shares' => 0,
            'split_farming_shares' => 0,
            'split_total_shares' => 0,
            'status' => 'approved',
            'remark' => null,
            'related_case_id' => null,
            'person_id' => null,
            'from_person_id' => null,
            'to_person_id' => null,
            'from_household_id' => null,
            'to_household_id' => null,
        ];

        if ($entry['from_person_id'] !== null) {
            $this->applyDelta(
                (int) $entry['from_person_id'],
                -$entry['population_delta'],
                -$entry['farming_delta'],
                -$entry['total_delta']
            );
        }
        if ($entry['to_person_id'] !== null) {
            $this->applyDelta(
                (int) $entry['to_person_id'],
                $entry['population_delta'],
                $entry['farming_delta'],
                $entry['total_delta']
            );
        }
        // 单方记入账（如固化 INITIAL、行政调整）
        if ($entry['from_person_id'] === null && $entry['to_person_id'] === null && $entry['person_id'] !== null) {
            $this->applyDelta(
                (int) $entry['person_id'],
                $entry['population_delta'],
                $entry['farming_delta'],
                $entry['total_delta']
            );
        }

        return $this->db->insert('share_transactions', [
            'village_id' => $entry['village_id'],
            'transaction_no' => $entry['transaction_no'],
            'type' => $entry['type'],
            'person_id' => $entry['person_id'],
            'from_person_id' => $entry['from_person_id'],
            'to_person_id' => $entry['to_person_id'],
            'from_household_id' => $entry['from_household_id'],
            'to_household_id' => $entry['to_household_id'],
            'population_delta' => $entry['population_delta'],
            'farming_delta' => $entry['farming_delta'],
            'total_delta' => $entry['total_delta'],
            'split_population_shares' => $entry['split_population_shares'],
            'split_farming_shares' => $entry['split_farming_shares'],
            'split_total_shares' => $entry['split_total_shares'],
            'status' => $entry['status'],
            'related_case_id' => $entry['related_case_id'],
            'remark' => $entry['remark'],
        ]);
    }

    private function applyDelta(int $personId, int $popDelta, int $farmDelta, int $totalDelta): void
    {
        $balance = $this->requireBalance($personId);

        $newPop = (int) $balance['population_shares'] + $popDelta;
        $newFarm = (int) $balance['farming_shares'] + $farmDelta;
        $newTotal = (int) $balance['total_shares'] + $totalDelta;

        if ($newPop < 0 || $newFarm < 0 || $newTotal < 0) {
            throw new DomainException(
                '股权余额不足，交易后不能为负',
                [
                    'person_id' => $personId,
                    'balance' => (int) $balance['total_shares'],
                    'delta' => $totalDelta,
                ]
            );
        }

        $affected = $this->db->execute(
            'UPDATE share_balances
             SET population_shares = ?, farming_shares = ?, total_shares = ?, version = version + 1
             WHERE id = ? AND version = ?',
            [$newPop, $newFarm, $newTotal, $balance['id'], $balance['version']]
        );
        if ($affected !== 1) {
            throw new DomainException('股权台账并发冲突，请重试', ['person_id' => $personId]);
        }
    }

    public function setRestricted(int $personId, bool $restricted): void
    {
        $this->db->execute(
            'UPDATE share_balances SET restricted = ? WHERE person_id = ?',
            [(int) $restricted, $personId]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function transactions(int $villageId, ?int $personId = null): array
    {
        $sql = 'SELECT * FROM share_transactions WHERE village_id = ?';
        $params = [$villageId];
        if ($personId !== null) {
            $sql .= ' AND (person_id = ? OR from_person_id = ? OR to_person_id = ?)';
            $params[] = $personId;
            $params[] = $personId;
            $params[] = $personId;
        }
        $sql .= ' ORDER BY id DESC';
        return $this->db->query($sql, $params);
    }

    /**
     * 生成业务流水号：类型前缀 + 村ID + 全局自增序号。
     *
     * 以表内最大自增 ID 为基准（而非 COUNT），即使事务回滚或申请被拒，
     * 也不会产生重复流水号。
     */
    public function nextTransactionNo(string $prefix, int $villageId): string
    {
        $row = $this->db->queryOne('SELECT COALESCE(MAX(id), 0) AS m FROM share_transactions');
        return sprintf('%s-V%04d-%06d', $prefix, $villageId, (int) $row['m'] + 1);
    }
}
