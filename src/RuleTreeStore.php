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
 * 规则树缓存
 *
 * 按规则集指纹缓存编译结果，同一组模式重复调用不再解析。
 * 缓存只存规则树结构，替换内容不参与缓存，因此同一组模式换替换内容仍逐次生效。
 *
 * 常驻进程（Workerman、Swoole、队列 worker 等）里规则集数量无界增长时，
 * 达到上限会整体清空重建，可用 setLimit() 调整上限或 clear() 主动释放。
 */
final class RuleTreeStore
{
    /**
     * 默认缓存的规则树数量上限
     */
    public const DEFAULT_LIMIT = 64;

    /**
     * @var array<string, RuleTree> 指纹到规则树的映射
     */
    private static array $trees = [];

    /**
     * @var int 当前缓存上限
     */
    private static int $limit = self::DEFAULT_LIMIT;

    /**
     * 取规则集对应的规则树，未缓存时编译
     *
     * @param RuleSet $set 规则集
     * @param PatternParser $parser 片段解析器
     * @return RuleTree 规则树
     */
    public static function get(RuleSet $set, PatternParser $parser): RuleTree
    {
        $fingerprint = $set->fingerprint();
        if (isset(self::$trees[$fingerprint])) {
            return self::$trees[$fingerprint];
        }

        if (count(self::$trees) >= self::$limit) {
            self::$trees = [];
        }

        return self::$trees[$fingerprint] = RuleTree::compile($set, $parser);
    }

    /**
     * 调整缓存上限
     *
     * @param int $limit 上限条数，小于 1 时按 1 处理
     * @return void
     */
    public static function setLimit(int $limit): void
    {
        self::$limit = max(1, $limit);
        if (count(self::$trees) > self::$limit) {
            self::$trees = array_slice(self::$trees, -self::$limit, null, true);
        }
    }

    /**
     * 当前缓存条数
     *
     * @return int 条数
     */
    public static function count(): int
    {
        return count(self::$trees);
    }

    /**
     * 清空缓存
     *
     * @return void
     */
    public static function clear(): void
    {
        self::$trees = [];
    }

    /**
     * 仅作为静态容器，禁止实例化
     */
    private function __construct()
    {
    }
}
