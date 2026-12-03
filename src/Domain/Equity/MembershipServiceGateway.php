<?php

declare(strict_types=1);

namespace Nongjing\Domain\Equity;

use Nongjing\Domain\Membership\MembershipService;

/**
 * 继承服务对成员资格服务的窄接口（端口），降低模块间直接耦合。
 */
final class MembershipServiceGateway
{
    public function __construct(private readonly MembershipService $membership)
    {
    }

    public function isMemberAtBaseDate(int $personId): bool
    {
        return $this->membership->isMemberAtBaseDate($personId);
    }
}
