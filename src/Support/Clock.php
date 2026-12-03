<?php

declare(strict_types=1);

namespace Nongjing\Support;

use DateTimeImmutable;

/**
 * 统一时钟：领域计算只依赖固定基准日（固化日），不依赖系统当天时间，
 * 这样重复运行、回溯认定结果才可复现。
 */
final class Clock
{
    public static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today');
    }

    public static function date(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date);
    }

    /**
     * 两个日期之间的完整年度数（满年）。
     */
    public static function fullYearsBetween(
        DateTimeImmutable $from,
        DateTimeImmutable $to
    ): int {
        return (int) $from->diff($to)->y;
    }

    /**
     * 截至基准日的周岁年龄。
     */
    public static function ageOn(string $birthDate, string $onDate): int
    {
        return self::fullYearsBetween(
            new DateTimeImmutable($birthDate),
            new DateTimeImmutable($onDate)
        );
    }
}
