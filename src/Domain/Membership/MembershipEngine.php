<?php

declare(strict_types=1);

namespace Nongjing\Domain\Membership;

use Nongjing\Domain\Charter;

/**
 * 成员资格认定规则引擎。
 *
 * 管道按优先级短路求值：
 *   硬排除（死亡/公职） → 特殊保留（学生/军人/服刑/外嫁女）
 *   → 附条件取得（入赘/收养） → 大会兜底 → 三要素综合认定
 *
 * 每条规则要么给出明确结论，要么声明不适用（null）交给下一条，
 * 保证每个人员都有唯一结论且可追溯到具体规则码。
 */
final class MembershipEngine
{
    /** @var array<int, Rule> */
    private array $rules;

    public function __construct()
    {
        $this->rules = [
            new Rules\DeceasedRule(),
            new Rules\CivilServantRule(),
            new Rules\RetainedByPolicyRule(),
            new Rules\MarriedOutDaughterRule(),
            new Rules\LiveInSonInLawRule(),
            new Rules\AdoptionRule(),
            new Rules\ManualApprovalRule(),
            new Rules\CompositeMembershipRule(),
        ];
    }

    public function determine(Person $person, Charter $charter, RuleContext $context): Determination
    {
        foreach ($this->rules as $rule) {
            $result = $rule->evaluate($person, $charter, $context);
            if ($result !== null) {
                return $result;
            }
        }

        // 理论上 CompositeMembershipRule 总会返回结论，这里只是防御性兜底
        return Determination::deny(
            'NO_RULE_MATCHED',
            [],
            '无匹配认定规则，默认不予认定，提请成员（代表）大会审议'
        );
    }

    /**
     * @return array<int, array{code: string, class: string}>
     */
    public function pipeline(): array
    {
        return array_map(
            static fn(Rule $r) => ['code' => $r->code(), 'class' => $r::class],
            $this->rules
        );
    }
}
