<?php

declare(strict_types=1);

namespace Nongjing\Http;

/**
 * JSON 响应助手。
 */
final class JsonResponse
{
    /**
     * @param array<string, mixed>|array<int, mixed> $data
     */
    public static function send(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            ['code' => $status, 'data' => $data],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
        exit;
    }

    public static function error(int $status, string $message, array $context = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            ['code' => $status, 'error' => $message, 'context' => $context],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
        exit;
    }
}
