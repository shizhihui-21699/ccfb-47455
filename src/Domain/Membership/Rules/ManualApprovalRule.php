<?php

declare(strict_types=1);

namespace Nongjing\Domain\Membership\Rules;

use Nongjing\Domain\Charter;
use Nongjing\Domain\Membership\Determination;
use Nongjing\Domain\Membership\Person;
use Nongjing\Domain\Membership\Rule;
use Nongjing\Domain\Membership\RuleContext;

/**
 * 规则 7（人工兜底）：经本集体经济组织成员（代表）大会表决通过的特殊人员，
 * 直接认定为成员。用于历史遗留、政策移民等三要素难以覆盖的情形（章程可关）。
 */
final class ManualApprovalRule implements Rule
{
    public function code(): string
    {
        return 'ASSEMBLY_APPROVED';
    }

    public function evaluate(Person $person, Charter $charter, RuleContext $context): ?Determination
    {
        if (!$charter->get('membership.allow_manual_approved', true)) {
            return null;
        }
        if ($person->manualApproved) {
            return Determination::allow(
                $this->code(),
                ['manual_approved' => true],
                '经成员（代表）大会表决确认，认定为成员'
            );
        }
        return null;
    }
}
