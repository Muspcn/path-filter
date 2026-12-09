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
 * 规则树
 *
 * 全部规则编译成一棵共享前缀的树：精确片段走哈希查表、`*` 走通配子节点、
 * 正则片段走正则子节点，单个键名只需查表即可判定命中，匹配耗时与规则总条数无关。
 *
 * 节点结构：
 * - `exact`     精确片段分支表，键为片段文本，值为子节点编号
 * - `any`       通配分支子节点编号，-1 表示没有
 * - `regex`     正则分支表，键为 PCRE 模式，值为子节点编号
 * - `termIndex` 该节点作为规则终点时所属的规则序号，-1 表示非终点
 *
 * 本对象会被缓存复用，遍历过程中新增的合并节点也写回 `unionMemo`，因此内部状态是增量增长的。
 */
final class RuleTree
{
    /**
     * 根节点编号
     */
    public const ROOT = 0;

    /**
     * @var array<int, array{exact: array<string|int, int>, any: int, regex: array<string, int>, termIndex: int}> 节点池
     */
    public array $nodes = [];

    /**
     * @var array<string, int> 同层多分支合并结果缓存，键为分支编号组合
     */
    public array $unionMemo = [];

    /**
     * 编译规则集为规则树
     *
     * 多条规则终点重合时保留较前的序号，实现「规则顺序即优先级，越靠前越优先」。
     *
     * @param RuleSet $set 规则集
     * @param PatternParser $parser 片段解析器
     * @return self 规则树
     */
    public static function compile(RuleSet $set, PatternParser $parser): self
    {
        $tree = new self();
        $tree->alloc();

        $regexIds = [];
        foreach ($set->patterns() as $index => $pattern) {
            $tree->insert($parser->parse($pattern), $index, $regexIds);
        }

        return $tree;
    }

    /**
     * 分配一个空节点
     *
     * @return int 新节点编号
     */
    public function alloc(): int
    {
        $id = count($this->nodes);
        $this->nodes[$id] = ['exact' => [], 'any' => -1, 'regex' => [], 'termIndex' => -1];

        return $id;
    }

    /**
     * 把一条已解析的规则插入规则树，与已有规则共享前缀节点
     *
     * @param array<int, array{0:string, 1:string}> $segments 分段列表
     * @param int $index 规则在规则集中的序号
     * @param array<string, int> $regexIds 正则分支复用映射，按父节点与正则文本去重
     * @return void
     */
    public function insert(array $segments, int $index, array &$regexIds): void
    {
        $currentId = self::ROOT;

        foreach ($segments as [$type, $text]) {
            $currentId = match ($type) {
                SegmentType::EXACT => $this->exactChild($currentId, $text),
                SegmentType::ANY => $this->anyChild($currentId),
                default => $this->regexChild($currentId, $text, $regexIds),
            };
        }

        if ($this->nodes[$currentId]['termIndex'] === -1) {
            $this->nodes[$currentId]['termIndex'] = $index;
        }
    }

    /**
     * 取（或创建）精确片段子节点
     *
     * @param int $parentId 父节点编号
     * @param string $text 片段文本
     * @return int 子节点编号
     */
    private function exactChild(int $parentId, string $text): int
    {
        $childId = $this->nodes[$parentId]['exact'][$text] ?? -1;
        if ($childId === -1) {
            $childId = $this->alloc();
            $this->nodes[$parentId]['exact'][$text] = $childId;
        }

        return $childId;
    }

    /**
     * 取（或创建）通配子节点
     *
     * @param int $parentId 父节点编号
     * @return int 子节点编号
     */
    private function anyChild(int $parentId): int
    {
        $childId = $this->nodes[$parentId]['any'];
        if ($childId === -1) {
            $childId = $this->alloc();
            $this->nodes[$parentId]['any'] = $childId;
        }

        return $childId;
    }

    /**
     * 取（或创建）正则子节点
     *
     * 按「父节点 + 正则文本」复用，保证不同父节点下的同名正则互不影响。
     *
     * @param int $parentId 父节点编号
     * @param string $text PCRE 模式
     * @param array<string, int> $regexIds 复用映射，按引用累积
     * @return int 子节点编号
     */
    private function regexChild(int $parentId, string $text, array &$regexIds): int
    {
        $reuseKey = $parentId . '|' . $text;
        $childId = $regexIds[$reuseKey] ?? -1;
        if ($childId === -1) {
            $childId = $this->alloc();
            $regexIds[$reuseKey] = $childId;
            $this->nodes[$parentId]['regex'][$text] = $childId;
        }

        return $childId;
    }

    /**
     * 合并同一层命中的多个分支节点，子分支同样递归合并
     *
     * 合并结果按「分支编号组合」缓存，同组合可反复复用。终点序号取各来源节点的最小值，
     * 与「较前规则优先」的语义一致。
     *
     * @param array<int, int> $ids 待合并节点编号，调用方已去重
     * @return int 合并后的节点编号
     */
    public function merge(array $ids): int
    {
        $memoKey = 'u' . implode(',', $ids);
        if (isset($this->unionMemo[$memoKey])) {
            return $this->unionMemo[$memoKey];
        }

        $mergedId = $this->alloc();
        $exactGroups = [];
        $regexGroups = [];
        $anyIds = [];
        $termIndex = -1;

        foreach ($ids as $id) {
            $child = $this->nodes[$id];
            if ($child['termIndex'] !== -1 && ($termIndex === -1 || $child['termIndex'] < $termIndex)) {
                $termIndex = $child['termIndex'];
            }
            if ($child['any'] !== -1) {
                $anyIds[] = $child['any'];
            }
            foreach ($child['exact'] as $key => $childId) {
                $exactGroups[(string)$key][] = $childId;
            }
            foreach ($child['regex'] as $regex => $childId) {
                $regexGroups[$regex][] = $childId;
            }
        }

        $this->nodes[$mergedId]['termIndex'] = $termIndex;

        foreach ($exactGroups as $key => $groupIds) {
            $this->nodes[$mergedId]['exact'][$key] = count($groupIds) === 1
                ? $groupIds[0]
                : $this->merge($groupIds);
        }
        foreach ($regexGroups as $regex => $groupIds) {
            $this->nodes[$mergedId]['regex'][$regex] = count($groupIds) === 1
                ? $groupIds[0]
                : $this->merge($groupIds);
        }
        if ($anyIds !== []) {
            $this->nodes[$mergedId]['any'] = count($anyIds) === 1
                ? $anyIds[0]
                : $this->merge($anyIds);
        }

        $this->unionMemo[$memoKey] = $mergedId;

        return $mergedId;
    }
}
