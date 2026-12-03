<?php

declare(strict_types=1);

namespace Nongjing\Http;

use Nongjing\Domain\DomainException;

/**
 * 请求解析助手。
 */
final class Request
{
    /**
     * @return array<string, mixed>
     */
    public static function body(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === '' || $raw === false) {
            return [];
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new DomainException('请求体不是合法 JSON：' . $e->getMessage());
        }
        if (!is_array($data)) {
            throw new DomainException('请求体必须是 JSON 对象');
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function require(array $body, string $key): mixed
    {
        if (!array_key_exists($key, $body) || $body[$key] === null || $body[$key] === '') {
            throw new DomainException("缺少必填参数：{$key}");
        }
        return $body[$key];
    }
}
