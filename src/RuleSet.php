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
 * 一组路径模式规则
 *
 * 保存规则文本、可选的替换内容与规则集指纹，是解析与缓存之间的传递载体。
 * 替换内容只留在本对象里，不写进规则树缓存，因此同一组模式换内容仍可得到不同结果。
 */
final class RuleSet
{
    /**
     * @var array<int, string> 路径模式列表，顺序即优先级
     */
    private array $patterns;

    /**
     * @var array<int, mixed>|null 与 $patterns 下标对齐的替换内容，null 表示删除模式
     */
    private ?array $values;

    /**
     * @var string 规则集缓存指纹
     */
    private string $fingerprint;

    /**
     * @param array<int, string> $patterns 路径模式列表
     * @param array<int, mixed>|null $values 替换内容列表，null 表示删除模式
     * @param string $fingerprint 缓存指纹
     */
    private function __construct(array $patterns, ?array $values, string $fingerprint)
    {
        $this->patterns = $patterns;
        $this->values = $values;
        $this->fingerprint = $fingerprint;
    }

    /**
     * 由模式列表构造（删除、查询用）
     *
     * @param array $patterns 路径模式列表，键为字符串或数字均可
     * @param PatternParser $parser 解析器，用于生成缓存指纹前缀
     * @return self 规则集
     */
    public static function of(array $patterns, PatternParser $parser): self
    {
        return self::build($patterns, null, $parser);
    }

    /**
     * 由「路径模式 => 替换内容」映射构造（替换用）
     *
     * 关联数组的键天然唯一，同一路径模式只能对应一个替换内容。
     *
     * @param array $rules 路径模式到替换内容的映射
     * @param PatternParser $parser 解析器，用于生成缓存指纹前缀
     * @return self 规则集
     */
    public static function mapping(array $rules, PatternParser $parser): self
    {
        return self::build(array_keys($rules), array_values($rules), $parser);
    }

    /**
     * 归一化模式文本并生成缓存指纹
     *
     * 数字型模式（如 `"74"`）作为关联数组键时会被 PHP 转成整型，这里统一还原成字符串；
     * 指纹以 `\0` 分隔每条规则，避免 `["a.b"]` 与 `["a", "b"]` 得到相同指纹。
     *
     * @param array $keys 路径模式列表
     * @param array<int, mixed>|null $values 替换内容列表
     * @param PatternParser $parser 解析器
     * @return self 规则集
     */
    private static function build(array $keys, ?array $values, PatternParser $parser): self
    {
        $patterns = [];
        foreach ($keys as $key) {
            $patterns[] = is_string($key) ? $key : (string)$key;
        }

        $parts = [];
        foreach ($patterns as $pattern) {
            $parts[] = "\0" . $pattern;
        }

        return new self($patterns, $values, $parser->cachePrefix() . '#' . implode('', $parts));
    }

    /**
     * 路径模式列表
     *
     * @return array<int, string> 模式列表
     */
    public function patterns(): array
    {
        return $this->patterns;
    }

    /**
     * 替换内容列表
     *
     * @return array<int, mixed>|null 与模式对齐的内容列表，null 表示删除模式
     */
    public function values(): ?array
    {
        return $this->values;
    }

    /**
     * 规则集缓存指纹
     *
     * @return string 指纹
     */
    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    /**
     * 是否为空规则集
     *
     * @return bool 没有任何模式时为 true
     */
    public function isEmpty(): bool
    {
        return $this->patterns === [];
    }

    /**
     * 取某条模式对应的替换内容
     *
     * @param int $index 模式序号
     * @return mixed 替换内容
     */
    public function valueAt(int $index): mixed
    {
        return $this->values[$index];
    }
}
