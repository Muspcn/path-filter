# path-filter

按路径模式对嵌套数组做**脱敏删除**、**整体替换**与**命中查询**的 PHP 库。

> 语言：**中文（默认）** · [English](README.en.md) · [日本語](README.ja.md) 

规则写成 `order_list.\d.buyer.phone` 这样的路径模式，一条规则就能覆盖列表里所有订单的同一个字段。
规则会被编译成一棵共享前缀的规则树并按规则集缓存，**单个键的匹配耗时与规则总条数无关**，
没有命中的分支直接复用原数组，入参不会被修改——即使入参里残留着 `=&` 留下的引用槽，改写也只发生在返回的新数组上。

```php
use Qisen\PathFilter\PathFilter;

$masked = PathFilter::replace($order, [
    'order_list.\d.buyer.phone' => '***',
    'order_list.\d.buyer.open_id' => '***',
    'order_list.\d.goods_data.\d./(cost_price|cost_goods_money)/' => '***',
]);
```

- 无运行时依赖，只用 PCRE，PHP >= 8.1
- 三类入口共用同一套语义与同一次遍历，查询结果与删除、替换结果口径一致
- DSL 可继承扩展，自定义片段写法不需要改动遍历和缓存

## 安装

```bash
composer require qisen/path-filter
```

## 快速上手

### 1. 删除命中的键

```php
PathFilter::remove($data, ['user.phone', 'user.secret.x']);
// user.phone 与 user.secret.x 被删除；user.secret 只剩空数组
```

### 2. 替换命中的值

规则写成「路径模式 => 替换内容」的关联数组，替换内容可以是标量、数组或 `null`。

```php
PathFilter::replace($data, [
    'user.phone' => '***',
    'user.secret' => null,      // 保留键名，值变成 null（remove 是删掉键名）
    'user.address' => ['city' => '未知'],
]);
```

### 3. 查询命中了什么

```php
PathFilter::paths($data, $patterns);     // ['order_list.74.basic.cost_goods_money', ...]
PathFilter::collect($data, $patterns);   // [125.4, '125.40']
PathFilter::matches($data, $patterns);   // ['order_list.74.basic.cost_goods_money' => 125.4, ...]
PathFilter::first($data, $patterns, '缺省');
PathFilter::has($data, $patterns);       // 命中即停，常用来做脱敏后的兜底校验
```

`paths()` 返回空数组说明一条都没命中——这正是排查规则写法的入口：

```php
// 括号分组写成裸片段时会被当成字面键名，规则静默失效
PathFilter::paths($data, ['order_list.\d.goods_data.\d.(cost_price|cost_goods_money)']); // []

// 改成正则片段即可命中
PathFilter::paths($data, ['order_list.\d.goods_data.\d./(cost_price|cost_goods_money)/']); // 有结果
```

## 路径模式语法

模式按 `.` 分段，**一段只对应一层**，段数等于数据的嵌套层数；`/正则/` 片段整体取形，片段内部的 `.` 不算分段符。

| 写法 | 含义 | 例 |
| --- | --- | --- |
| `键名` | 与键名精确相等 | `user.name` |
| `12` | 纯数字片段，同时命中整型键 `12` 与字符串键 `"12"` | `list.0.mobile` |
| `*` | 任意非空键名（空串键不命中） | `*.phone` |
| `\d` | 全数字键名 | `list.\d.price` |
| `\w` | 字母、数字、下划线组成的键名 | `list.\w.token` |
| `/正则/` | 自定义正则片段，可带 `i` 等修正符，直接以原文交给 PCRE；片段内部的 `.` 不参与分段 | `/(^open_id$)/i` |

不以 `/` 结尾、或形如 `/x` 的片段仍是普通精确键名，不会被当成正则。

一段模式里，段首的 `/` 先整体取出「`/正则/修正符`」，剩余部分才继续按 `.` 分段，
所以 `\.`、`.*`、`[.]` 这些含点写法都不会被拆成两段：

```php
// 键名本身含点：用正则片段整段匹配，一段仍然只对应一层
PathFilter::paths(['tags' => ['price.tag' => 'x']], ['tags./price[.].*/']);   // ['tags.price.tag']

// 字面点写成 \. 或 [.] 都可以，正则里的斜杠要转义成 \/，否则会被当成分隔符提前结束
PathFilter::remove(['x.y' => 1], ['/^x\\.y$/']);
PathFilter::remove(['a/b' => 1], ['/a[\/]b/']);
```

正则非法时抛出 `Qisen\PathFilter\Exception\InvalidPatternException`（继承 `InvalidArgumentException`）。
匹配期出错也照样抛出，六个入口口径一致，不会静默当成「不命中」——`/u` 遇上非法 UTF-8 键名、
`pcre.backtrack_limit` 打满时 `preg_match()` 返回的是 `false` 而不是 `0`，
按不命中处理就会漏掉脱敏，因此本包选择失败即停。
异常消息只带正则原文与 PCRE 错误说明，不带上键名，避免键名本身是手机号时被写进日志。

## 语义规则

1. **命中终点即停止**，不再深入该键内部。`['order', 'order.sn']` 与只写 `['order']` 结果相同。
2. **规则顺序即优先级**：多条规则命中同一个键时，写在较前位置的那条生效。`replace()` 想让更具体的规则胜出，就把它写在前面。
3. **入参不会被修改**：返回新数组；没有命中的分支直接复用原数组，未发生改动的层不产生拷贝。
   入参里由 `=&` 留下的引用槽也会在改写那一层断开，删除、替换都写不到调用方共享的外部变量上。
4. **键顺序、键类型、值类型全部保持原样**，数字键不会被重排，对象值按同一实例复用且不进入下一层比对。
5. **重复调用幂等**：值已经等于替换内容时不产生新数组。
6. 键名本身含 `.` 时，`paths()` 拼出的路径有歧义，此时请改用 `collect()` 或自行按层遍历。
   要命中这类键名请用正则片段（如 `tags./price[.].*/`），按字面写 `tags.price.tag` 会被当成三段路径。

## API

### 静态门面 `PathFilter`

```php
PathFilter::remove(array $data, array $patterns): array
PathFilter::replace(array $data, array $rules): array      // 路径模式 => 替换内容
PathFilter::matches(array $data, array $patterns): array   // 具体键路径 => 命中值
PathFilter::collect(array $data, array $patterns): array   // 命中值列表
PathFilter::paths(array $data, array $patterns): array     // 具体键路径列表
PathFilter::first(array $data, array $patterns, mixed $default = null): mixed
PathFilter::has(array $data, array $patterns): bool
PathFilter::clearCache(): void      // 释放规则树缓存
PathFilter::processor(): PathProcessor
```

门面内部共用一个 `PathProcessor` 实例，只服务内置 DSL。

### 实例入口 `PathProcessor`

与门面的方法一一对应，区别是可以注入自定义解析器；在常驻进程里建议复用一个实例。

```php
use Qisen\PathFilter\PathProcessor;

$processor = new PathProcessor(new SuffixPatternParser()); // 解析器见下方「自定义 DSL」
$masked = $processor->remove($data, ['~secret']);
```

## 自定义 DSL

语法解析集中在 `PatternParser`，只有 `parseSegment()` 是需要你写的部分。

在内置写法之上叠加自己的片段——继承 `DefaultPatternParser`，未识别的片段交回 `parent`：

```php
use Qisen\PathFilter\DefaultPatternParser;
use Qisen\PathFilter\SegmentType;

final class SuffixPatternParser extends DefaultPatternParser
{
    protected function parseSegment(string $segment): ?array
    {
        // ~后缀：命中所有以该后缀结尾的键名
        if (strlen($segment) > 1 && str_starts_with($segment, '~')) {
            return [SegmentType::REGEX, '/' . preg_quote(substr($segment, 1), '/') . '$/'];
        }

        // @：另一种通配写法
        if ($segment === '@') {
            return [SegmentType::ANY, ''];
        }

        return parent::parseSegment($segment); // * \d \w /正则/ 仍然可用
    }
}
```

返回 `null` 表示该片段按精确键名处理；`[SegmentType::ANY, '']` 表示通配；
`[SegmentType::REGEX, '/正则/']` 表示正则，正则必须是可以直接交给 `preg_match()` 的完整模式。
基类的 `looksLikeRegex()` 与 `regexSegment()`（含非法正则校验）都是 `final protected`，可直接复用。

分段本身由 `parse()` 定稿（`final`）：先按 `.` 切段，段首是 `/` 时整体取「`/正则/修正符`」。
子类只能改变单段的解释方式，不能改变如何切分，所以自定义片段若以 `/` 开头也会先按正则取形。

规则树缓存的指纹带上解析器标识，因此**同一段文本在不同解析器下含义不同也不会互相污染**。

## 规则树缓存

同一组模式（顺序也算在内）只编译一次，之后按指纹复用；替换内容不进缓存，
所以同一组模式换替换值照样逐次生效。默认最多缓存 64 组规则树，超出即整体清空重建。

```php
use Qisen\PathFilter\RuleTreeStore;

RuleTreeStore::setLimit(256);   // 规则集很多的常驻进程可调大
RuleTreeStore::count();         // 当前缓存条数
RuleTreeStore::clear();         // 主动释放
```

## 性能

同一台机器（PHP 8.1.34 CLI，Windows）内一轮实测，对照「每条规则逐个键线性比对」的旧写法：

| 场景 | 线性旧实现 | 本包 |
| --- | --- | --- |
| 4000 行 × 5 条规则 | 0.019s | 0.016s |
| 4000 行 × 16 条规则 | 0.033s | 0.014s |
| 4000 行 × 31 条规则 | 0.058s | 0.023s |
| 小数据 20000 次调用 | 0.078s | 0.058s |

差距随规则条数拉大：旧实现是线性的，本包 16 条与 31 条规则在同一份数据上的耗时接近。
`has()`、`first()` 命中即停，20000 次小数据调用约 0.031s，适合做脱敏后的兜底校验。

## 测试

```bash
composer install
composer test        # 等价于 php tests/run.php
php tests/run.php Remove   # 只跑类名含 Remove 的用例
```

测试不依赖 PHPUnit，`php tests/run.php` 在没装 composer 的裸仓库里也能跑
（`tests/bootstrap.php` 按 PSR-4 兜底加载）。用例包含 3700+ 条边界断言，
以及与 `tests/Reference.php` 里线性参照实现的随机差分对照。

## 目录结构

```
src/
  SegmentType.php        片段类型常量
  PatternParser.php      DSL 解析核心（继承点在这里）
  DefaultPatternParser.php  内置 * \d \w /正则/ 语法
  RuleSet.php            一组规则：模式列表、替换内容、缓存指纹
  RuleTree.php           规则树的编译与分支合并
  RuleTreeStore.php      按指纹缓存规则树
  PathTraverser.php      遍历与写时复制（内部使用）
  PathProcessor.php      实例 API
  PathFilter.php         静态门面
  Exception/InvalidPatternException.php
```

## 许可

[Apache-2.0](LICENSE)
