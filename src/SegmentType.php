<?php

declare(strict_types=1);

/**
 * path-filter — 按路径模式对嵌套数组做删除、替换与查询
 *
 * @author  琦森 <admin@musp.cn>
 * @license https://opensource.org/licenses/Apache-2.0 Apache-2.0
 */

namespace Qisen\PathFilter;

/**
 * 路径片段类型
 *
 * 解析器把路径模式逐段拆成 `[类型, 匹配文本]`，类型取值即本类的常量。
 */
final class SegmentType
{
    /**
     * 精确匹配：片段文本与键名相等
     */
    public const EXACT = 'exact';

    /**
     * 通配匹配：等价于 `*`，命中任意非空键名
     */
    public const ANY = 'any';

    /**
     * 正则匹配：片段文本已是可直接执行的完整 PCRE 模式
     */
    public const REGEX = 'regex';

    /**
     * 仅作为常量容器，禁止实例化
     */
    private function __construct()
    {
    }
}
