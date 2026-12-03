<?php

declare(strict_types=1);

/**
 * 前端控制器（public/index.php）。
 *
 * 本地启动：
 *   php -S 127.0.0.1:8080 -t public
 * 数据库路径可用环境变量 NJ_DB_PATH 覆盖，默认 data/nongjing.sqlite。
 */

require __DIR__ . '/../vendor/autoload.php';

use Nongjing\App\Container;
use Nongjing\Http\ApiKernel;

$dbPath = getenv('NJ_DB_PATH') ?: dirname(__DIR__) . '/data/nongjing.sqlite';
$dir = dirname($dbPath);
if (!is_dir($dir)) {
    mkdir($dir, 0775, true);
}

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

(new ApiKernel(new Container($dbPath)))->handle($method, $path);
