<?php

declare(strict_types=1);

namespace Nongjing\Domain\Membership\Rules;

use Nongjing\Domain\Charter;
use Nongjing\Domain\Membership\Determination;
use Nongjing\Domain\Membership\Person;
use Nongjing\Domain\Membership\Rule;
use Nongjing\Domain\Membership\RuleContext;

/**
 * 规则 5（附条件取得）：入赘女婿。
 * 常见章程条件（均可配置）：
 *   1. 婚姻关系存续，且女方（配偶）为本组织成员；
 *   2. 户籍已迁入本集体；
 *   3. 在原集体经济组织未取得承包地/股权（避免两头占）；
 *   4. 承担女方家庭赡养义务，以本集体为基本生活保障。
 */
final class LiveInSonInLawRule implements Rule
{
    public function code(): string
    {
        return 'LIVE_IN_SON_IN_LAW';
    }

    public function evaluate(Person $person, Charter $charter, RuleContext $context): ?Determination
    {
        if (!$person->hasTag('live_in_son_in_law') || !$charter->get('membership.live_in_son_in_law.enabled', true)) {
            return null;
        }

        $factors = [
            'hukou_in' => $person->hukouStatus === 'local',
            'no_external_shares' => !$person->externalShares,
            'spouse_is_member' => $context->spouseIsMember($person),
            'collective_security' => $person->collectiveSecurity,
        ];

        $fail = [];
        if ($charter->get('membership.live_in_son_in_law.require_hukou_in', true) && !$factors['hukou_in']) {
            $fail[] = '户籍未迁入';
        }
        if ($charter->get('membership.live_in_son_in_law.require_no_external_shares', true) && !$factors['no_external_shares']) {
            $fail[] = '在原集体仍持有承包地/股权';
        }
        if ($charter->get('membership.live_in_son_in_law.require_spouse_member', true) && !$factors['spouse_is_member']) {
            $fail[] = '配偶不具备本组织成员资格';
        }
        if (!$person->collectiveSecurity) {
            $fail[] = '未以本集体为基本生活保障';
        }

        if ($fail === []) {
            return Determination::allow(
                $this->code(),
                $factors,
                '入赘女婿满足婚姻、户籍迁入、原集体无股权、承担赡养义务等条件，认定为成员'
            );
        }

        return Determination::deny(
            $this->code(),
            $factors,
            '入赘女婿认定条件不满足：' . implode('；', $fail)
        );
    }
}
