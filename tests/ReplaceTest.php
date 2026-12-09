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
use stdClass;

/**
 * 替换入口用例
 *
 * 覆盖标量与 null 替换、整棵子树替换、规则顺序即优先级、命中即停、
 * 分段简写与正则（含正则内部的点）、中文替换内容、键顺序与入参不变、
 * 引用槽隔离以及空输入。
 */
final class ReplaceTest extends TestCase
{
    /**
     * 执行用例
     *
     * @return void
     */
    public function run(): void
    {
        $this->basic();
        $this->rulePriority();
        $this->shorthandAndRegex();
        $this->keyOrderAndImmutability();
        $this->referenceSlotIsolation();
        $this->emptyAndInvalid();
        $this->nullKeepsKey();
    }

    /**
     * 基础替换：标量、null、整棵子树
     *
     * @return void
     */
    private function basic(): void
    {
        $this->assertSame(
            ['a' => '***', 'b' => 2],
            PathFilter::replace(['a' => 1, 'b' => 2], ['a' => '***']),
            '单层替换不影响其他键'
        );

        // 替换成 null 时保留键名、值变成 null，与删除语义不同
        $nested = ['user' => ['phone' => '13800000000', 'name' => '张三', 'secret' => ['x' => 1]]];
        $this->assertSame(
            ['user' => ['phone' => '***', 'name' => '张三', 'secret' => null]],
            PathFilter::replace($nested, ['user.phone' => '***', 'user.secret' => null]),
            '替换为 null 时保留键'
        );

        $this->assertSame(
            ['user' => ['phone' => '13800000000', 'name' => '张三', 'secret' => ['y' => 2]]],
            PathFilter::replace($nested, ['user.secret' => ['y' => 2]]),
            '命中分支节点时整棵子树被替换'
        );

        $this->assertSame(
            ['user' => ['phone' => '13800000000', 'name' => '匿名', 'secret' => ['x' => 1]]],
            PathFilter::replace($nested, ['user.name' => '匿名']),
            '中文替换内容原样写入'
        );

        $this->assertSame(
            ['a' => ['b' => 'x'], 'c' => 'x'],
            PathFilter::replace(['a' => ['b' => 1], 'c' => 2], ['*.b' => 'x', 'c' => 'x']),
            '通配与精确规则同时替换'
        );
    }

    /**
     * 替换的规则优先级与命中即停
     *
     * @return void
     */
    private function rulePriority(): void
    {
        $data = ['a' => ['b' => 1, 'c' => 2], 'd' => ['b' => 3]];

        $this->assertSame(
            ['a' => ['b' => '通配', 'c' => 2], 'd' => ['b' => '通配']],
            PathFilter::replace($data, ['*.b' => '通配', 'a.b' => '精确']),
            '同一键命中多条规则时较前规则生效'
        );

        $this->assertSame(
            ['a' => ['b' => '精确', 'c' => 2], 'd' => ['b' => '通配']],
            PathFilter::replace($data, ['a.b' => '精确', '*.b' => '通配']),
            '规则顺序调换后优先级随之调换'
        );

        // 终点命中即停，更深层的规则没有机会执行
        $this->assertSame(
            ['order' => '整体'],
            PathFilter::replace(['order' => ['sn' => 'A1']], ['order' => '整体', 'order.sn' => '单号']),
            '父规则与子规则同时给出'
        );

        // 重复执行结果不变，值已等于替换内容时不产生新数组
        $rules = ['a.b' => 'x', '*.b' => 'y'];
        $once = PathFilter::replace($data, $rules);
        $this->assertSame($once, PathFilter::replace($once, $rules), '重复替换保持幂等');
    }

    /**
     * 替换的分段简写与自定义正则，含成本字段脱敏场景
     *
     * @return void
     */
    private function shorthandAndRegex(): void
    {
        $order = [
            'order_list' => [
                '74' => [
                    'basic' => ['cost_goods_money' => 125.4, 'goods_money' => 158],
                    'goods_data' => [
                        '284751' => [
                            'cost_price' => '125.40',
                            'price' => '158.00',
                            'goods' => ['cost_price' => '0.00'],
                        ],
                    ],
                ],
            ],
        ];

        $result = PathFilter::replace($order, [
            'order_list.\d.goods_data.\d./(cost_price|cost_goods_money)/' => '***',
            'order_list.\d.basic.cost_goods_money' => '***',
        ]);

        $this->assertSame('***', $result['order_list'][74]['goods_data'][284751]['cost_price'], '成本价被替换');
        $this->assertSame('***', $result['order_list'][74]['basic']['cost_goods_money'], '成本合计被替换');
        $this->assertSame('158.00', $result['order_list'][74]['goods_data'][284751]['price'], '售价不受影响');
        $this->assertSame(158, $result['order_list'][74]['basic']['goods_money'], '同层其他字段不变');
        $this->assertSame(
            '0.00',
            $result['order_list'][74]['goods_data'][284751]['goods']['cost_price'],
            '每段只对应一层，再下一层的同名字段不被误替换'
        );

        $list = [
            'name' => '顶层',
            'list' => [
                0 => ['mobile' => '13800000000', 'name' => '张三'],
                1 => ['mobile' => '13900000000', 'name' => '李四'],
            ],
        ];

        $this->assertSame(
            [
                'name' => '顶层',
                'list' => [
                    0 => ['mobile' => '***', 'name' => '匿名'],
                    1 => ['mobile' => '***', 'name' => '匿名'],
                ],
            ],
            PathFilter::replace($list, ['list.\d.mobile' => '***', 'list.\d.name' => '匿名']),
            '\d 命中列表下标'
        );

        $this->assertSame(
            ['name' => '顶层', 'list' => [0 => ['mobile' => '***', 'name' => '张三'], 1 => ['mobile' => '***', 'name' => '李四']]],
            PathFilter::replace($list, ['list.\d.mobile' => '***']),
            '未列出的字段保持不变'
        );

        $this->assertSame(
            ['a' => ['name' => '匿名', 'x' => 1], 'b' => ['name' => '匿名', 'x' => 2], 'name' => '顶层'],
            PathFilter::replace(
                ['a' => ['name' => '张三', 'x' => 1], 'b' => ['name' => '李四', 'x' => 2], 'name' => '顶层'],
                ['*.name' => '匿名']
            ),
            '* 只对应一层，规则终点键必须位于通配段的下一层'
        );

        // 含点键名写成正则片段即可命中，正则内部的 `.` 不再被当成分段符
        $this->assertSame(
            ['price.tag' => '***', 'other' => 'y'],
            PathFilter::replace(['price.tag' => 'x', 'other' => 'y'], ['/(^price[.].*$)/' => '***']),
            '正则片段含点'
        );
    }

    /**
     * 替换后键顺序、类型不变且入参不被修改
     *
     * @return void
     */
    private function keyOrderAndImmutability(): void
    {
        $object = new stdClass();
        $data = ['7' => 'seven', 'name' => 'n', 'gone' => 1, 'z' => ['k' => 1], 'o' => $object];
        $result = PathFilter::replace($data, ['gone' => 2, 'z.k' => 'x']);

        $this->assertSame(
            ['7' => 'seven', 'name' => 'n', 'gone' => 2, 'z' => ['k' => 'x'], 'o' => $object],
            $result,
            '替换结果保持键顺序与值类型'
        );
        $this->assertSame([7, 'name', 'gone', 'z', 'o'], array_keys($result), '数字键不被重排');
        $this->assertSame(
            ['7' => 'seven', 'name' => 'n', 'gone' => 1, 'z' => ['k' => 1], 'o' => $object],
            $data,
            '入参不被修改'
        );
        $this->assertTrue($result['o'] === $object, '对象值按引用复用');
    }

    /**
     * 引用槽不被写穿
     *
     * @return void
     */
    private function referenceSlotIsolation(): void
    {
        $shared = ['phone' => '13800000000', 'name' => '张三'];
        $data = ['r' => &$shared];

        $result = PathFilter::replace($data, ['r.phone' => '***']);
        $this->assertSame(['phone' => '13800000000', 'name' => '张三'], $shared, '引用目标仍是原值');
        $this->assertSame(['phone' => '***', 'name' => '张三'], $result['r'], '替换只作用在返回的新数组上');

        // 替换成数组时同样只写进副本
        $leaf = ['secret' => 'x'];
        $nested = ['m' => ['i' => &$leaf]];
        $result = PathFilter::replace($nested, ['m.i.secret' => ['y' => 1]]);
        $this->assertSame(['secret' => 'x'], $leaf, '深层引用目标未被改写');
        $this->assertSame(['y' => 1], $result['m']['i']['secret'], '深层替换照常生效');
    }

    /**
     * 替换的空输入与非法正则
     *
     * @return void
     */
    private function emptyAndInvalid(): void
    {
        $data = ['a' => 1];
        $this->assertSame($data, PathFilter::replace($data, []), '空规则集原样返回');
        $this->assertSame([], PathFilter::replace([], ['a' => 1]), '空数据原样返回');
        $this->assertSame(
            ['a' => 1],
            PathFilter::replace($data, ['a.b.c' => 2]),
            '未命中规则时不复制数组'
        );
        $this->assertThrows(
            static fn(): array => PathFilter::replace(['a' => ['b' => 1]], ['/(cost_price(/' => 'x']),
            InvalidPatternException::class,
            '非法正则片段抛出异常'
        );
    }

    /**
     * 替换成 null 与删除的语义差别
     *
     * @return void
     */
    private function nullKeepsKey(): void
    {
        $data = ['a' => ['b' => 1, 'c' => 2]];

        $this->assertSame(
            ['a' => ['b' => null, 'c' => 2]],
            PathFilter::replace($data, ['a.b' => null]),
            '替换为 null 时键名保留'
        );
        $this->assertSame(['a' => ['c' => 2]], PathFilter::remove($data, ['a.b']), '删除时键名消失');

        // 值已经是 null 时不产生拷贝，重复调用返回值完全相同
        $maskedOnce = PathFilter::replace($data, ['a.b' => null]);
        $maskedTwice = PathFilter::replace($maskedOnce, ['a.b' => null]);
        $this->assertSame($maskedOnce, $maskedTwice, 'null 替换同样幂等');
        $this->assertTrue($maskedOnce === $maskedTwice, '幂等时复用原数组');
    }
}
