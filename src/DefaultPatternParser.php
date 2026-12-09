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
 * 内置路径模式 DSL 解析器
 *
 * 支持的片段写法：
 * - `*`      ：匹配任意非空键名（空串键不命中）
 * - `\d`     ：匹配全数字键名
 * - `\w`     ：匹配字母、数字、下划线组成的键名
 * - `/正则/` ：自定义正则片段，可带 i 等修正符，段内的 `.` 不参与分段
 * - 其他     ：与键名精确相等；纯数字片段同时命中整型键与同值字符串键
 *
 * 本类不加 final：想保留内置写法再叠加自己的片段，直接继承并在末路
 * `return parent::parseSegment($segment);` 即可。完全换一套语法则继承 PatternParser。
 */
class DefaultPatternParser extends PatternParser
{
    /**
     * 解析单个路径片段
     *
     * @param string $segment 单个片段原文
     * @return array{0:string, 1:string}|null 片段描述，null 表示按精确键名处理
     */
    protected function parseSegment(string $segment): ?array
    {
        return match (true) {
            $segment === '*' => [SegmentType::ANY, ''],
            $segment === '\d' => [SegmentType::REGEX, '/^\d+$/'],
            $segment === '\w' => [SegmentType::REGEX, '/^\w+$/'],
            $this->looksLikeRegex($segment) => $this->regexSegment($segment),
            default => null,
        };
    }
}
