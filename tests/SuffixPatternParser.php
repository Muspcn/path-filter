<?php

declare(strict_types=1);

/**
 * path-filter — 按路径模式对嵌套数组做删除、替换与查询
 *
 * @author  琦森 <admin@musp.cn>
 * @license https://opensource.org/licenses/Apache-2.0 Apache-2.0
 */

namespace Qisen\PathFilter\Tests;

use Qisen\PathFilter\DefaultPatternParser;
use Qisen\PathFilter\SegmentType;

/**
 * 测试用扩展解析器：`~后缀` 命中所有以该后缀结尾的键名
 *
 * 演示继承点：只覆写 parseSegment()，未识别的片段交回 parent::parseSegment()
 * 继续按内置 DSL 处理，因此 `* \d \w /正则/` 在扩展语法下依然可用。
 */
final class SuffixPatternParser extends DefaultPatternParser
{
    /**
     * 解析单个路径片段
     *
     * @param string $segment 单个片段原文
     * @return array{0:string, 1:string}|null 片段描述，null 表示按精确键名处理
     */
    protected function parseSegment(string $segment): ?array
    {
        if (strlen($segment) > 1 && str_starts_with($segment, '~')) {
            return [SegmentType::REGEX, '/' . preg_quote(substr($segment, 1), '/') . '$/'];
        }

        // `@` 写作通配段，验证扩展解析器同样能返回 ANY
        if ($segment === '@') {
            return [SegmentType::ANY, ''];
        }

        return parent::parseSegment($segment);
    }
}
