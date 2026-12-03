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
 * 规则 6（附条件取得）：收养子女。
 *   - 合法收养：办理收养登记且户籍迁入的，认定为成员；
 *   - 事实收养：未办理登记但自幼共同生活满章程年限、以本集体为生活保障的，
 *     经成员（代表）大会确认可认定（manual_approved 兜底）。
 */
final class AdoptionRule implements Rule
{
    public function code(): string
    {
        return 'ADOPTED_CHILD';
    }

    public function evaluate(Person $person, Charter $charter, RuleContext $context): ?Determination
    {
        $isAdopted = $person->hasTag('adopted') || $person->hasTag('de_facto_adopted');
        if (!$isAdopted || !$charter->get('membership.adoption.enabled', true)) {
            return null;
        }

        $baseDate = (string) $charter->get('solidification.base_date');

        // 合法收养
        if ($person->hasTag('adopted')) {
            $requireRegistration = $charter->get('membership.adoption.require_legal_registration', true);
            if (!$requireRegistration || $person->legalAdoptionRegistered) {
                if ($person->hukouStatus === 'local') {
                    return Determination::allow(
                        $this->code(),
                        ['legal_registered' => $person->legalAdoptionRegistered, 'hukou_in' => true],
                        '合法收养且户籍迁入，认定为成员'
                    );
                }
                return Determination::deny(
                    $this->code(),
                    ['legal_registered' => $person->legalAdoptionRegistered, 'hukou_in' => false],
                    '已办理收养登记但户籍未迁入，暂不认定'
                );
            }
        }

        // 事实收养：共同生活年限 + 大会确认
        $requiredYears = (int) $charter->get('membership.adoption.de_facto_cohabitation_years', 3);
        $cohabYears = 0;
        if ($person->cohabitationStartDate !== null) {
            $cohabYears = Clock::fullYearsBetween(
                Clock::date($person->cohabitationStartDate),
                Clock::date($baseDate)
            );
        }

        if ($person->hasTag('de_facto_adopted') && $cohabYears >= $requiredYears && $person->manualApproved) {
            return Determination::allow(
                $this->code(),
                [
                    'de_facto' => true,
                    'cohabitation_years' => $cohabYears,
                    'required_years' => $requiredYears,
                    'assembly_approved' => true,
                ],
                "事实收养共同生活满 {$requiredYears} 年且经成员（代表）大会确认，认定为成员"
            );
        }

        if ($person->hasTag('de_facto_adopted')) {
            return Determination::deny(
                $this->code(),
                [
                    'de_facto' => true,
                    'cohabitation_years' => $cohabYears,
                    'required_years' => $requiredYears,
                    'assembly_approved' => $person->manualApproved,
                ],
                "事实收养需共同生活满 {$requiredYears} 年并经成员（代表）大会确认，条件未齐备"
            );
        }

        return null;
    }
}
