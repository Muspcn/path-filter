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
 * 路径模式 DSL 解析核心
 *
 * 只负责把模式串按 `.` 拆成 `[片段类型, 匹配文本]` 列表，不涉及规则树与遍历，
 * 因此自定义片段写法只要继承本类、覆写 parseSegment() 即可被整套 API 复用。
 *
 * 约定：parseSegment() 返回 `null` 表示该片段按精确键名处理，
 * 返回 `[SegmentType::ANY, '']` 或 `[SegmentType::REGEX, '/正则/']` 表示通配或正则片段。
 *
 * 两种继承方式：
 * - 继承 DefaultPatternParser 并在末路 `return parent::parseSegment($segment);`，保留 `* \d \w /正则/` 内置写法；
 * - 直接继承本类，自定义单段解释，此时内置简写不再可用。
 *   切分方式由 parse() 定稿，始终是「按 `.` 分段 + 段首 `/正则/` 整体取形」。
 *
 * 扩展示例：
 * ```
 * final class TagPatternParser extends DefaultPatternParser
 * {
 *     protected function parseSegment(string $segment): ?array
 *     {
 *         // 让 #username 命中所有以 username 结尾的键名
 *         if (str_starts_with($segment, '#')) {
 *             return [SegmentType::REGEX, '/' . preg_quote(substr($segment, 1), '/') . '$/'];
 *         }
 *
 *         return parent::parseSegment($segment);
 *     }
 * }
 * ```
 */
abstract class PatternParser
{
    /**
     * 解析整条路径模式
     *
     * 段首的 `/正则/` 片段先按整体取出，再对剩余部分按 `.` 分段，
     * 否则正则里的 `.`（`.*`、`\.`、`[.]`）会被当成分段符吃掉。
     *
     * @param string $pattern 以 `.` 分段的路径模式
     * @return array<int, array{0:string, 1:string}> 分段列表，元素为 `[片段类型, 匹配文本]`
     * @throws InvalidPatternException 片段正则非法时抛出
     */
    final public function parse(string $pattern): array
    {
        $segments = [];
        $length = strlen($pattern);
        $offset = 0;

        while (true) {
            if ($offset === $length) {
                // 结尾分隔符产生一个空片段，与 explode() 的行为保持一致
                $segments[] = $this->describe('');
                break;
            }

            $end = $pattern[$offset] === '/' ? $this->regexTokenEnd($pattern, $offset) : -1;
            if ($end !== -1) {
                $segments[] = $this->describe(substr($pattern, $offset, $end - $offset));
                if ($end === $length) {
                    break;
                }
                $offset = $end + 1;
                continue;
            }

            $dot = strpos($pattern, '.', $offset);
            if ($dot === false) {
                $segments[] = $this->describe(substr($pattern, $offset));
                break;
            }

            $segments[] = $this->describe(substr($pattern, $offset, $dot - $offset));
            $offset = $dot + 1;
        }

        return $segments;
    }

    /**
     * 解析单个片段并归一为片段描述
     *
     * @param string $segment 单个片段原文
     * @return array{0:string, 1:string} 片段描述
     */
    private function describe(string $segment): array
    {
        return $this->parseSegment($segment) ?? [SegmentType::EXACT, $segment];
    }

    /**
     * 找出从 $start 开始的 `/正则/修正符` 片段在模式中的结束位置
     *
     * 结束位置指向修正符之后的第一个字符，即下一个 `.` 或模式末尾；
     * 判定不出一个完整正则片段时返回 -1，交回按 `.` 分段的常规路径处理。
     *
     * @param string $pattern 完整路径模式
     * @param int $start 片段起始位置，该位置必然是 `/`
     * @return int 片段结束位置（不含分隔符），无法成段时返回 -1
     */
    private function regexTokenEnd(string $pattern, int $start): int
    {
        $length = strlen($pattern);
        $index = $start + 1;

        while ($index < $length) {
            $char = $pattern[$index];

            if ($char === '\\') {
                // 反斜杠转义下一个字符，`\/` 不是结束分隔符
                $index += 2;
                continue;
            }

            if ($char !== '/') {
                $index++;
                continue;
            }

            $end = $index + 1;
            while ($end < $length && ctype_alpha($pattern[$end])) {
                $end++;
            }

            return ($end === $length || $pattern[$end] === '.') ? $end : -1;
        }

        return -1;
    }

    /**
     * 解析单个路径片段
     *
     * @param string $segment 单个片段原文
     * @return array{0:string, 1:string}|null 片段描述，null 表示按精确键名处理
     * @throws InvalidPatternException 片段正则非法时抛出
     */
    abstract protected function parseSegment(string $segment): ?array;

    /**
     * 规则树缓存的命名前缀
     *
     * 同一段模式文本在不同解析器下含义可能不同，缓存必须按解析器区分。
     * 默认用类名，解析器无状态时可直接使用默认实现。
     *
     * @return string 缓存前缀
     */
    public function cachePrefix(): string
    {
        return static::class;
    }

    /**
     * 判断片段是否应作为自定义正则处理
     *
     * 形如 `/正则/修正符`，且长度大于 2（排除单字符 `/` 与空模式 `//`）。
     *
     * @param string $segment 单个片段原文
     * @return bool 是否为正则片段写法
     */
    final protected function looksLikeRegex(string $segment): bool
    {
        return strlen($segment) > 2
            && $segment[0] === '/'
            && preg_match('{^/.+/[a-zA-Z]*$}D', $segment) === 1;
    }

    /**
     * 校验并返回正则片段描述
     *
     * 直接以片段原文作为 PCRE 模式，避免二次包裹改变分隔符语义。
     *
     * @param string $segment 单个片段原文
     * @return array{0:string, 1:string} 正则片段描述
     * @throws InvalidPatternException 正则非法时抛出
     */
    final protected function regexSegment(string $segment): array
    {
        if (@preg_match($segment, '') === false) {
            throw new InvalidPatternException(sprintf('路径片段正则非法：%s', $segment));
        }

        return [SegmentType::REGEX, $segment];
    }
}
