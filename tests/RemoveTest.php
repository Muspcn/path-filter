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
 * 删除入口用例
 *
 * 覆盖精确路径、分段简写、自定义正则（含正则内部的点）、数字键、规则顺序与叠加、
 * 键顺序与值类型保持、引用槽隔离、未命中分支零拷贝、空输入、非法正则以及大数据量。
 */
final class RemoveTest extends TestCase
{
    /**
     * 执行用例
     *
     * @return void
     */
    public function run(): void
    {
        $this->basicExactPath();
        $this->shorthandSegments();
        $this->customRegexSegment();
        $this->dotInsideRegexSegment();
        $this->numericSegmentMatchesIntKey();
        $this->ruleOrderAndOverlap();
        $this->keyOrderAndValueTypePreserved();
        $this->referenceSlotIsolation();
        $this->unmatchedBranchUntouched();
        $this->emptyInput();
        $this->invalidRegexThrows();
        $this->largePayload();
    }

    /**
     * 基础精确路径删除
     *
     * @return void
     */
    private function basicExactPath(): void
    {
        $data = ['a' => 1, 'b' => 2];
        $this->assertSame(['b' => 2], PathFilter::remove($data, ['a']), '单层精确路径');

        $nested = ['user' => ['phone' => '13800000000', 'name' => '张三', 'secret' => ['x' => 1]]];
        $this->assertSame(
            ['user' => ['name' => '张三', 'secret' => []]],
            PathFilter::remove($nested, ['user.phone', 'user.secret.x']),
            '多层路径与共享前缀'
        );

        $this->assertSame(
            ['user' => ['phone' => '13800000000', 'name' => '张三']],
            PathFilter::remove($nested, ['user.secret']),
            '命中分支节点时整棵删除'
        );

        // 父规则终止时子规则不再有机会执行，结果与只删除父节点一致
        $this->assertSame(
            [],
            PathFilter::remove(['order' => ['sn' => 'A1']], ['order', 'order.sn']),
            '父规则与子规则同时给出'
        );

        $this->assertSame(
            ['data' => ['user' => ['id' => 1]]],
            PathFilter::remove(['data' => ['user' => ['password' => 'p', 'id' => 1]]], ['data.*.password']),
            '中间层通配'
        );
    }

    /**
     * 分段简写 * \d \w
     *
     * @return void
     */
    private function shorthandSegments(): void
    {
        $list = ['list' => [0 => ['phone' => 'a', 'name' => 'n'], 1 => ['phone' => 'b', 'name' => 'm']]];
        $this->assertSame(
            ['list' => [0 => ['name' => 'n'], 1 => ['name' => 'm']]],
            PathFilter::remove($list, ['list.\d.phone']),
            '\d 命中数字下标'
        );

        $map = ['a' => ['secret' => 1], 'b' => ['secret' => 2], '' => ['secret' => 3]];
        $this->assertSame(
            ['a' => [], 'b' => [], '' => ['secret' => 3]],
            PathFilter::remove($map, ['*.secret']),
            '* 匹配任意非空键名，空串键不命中'
        );

        $this->assertSame(
            ['-' => 2, 'a-b' => 3],
            PathFilter::remove(['a' => 1, 'b_c' => 2, '-' => 2, 'a-b' => 3], ['\w']),
            '\w 只命中字母数字下划线'
        );

        $this->assertSame(
            ['items' => [['v' => 1], ['v' => 2]]],
            PathFilter::remove(['items' => [['sk' => 1, 'v' => 1], ['sk' => 2, 'v' => 2]]], ['items.\d.sk']),
            '列表内按下标删除字段'
        );
    }

    /**
     * 自定义正则片段
     *
     * @return void
     */
    private function customRegexSegment(): void
    {
        $data = ['id' => 1, 'open_id' => 2, 'token' => 3];
        $this->assertSame(
            ['id' => 1],
            PathFilter::remove($data, ['/^(open_id|token)$/']),
            '正则分支命中多个键'
        );

        // 带修正符的片段按正则处理，i 表示忽略大小写
        $this->assertSame(
            [],
            PathFilter::remove(['id' => 1, 'ID' => 2], ['/(^id$)/i']),
            '正则修正符'
        );

        $this->assertSame(
            ['a/b' => 1, 'ab' => 2],
            PathFilter::remove(['a/b' => 1, 'ab' => 2, 'abc' => 3], ['/c$/']),
            '非锚定正则片段'
        );

        // 不以 / 结尾且不含修正符的片段仍是普通精确片段
        $this->assertSame(
            ['/x/' => 1],
            PathFilter::remove(['/x/' => 1], ['/x']),
            '非法则形式退回精确匹配'
        );
    }

    /**
     * 正则片段内部的 `.` 不参与分段
     *
     * 段首的 `/` 会先整体取出「`/正则/修正符`」再看剩下的部分，
     * 因此 `.*`、`\.`、`[.]` 这些含点写法都能命中含点键名。
     *
     * @return void
     */
    private function dotInsideRegexSegment(): void
    {
        $data = ['price.tag' => 'x', 'other' => 'y'];
        $this->assertSame(
            ['other' => 'y'],
            PathFilter::remove($data, ['/price[.].*/']),
            '字符类里的点不再被当成分段符'
        );
        $this->assertSame(
            ['other' => 'y'],
            PathFilter::remove($data, ['/price\\.tag/']),
            '转义点写法'
        );

        // 正则整段取出后，其后的 `.` 仍然作为分段符继续切分
        $nested = ['a' => ['x.y' => 1, 'z' => 2], 'b' => ['x.y' => 3]];
        $this->assertSame(
            ['a' => ['z' => 2], 'b' => ['x.y' => 3]],
            PathFilter::remove($nested, ['a./^x\\.y$/']),
            '正则段与前后普通段混写'
        );

        // 键名含点时 paths() 有歧义，删除按两段解释、只作用于真实层级
        $this->assertSame(
            ['a.b' => 1],
            PathFilter::remove(['a.b' => 1], ['a./b/']),
            '含点键名按两段处理'
        );
    }

    /**
     * 数字片段同时命中整型键与同值字符串键
     *
     * @return void
     */
    private function numericSegmentMatchesIntKey(): void
    {
        $this->assertSame(
            ['05' => 'b', 'five' => 'd'],
            PathFilter::remove([5 => 'a', '05' => 'b', 'five' => 'd'], ['5']),
            '数字片段命中整型键'
        );

        $this->assertSame(
            ['5x' => 'c'],
            PathFilter::remove(['5' => 'a', '5x' => 'c'], ['5']),
            '数字片段命中同值字符串键'
        );

        $list = ['a', 'b', 'c'];
        $this->assertSame(
            [1 => 'b', 2 => 'c'],
            PathFilter::remove($list, ['0']),
            '下标 0 命中列表首元素'
        );

        $this->assertSame(
            ['0x' => 'hex'],
            PathFilter::remove(['0x' => 'hex', 0 => 'zero', '5' => 'five'], ['\d']),
            '\d 只命中全数字键'
        );
    }

    /**
     * 规则顺序无关，父子规则叠加
     *
     * @return void
     */
    private function ruleOrderAndOverlap(): void
    {
        $data = ['a' => ['b' => ['c' => 1, 'z' => 2]], 'x' => ['b' => 3]];
        $this->assertSame(
            ['a' => ['b' => ['z' => 2]], 'x' => ['b' => 3]],
            PathFilter::remove($data, ['a.b.c']),
            '单条深层规则'
        );
        $this->assertSame(
            ['a' => ['b' => []], 'x' => ['b' => 3]],
            PathFilter::remove($data, ['a.b.c', 'a.b.z']),
            '多条同前缀规则'
        );
        $this->assertSame(
            ['a' => ['b' => []], 'x' => ['b' => 3]],
            PathFilter::remove($data, ['a.b.z', 'a.b.c']),
            '规则顺序调换结果一致'
        );
        $this->assertSame(
            ['a' => ['b' => []], 'x' => ['b' => 3]],
            PathFilter::remove($data, ['a.b.c', 'a.b.c', 'a.b.z']),
            '重复规则不改变结果'
        );

        $this->assertSame(
            ['a' => [], 'x' => []],
            PathFilter::remove(['a' => ['b' => 1], 'x' => ['b' => 2]], ['*.b']),
            '通配删除各分支同名字段'
        );

        $this->assertSame(
            ['token' => 'root', 'sub' => []],
            PathFilter::remove(['token' => 'root', 'sub' => ['token' => 'x']], ['sub.token']),
            '精确规则不误伤同名单层键'
        );
    }

    /**
     * 键顺序、数字键不重排，各类值原样保留
     *
     * @return void
     */
    private function keyOrderAndValueTypePreserved(): void
    {
        $data = ['7' => 'seven', '03' => 'three', 'name' => 'n', 'gone' => 1];
        $result = PathFilter::remove($data, ['gone']);
        $this->assertSame([7, '03', 'name'], array_keys($result), '删除后键顺序与键类型不变');

        $object = new stdClass();
        $mixed = [
            'f' => 1.5,
            't' => true,
            'n' => null,
            'z' => 0,
            'e' => '',
            'obj' => $object,
            'gone' => 1,
        ];
        $result = PathFilter::remove($mixed, ['gone']);
        unset($mixed['gone']);
        $this->assertSame($mixed, $result, '标量与对象值类型保留');
        $this->assertSame($object, PathFilter::remove($mixed, ['obj.inner'])['obj'], '对象不进入下一层，整值保留');
    }

    /**
     * 入参里的引用槽不会被写穿到外部变量
     *
     * PHP 复制数组时原样保留引用槽，因此「浅拷贝一份再改写」会直接改到
     * 调用方共享的外部变量上。这里逐层验证引用目标始终不受删除影响。
     *
     * @return void
     */
    private function referenceSlotIsolation(): void
    {
        $shared = ['phone' => '13800000000', 'keep' => 1];
        $data = ['r' => &$shared, 'plain' => 1];

        $result = PathFilter::remove($data, ['r.phone']);
        $this->assertSame(['phone' => '13800000000', 'keep' => 1], $shared, '引用目标未被删除');
        $this->assertSame(['keep' => 1], $result['r'], '删除只作用在返回的新数组上');
        $this->assertSame(['r' => ['phone' => '13800000000', 'keep' => 1], 'plain' => 1], $data, '入参本身不变');

        // 引用链更深时，每一层都各自断开，写不到最外层的变量
        $leaf = ['phone' => '138'];
        $inner = ['deep' => &$leaf];
        $deep = ['m' => ['i' => &$inner]];
        $result = PathFilter::remove($deep, ['m.i.deep.phone']);
        $this->assertSame(['phone' => '138'], $leaf, '两层引用链的引用目标未被删除');
        $this->assertSame([], $result['m']['i']['deep'], '深层命中照常删除');

        // 同一个引用的两个槽位各自独立，删一个不影响另一个
        $twice = ['k' => 'v'];
        $result = PathFilter::remove(['a' => &$twice, 'b' => &$twice], ['a']);
        $this->assertSame(['k' => 'v'], $twice, '同一引用的两个槽位都不被改写');
        $this->assertSame(['b' => ['k' => 'v']], $result, '被删的只有命中的那个槽位');
    }

    /**
     * 未命中规则时不产生拷贝，且入参不被修改
     *
     * @return void
     */
    private function unmatchedBranchUntouched(): void
    {
        $data = ['a' => ['b' => 1, 'c' => range(1, 50)], 'd' => 2];
        $snapshot = $data;

        $result = PathFilter::remove($data, ['nope']);
        $this->assertSame($data, $result, '全未命中时数据完整返回');
        $this->assertSame($snapshot, $data, '入参未被修改');

        $result = PathFilter::remove($data, ['a.b']);
        $this->assertSame(['a' => ['c' => $data['a']['c']], 'd' => 2], $result, '命中层复制，未命中分支复用原数组');
        $this->assertSame($snapshot, $data, '命中删除后入参仍未被修改');
    }

    /**
     * 空数据与空规则
     *
     * @return void
     */
    private function emptyInput(): void
    {
        $this->assertSame([], PathFilter::remove([], ['a']), '空数据');
        $this->assertSame(['a' => 1], PathFilter::remove(['a' => 1], []), '空规则列表');
        $this->assertSame(
            ['' => 'empty'],
            PathFilter::remove(['' => 'empty'], ['*']),
            '* 不匹配空字符串键'
        );

        // 空串规则退化为精确匹配空字符串键
        $this->assertSame(
            ['a' => 1],
            PathFilter::remove(['' => 'empty', 'a' => 1], ['']),
            '空串规则命中空键'
        );
        $this->assertSame(
            ['a' => ['b' => 1]],
            PathFilter::remove(['a' => ['' => 'x', 'b' => 1]], ['a.']),
            '末段为空串'
        );

        $this->assertSame(
            ['a.b' => 1],
            PathFilter::remove(['a.b' => 1], ['a.b']),
            '含点键名按两段处理，不误删'
        );
    }

    /**
     * 非法正则片段抛异常
     *
     * @return void
     */
    private function invalidRegexThrows(): void
    {
        $this->assertThrows(
            static fn(): array => PathFilter::remove(['a' => 1], ['/([/']),
            InvalidPatternException::class,
            '非法正则片段应抛异常'
        );
        $this->assertThrows(
            static fn(): array => PathFilter::remove(['a' => 1], ['a./(+/']),
            InvalidPatternException::class,
            '中间段非法正则应抛异常'
        );
        // 修正符非法同样视为非法正则
        $this->assertThrows(
            static fn(): array => PathFilter::remove(['a' => 1], ['/a/z']),
            InvalidPatternException::class,
            '非法修正符应抛异常'
        );
    }

    /**
     * 大数据量下规则条数不影响单键匹配耗时
     *
     * @return void
     */
    private function largePayload(): void
    {
        $rows = [];
        for ($i = 0; $i < 800; $i++) {
            $rows[] = [
                'id' => $i,
                'name' => '用户' . $i,
                'profile' => ['phone' => '13800000000', 'address' => '地址', 'level' => 1],
                'orders' => [['sn' => 'A', 'pay' => ['card_no' => '6222', 'amount' => 1]]],
            ];
        }

        $patterns = [];
        foreach (['phone', 'address', 'card_no', 'name', 'sn'] as $field) {
            $patterns[] = '*.profile.' . $field;
            $patterns[] = '*.orders.\d.pay.' . $field;
        }

        $result = PathFilter::remove($rows, $patterns);
        $this->assertSame(800, count($result), '行数不变');
        $this->assertSame(
            ['id' => 0, 'name' => '用户0', 'profile' => ['level' => 1], 'orders' => [['sn' => 'A', 'pay' => ['amount' => 1]]]],
            $result[0],
            '首行脱敏结果'
        );
        $this->assertSame(
            ['id' => 799, 'name' => '用户799', 'profile' => ['level' => 1], 'orders' => [['sn' => 'A', 'pay' => ['amount' => 1]]]],
            $result[799],
            '末行脱敏结果'
        );
    }
}
