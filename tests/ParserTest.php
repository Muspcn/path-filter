<?php

declare(strict_types=1);

/**
 * path-filter — 按路径模式对嵌套数组做删除、替换与查询
 *
 * @author  琦森 <admin@musp.cn>
 * @license https://opensource.org/licenses/Apache-2.0 Apache-2.0
 */

namespace Qisen\PathFilter\Tests;

use InvalidArgumentException;
use Qisen\PathFilter\DefaultPatternParser;
use Qisen\PathFilter\Exception\InvalidPatternException;
use Qisen\PathFilter\PathFilter;
use Qisen\PathFilter\PathProcessor;
use Qisen\PathFilter\PatternParser;
use Qisen\PathFilter\RuleSet;
use Qisen\PathFilter\SegmentType;
use ReflectionClass;
use ReflectionMethod;

/**
 * DSL 解析与扩展点用例
 *
 * 覆盖内置片段的解析结果、正则片段内部 `.` 的分段边界、RuleSet 的归一化与指纹、
 * 继承 PatternParser 叠加自定义片段后的行为，以及两套语法共用缓存时互不污染。
 */
final class ParserTest extends TestCase
{
    /**
     * 执行用例
     *
     * @return void
     */
    public function run(): void
    {
        $this->defaultSegments();
        $this->regexValidation();
        $this->ruleSetNormalization();
        $this->extendedSyntax();
        $this->parserCacheIsolation();
        $this->injectionPoints();
    }

    /**
     * 内置片段的解析结果
     *
     * @return void
     */
    private function defaultSegments(): void
    {
        $parser = new DefaultPatternParser();

        $this->assertSame(
            [
                [SegmentType::EXACT, 'order'],
                [SegmentType::ANY, ''],
                [SegmentType::REGEX, '/^\d+$/'],
                [SegmentType::REGEX, '/^\w+$/'],
                [SegmentType::REGEX, '/^(a|b)$/i'],
                [SegmentType::EXACT, 'name'],
            ],
            $parser->parse('order.*.\\d.\\w./^(a|b)$/i.name'),
            '一段模式内各类写法各自解析成对应类型'
        );

        // 形式不完整的斜杠片段退回精确键名
        $this->assertSame([[SegmentType::EXACT, '/x']], $parser->parse('/x'), '缺少结尾分隔符');
        $this->assertSame([[SegmentType::EXACT, '//']], $parser->parse('//'), '空正则写法退回精确键名');
        $this->assertSame([[SegmentType::EXACT, '']], $parser->parse(''), '空串模式退化成一段空键名');

        // 正则片段直接以原文作为 PCRE 模式，分隔符与修正符都由 PCRE 判定
        $this->assertSame(
            [[SegmentType::REGEX, '/#c#/']],
            $parser->parse('/#c#/'),
            '交替写法按原文交给 PCRE'
        );
        $this->assertThrows(
            static fn(): array => $parser->parse('/a/b'),
            InvalidPatternException::class,
            '把字面斜杠当修正符的片段由 PCRE 判非法'
        );

        // 反斜杠转义的分隔符不算结束位置，整段仍一次取形，其后的 `.` 才是分段符
        $this->assertSame(
            [[SegmentType::REGEX, '/https?:\\//'], [SegmentType::EXACT, 'name']],
            $parser->parse('/https?:\\//.name'),
            '转义分隔符与后继片段共存'
        );
    }

    /**
     * 非法正则的校验与异常类型
     *
     * @return void
     */
    private function regexValidation(): void
    {
        $parser = new DefaultPatternParser();

        $this->assertThrows(
            static fn(): array => $parser->parse('/([/'),
            InvalidPatternException::class,
            '括号未闭合应抛出'
        );
        $this->assertThrows(
            static fn(): array => $parser->parse('/a/z'),
            InvalidPatternException::class,
            '非法修正符应抛出'
        );

        // 异常同时是 InvalidArgumentException，老代码的 catch 类型仍然接得住
        $this->assertThrows(
            static fn(): array => $parser->parse('/([/'),
            InvalidArgumentException::class,
            '异常保持 InvalidArgumentException 家族'
        );
        $this->assertTrue(
            (new ReflectionClass(InvalidPatternException::class))->isSubclassOf(InvalidArgumentException::class),
            'InvalidPatternException 继承 InvalidArgumentException'
        );

        // 段首的 `/` 只有取不出完整正则片段时才退回按 `.` 分段，逐段按字面键名处理
        $this->assertSame(
            [[SegmentType::EXACT, '/(['], [SegmentType::EXACT, 'a']],
            $parser->parse('/([.a'),
            '不成形的斜杠片段不触发正则校验'
        );

        // 正则片段整体取形，片段内部的 `.` 不再被当成分段符
        $this->assertSame(
            [[SegmentType::REGEX, '/.*price.*/']],
            $parser->parse('/.*price.*/'),
            '正则内部的点不参与分段'
        );
        $this->assertSame(
            [
                [SegmentType::EXACT, 'order'],
                [SegmentType::REGEX, '/^a\\.b$/'],
                [SegmentType::EXACT, 'name'],
            ],
            $parser->parse('order./^a\\.b$/.name'),
            '正则里的 \\. 与其后的分段符共存'
        );

        // 取形后正则本身非法时抛出，而不是静默退化成字面键名
        $this->assertThrows(
            static fn(): array => $parser->parse('/([.a/b'),
            InvalidPatternException::class,
            '斜杠成段但正则非法时抛出'
        );
    }

    /**
     * RuleSet 的归一化、指纹与取值
     *
     * @return void
     */
    private function ruleSetNormalization(): void
    {
        $parser = new DefaultPatternParser();

        // 数字型模式作为关联数组键时会被 PHP 转成整型，这里必须还原成字符串
        $set = RuleSet::mapping([74 => 'x', 'a.b' => 'y'], $parser);
        $this->assertSame(['74', 'a.b'], $set->patterns(), '整型键还原为字符串');
        $this->assertSame('x', $set->valueAt(0), '替换内容与模式顺序对齐');
        $this->assertSame('y', $set->valueAt(1), '替换内容按下标取值');
        $this->assertTrue($set->values() === ['x', 'y'], '替换内容列表完整');
        $this->assertFalse($set->isEmpty(), '非空规则集');

        $this->assertTrue(RuleSet::of([], $parser)->isEmpty(), '空规则集');
        $this->assertNull(RuleSet::of(['a'], $parser)->values(), '删除模式不携带替换内容');

        // 指纹按 \0 分隔，避免 ["a.b"] 与 ["a","b"] 撞车，也要区分规则顺序
        $this->assertTrue(
            RuleSet::of(['a.b'], $parser)->fingerprint() !== RuleSet::of(['a', 'b'], $parser)->fingerprint(),
            '拆段后的规则集指纹不同'
        );
        $this->assertTrue(
            RuleSet::of(['a', 'b'], $parser)->fingerprint() !== RuleSet::of(['b', 'a'], $parser)->fingerprint(),
            '规则顺序不同即视为另一组规则'
        );
        $this->assertSame(
            RuleSet::of(['a', 'b'], $parser)->fingerprint(),
            RuleSet::of(['a', 'b'], $parser)->fingerprint(),
            '同规则集指纹稳定'
        );
    }

    /**
     * 继承解析器叠加自定义片段
     *
     * @return void
     */
    private function extendedSyntax(): void
    {
        $processor = new PathProcessor(new SuffixPatternParser());

        $data = ['app_secret' => 1, 'token' => 2, 'db_password' => 3, 'name' => 'n'];

        $this->assertSame(
            ['token' => 2, 'name' => 'n'],
            $processor->remove($data, ['~secret', '~password']),
            '~后缀 命中所有以此结尾的键名'
        );

        // `@` 被扩展成通配段，内置的 * 仍然可用，两者的终点写法命中范围不同
        $tree = ['a' => ['secret' => 1, 'app_secret' => 9, 'keep' => 0], 'b' => ['token' => 2]];
        $this->assertSame(
            ['a' => ['keep' => 0], 'b' => ['token' => 2]],
            $processor->remove($tree, ['@.~secret']),
            '扩展通配段与后缀正则组合'
        );
        $this->assertSame(
            ['a' => ['app_secret' => 9, 'keep' => 0], 'b' => ['token' => 2]],
            $processor->remove($tree, ['*.secret']),
            '内置通配段写在扩展解析器里同样生效'
        );

        $this->assertSame(
            ['app_secret' => '***', 'token' => 2, 'db_password' => 3, 'name' => 'n'],
            $processor->replace($data, ['~secret' => '***']),
            '扩展语法同样支持替换'
        );
        $this->assertSame(
            ['app_secret', 'db_password'],
            $processor->paths(['app_secret' => 1, 'keep' => 2, 'db_password' => 3], ['~secret', '~password']),
            '扩展语法同样支持查询'
        );
    }

    /**
     * 同一段文本在不同解析器下含义不同，缓存不得共用
     *
     * @return void
     */
    private function parserCacheIsolation(): void
    {
        $default = new PathProcessor();
        $suffix = new PathProcessor(new SuffixPatternParser());
        $pattern = '~secret';
        $data = ['app_secret' => 1, '~secret' => 2, 'name' => 'n'];

        // 默认 DSL 把 ~secret 当字面键名，只删掉这一个键
        $this->assertSame(
            ['app_secret' => 1, 'name' => 'n'],
            $default->remove($data, [$pattern]),
            '默认解析器按字面键名处理'
        );

        // 扩展解析器把它当后缀正则，两个键都删掉
        $this->assertSame(
            ['name' => 'n'],
            $suffix->remove($data, [$pattern]),
            '扩展解析器按后缀正则处理'
        );

        // 反向再跑一次，确认两种解析器写进的是两份缓存
        $this->assertSame(
            ['app_secret' => 1, 'name' => 'n'],
            $default->remove($data, [$pattern]),
            '扩展解析器不污染默认解析器的缓存'
        );
        $this->assertSame(
            ['name' => 'n'],
            $suffix->remove($data, [$pattern]),
            '默认解析器不污染扩展解析器的缓存'
        );

        $this->assertTrue(
            RuleSet::of([$pattern], new DefaultPatternParser())->fingerprint()
            !== RuleSet::of([$pattern], new SuffixPatternParser())->fingerprint(),
            '指纹包含解析器标识'
        );
    }

    /**
     * 注入点与门面默认解析器
     *
     * @return void
     */
    private function injectionPoints(): void
    {
        $suffix = new SuffixPatternParser();
        $processor = new PathProcessor($suffix);

        $this->assertTrue($processor->parser() === $suffix, 'parser() 返回注入的实例');
        $this->assertTrue((new PathProcessor())->parser() instanceof DefaultPatternParser, '缺省使用内置 DSL');
        $this->assertTrue(PathFilter::processor()->parser() instanceof DefaultPatternParser, '门面使用内置 DSL');

        $method = new ReflectionMethod(DefaultPatternParser::class, 'parseSegment');
        $this->assertTrue($method->isProtected(), 'parseSegment() 供子类覆写');
        $this->assertTrue(
            (new ReflectionMethod(PatternParser::class, 'parse'))->isFinal(),
            'parse() 由基类定稿，子类只能改写单段解析'
        );
        $this->assertTrue(
            (new ReflectionMethod(SuffixPatternParser::class, 'parseSegment'))->isProtected(),
            '子类覆写后仍为 protected，parent 回路可调'
        );
    }
}
