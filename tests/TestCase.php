<?php

declare(strict_types=1);

/**
 * path-filter — 按路径模式对嵌套数组做删除、替换与查询
 *
 * @author  琦森 <admin@musp.cn>
 * @license https://opensource.org/licenses/Apache-2.0 Apache-2.0
 */

namespace Qisen\PathFilter\Tests;

use RuntimeException;
use Throwable;

/**
 * 零依赖测试基类
 *
 * 只提供断言与计数，不依赖 PHPUnit，`php tests/run.php` 即可跑完整套用例。
 */
abstract class TestCase
{
    /**
     * 已通过断言计数
     */
    private int $assertions = 0;

    /**
     * 执行用例
     *
     * @return void
     */
    abstract public function run(): void;

    /**
     * 断言两值严格相同
     *
     * 数组按 `===` 逐层严格比较，键顺序、键类型、值类型都必须一致；
     * 对象按同一实例比较，用于校验值对象被原样复用。
     *
     * @param mixed $expected 期望值
     * @param mixed $actual 实际值
     * @param string $message 断言说明
     * @return void
     */
    protected function assertSame(mixed $expected, mixed $actual, string $message): void
    {
        $this->assertions++;
        if ($actual !== $expected) {
            throw new RuntimeException(
                $message . PHP_EOL
                . '  期望：' . $this->export($expected) . PHP_EOL
                . '  实际：' . $this->export($actual)
            );
        }
    }

    /**
     * 断言条件为真
     *
     * @param bool $condition 条件
     * @param string $message 断言说明
     * @return void
     */
    protected function assertTrue(bool $condition, string $message): void
    {
        $this->assertions++;
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /**
     * 断言条件为假
     *
     * @param bool $condition 条件
     * @param string $message 断言说明
     * @return void
     */
    protected function assertFalse(bool $condition, string $message): void
    {
        $this->assertTrue(!$condition, $message);
    }

    /**
     * 断言值为 null
     *
     * @param mixed $value 待断言值
     * @param string $message 断言说明
     * @return void
     */
    protected function assertNull(mixed $value, string $message): void
    {
        $this->assertTrue($value === null, $message);
    }

    /**
     * 断言回调抛出指定异常
     *
     * @param callable $callback 待执行回调
     * @param class-string<Throwable> $expected 期望异常类名
     * @param string $message 断言说明
     * @return void
     */
    protected function assertThrows(callable $callback, string $expected, string $message): void
    {
        $this->assertions++;
        try {
            $callback();
        } catch (Throwable $throwable) {
            if (!$throwable instanceof $expected) {
                throw new RuntimeException($message . '，实际抛出：' . $throwable::class);
            }

            return;
        }

        throw new RuntimeException($message . '，实际未抛出异常');
    }

    /**
     * 已完成断言条数
     *
     * @return int 条数
     */
    public function assertionCount(): int
    {
        return $this->assertions;
    }

    /**
     * 输出便于阅读的失败详情
     *
     * @param mixed $value 待输出值
     * @return string 单行描述
     */
    private function export(mixed $value): string
    {
        if (is_object($value)) {
            return get_debug_type($value) . '#' . spl_object_hash($value);
        }

        return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
