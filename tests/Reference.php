<?php

declare(strict_types=1);

/**
 * path-filter — 按路径模式对嵌套数组做删除、替换与查询
 *
 * @author  琦森 <admin@musp.cn>
 * @license https://opensource.org/licenses/Apache-2.0 Apache-2.0
 */

namespace Qisen\PathFilter\Tests;

/**
 * 线性参照实现与随机数据生成
 *
 * 参照实现逐条规则、逐段比对，不用规则树也不缓存，只作为差分测试的基准，
 * 与被测实现保持独立，才能证明规则树、分支合并与缓存复用没有改变行为。
 *
 * 与现实现的三处有意差异：
 * 1. 参照实现把带修正符的 `/正则/i` 当成字面键名（现实现按正则处理）；
 * 2. 参照实现的精确片段用 `===` 比较，命中不了整型数字键（现实现两种形式都命中）；
 * 3. 参照实现的 `*` 编译成 `/^.+$/`（现实现按「任意非空键名」判定）。
 * 随机用例不触发这三处，因此差分结果必须完全相同。
 */
final class Reference
{
    /**
     * 词根表，供随机键名与随机规则复用
     *
     * @var array<int, string>
     */
    public const WORDS = ['id', 'name', 'phone', 'secret', 'token', 'card', 'amount', 'openid'];

    /**
     * 参照实现：删除命中路径模式的节点
     *
     * @param array $data 待处理数据
     * @param array $patterns 路径模式规则列表
     * @return array 处理后的数据
     */
    public static function remove(array $data, array $patterns): array
    {
        $rules = [];
        foreach ($patterns as $pattern) {
            $rules[] = self::segments((string)$pattern);
        }

        $walk = static function (array $node, array $ruleList) use (&$walk): array {
            $out = [];
            foreach ($node as $key => $value) {
                $keep = true;
                $subRuleList = [];
                foreach ($ruleList as $rule) {
                    if ($rule === []) {
                        continue;
                    }
                    [$type, $text] = $rule[0];
                    if (!self::matched($type, $text, $key)) {
                        continue;
                    }
                    $next = array_slice($rule, 1);
                    if ($next === []) {
                        $keep = false;
                        break;
                    }
                    $subRuleList[] = $next;
                }
                if (!$keep) {
                    continue;
                }
                $out[$key] = is_array($value) && $subRuleList !== [] ? $walk($value, $subRuleList) : $value;
            }

            return $out;
        };

        return $walk($data, $rules);
    }

    /**
     * 参照实现：替换命中路径模式的节点
     *
     * 多条规则命中同一键时取最先出现的那条的替换内容，命中后不再深入。
     *
     * @param array $data 待处理数据
     * @param array $rules 路径模式到替换内容的映射
     * @return array 处理后的数据
     */
    public static function replace(array $data, array $rules): array
    {
        $entries = [];
        foreach ($rules as $pattern => $replacement) {
            $entries[] = [self::segments((string)$pattern), $replacement];
        }

        $walk = static function (array $node, array $entries) use (&$walk): array {
            $out = [];
            foreach ($node as $key => $value) {
                $replacement = null;
                $hit = false;
                $next = [];
                foreach ($entries as $position => [$segments, $content]) {
                    [$type, $text] = $segments[0];
                    if (!self::matched($type, $text, $key)) {
                        continue;
                    }
                    if (count($segments) === 1) {
                        if (!$hit) {
                            $replacement = $content;
                            $hit = true;
                        }
                        continue;
                    }
                    $next[$position] = [array_slice($segments, 1), $content];
                }
                if ($hit) {
                    $out[$key] = $replacement;
                    continue;
                }
                $out[$key] = is_array($value) && $next !== [] ? $walk($value, $next) : $value;
            }

            return $out;
        };

        return $walk($data, $entries);
    }

    /**
     * 参照实现：收集命中节点
     *
     * @param array $data 待查询数据
     * @param array $patterns 路径模式规则列表
     * @return array<int, array{0:string, 1:mixed}> 命中列表，元素为 `[具体键路径, 命中值]`
     */
    public static function hits(array $data, array $patterns): array
    {
        $rules = [];
        foreach ($patterns as $pattern) {
            $rules[] = self::segments((string)$pattern);
        }

        $walk = static function (array $node, array $ruleList, string $prefix) use (&$walk): array {
            $hits = [];
            foreach ($node as $key => $value) {
                $path = $prefix === '' ? (string)$key : $prefix . '.' . $key;
                $hit = false;
                $subRuleList = [];
                foreach ($ruleList as $rule) {
                    if ($rule === []) {
                        continue;
                    }
                    [$type, $text] = $rule[0];
                    if (!self::matched($type, $text, $key)) {
                        continue;
                    }
                    $next = array_slice($rule, 1);
                    if ($next === []) {
                        $hit = true;
                        break;
                    }
                    $subRuleList[] = $next;
                }
                if ($hit) {
                    $hits[] = [$path, $value];
                    continue;
                }
                if (is_array($value) && $subRuleList !== []) {
                    $hits = array_merge($hits, $walk($value, $subRuleList, $path));
                }
            }

            return $hits;
        };

        return $walk($data, $rules, '');
    }

    /**
     * 统计从原数组到结果数组被移除的键数量
     *
     * @param array $masked 处理后的数组
     * @param array $origin 处理前的数组
     * @return int 被移除的键数量
     */
    public static function countRemoved(array $masked, array $origin): int
    {
        $count = 0;
        foreach ($origin as $key => $value) {
            if (!array_key_exists($key, $masked)) {
                $count++;
                continue;
            }
            if (is_array($value) && is_array($masked[$key])) {
                $count += self::countRemoved($masked[$key], $value);
            }
        }

        return $count;
    }

    /**
     * 把路径模式拆成片段描述列表
     *
     * @param string $pattern 路径模式
     * @return array<int, array{0:string, 1:string}> 片段列表
     */
    private static function segments(string $pattern): array
    {
        return array_map(static function (string $segment): array {
            return match (true) {
                $segment === '*' => ['regex', '/^.+$/'],
                $segment === '\d' => ['regex', '/^\d+$/'],
                $segment === '\w' => ['regex', '/^\w+$/'],
                str_starts_with($segment, '/') && str_ends_with($segment, '/') => ['regex', $segment],
                default => ['exact', $segment],
            };
        }, explode('.', $pattern));
    }

    /**
     * 单个片段与键名的比对
     *
     * @param string $type 片段类型
     * @param string $text 匹配文本
     * @param string|int $key 数据键名
     * @return bool 是否命中
     */
    private static function matched(string $type, string $text, string|int $key): bool
    {
        return $type === 'exact' ? $key === $text : preg_match($text, (string)$key) === 1;
    }

    /**
     * 生成随机键名
     *
     * @param int $seed 种子
     * @return string 键名
     */
    public static function key(int $seed): string
    {
        $suffix = $seed % 3 === 0 ? '' : (string)($seed % 3);

        return self::WORDS[$seed % count(self::WORDS)] . $suffix;
    }

    /**
     * 生成随机数据
     *
     * @param int $depth 嵌套层数
     * @param int $breadth 每层键数
     * @param int $seed 种子
     * @return array 随机数据
     */
    public static function data(int $depth, int $breadth, int $seed): array
    {
        $out = [];
        for ($i = 0; $i < $breadth; $i++) {
            $key = self::key($seed + $i);
            $kind = ($seed + $i) % 5;
            if ($depth > 0 && $kind < 2) {
                $out[$key] = self::data($depth - 1, $breadth, $seed * 3 + $i);
            } elseif ($kind === 2) {
                $out[$key] = [$seed + $i, $seed * 2];
            } elseif ($kind === 3) {
                $out[$key] = null;
            } else {
                $out[$key] = $seed + $i;
            }
        }

        return $out;
    }

    /**
     * 生成随机路径规则
     *
     * @param int $seed 种子
     * @return string 路径模式
     */
    public static function pattern(int $seed): string
    {
        $segments = [];
        $length = 1 + $seed % 4;
        for ($i = 0; $i < $length; $i++) {
            $segments[] = match (($seed + $i) % 6) {
                0 => '*',
                1 => '\d',
                2 => '\w',
                3 => '/^' . self::key($seed + $i) . '\d*$/',
                default => self::key($seed * 5 + $i),
            };
        }

        return implode('.', $segments);
    }

    /**
     * 仅作为静态容器，禁止实例化
     */
    private function __construct()
    {
    }
}
