<?php

declare(strict_types=1);

namespace Nongjing\Domain\Equity;

use Nongjing\Domain\Charter;
use Nongjing\Domain\Membership\Person;
use Nongjing\Support\Clock;

/**
 * 农龄计算服务。
 *
 * 常见口径（均可在章程配置）：
 *  - 年满 start_age（默认16周岁）起算；
 *  - 到 end_age（默认60周岁）截止，end_age 为空则算到固化基准日；
 *  - 按满年计，不足一年不另计（round_up_partial_year=false）。
 *
 * 因就学/服兵役保留资格的人员，在校/服役年限计入农龄（与成员资格保留口径一致）。
 */
final class FarmingAgeService
{
    public function farmingYears(Person $person, Charter $charter): int
    {
        $baseDate = (string) $charter->get('solidification.base_date');
        $startAge = (int) $charter->get('farming_age.start_age', 16);
        $endAge = $charter->get('farming_age.end_age');
        $roundUp = (bool) $charter->get('farming_age.round_up_partial_year', false);

        $birth = Clock::date($person->birthDate);
        $base = Clock::date($baseDate);

        // 起算日：满 start_age 周岁之日
        $startDate = $birth->modify("+{$startAge} years");
        if ($startDate > $base) {
            return 0; // 基准日尚未到起算年龄
        }

        // 截止日：满 end_age 周岁之日与基准日孰早
        $endDate = $base;
        if ($endAge !== null) {
            $ageCapDate = $birth->modify('+' . (int) $endAge . ' years');
            if ($ageCapDate < $endDate) {
                $endDate = $ageCapDate;
            }
        }

        $years = Clock::fullYearsBetween($startDate, $endDate);
        if ($roundUp && $startDate->diff($endDate)->m > 0) {
            $years++;
        }
        return max(0, $years);
    }
}
