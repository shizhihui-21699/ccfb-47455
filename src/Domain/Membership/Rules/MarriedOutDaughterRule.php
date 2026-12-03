<?php

declare(strict_types=1);

namespace Nongjing\Domain\Membership\Rules;

use Nongjing\Domain\Charter;
use Nongjing\Domain\Membership\Determination;
use Nongjing\Domain\Membership\Person;
use Nongjing\Domain\Membership\Rule;
use Nongjing\Domain\Membership\RuleContext;

/**
 * 规则 4（特殊保留）："外嫁女"规则。
 * 与外村人员结婚但户籍未迁出、仍在本集体享有土地承包经营权并以集体为
 * 基本生活保障的，保留成员资格，不得因婚嫁而剥夺（农村土地承包法、妇女权益保障法口径）。
 * 户籍已迁出的，交由综合认定规则判断。
 */
final class MarriedOutDaughterRule implements Rule
{
    public function code(): string
    {
        return 'MARRIED_OUT_DAUGHTER_RETAINED';
    }

    public function evaluate(Person $person, Charter $charter, RuleContext $context): ?Determination
    {
        if (!$person->hasTag('married_out') || !$charter->get('membership.married_out_daughter.enabled', true)) {
            return null;
        }

        $requireHukou = $charter->get('membership.married_out_daughter.require_hukou_retained', true);
        $hukouRetained = in_array($person->hukouStatus, ['local', 'community'], true);

        if ($requireHukou && !$hukouRetained) {
            // 不直接否定，交给综合认定规则
            return null;
        }

        if ($hukouRetained && $person->hasLandContract && $person->collectiveSecurity) {
            return Determination::allow(
                $this->code(),
                [
                    'hukou_retained' => $hukouRetained,
                    'land_contract' => $person->hasLandContract,
                    'collective_security' => $person->collectiveSecurity,
                ],
                '外嫁女户籍未迁出且保留承包地、以本集体为基本生活保障，保留成员资格'
            );
        }

        return null;
    }
}
