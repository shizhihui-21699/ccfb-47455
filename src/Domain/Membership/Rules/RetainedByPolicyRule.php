<?php

declare(strict_types=1);

namespace Nongjing\Domain\Membership\Rules;

use Nongjing\Domain\Charter;
use Nongjing\Domain\Membership\Determination;
use Nongjing\Domain\Membership\Person;
use Nongjing\Domain\Membership\Rule;
use Nongjing\Domain\Membership\RuleContext;
use Nongjing\Support\Clock;

/**
 * 规则 3（特殊保留）：因就学、服兵役迁出户籍的人员，成员资格不随户籍迁出而丧失。
 *  - 大中专院校学生：就学期间保留；毕业超章程年限且未回村生产生活的，可不再保留
 *  - 义务兵/士官：服役期间及退役后保留（职业军官由 CivilServantRule 排除）
 *  - 服刑人员：服刑期间保留
 */
final class RetainedByPolicyRule implements Rule
{
    public function code(): string
    {
        return 'RETAINED_POLICY';
    }

    public function evaluate(Person $person, Charter $charter, RuleContext $context): ?Determination
    {
        $baseDate = (string) $charter->get('solidification.base_date');

        // 在校大中专学生（因就学迁出）
        if ($person->hasTag('student') && $charter->get('membership.student.enabled', true)) {
            if ($person->hukouStatus === 'out' || $person->hukouStatus === 'community') {
                return Determination::allow(
                    $this->code(),
                    ['tag' => 'student', 'hukou_status' => $person->hukouStatus],
                    '因就学迁出户籍的在校学生，按章程保留成员资格'
                );
            }
        }

        // 义务兵/士官（因服役迁出），军官已在前置规则排除
        if ($person->hasTag('serviceman') && $charter->get('membership.serviceman.enabled', true)) {
            return Determination::allow(
                $this->code(),
                ['tag' => 'serviceman', 'hukou_status' => $person->hukouStatus],
                '因服兵役迁出户籍的义务兵/士官，按章程保留成员资格'
            );
        }

        // 服刑人员
        if ($person->hasTag('prisoner') && $charter->get('membership.prisoner.enabled', true)) {
            return Determination::allow(
                $this->code(),
                ['tag' => 'prisoner'],
                '服刑人员成员资格不因服刑而丧失，按章程保留'
            );
        }

        // 毕业回村宽限：已毕业但在章程允许年限内迁回的，仍保留
        if (
            $charter->get('membership.student.enabled', true) &&
            $person->hukouMoveDate !== null &&
            $person->hukouStatus === 'local'
        ) {
            $graceYears = (int) $charter->get('membership.student.retain_after_graduation_years', 2);
            $yearsBack = Clock::fullYearsBetween(
                Clock::date($person->hukouMoveDate),
                Clock::date($baseDate)
            );
            if ($person->hasTag('student') && $yearsBack <= $graceYears) {
                return Determination::allow(
                    $this->code(),
                    ['tag' => 'student_returned', 'years_since_move_back' => $yearsBack],
                    "毕业后 {$graceYears} 年内户籍迁回，按章程保留成员资格"
                );
            }
        }

        return null;
    }
}
