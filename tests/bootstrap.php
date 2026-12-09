<?php

declare(strict_types=1);

/**
 * 零依赖自动加载
 *
 * 正常安装请直接使用 composer 的 vendor/autoload.php。
 * 本文件只为「不装 composer 也要跑测试」的场景兜底，按 PSR-4 规则加载 src 与 tests。
 */

spl_autoload_register(static function (string $class): void {
    static $prefixes = [
        'Qisen\\PathFilter\\Tests\\' => __DIR__ . '/',
        'Qisen\\PathFilter\\' => __DIR__ . '/../src/',
    ];

    foreach ($prefixes as $prefix => $directory) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }
        $relative = substr($class, strlen($prefix));
        $file = $directory . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require $file;
        }

        return;
    }
});
