<?php

declare(strict_types=1);

namespace Nongjing\Domain\Membership;

use Nongjing\Domain\Charter;

/**
 * 一次成员资格认定的结果（留痕，供公示与异议复核）。
 */
final class Determination
{
    /**
     * @param array<string, mixed> $factors 三要素与特殊情形的判定因子快照
     */
    public function __construct(
        public readonly bool $isMember,
        public readonly string $ruleCode,
        public readonly array $factors,
        public readonly string $reason
    ) {
    }

    public static function deny(string $ruleCode, array $factors, string $reason): self
    {
        return new self(false, $ruleCode, $factors, $reason);
    }

    public static function allow(string $ruleCode, array $factors, string $reason): self
    {
        return new self(true, $ruleCode, $factors, $reason);
    }
}

/**
 * 认定规则：evaluate 返回 null 表示本规则不适用，交给下一条规则。
 */
interface Rule
{
    public function code(): string;

    public function evaluate(Person $person, Charter $charter, RuleContext $context): ?Determination;
}
