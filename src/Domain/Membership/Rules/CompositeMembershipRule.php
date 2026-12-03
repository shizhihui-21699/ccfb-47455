<?php

declare(strict_types=1);

namespace Nongjing\Domain\Membership\Rules;

use Nongjing\Domain\Charter;
use Nongjing\Domain\Membership\Determination;
use Nongjing\Domain\Membership\Person;
use Nongjing\Domain\Membership\Rule;
use Nongjing\Domain\Membership\RuleContext;

/**
 * 规则 8（一般综合认定，兜底规则）：户籍 + 土地承包 + 生活保障 三要素。
 *
 * 严格模式 strict：三要素同时具备才认定（农村集体经济组织成员资格认定常见口径）。
 *   - 户籍要素：本村户籍，或镇/街道集体户（历史迁移原因）；章程可要求必须本村户籍
 *   - 承包地要素：在本集体享有土地承包经营权
 *   - 保障要素：以本集体土地/收益为基本生活保障
 *
 * 加权模式 weighted：三要素按章程权重打分，达到分数线即认定，
 *   用于人口流动频繁、个别要素缺失但联系紧密的村庄。
 */
final class CompositeMembershipRule implements Rule
{
    public function code(): string
    {
        return 'COMPOSITE_THREE_FACTORS';
    }

    public function evaluate(Person $person, Charter $charter, RuleContext $context): ?Determination
    {
        $hukouFactor = in_array($person->hukouStatus, ['local', 'community'], true);
        if ($charter->get('membership.require_hukou', true)) {
            $hukouFactor = $person->hukouStatus === 'local'
                || (!$charter->get('membership.require_hukou', true) && $person->hukouStatus === 'community');
            // 要求本村户籍时，镇集体户不计入
            $hukouFactor = $person->hukouStatus === 'local';
        }

        $landFactor = $person->hasLandContract;
        $securityFactor = $person->collectiveSecurity;

        $factors = [
            'hukou' => $hukouFactor,
            'land' => $landFactor,
            'security' => $securityFactor,
        ];

        $mode = $charter->get('membership.mode', 'strict');

        if ($mode === 'weighted') {
            $weights = $charter->get('membership.weighted.weights',
                ['hukou' => 0.4, 'land' => 0.3, 'security' => 0.3]);
            $passScore = (float) $charter->get('membership.weighted.pass_score', 0.6);
            $score = ($hukouFactor ? (float) $weights['hukou'] : 0.0)
                + ($landFactor ? (float) $weights['land'] : 0.0)
                + ($securityFactor ? (float) $weights['security'] : 0.0);

            $factors['score'] = round($score, 4);
            $factors['pass_score'] = $passScore;

            if ($score >= $passScore) {
                return Determination::allow(
                    $this->code(),
                    $factors,
                    sprintf('三要素加权得分 %.2f 达到分数线 %.2f，综合认定为成员', $score, $passScore)
                );
            }

            return Determination::deny(
                $this->code(),
                $factors,
                sprintf('三要素加权得分 %.2f 未达分数线 %.2f，不予认定', $score, $passScore)
            );
        }

        // 严格模式
        if ($hukouFactor && $landFactor && $securityFactor) {
            return Determination::allow(
                $this->code(),
                $factors,
                '户籍在本村、享有土地承包经营权并以本集体为基本生活保障，三要素齐备，认定为成员'
            );
        }

        $missing = [];
        if (!$hukouFactor) {
            $missing[] = '本集体户籍';
        }
        if (!$landFactor) {
            $missing[] = '土地承包经营权';
        }
        if (!$securityFactor) {
            $missing[] = '以本集体为基本生活保障';
        }

        return Determination::deny(
            $this->code(),
            $factors,
            '三要素不齐备，缺少：' . implode('、', $missing) . '，不予认定'
        );
    }
}
