<?php

declare(strict_types=1);

/**
 * path-filter — 按路径模式对嵌套数组做删除、替换与查询
 *
 * @author  琦森 <admin@musp.cn>
 * @license https://opensource.org/licenses/Apache-2.0 Apache-2.0
 */

namespace Qisen\PathFilter;

use Qisen\PathFilter\Exception\InvalidPatternException;

/**
 * 规则树遍历引擎
 *
 * 变更（删除、替换）与查询（收集命中）共用同一次遍历：
 * 按键名解析规则树分支的逻辑只保留一份，两类入口的命中口径不可能分叉。
 *
 * @internal 供 PathProcessor 内部调用，不属于公开 API
 */
final class PathTraverser
{
    /**
     * 执行变更：`$values` 为 null 时删除命中键，否则用同序号位置的内容整体替换
     *
     * @param array $data 待处理数据
     * @param RuleTree $tree 规则树
     * @param array|null $values 与规则顺序对齐的替换内容列表，null 表示删除
     * @return array 处理后的数据，入参不会被修改
     */
    public static function mutate(array $data, RuleTree $tree, ?array $values): array
    {
        $query = null;
        $changed = false;

        return self::walk($data, RuleTree::ROOT, $tree, $values, $query, $changed);
    }

    /**
     * 执行查询：收集命中的键路径与值，不改动数据
     *
     * @param array $data 待查询数据
     * @param RuleTree $tree 规则树
     * @param bool $firstOnly 是否命中即停，只取首个命中
     * @return array<int, array{0:string, 1:mixed}> 命中列表，元素为 `[具体键路径, 命中值]`
     */
    public static function query(array $data, RuleTree $tree, bool $firstOnly): array
    {
        $query = ['hits' => [], 'trail' => [], 'stop' => false, 'firstOnly' => $firstOnly];
        $changed = false;

        self::walk($data, RuleTree::ROOT, $tree, null, $query, $changed);

        return $query['hits'];
    }

    /**
     * 沿规则树遍历一层数据
     *
     * 变更模式下未发生改动时直接返回原数组，利用写时复制避免整树重建。
     *
     * @param array $node 当前数据节点
     * @param int $treeId 命中的规则树节点编号
     * @param RuleTree $tree 规则树，合并节点会写回其节点池
     * @param array|null $values 替换内容列表，null 表示删除
     * @param array|null $query 查询状态 `[hits, trail, stop, firstOnly]`，按引用传递，null 表示变更模式
     * @param bool $changed 输出参数，本层是否发生改动
     * @return array 处理后的数据节点
     */
    private static function walk(
        array $node,
        int $treeId,
        RuleTree $tree,
        ?array $values,
        ?array &$query,
        bool &$changed
    ): array {
        $nodes = &$tree->nodes;
        $branch = $nodes[$treeId];
        $exact = $branch['exact'];
        $anyId = $branch['any'];
        $regex = $branch['regex'];
        $hasRegex = $regex !== [];
        $isQuery = $query !== null;
        $result = null;
        $changed = false;

        foreach ($node as $key => $value) {
            $first = -1;
            $extra = null;

            if (isset($exact[$key])) {
                $first = $exact[$key];
                // 数字片段在编译期已被 PHP 归一为整型键，字符串键需要回看一次
                if (is_string($key) && (string)(int)$key === $key && isset($exact[(int)$key])) {
                    $extra = [$exact[(int)$key]];
                }
            } elseif (is_int($key) && $key > 0 && isset($exact[(string)$key])) {
                // 整型键可能对应规则中另一种存储形式的数字片段
                $first = $exact[(string)$key];
            }

            if ($anyId !== -1 && $key !== '') {
                if ($first === -1) {
                    $first = $anyId;
                } else {
                    $extra[] = $anyId;
                }
            }

            if ($hasRegex) {
                $subject = (string)$key;
                foreach ($regex as $pattern => $childId) {
                    $matched = preg_match($pattern, $subject);
                    if ($matched === false) {
                        // 匹配期出错（/u 遇非法 UTF-8 键名、回溯上限打满）必须抛出，静默当作不命中会漏脱敏
                        throw new InvalidPatternException(sprintf(
                            '路径片段正则匹配失败：%s（%s）',
                            $pattern,
                            preg_last_error_msg()
                        ));
                    }

                    if ($matched === 1) {
                        if ($first === -1) {
                            $first = $childId;
                        } else {
                            $extra[] = $childId;
                        }
                    }
                }
            }

            if ($first === -1) {
                continue;
            }

            $childId = $first;
            if ($extra !== null) {
                // 同一层可同时命中精确、通配与多条正则，先去重再合并分支
                $ids = [$first];
                foreach ($extra as $id) {
                    if (!in_array($id, $ids, true)) {
                        $ids[] = $id;
                    }
                }
                $childId = count($ids) > 1 ? $tree->merge($ids) : $first;
            }

            $termIndex = $nodes[$childId]['termIndex'];
            if ($termIndex === -1 && !is_array($value)) {
                continue;
            }

            if ($isQuery) {
                $query['trail'][] = $key;
                if ($termIndex !== -1) {
                    $query['hits'][] = [implode('.', $query['trail']), $value];
                    if ($query['firstOnly']) {
                        $query['stop'] = true;
                    }
                } else {
                    $subChanged = false;
                    self::walk($value, $childId, $tree, null, $query, $subChanged);
                }
                array_pop($query['trail']);
                if ($query['stop']) {
                    return $node;
                }
                continue;
            }

            if ($termIndex !== -1) {
                if ($values === null) {
                    $changed = true;
                    if ($result === null) {
                        $result = self::detached($node);
                    }
                    unset($result[$key]);
                } elseif ($value !== $values[$termIndex]) {
                    // 值已经等于替换内容时不复制该层，重复脱敏保持幂等
                    $changed = true;
                    if ($result === null) {
                        $result = self::detached($node);
                    }
                    $result[$key] = $values[$termIndex];
                }
            } else {
                $subChanged = false;
                $sub = self::walk($value, $childId, $tree, $values, $query, $subChanged);
                if ($subChanged) {
                    $changed = true;
                    if ($result === null) {
                        $result = self::detached($node);
                    }
                    $result[$key] = $sub;
                }
            }
        }

        return $result ?? $node;
    }

    /**
     * 浅拷贝本层并断开引用槽
     *
     * PHP 复制数组时原样保留引用槽，改写副本会写穿调用方共享的外部变量，
     * 只有逐键普通赋值才能让副本与入参彻底无关。
     *
     * @param array $node 当前数据节点
     * @return array 与入参无引用关联的本层副本
     */
    private static function detached(array $node): array
    {
        $copy = [];
        foreach ($node as $key => $value) {
            $copy[$key] = $value;
        }

        return $copy;
    }

    /**
     * 仅作为静态容器，禁止实例化
     */
    private function __construct()
    {
    }
}
