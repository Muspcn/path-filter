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
 * 静态门面：使用内置 DSL 的一行式调用入口
 *
 * 全部方法转发给同一个 PathProcessor 实例。需要自定义片段写法时改用
 * `new PathProcessor($parser)`，本门面只服务默认的 `* \d \w /正则/` 语法。
 *
 * ```
 * use Qisen\PathFilter\PathFilter;
 *
 * $masked = PathFilter::replace($order, [
 *     'order_list.\d.goods_data.\d./(cost_price|cost_goods_money)/' => '***',
 *     'order_list.\d.basic.cost_goods_money' => '***',
 * ]);
 * ```
 */
final class PathFilter
{
    /**
     * @var PathProcessor 共享处理器
     */
    private static PathProcessor $processor;

    /**
     * 删除命中路径模式的节点
     *
     * @param array $data 待处理数据
     * @param array $patterns 路径模式规则列表，顺序即优先级
     * @return array 处理后的数据，入参不会被修改
     */
    public static function remove(array $data, array $patterns): array
    {
        return self::processor()->remove($data, $patterns);
    }

    /**
     * 把命中路径模式的节点整体替换成指定内容
     *
     * @param array $data 待处理数据
     * @param array $rules 路径模式到替换内容的映射，键为路径模式
     * @return array 处理后的数据，入参不会被修改
     */
    public static function replace(array $data, array $rules): array
    {
        return self::processor()->replace($data, $rules);
    }

    /**
     * 查询命中路径模式的节点，返回「具体键路径 => 命中值」的关联数组
     *
     * @param array $data 待查询数据
     * @param array $patterns 路径模式规则列表
     * @return array<string, mixed> 命中路径与命中值
     */
    public static function matches(array $data, array $patterns): array
    {
        return self::processor()->matches($data, $patterns);
    }

    /**
     * 收集命中路径模式的节点值
     *
     * @param array $data 待查询数据
     * @param array $patterns 路径模式规则列表
     * @return array<int, mixed> 命中值列表
     */
    public static function collect(array $data, array $patterns): array
    {
        return self::processor()->collect($data, $patterns);
    }

    /**
     * 收集命中路径模式的具体键路径
     *
     * @param array $data 待查询数据
     * @param array $patterns 路径模式规则列表
     * @return array<int, string> 键路径列表
     */
    public static function paths(array $data, array $patterns): array
    {
        return self::processor()->paths($data, $patterns);
    }

    /**
     * 取第一个命中路径模式的节点值
     *
     * @param array $data 待查询数据
     * @param array $patterns 路径模式规则列表
     * @param mixed $default 未命中时的返回值
     * @return mixed 首个命中值或默认值
     */
    public static function first(array $data, array $patterns, mixed $default = null): mixed
    {
        return self::processor()->first($data, $patterns, $default);
    }

    /**
     * 判断是否存在命中路径模式的节点
     *
     * @param array $data 待查询数据
     * @param array $patterns 路径模式规则列表
     * @return bool 是否命中
     */
    public static function has(array $data, array $patterns): bool
    {
        return self::processor()->has($data, $patterns);
    }

    /**
     * 共享处理器
     *
     * @return PathProcessor 使用内置 DSL 的处理器
     */
    public static function processor(): PathProcessor
    {
        return self::$processor ??= new PathProcessor();
    }

    /**
     * 释放规则树缓存，常驻进程内存敏感时可调用
     *
     * @return void
     */
    public static function clearCache(): void
    {
        RuleTreeStore::clear();
    }

    /**
     * 仅作为静态容器，禁止实例化
     */
    private function __construct()
    {
    }
}
