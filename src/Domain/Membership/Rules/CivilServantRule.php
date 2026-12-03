<?php

declare(strict_types=1);

namespace Nongjing\Domain\Membership\Rules;

use Nongjing\Domain\Charter;
use Nongjing\Domain\Membership\Determination;
use Nongjing\Domain\Membership\Person;
use Nongjing\Domain\Membership\Rule;
use Nongjing\Domain\Membership\RuleContext;

/**
 * 规则 2（硬排除）：已纳入公务员/事业单位编制或国企正式人员序列的，
 * 已享受国家公职保障，不再具备农村集体经济组织成员资格（章程可关）。
 * 职业军官按同口径处理。
 */
final class CivilServantRule implements Rule
{
    public function code(): string
    {
        return 'PUBLIC_SECTOR_EXCLUDED';
    }

    public function evaluate(Person $person, Charter $charter, RuleContext $context): ?Determination
    {
        if (!$charter->get('membership.exclude_civil_servant', true)) {
            return null;
        }

        $isOfficer = $person->hasTag('officer') && $charter->get('membership.serviceman.exclude_officer', true);
        $isCivilServant = $person->hasTag('civil_servant');

        if ($isCivilServant || $isOfficer) {
            $tag = $isOfficer ? 'officer' : 'civil_servant';
            return Determination::deny(
                $this->code(),
                ['tag' => $tag],
                $isOfficer
                    ? '职业军官已纳入国家保障体系，按章程不保留本组织成员资格'
                    : '机关事业单位在编/国企正式人员已享受公职保障，按章程不具备成员资格'
            );
        }
        return null;
    }
}
