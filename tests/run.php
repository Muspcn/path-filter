<?php

declare(strict_types=1);

/**
 * 零依赖测试入口
 *
 * 装了 composer 就用它的自动加载，没装则回退到 tests/bootstrap.php 按 PSR-4 载入，
 * 因此 `php tests/run.php` 在裸仓库里也能直接跑完整套用例。
 *
 * 用法：
 * - `php tests/run.php`         跑全部用例
 * - `php tests/run.php Remove`  只跑类名包含 Remove 的用例
 *
 * @author  琦森 <admin@musp.cn>
 * @license https://opensource.org/licenses/Apache-2.0 Apache-2.0
 */

namespace Qisen\PathFilter\Tests;

use Qisen\PathFilter\PathFilter;
use Qisen\PathFilter\RuleTreeStore;
use Throwable;

$composerAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require $composerAutoload;
} else {
    require __DIR__ . '/bootstrap.php';
}

$classes = [
    RemoveTest::class,
    ReplaceTest::class,
    QueryTest::class,
    CacheTest::class,
    ParserTest::class,
    FuzzTest::class,
];

$filter = $argv[1] ?? '';
if ($filter !== '') {
    $classes = array_values(array_filter(
        $classes,
        static fn(string $class): bool => stripos(substr($class, strrpos($class, '\\') + 1), $filter) !== false
    ));
}

if ($classes === []) {
    fwrite(STDERR, '没有匹配的用例：' . $filter . PHP_EOL);
    exit(2);
}

$total = 0;
foreach ($classes as $class) {
    /** @var TestCase $case */
    $case = new $class();
    $started = microtime(true);
    try {
        $case->run();
    } catch (Throwable $throwable) {
        fwrite(
            STDERR,
            sprintf(
                '%s 失败：%s%s  位置：%s:%d%s',
                $class,
                $throwable->getMessage(),
                PHP_EOL,
                $throwable->getFile(),
                $throwable->getLine(),
                PHP_EOL
            )
        );
        exit(1);
    }

    $count = $case->assertionCount();
    $total += $count;
    printf(
        '%-12s 断言 %6d 条，耗时 %6.1f ms%s',
        substr($class, strrpos($class, '\\') + 1),
        $count,
        (microtime(true) - $started) * 1000,
        PHP_EOL
    );
}

// 顺带验证两个主动释放缓存的入口
PathFilter::clearCache();
RuleTreeStore::clear();

echo '全部通过，断言合计：' . $total . PHP_EOL;
exit(0);
