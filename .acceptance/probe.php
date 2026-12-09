<?php

declare(strict_types=1);

require __DIR__ . '/../tests/bootstrap.php';

use Qisen\PathFilter\DefaultPatternParser;
use Qisen\PathFilter\PathFilter;
use Qisen\PathFilter\PathProcessor;
use Qisen\PathFilter\PatternParser;
use Qisen\PathFilter\RuleSet;
use Qisen\PathFilter\RuleTreeStore;
use Qisen\PathFilter\SegmentType;

function out(string $label, mixed $v): void
{
    echo str_pad($label, 34) . json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}

/** 把一次调用包成 [结果] 或 [异常类: 消息]，避免单点 fatal 中断整轮探针 */
function attempt(callable $fn): mixed
{
    try {
        return $fn();
    } catch (Throwable $e) {
        return get_class($e) . ': ' . $e->getMessage();
    }
}

echo 'PHP ' . PHP_VERSION . PHP_EOL;

// ---- P3 正则片段内的 / 是否 fail-closed（不静默退化成字面键名）
$data = ['tags' => ['a/b' => 1, 'ab' => 2]];
out('P3 [^/]+ 字符类', attempt(fn() => PathFilter::paths($data, ['tags./[^/]+/'])));
out('P3 转义 [^\\/]+', attempt(fn() => PathFilter::paths($data, ['tags./[^\\/]+/'])));
out('P3 /a/b/ 裸斜杠', attempt(fn() => PathFilter::paths($data, ['tags./a/b/'])));
out('P3 形如 /x 片段', attempt(fn() => PathFilter::paths(['/x' => 1, 'y' => 2], ['/x'])));
out('P3 非法正则 (', attempt(fn() => PathFilter::paths($data, ['tags./(/'])));

// ---- P4 匹配期出错：抛异常 / 是否伴随 PHP warning
$warnings = [];
set_error_handler(function (int $no, string $msg) use (&$warnings) {
    $warnings[] = $msg;
    return true;
});
foreach ([
    'backtrack' => [[str_repeat('a', 30) . 'b' => 1], ['/(^(a+)+$)/']],
    'bad utf8' => [["\xFF\xFE" => 1], ['/.*/u']],
] as $case => [$d, $p]) {
    out("P4 {$case}", attempt(fn() => PathFilter::paths($d, $p)));
}
restore_error_handler();
out('P4 php warnings', $warnings);

// ---- P5 同层正则分支数 vs 耗时
function bench(int $n, string $kind): float
{
    RuleTreeStore::clear();
    $rules = [];
    for ($i = 0; $i < $n; $i++) {
        $rules[$kind === 'regex' ? "/^(nomatch{$i})$/" : "field{$i}"] = '***';
    }
    $rows = [];
    for ($i = 0; $i < 4000; $i++) {
        $rows[] = ['id' => $i, 'name' => "n{$i}"];
    }
    $t = microtime(true);
    PathFilter::replace($rows, $rules);
    return round(microtime(true) - $t, 4);
}
out('P5 同层正则 5/20/40/80', [bench(5, 'regex'), bench(20, 'regex'), bench(40, 'regex'), bench(80, 'regex')]);
out('P5 精确片段 5/20/40/80', [bench(5, 'exact'), bench(20, 'exact'), bench(40, 'exact'), bench(80, 'exact')]);

// ---- P6 指纹以 \0 分隔：["a","b"] 与 ["a\\0b"] 撞车
$nul = "a\0b";
RuleTreeStore::clear();
out('P6 先编译 ["a","b"]', PathFilter::paths(['a' => 1, 'b' => 2, 'x' => 3], ['a', 'b']));
out('P6 复用后 ["a\\0b"]', attempt(fn() => PathFilter::paths([$nul => 1, 'a' => 2, 'b' => 3], [$nul])));
RuleTreeStore::clear();
out('P6 先编译 ["a\\0b"]', PathFilter::paths([$nul => 1], [$nul]));
out('P6 复用后 ["a","b"]', PathFilter::paths(['a' => 1, 'b' => 2], ['a', 'b']));
out('P6 缓存条目数', RuleTreeStore::count());

// ---- P7 cachePrefix 默认类名：同解析器类、不同配置共用缓存
final class CaseParser extends PatternParser
{
    public function __construct(private bool $upper)
    {
    }

    protected function parseSegment(string $segment): ?array
    {
        return $segment === '@u' ? [SegmentType::REGEX, $this->upper ? '/^[A-Z]+$/' : '/^[a-z]+$/'] : null;
    }
}
RuleTreeStore::clear();
out('P7 小写实例 @u', (new PathProcessor(new CaseParser(false)))->paths(['abc' => 1, 'ABC' => 2], ['@u']));
out('P7 大写实例 @u', (new PathProcessor(new CaseParser(true)))->paths(['abc' => 1, 'ABC' => 2], ['@u']));

// ---- P8 缓存的规则树被运行期 merge() 持续写入
RuleTreeStore::clear();
$parser = new DefaultPatternParser();
$patterns = ['*', '/^r[12]$/', 'k1', 'k2'];
$proc = new PathProcessor($parser);
$tree = RuleTreeStore::get(RuleSet::of($patterns, $parser), $parser);
$before = [count($tree->nodes), count($tree->unionMemo)];
$mem0 = memory_get_usage();
for ($i = 0; $i < 200; $i++) {
    $proc->paths([["uniq{$i}" => 'a', 'k' . ($i % 3) => 'b', 'r1' => 'c']], $patterns);
}
out('P8 节点/合并 before=>after', [$before, [count($tree->nodes), count($tree->unionMemo)]]);
out('P8 内存增量 byte', memory_get_usage() - $mem0);
out('P8 缓存条目数', RuleTreeStore::count());

// ---- P10 matches() 键名含点时静默覆盖
out('P10 点键覆盖 命中数', count(PathFilter::matches(
    ['a' => ['b.c' => 1], 'a.b' => ['c' => 2]],
    ['a.b.c', 'a.b.c']
)));
out('P10 实际结果', PathFilter::matches(['a' => ['b.c' => 'S1'], 'a.b' => ['c' => 'S2']], ['a.b.c']));

// ---- P11 引用槽：S2 修复是否覆盖多层
$shared = 'REAL_PHONE';
$inner = ['phone' => &$shared];
$outer = ['level1' => ['level2' => $inner]];
unset($inner);
$res = PathFilter::replace($outer, ['level1.level2.phone' => '***']);
out('P11 外部变量未被写穿', [$shared, $res['level1']['level2']['phone']]);

// ---- P9 递归深度（子进程，崩了不影响本脚本）
foreach ([1000, 20000, 30000, 45000] as $depth) {
    $lines = [];
    exec('php ' . escapeshellarg(__DIR__ . '/depth.php') . ' ' . $depth . ' 2>&1', $lines, $code);
    out("P9 depth={$depth} exit={$code}", array_slice($lines, -2));
}

echo 'DONE' . PHP_EOL;
