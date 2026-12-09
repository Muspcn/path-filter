# path-filter

A PHP library that performs **redaction (key removal)**, **whole-node replacement** and **hit queries** on nested arrays, driven by path patterns.

> Languages: [中文（默认）](README.md) · **English** · [日本語](README.ja.md) — for the architecture and acceptance review, see [ACCEPTANCE.en.md](ACCEPTANCE.en.md).

Write rules as path patterns like `order_list.\d.buyer.phone` and a single rule covers the same field of every order in the list.
Rules are compiled into one shared-prefix rule tree and cached per rule set, so **matching one key costs the same no matter how many rules you have**;
branches that are not hit reuse the original array, the input is never modified — even if the input still carries reference slots left by `=&`, all writes happen only on the new array that is returned.

```php
use Qisen\PathFilter\PathFilter;

$masked = PathFilter::replace($order, [
    'order_list.\d.buyer.phone' => '***',
    'order_list.\d.buyer.open_id' => '***',
    'order_list.\d.goods_data.\d./(cost_price|cost_goods_money)/' => '***',
]);
```

- No runtime dependencies, PCRE only, PHP >= 8.1
- The three families of entries share one set of semantics and one single traversal, so query results agree exactly with removal and replacement results
- The DSL is extensible by inheritance; adding a custom segment syntax needs no changes to the traversal or the cache

## Installation

```bash
composer require qisen/path-filter
```

## Quick start

### 1. Remove the matched keys

```php
PathFilter::remove($data, ['user.phone', 'user.secret.x']);
// user.phone and user.secret.x are removed; user.secret is left as an empty array
```

### 2. Replace the matched values

Rules are an associative array of `path pattern => replacement`; a replacement may be a scalar, an array or `null`.

```php
PathFilter::replace($data, [
    'user.phone' => '***',
    'user.secret' => null,      // keeps the key name, the value becomes null (remove deletes the key itself)
    'user.address' => ['city' => '未知'],
]);
```

### 3. Query what was hit

```php
PathFilter::paths($data, $patterns);     // ['order_list.74.basic.cost_goods_money', ...]
PathFilter::collect($data, $patterns);   // [125.4, '125.40']
PathFilter::matches($data, $patterns);   // ['order_list.74.basic.cost_goods_money' => 125.4, ...]
PathFilter::first($data, $patterns, '缺省');
PathFilter::has($data, $patterns);       // stops on the first hit; typically used as a safety check after masking
```

An empty array from `paths()` means nothing was hit at all — which is exactly the entry point for debugging your rule syntax:

```php
// A parenthesised group written as a bare segment is treated as a literal key name, so the rule silently does nothing
PathFilter::paths($data, ['order_list.\d.goods_data.\d.(cost_price|cost_goods_money)']); // []

// Written as a regex segment it matches
PathFilter::paths($data, ['order_list.\d.goods_data.\d./(cost_price|cost_goods_money)/']); // has results
```

## Path pattern syntax

Patterns are split on `.`, and **one segment maps to exactly one level** — the number of segments equals the nesting depth of the data; a `/regex/` segment is taken as a whole, and a `.` inside it is not a separator.

| Syntax | Meaning | Example |
| --- | --- | --- |
| `key` | exactly equal to the key name | `user.name` |
| `12` | a purely numeric segment; matches both the integer key `12` and the string key `"12"` | `list.0.mobile` |
| `*` | any non-empty key name (an empty-string key does not match) | `*.phone` |
| `\d` | an all-digit key name | `list.\d.price` |
| `\w` | a key name made of letters, digits and underscores | `list.\w.token` |
| `/regex/` | a custom regex segment, may carry modifiers such as `i` and is handed to PCRE verbatim; `.` inside the segment does not split | `/(^open_id$)/i` |

A segment that does not end with `/`, or one shaped like `/x`, stays an ordinary exact key name and is never treated as a regex.

Within one segment, a leading `/` first takes the whole `/regex/modifiers` token, and only the remainder continues to be split on `.`,
so spellings that contain dots — `\.`、`.*` and `[.]` — are never broken into two segments:

```php
// The key name itself contains a dot: match the whole segment with a regex segment, one segment still maps to one level
PathFilter::paths(['tags' => ['price.tag' => 'x']], ['tags./price[.].*/']);   // ['tags.price.tag']

// A literal dot can be written as \. or [.]; a slash inside the regex must be escaped as \/ or it ends the segment early
PathFilter::remove(['x.y' => 1], ['/^x\\.y$/']);
PathFilter::remove(['a/b' => 1], ['/a[\/]b/']);
```

An illegal regex throws `Qisen\PathFilter\Exception\InvalidPatternException` (extends `InvalidArgumentException`).
Errors raised while matching are thrown as well, and every entry behaves the same — a failure is never silently treated as "no match".
When `/u` meets an invalid UTF-8 key name, or `pcre.backtrack_limit` is exhausted, `preg_match()` returns `false` rather than `0`;
treating that as a miss would silently skip redaction, so this package prefers to stop on failure.
Exception messages carry only the regex text and the PCRE error description, never the key name, so that a key which is itself a phone number cannot end up in a log.

## Semantic rules

1. **A terminal hit stops the descent**; the library never goes inside that key. `['order', 'order.sn']` gives the same result as `['order']` alone.
2. **Rule order is priority**: when several rules hit the same key, the one written earlier wins. In `replace()`, put the more specific rule earlier if you want it to prevail.
3. **The input is never modified**: a new array is returned; branches that were not hit reuse the original array and unchanged levels produce no copy.
   Reference slots left in the input by `=&` are also broken at the level that gets rewritten, so neither removal nor replacement can write into external variables shared with the caller.
4. **Key order, key types and value types are preserved exactly**; numeric keys are not renumbered, and object values are reused as the same instance without descending further.
5. **Repeated calls are idempotent**: when a value already equals the replacement, no new array is produced.
6. When a key name itself contains `.`, the path built by `paths()` is ambiguous; use `collect()` or walk the levels yourself.
   To hit such a key name use a regex segment (for example `tags./price[.].*/`); writing `tags.price.tag` literally is treated as a three-segment path.

## API

### Static facade `PathFilter`

```php
PathFilter::remove(array $data, array $patterns): array
PathFilter::replace(array $data, array $rules): array      // path pattern => replacement
PathFilter::matches(array $data, array $patterns): array   // concrete key path => matched value
PathFilter::collect(array $data, array $patterns): array   // list of matched values
PathFilter::paths(array $data, array $patterns): array     // list of concrete key paths
PathFilter::first(array $data, array $patterns, mixed $default = null): mixed
PathFilter::has(array $data, array $patterns): bool
PathFilter::clearCache(): void      // release the rule tree cache
PathFilter::processor(): PathProcessor
```

The facade shares one `PathProcessor` instance internally and serves only the built-in DSL.

### Instance entry `PathProcessor`

One-to-one with the facade methods, the difference being that you can inject a custom parser; in a long-running process, reuse a single instance.

```php
use Qisen\PathFilter\PathProcessor;

$processor = new PathProcessor(new SuffixPatternParser()); // see "Custom DSL" below for the parser
$masked = $processor->remove($data, ['~secret']);
```

## Custom DSL

Syntax parsing lives in `PatternParser`, and `parseSegment()` is the only part you have to write.

To layer your own segments on top of the built-in ones, extend `DefaultPatternParser` and hand unrecognised segments back to `parent`:

```php
use Qisen\PathFilter\DefaultPatternParser;
use Qisen\PathFilter\SegmentType;

final class SuffixPatternParser extends DefaultPatternParser
{
    protected function parseSegment(string $segment): ?array
    {
        // ~suffix: match every key name ending with this suffix
        if (strlen($segment) > 1 && str_starts_with($segment, '~')) {
            return [SegmentType::REGEX, '/' . preg_quote(substr($segment, 1), '/') . '$/'];
        }

        // @: an alternative wildcard
        if ($segment === '@') {
            return [SegmentType::ANY, ''];
        }

        return parent::parseSegment($segment); // * \d \w /regex/ remain available
    }
}
```

Returning `null` means the segment is an exact key name; `[SegmentType::ANY, '']` means a wildcard;
`[SegmentType::REGEX, '/regex/']` means a regex, and the regex must be a complete pattern that can be passed to `preg_match()` directly.
The base class's `looksLikeRegex()` and `regexSegment()` (including invalid-regex validation) are both `final protected` and can be reused as-is.

Segmentation itself is fixed by `parse()` (`final`): split on `.` first, and when a segment starts with `/` take the whole `/regex/modifiers` token.
A subclass can only change how a single segment is interpreted, not how the pattern is split, so a custom segment that starts with `/` is also tokenised as a regex first.

The rule tree cache fingerprint includes the parser identity, so **the same pattern text means different things under different parsers without contaminating each other**.

## Rule tree cache

The same set of patterns (order included) is compiled only once and then reused by fingerprint; replacements are not part of the cache,
so changing the replacement values under the same patterns still takes effect on every call. By default at most 64 rule trees are cached, and above that the whole cache is cleared and rebuilt.

```php
use Qisen\PathFilter\RuleTreeStore;

RuleTreeStore::setLimit(256);   // raise this in long-running processes with many rule sets
RuleTreeStore::count();         // current number of cached entries
RuleTreeStore::clear();         // release explicitly
```

## Performance

Measured in one round on the same machine (PHP 8.1.34 CLI, Windows), against the old approach of comparing every rule one key at a time linearly:

| Scenario | Linear old implementation | This library |
| --- | --- | --- |
| 4000 rows × 5 rules | 0.019s | 0.016s |
| 4000 rows × 16 rules | 0.033s | 0.014s |
| 4000 rows × 31 rules | 0.058s | 0.023s |
| 20000 calls on small data | 0.078s | 0.058s |

The gap widens with the number of rules: the old implementation is linear, while 16 and 31 rules on the same data take almost the same time here.
`has()` and `first()` stop on the first hit; 20000 small-data calls take about 0.031s, which makes them suitable as a safety check after masking.

## Tests

```bash
composer install
composer test        # equivalent to php tests/run.php
php tests/run.php Remove   # run only the cases whose class name contains Remove
```

The tests do not depend on PHPUnit; `php tests/run.php` runs in a bare repository even without composer installed
(`tests/bootstrap.php` falls back to PSR-4 loading). The suite includes 3700+ boundary assertions
plus randomized differential comparison against the linear reference implementation in `tests/Reference.php`.

## Directory layout

```
src/
  SegmentType.php        segment type constants
  PatternParser.php      DSL parsing core (the inheritance point lives here)
  DefaultPatternParser.php  built-in * \d \w /regex/ syntax
  RuleSet.php            one rule set: pattern list, replacements, cache fingerprint
  RuleTree.php           rule tree compilation and branch merging
  RuleTreeStore.php      caches rule trees by fingerprint
  PathTraverser.php      traversal and copy-on-write (internal use)
  PathProcessor.php      instance API
  PathFilter.php         static facade
  Exception/InvalidPatternException.php
```

## License

[Apache-2.0](LICENSE)
