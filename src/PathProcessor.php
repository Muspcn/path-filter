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
 * 路径模式处理器
 *
 * 三类入口共用同一组规则语法：
 * - 变更：remove() 删除命中节点、replace() 把命中节点整体换成指定内容
 * - 查询：matches() 取「键路径 => 值」、collect() 取命中值列表、paths() 取命中的具体键路径
 * - 判断：has() 是否存在命中、first() 取首个命中值（后两者命中即停止遍历）
 *
 * 语义约定：
 * 1. 命中终点即停止，不再深入该键内部，即使其子层也符合规则（三类入口口径一致）；
 * 2. 多条规则命中同一个键时，较前一条规则生效；
 * 3. 未命中规则的分支直接复用原数组，入参不会被修改，返回新数组；
 * 4. 键名含 `.` 时 paths() 拼出的路径有歧义，请改用 collect() 或自行按层遍历。
 *
 * 需要自定义片段写法时，继承 PatternParser 并注入本类即可，无需改动遍历与缓存：
 * ```
 * $processor = new PathProcessor(new TagPatternParser());
 * $processor->replace($data, ['#username' => '***']);
 * ```
 */
class PathProcessor
{
    /**
     * @var PatternParser 片段解析器
     */
    private PatternParser $parser;

    /**
     * @param PatternParser|null $parser 片段解析器，默认使用内置 DSL
     */
    public function __construct(?PatternParser $parser = null)
    {
        $this->parser = $parser ?? new DefaultPatternParser();
    }

    /**
     * 当前使用的片段解析器
     *
     * @return PatternParser 解析器
     */
    public function parser(): PatternParser
    {
        return $this->parser;
    }

    /**
     * 删除命中路径模式的节点
     *
     * @param array $data 待处理数据
     * @param array $patterns 路径模式规则列表，顺序即优先级
     * @return array 处理后的数据，入参不会被修改
     * @throws InvalidPatternException 正则片段非法时抛出
     */
    public function remove(array $data, array $patterns): array
    {
        if ($data === [] || $patterns === []) {
            return $data;
        }

        $set = RuleSet::of($patterns, $this->parser);

        return PathTraverser::mutate($data, RuleTreeStore::get($set, $this->parser), null);
    }

    /**
     * 把命中路径模式的节点整体替换成指定内容
     *
     * 规则写成「路径模式 => 替换内容」的关联数组，替换内容可以是标量、数组或 null。
     * 替换成 null 时保留键名、值变成 null，与 remove() 移除键名不同。
     * 想让某条规则覆盖另一条，把更具体的规则写在前面。
     *
     * @param array $data 待处理数据
     * @param array $rules 路径模式到替换内容的映射，键为路径模式
     * @return array 处理后的数据，入参不会被修改
     * @throws InvalidPatternException 正则片段非法时抛出
     */
    public function replace(array $data, array $rules): array
    {
        if ($data === [] || $rules === []) {
            return $data;
        }

        $set = RuleSet::mapping($rules, $this->parser);

        return PathTraverser::mutate($data, RuleTreeStore::get($set, $this->parser), $set->values());
    }

    /**
     * 查询命中路径模式的节点，返回「具体键路径 => 命中值」的关联数组
     *
     * 键路径由数据里真实的键名拼接而成，如 `order_list.74.basic.cost_goods_money`，
     * 返回空数组即规则一条都没命中，可直接用来排查规则写法。
     *
     * @param array $data 待查询数据
     * @param array $patterns 路径模式规则列表
     * @return array<string, mixed> 命中路径与命中值
     * @throws InvalidPatternException 正则片段非法时抛出
     */
    public function matches(array $data, array $patterns): array
    {
        $out = [];
        foreach ($this->hits($data, $patterns, false) as [$path, $value]) {
            $out[$path] = $value;
        }

        return $out;
    }

    /**
     * 收集命中路径模式的节点值，顺序与数据遍历顺序一致
     *
     * @param array $data 待查询数据
     * @param array $patterns 路径模式规则列表
     * @return array<int, mixed> 命中值列表
     * @throws InvalidPatternException 正则片段非法时抛出
     */
    public function collect(array $data, array $patterns): array
    {
        return array_column($this->hits($data, $patterns, false), 1);
    }

    /**
     * 收集命中路径模式的具体键路径
     *
     * @param array $data 待查询数据
     * @param array $patterns 路径模式规则列表
     * @return array<int, string> 键路径列表
     * @throws InvalidPatternException 正则片段非法时抛出
     */
    public function paths(array $data, array $patterns): array
    {
        return array_column($this->hits($data, $patterns, false), 0);
    }

    /**
     * 取第一个命中路径模式的节点值，命中即停止遍历
     *
     * @param array $data 待查询数据
     * @param array $patterns 路径模式规则列表
     * @param mixed $default 未命中时的返回值
     * @return mixed 首个命中值，未命中返回 $default
     * @throws InvalidPatternException 正则片段非法时抛出
     */
    public function first(array $data, array $patterns, mixed $default = null): mixed
    {
        $hits = $this->hits($data, $patterns, true);

        return $hits === [] ? $default : $hits[0][1];
    }

    /**
     * 判断是否存在命中路径模式的节点，命中即停止遍历
     *
     * 常用于脱敏后的兜底校验，确认敏感字段确实被规则覆盖到了。
     *
     * @param array $data 待查询数据
     * @param array $patterns 路径模式规则列表
     * @return bool 是否命中
     * @throws InvalidPatternException 正则片段非法时抛出
     */
    public function has(array $data, array $patterns): bool
    {
        return $this->hits($data, $patterns, true) !== [];
    }

    /**
     * 查询命中列表
     *
     * @param array $data 待查询数据
     * @param array $patterns 路径模式规则列表
     * @param bool $firstOnly 是否命中即停
     * @return array<int, array{0:string, 1:mixed}> 命中列表，元素为 `[具体键路径, 命中值]`
     * @throws InvalidPatternException 正则片段非法时抛出
     */
    private function hits(array $data, array $patterns, bool $firstOnly): array
    {
        if ($data === [] || $patterns === []) {
            return [];
        }

        $set = RuleSet::of($patterns, $this->parser);

        return PathTraverser::query($data, RuleTreeStore::get($set, $this->parser), $firstOnly);
    }
}
