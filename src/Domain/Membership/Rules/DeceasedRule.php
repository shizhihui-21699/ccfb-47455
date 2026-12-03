<?php

declare(strict_types=1);

namespace Nongjing\Domain\Membership\Rules;

use Nongjing\Domain\Charter;
use Nongjing\Domain\Membership\Determination;
use Nongjing\Domain\Membership\Person;
use Nongjing\Domain\Membership\Rule;
use Nongjing\Domain\Membership\RuleContext;

/**
 * 规则 1（硬排除）：固化基准日之前已死亡的人员不具备成员资格。
 * 基准日之后死亡的，基准日时点仍为成员，固化股权由继承人继承（死不减）。
 */
final class DeceasedRule implements Rule
{
    public function code(): string
    {
        return 'DECEASED_BEFORE_BASE';
    }

    public function evaluate(Person $person, Charter $charter, RuleContext $context): ?Determination
    {
        $baseDate = (string) $charter->get('solidification.base_date');
        if ($person->status === 'deceased' && $person->deathDate !== null && $person->deathDate <= $baseDate) {
            return Determination::deny(
                $this->code(),
                ['death_date' => $person->deathDate, 'base_date' => $baseDate],
                "人员于固化基准日（{$baseDate}）前死亡，不具备成员资格"
            );
        }
        return null;
    }
}
