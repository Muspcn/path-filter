<?php

declare(strict_types=1);

/**
 * path-filter — 按路径模式对嵌套数组做删除、替换与查询
 *
 * @author  琦森 <admin@musp.cn>
 * @license https://opensource.org/licenses/Apache-2.0 Apache-2.0
 */

namespace Qisen\PathFilter\Tests;

use Qisen\PathFilter\PathFilter;

/**
 * 与线性参照实现的随机差分用例
 *
 * 参照实现逐条规则、逐段比对，不使用规则树与缓存。随机数据与随机规则覆盖
 * 通配、数字、单词、正则片段的各种组合，输出必须与参照实现逐键严格相同，
 * 以此证明规则树合并、分支复用与缓存转换没有改变行为。
 */
final class FuzzTest extends TestCase
{
    /**
     * 执行用例
     *
     * @return void
     */
    public function run(): void
    {
        $this->randomRemove(600);
        $this->randomReplace(600);
        $this->randomQuery(400);
    }

    /**
     * 随机数据与参照算法做删除差分
     *
     * @param int $rounds 对照轮数
     * @return void
     */
    private function randomRemove(int $rounds): void
    {
        for ($round = 0; $round < $rounds; $round++) {
            $patterns = [];
            $count = 1 + $round % 5;
            for ($i = 0; $i < $count; $i++) {
                $patterns[] = Reference::pattern($round * 17 + $i);
            }
            // 重复注入一条已有规则，覆盖规则树合并分支
            $patterns[] = $patterns[0];

            $data = Reference::data($round % 4, 1 + $round % 5, $round);
            $this->assertSame(
                Reference::remove($data, $patterns),
                PathFilter::remove($data, $patterns),
                '随机对照第 ' . $round . ' 轮，规则：' . json_encode($patterns, JSON_UNESCAPED_SLASHES)
            );
        }
    }

    /**
     * 随机数据与参照算法做替换差分
     *
     * @param int $rounds 轮数
     * @return void
     */
    private function randomReplace(int $rounds): void
    {
        $replacements = ['***', '匿名', 0, null, ['x' => 1], 1.5];

        for ($round = 0; $round < $rounds; $round++) {
            $rules = [];
            $count = 1 + $round % 5;
            for ($i = 0; $i < $count; $i++) {
                // 关联数组天然去重同一路径模式，同一模式只有一个替换内容
                $rules[Reference::pattern($round * 19 + $i)] = $replacements[($round + $i) % count($replacements)];
            }

            $data = Reference::data($round % 4, 1 + $round % 5, $round);
            $this->assertSame(
                Reference::replace($data, $rules),
                PathFilter::replace($data, $rules),
                '替换随机对照第 ' . $round . ' 轮，规则：'
                . json_encode($rules, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
        }
    }

    /**
     * 随机数据与参照算法做查询差分
     *
     * @param int $rounds 轮数
     * @return void
     */
    private function randomQuery(int $rounds): void
    {
        for ($round = 0; $round < $rounds; $round++) {
            $patterns = [];
            $count = 1 + $round % 5;
            for ($i = 0; $i < $count; $i++) {
                $patterns[] = Reference::pattern($round * 29 + $i);
            }
            $patterns[] = $patterns[0];

            $data = Reference::data($round % 4, 1 + $round % 5, $round);
            $expected = Reference::hits($data, $patterns);

            $this->assertSame(
                array_column($expected, 0),
                PathFilter::paths($data, $patterns),
                '查询路径随机对照第 ' . $round . ' 轮，规则：' . json_encode($patterns, JSON_UNESCAPED_SLASHES)
            );
            $this->assertSame(
                array_column($expected, 1),
                PathFilter::collect($data, $patterns),
                '查询取值随机对照第 ' . $round . ' 轮'
            );
            $this->assertSame(
                $expected === [] ? null : $expected[0][1],
                PathFilter::first($data, $patterns),
                '查询首个随机对照第 ' . $round . ' 轮'
            );
            $this->assertSame(
                $expected !== [],
                PathFilter::has($data, $patterns),
                '查询命中随机对照第 ' . $round . ' 轮'
            );
        }
    }
}
