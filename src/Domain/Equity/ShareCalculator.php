<?php

declare(strict_types=1);

namespace Nongjing\Domain\Equity;

use Nongjing\Domain\Charter;
use Nongjing\Domain\DomainException;
use Nongjing\Domain\Membership\Person;

/**
 * 折股量化计算器：人口股 + 农龄股。
 *
 * fixed 模式（固定折股率，常见）：
 *   人口股 = per_capita_shares（成员人人相等）
 *   农龄股 = 农龄年数 × per_farming_year_shares
 *
 * pool 模式（股权池权重，适合集体资产净值折股总量固定的村）：
 *   人口股池 = 总股数 × weight_population，按成员人数均分
 *   农龄股池 = 总股数 × weight_farming，按全体成员农龄总和比例分配
 *   取整采用最大余数法，保证池子分文不差、户户守恒
 */
final class ShareCalculator
{
    public function __construct(private readonly FarmingAgeService $farmingAge)
    {
    }

    /**
     * @param array<int, Person> $members 基准日时点认定为成员的人员
     * @return array<int, array{person_id: int, farming_years: int, population_shares: int, farming_shares: int, total_shares: int}>
     */
    public function calculateAll(array $members, Charter $charter): array
    {
        $mode = $charter->get('equity.mode', 'fixed');

        $farmingYears = [];
        foreach ($members as $member) {
            $farmingYears[$member->id] = $this->farmingAge->farmingYears($member, $charter);
        }

        if ($mode === 'pool') {
            return $this->calculateByPool($members, $farmingYears, $charter);
        }

        return $this->calculateFixed($members, $farmingYears, $charter);
    }

    /**
     * @param array<int, Person> $members
     * @param array<int, int> $farmingYears
     * @return array<int, array<string, int>>
     */
    private function calculateFixed(array $members, array $farmingYears, Charter $charter): array
    {
        $perCapita = (int) $charter->get('equity.fixed.per_capita_shares', 100);
        $perYear = (int) $charter->get('equity.fixed.per_farming_year_shares', 10);

        $result = [];
        foreach ($members as $member) {
            $years = $farmingYears[$member->id];
            $population = $perCapita;
            $farming = $years * $perYear;
            $result[] = $this->row($member->id, $years, $population, $farming);
        }
        return $result;
    }

    /**
     * @param array<int, Person> $members
     * @param array<int, int> $farmingYears
     * @return array<int, array<string, int>>
     */
    private function calculateByPool(array $members, array $farmingYears, Charter $charter): array
    {
        $totalShares = (int) $charter->get('equity.pool.total_collective_shares', 1_000_000);
        $wPop = (float) $charter->get('equity.pool.weight_population', 0.6);
        $wFarm = (float) $charter->get('equity.pool.weight_farming', 0.4);

        if (abs(($wPop + $wFarm) - 1.0) > 0.000001) {
            throw new DomainException(
                '股权池权重配置错误：人口股与农龄股权重之和必须为 1',
                ['weight_population' => $wPop, 'weight_farming' => $wFarm]
            );
        }

        $memberCount = count($members);
        if ($memberCount === 0) {
            return [];
        }

        $populationPool = (int) round($totalShares * $wPop);
        $farmingPool = $totalShares - $populationPool;
        $totalFarmingYears = array_sum($farmingYears);

        // 人口股：池子按人数均分，最大余数法取整
        $populationAlloc = $this->largestRemainder(
            array_map(static fn() => 1.0, $members),
            $populationPool
        );

        // 农龄股：按农龄比例分配；全体农龄为 0 时退化为按人数均分
        $weights = $totalFarmingYears > 0
            ? array_map(static fn(Person $m) => (float) $farmingYears[$m->id], $members)
            : array_map(static fn() => 1.0, $members);
        $farmingAlloc = $this->largestRemainder($weights, $farmingPool);

        $result = [];
        $i = 0;
        foreach ($members as $member) {
            $result[] = $this->row(
                $member->id,
                $farmingYears[$member->id],
                $populationAlloc[$i],
                $farmingAlloc[$i]
            );
            $i++;
        }
        return $result;
    }

    /**
     * 最大余数法：按权重分配固定总量，余数从大到小补 1，直到分完。
     *
     * @param array<int, float> $weights
     * @return array<int, int>
     */
    private function largestRemainder(array $weights, int $pool): array
    {
        $weightSum = array_sum($weights);
        $exact = [];
        $floors = [];
        foreach ($weights as $i => $w) {
            $share = $pool * ($w / $weightSum);
            $exact[$i] = $share;
            $floors[$i] = (int) floor($share);
        }

        $remainder = $pool - array_sum($floors);
        // 余数降序（相同余数保持原序，结果稳定可复现）
        $order = array_keys($exact);
        usort($order, static fn(int $a, int $b) => ($exact[$b] - $floors[$b]) <=> ($exact[$a] - $floors[$a]));

        for ($k = 0; $k < $remainder; $k++) {
            $floors[$order[$k]]++;
        }
        ksort($floors);
        return array_values($floors);
    }

    /**
     * @return array{person_id: int, farming_years: int, population_shares: int, farming_shares: int, total_shares: int}
     */
    private function row(int $personId, int $years, int $population, int $farming): array
    {
        return [
            'person_id' => $personId,
            'farming_years' => $years,
            'population_shares' => $population,
            'farming_shares' => $farming,
            'total_shares' => $population + $farming,
        ];
    }
}
