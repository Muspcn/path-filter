<?php

declare(strict_types=1);

/**
 * path-filter — 按路径模式对嵌套数组做删除、替换与查询
 *
 * @author  琦森 <admin@musp.cn>
 * @license https://opensource.org/licenses/Apache-2.0 Apache-2.0
 */

namespace Qisen\PathFilter\Tests;

use Qisen\PathFilter\Exception\InvalidPatternException;
use Qisen\PathFilter\PathFilter;

/**
 * 查询入口用例
 *
 * 覆盖 matches()、collect()、paths() 的路径与命中口径，first()/has() 的早退语义，
 * 查询与删除、替换之间的行为一致性，以及匹配期正则出错时的失败即停。
 */
final class QueryTest extends TestCase
{
    /**
     * 执行用例
     *
     * @return void
     */
    public function run(): void
    {
        $this->entries();
        $this->firstAndHas();
        $this->consistentWithMutation();
        $this->ruleWrittenWrongHasNoHit();
        $this->regexMatchFailureThrows();
    }

    /**
     * 查询入口：matches、collect、paths 的路径与命中口径
     *
     * @return void
     */
    private function entries(): void
    {
        $data = [
            'order_list' => [
                '74' => [
                    'basic' => ['cost_goods_money' => 125.4, 'goods_money' => 158],
                    'goods_data' => [
                        '284751' => ['cost_price' => '125.40', 'price' => '158.00'],
                    ],
                ],
            ],
        ];
        $patterns = [
            'order_list.\d.goods_data.\d./(cost_price|cost_goods_money)/',
            'order_list.\d.basic.cost_goods_money',
        ];

        $this->assertSame(
            ['order_list.74.basic.cost_goods_money', 'order_list.74.goods_data.284751.cost_price'],
            PathFilter::paths($data, $patterns),
            'paths 返回真实键名拼接的具体路径，顺序按数据遍历而非规则顺序'
        );
        $this->assertSame(
            [125.4, '125.40'],
            PathFilter::collect($data, $patterns),
            'collect 与 paths 顺序一一对应'
        );
        $this->assertSame(
            ['order_list.74.basic.cost_goods_money' => 125.4, 'order_list.74.goods_data.284751.cost_price' => '125.40'],
            PathFilter::matches($data, $patterns),
            'matches 返回路径到值的映射'
        );

        // 命中的是分支节点时整棵子树作为值返回，且不再深入
        $tree = ['a' => ['b' => ['c' => 1]], 'd' => 2];
        $this->assertSame(
            ['a.b' => ['c' => 1]],
            PathFilter::matches($tree, ['a.b', 'a.b.c']),
            '父规则命中即停，子规则不再记录'
        );
        $this->assertSame(
            ['a'],
            PathFilter::paths($tree, ['a', 'a.b', 'a.b.c']),
            '父规则命中即停，更深的规则不会再记录路径'
        );

        // 命中值为 null 仍算命中
        $this->assertSame(
            ['x.y' => null],
            PathFilter::matches(['x' => ['y' => null]], ['x.y']),
            '值为 null 的节点同样命中'
        );

        // 空输入
        $this->assertSame([], PathFilter::collect([], ['a']), '空数据无命中');
        $this->assertSame([], PathFilter::paths($tree, []), '空规则无命中');
        $this->assertFalse(PathFilter::has($tree, []), '空规则不算命中');
        $this->assertSame([], PathFilter::matches($tree, ['z.z.z']), '未命中规则返回空');
    }

    /**
     * first 与 has 的早退语义
     *
     * @return void
     */
    private function firstAndHas(): void
    {
        $data = ['list' => [0 => ['mobile' => '13800000000'], 1 => ['mobile' => '13900000000']]];

        $this->assertSame('13800000000', PathFilter::first($data, ['list.\d.mobile']), 'first 取遍历到的首个命中');
        $this->assertSame('13800000000', PathFilter::first($data, ['list.*.mobile']), 'first 与 \\d、* 口径一致');
        $this->assertTrue(PathFilter::has($data, ['list.\d.mobile']), 'has 命中为真');
        $this->assertTrue(PathFilter::has($data, ['list.0.mobile']), 'has 精确路径命中');
        $this->assertFalse(PathFilter::has($data, ['list.\d.phone']), 'has 未命中为假');
        $this->assertNull(PathFilter::first($data, ['list.\d.phone']), 'first 未命中默认返回 null');
        $this->assertSame('缺省', PathFilter::first($data, ['list.\d.phone'], '缺省'), 'first 支持缺省值');

        // 命中的值是数组时原样返回
        $this->assertSame(['mobile' => '13800000000'], PathFilter::first($data, ['list.\d']), 'first 返回整棵子树');

        // 空数组入参
        $this->assertFalse(PathFilter::has([], ['a.b']), '空数据 has 为假');
        $this->assertNull(PathFilter::first([], ['a.b']), '空数据 first 返回缺省');
    }

    /**
     * 查询入口与变更入口的行为一致性
     *
     * @return void
     */
    private function consistentWithMutation(): void
    {
        for ($round = 0; $round < 120; $round++) {
            $patterns = [];
            $count = 1 + $round % 4;
            for ($i = 0; $i < $count; $i++) {
                $patterns[] = Reference::pattern($round * 23 + $i);
            }
            $data = Reference::data($round % 4, 1 + $round % 5, $round);

            $paths = PathFilter::paths($data, $patterns);
            $removed = Reference::countRemoved(PathFilter::remove($data, $patterns), $data);

            // 命中数量必须等于删除节点数量，未命中则 remove 必须原样返回
            $this->assertSame($removed, count($paths), '第 ' . $round . ' 轮命中数与删除数一致');
            $this->assertSame($paths === [], $removed === 0, '第 ' . $round . ' 轮空命中不改动数据');
            $this->assertSame(PathFilter::has($data, $patterns), $paths !== [], '第 ' . $round . ' 轮 has 与 paths 一致');
            $this->assertSame(
                $paths === [] ? null : PathFilter::collect($data, $patterns)[0],
                PathFilter::first($data, $patterns),
                '第 ' . $round . ' 轮 first 与 collect 一致'
            );

            // 用命中的路径逐条替换成统一值后，再按同规则查询应全部命中同一值
            $replaceMap = [];
            foreach ($patterns as $pattern) {
                $replaceMap[$pattern] = '@';
            }
            $masked = PathFilter::replace($data, $replaceMap);
            $this->assertSame(
                array_fill(0, count($paths), '@'),
                PathFilter::collect($masked, $patterns),
                '第 ' . $round . ' 轮替换后命中值全部为替换内容'
            );
            $this->assertSame(
                $paths,
                PathFilter::paths($masked, $patterns),
                '第 ' . $round . ' 轮替换不改变命中的键路径'
            );
        }
    }

    /**
     * 规则写错时查询入口可直接给出「命中 0 条」的诊断
     *
     * 复现括号分组写成裸片段的场景：`(cost_price|cost_goods_money)` 会被当成字面键名，
     * 因此一条都命中不到；写成 `/正则/` 形式后才有命中。
     *
     * @return void
     */
    private function ruleWrittenWrongHasNoHit(): void
    {
        $data = ['order_list' => ['74' => ['goods_data' => ['284751' => ['cost_price' => '125.40', 'price' => '158.00']]]]];

        $this->assertSame(
            [],
            PathFilter::paths($data, ['order_list.\d.goods_data.\d.(cost_price|cost_goods_money)']),
            '分组写法没有命中'
        );
        $this->assertFalse(
            PathFilter::has($data, ['order_list.\d.goods_data.\d.(cost_price|cost_goods_money)']),
            '分组写法 has 为假'
        );
        $this->assertSame(
            ['order_list.74.goods_data.284751.cost_price'],
            PathFilter::paths($data, ['order_list.\d.goods_data.\d./(cost_price|cost_goods_money)/']),
            '改成正则片段后命中'
        );
    }

    /**
     * 匹配期正则出错必须抛出，不能静默当作不命中
     *
     * `preg_match()` 在运行期出错时返回 false，与「不命中」的 0 是两个值。
     * `/u` 遇上非法 UTF-8 键名、回溯上限打满都属于这种情况，静默放过等于漏脱敏，
     * 因此六类入口一律抛 InvalidPatternException。
     *
     * @return void
     */
    private function regexMatchFailureThrows(): void
    {
        $badKey = "\xC3\x28bad";
        $data = [$badKey => 'v', 'phone' => '13800000000'];
        $pattern = '/\\w+/u';

        $this->assertThrows(
            static fn(): bool => PathFilter::has($data, [$pattern]),
            InvalidPatternException::class,
            'has 匹配期出错应抛出'
        );
        $this->assertThrows(
            static fn(): array => PathFilter::paths($data, [$pattern]),
            InvalidPatternException::class,
            'paths 匹配期出错应抛出'
        );
        $this->assertThrows(
            static fn(): array => PathFilter::collect($data, [$pattern]),
            InvalidPatternException::class,
            'collect 匹配期出错应抛出'
        );
        $this->assertThrows(
            static fn(): array => PathFilter::matches($data, [$pattern]),
            InvalidPatternException::class,
            'matches 匹配期出错应抛出'
        );
        $this->assertThrows(
            static fn(): array => PathFilter::remove($data, [$pattern]),
            InvalidPatternException::class,
            'remove 匹配期出错应抛出'
        );
        $this->assertThrows(
            static fn(): array => PathFilter::replace($data, [$pattern => '***']),
            InvalidPatternException::class,
            'replace 匹配期出错应抛出'
        );

        // 键名合法时 `/u` 照常匹配；不写 `u` 时按字节匹配，非法序列不算出错
        $this->assertSame(['phone'], PathFilter::paths(['phone' => 'v'], [$pattern]), '合法 UTF-8 键不受影响');
        $this->assertTrue(PathFilter::has([$badKey => 'v'], ['/\\w+/']), '不写 u 修正符时按字节匹配');

        // 回溯上限打满同样是匹配期错误
        $original = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '100');
        try {
            $this->assertThrows(
                static fn(): array => PathFilter::remove([str_repeat('a', 40) . 'b' => 'v'], ['/(a+)+$/']),
                InvalidPatternException::class,
                '回溯上限打满应抛出'
            );
        } finally {
            ini_set('pcre.backtrack_limit', (string) $original);
        }
    }
}
