<?php

declare(strict_types=1);

namespace Nongjing\Domain\Membership;

/**
 * 规则运行上下文：提供配偶成员状态等跨人员查询，
 * 避免规则直接依赖数据库。
 */
final class RuleContext
{
    /**
     * @param (\Closure(int $personId): ?Person) $personLocator
     * @param (\Closure(int $personId): bool) $memberAtBaseDate
     */
    public function __construct(
        private readonly \Closure $personLocator,
        private readonly \Closure $memberAtBaseDate
    ) {
    }

    public function findPerson(int $personId): ?Person
    {
        return ($this->personLocator)($personId);
    }

    /**
     * 配偶在固化基准日是否具备成员资格（用于入赘认定）。
     */
    public function spouseIsMember(Person $person): bool
    {
        if ($person->spouseId === null) {
            return false;
        }
        return ($this->memberAtBaseDate)($person->spouseId);
    }
}
