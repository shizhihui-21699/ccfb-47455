<?php

declare(strict_types=1);

namespace Nongjing\Domain;

/**
 * 业务规则冲突统一异常（区别于系统错误），HTTP 层映射为 422。
 */
class DomainException extends \RuntimeException
{
    /** @var array<string, mixed> */
    private array $context;

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $message, array $context = [])
    {
        parent::__construct($message);
        $this->context = $context;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContext(): array
    {
        return $this->context;
    }
}
