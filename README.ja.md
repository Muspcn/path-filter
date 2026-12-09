# path-filter

パスパターンに基づき、ネスト配列に対して**秘匿削除（マスキング）**、**ノード全体の置換**、**ヒット照会**を行う PHP ライブラリ。

> 言語: [中文（デフォルト）](README.md) · [English](README.en.md) · **日本語** — アーキテクチャ受け入れ報告書は [ACCEPTANCE.ja.md](ACCEPTANCE.ja.md) 参照。

ルールは `order_list.\d.buyer.phone` のようなパスパターンとして記述し、1 本のルールでリスト内すべての注文の同一フィールドをカバーできます。
ルールは共通プレフィックスを持つルールツリーへコンパイルされ、ルール集合単位でキャッシュされるため、**1 キーの照合コストはルール総数に依存しません**。ヒットしなかった分枝は元の配列をそのまま再利用し、入力は変更されない——入力に `=&` が残す引用スロットがあったとしても、書き換えは返却される新配列上でしか起きません。

```php
use Qisen\PathFilter\PathFilter;

$masked = PathFilter::replace($order, [
    'order_list.\d.buyer.phone' => '***',
    'order_list.\d.buyer.open_id' => '***',
    'order_list.\d.goods_data.\d./(cost_price|cost_goods_money)/' => '***',
]);
```

- 実行時依存なし。PCRE のみを使用、PHP >= 8.1
- 3 系統の入口が同一のセマンティクスと単一の走査を共有するため、照会結果は削除・置換の結果と完全に同じ基準になる
- DSL は継承で拡張でき、カスタムセグメントの記法を追加しても走査とキャッシュの変更は不要

## インストール

```bash
composer require qisen/path-filter
```

## クイックスタート

### 1. ヒットしたキーを削除する

```php
PathFilter::remove($data, ['user.phone', 'user.secret.x']);
// user.phone と user.secret.x が削除され、user.secret は空配列だけが残る
```

### 2. ヒットした値を置換する

ルールは「パスパターン => 置換内容」の関連配列として記述します。置換内容はスカラー、配列、`null` のいずれでも構いません。

```php
PathFilter::replace($data, [
    'user.phone' => '***',
    'user.secret' => null,      // キー名は残り、値が null になる（remove はキー名自体を削除）
    'user.address' => ['city' => '未知'],
]);
```

### 3. 何がヒットしたか照会する

```php
PathFilter::paths($data, $patterns);     // ['order_list.74.basic.cost_goods_money', ...]
PathFilter::collect($data, $patterns);   // [125.4, '125.40']
PathFilter::matches($data, $patterns);   // ['order_list.74.basic.cost_goods_money' => 125.4, ...]
PathFilter::first($data, $patterns, '缺省');
PathFilter::has($data, $patterns);       // ヒット時点で即停止。マスキング後の最終確認として使うのが典型
```

`paths()` が空配列を返すのは 1 件もヒットしなかったことを意味し——これがまさにルールの書き方を切り分ける入口です：

```php
// 括弧グループを生のセグメントとして書くとリテラルのキー名として扱われ、ルールは静かに無効化する
PathFilter::paths($data, ['order_list.\d.goods_data.\d.(cost_price|cost_goods_money)']); // []

// 正規表現セグメントに書き直すとヒットする
PathFilter::paths($data, ['order_list.\d.goods_data.\d./(cost_price|cost_goods_money)/']); // 結果あり
```

## パスパターンの構文

パターンは `.` で区切られ、**1 セグメントは 1 層にのみ対応**します。セグメント数はデータのネスト層数と同じです。`/正規表現/` セグメントは全体として取得され、その内部の `.` は区切り文字として扱いません。

| 記法 | 意味 | 例 |
| --- | --- | --- |
| `キー名` | キー名と完全一致 | `user.name` |
| `12` | 数字のみからなるセグメント。整数キー `12` と文字列キー `"12"` の両方にヒット | `list.0.mobile` |
| `*` | 空でない任意のキー名（空文字列のキーにはヒットしない） | `*.phone` |
| `\d` | すべて数字のキー名 | `list.\d.price` |
| `\w` | 英数字とアンダースコアで構成されるキー名 | `list.\w.token` |
| `/正規表現/` | カスタムの正規表現セグメント。`i` などの修飾子を付けられ、原文のまま PCRE に渡す。セグメント内の `.` は区切りにならない | `/(^open_id$)/i` |

`/` で終わらないセグメントや、`/x` の形のセグメントは通常の完全一致キー名であり、正規表現として扱われません。

1 つのセグメント内では、先頭の `/` について「`/正規表現/修飾子`」をまず全体として取り出し、残りだけが `.` で分割を続けます。
そのため `\.`、`.*`、`[.]` のように点を含む記法が 2 セグメントへ分裂することはありません：

```php
// キー名自体に点を含む場合：正規表現セグメントでまとめて一致させ、1 セグメントは依旧 1 層に対応
PathFilter::paths(['tags' => ['price.tag' => 'x']], ['tags./price[.].*/']);   // ['tags.price.tag']

// リテラルの点は \. でも [.] でも書ける。正規表現内のスラッシュは \/ にエスケープしないと、途中でセグメントが早期終了する
PathFilter::remove(['x.y' => 1], ['/^x\\.y$/']);
PathFilter::remove(['a/b' => 1], ['/a[\/]b/']);
```

正規表現不正な場合は `Qisen\PathFilter\Exception\InvalidPatternException`（`InvalidArgumentException` を継承）をスローします。
照合中に発生したエラーも同様にスローし、6 つの入口で基準は同一——失敗を静かに「非ヒット」として扱うことはありません。
`/u` が不正な UTF-8 のキー名に当たる場合や `pcre.backtrack_limit` に達した場合、`preg_match()` の戻り値は `0` ではなく `false` です。
それを非ヒットとして扱えばマスキングが漏れるため、本パッケージは「失敗時に停止」を選択しています。
例外メッセージには正規表現の原文と PCRE のエラー説明のみを含め、キー名は含めません。キー名自体が電話番号の場合にログへ残るのを防ぐためです。

## セマンティクスの規則

1. **終点にヒットした時点で停止**し、そのキーの内部には入りません。`['order', 'order.sn']` は `['order']` だけで書いた場合と同じ結果になります。
2. **ルール順序が優先順位**：複数のルールが同じキーにヒットする場合、先に書かれた方が有効になります。`replace()` でより具体的なルールを勝たせたいなら、前に置いてください。
3. **入力は変更されません**：新しい配列を返します。ヒットしなかった分枝は元の配列をそのまま再利用し、変更が起きていない層はコピーを発生させません。
   入力に `=&` が残した引用スロットも、書き換える層で切断されるため、削除も置換も呼び出し側が共有する外部変数には書き込めません。
4. **キー順序・キー型・値型はすべてそのまま保持**されます。数字キーは振り直されず、オブジェクト値は同一インスタンスとして再利用され、さらに下の層との比較には入りません。
5. **重複呼び出しは冪等**：値がすでに置換内容と等しい場合、新しい配列は生成されません。
6. キー名自体に `.` を含む場合、`paths()` が組み立てるパスは曖昧になります。その際は `collect()` を使うか、自分で階層を辿ってください。
   このようなキー名にヒットさせるには正規表現セグメント（例 `tags./price[.].*/`）を使い、`tags.price.tag` とリテラルで書くと 3 セグメントのパスとして扱われます。

## API

### 静的ファサード `PathFilter`

```php
PathFilter::remove(array $data, array $patterns): array
PathFilter::replace(array $data, array $rules): array      // パスパターン => 置換内容
PathFilter::matches(array $data, array $patterns): array   // 具体的なキーパス => ヒット値
PathFilter::collect(array $data, array $patterns): array   // ヒット値のリスト
PathFilter::paths(array $data, array $patterns): array     // 具体的なキーパスのリスト
PathFilter::first(array $data, array $patterns, mixed $default = null): mixed
PathFilter::has(array $data, array $patterns): bool
PathFilter::clearCache(): void      // ルールツリーキャッシュを解放
PathFilter::processor(): PathProcessor
```

ファサードの内部では 1 個の `PathProcessor` インスタンスを共有しており、組み込み DSL 専用です。

### インスタンス入口 `PathProcessor`

ファサードのメソッドと 1 対 1 に対応しますが、パーサを注入できる点が異なります。常駐プロセスでは 1 つのインスタンスを再利用してください。

```php
use Qisen\PathFilter\PathProcessor;

$processor = new PathProcessor(new SuffixPatternParser()); // パーサについては下記の「カスタム DSL」参照
$masked = $processor->remove($data, ['~secret']);
```

## カスタム DSL

構文解析は `PatternParser` に集約されており、あなたが書く必要があるのは `parseSegment()` だけです。

組み込みの記法の上に自作のセグメントを重ねるには、`DefaultPatternParser` を継承し、認識できないセグメントを `parent` に返します：

```php
use Qisen\PathFilter\DefaultPatternParser;
use Qisen\PathFilter\SegmentType;

final class SuffixPatternParser extends DefaultPatternParser
{
    protected function parseSegment(string $segment): ?array
    {
        // ~サフィックス：この接尾辞で終わるすべてのキー名にヒット
        if (strlen($segment) > 1 && str_starts_with($segment, '~')) {
            return [SegmentType::REGEX, '/' . preg_quote(substr($segment, 1), '/') . '$/'];
        }

        // @：別のワイルドカード記法
        if ($segment === '@') {
            return [SegmentType::ANY, ''];
        }

        return parent::parseSegment($segment); // * \d \w /正規表現/ はそのまま利用可能
    }
}
```

`null` を返すとそのセグメントは完全一致のキー名として扱われます。`[SegmentType::ANY, '']` はワイルドカード、
`[SegmentType::REGEX, '/正規表現/']` は正規表現を意味し、正規表現は `preg_match()` にそのまま渡せる完全なパターンでなければなりません。
基底クラスの `looksLikeRegex()` と `regexSegment()`（不正な正規表現の検証を含む）はいずれも `final protected` で、そのまま再利用できます。

セグメント分割そのものは `parse()`（`final`）が確定させます：まず `.` で区切り、セグメント先頭が `/` なら「`/正規表現/修飾子`」を全体として取り出します。
サブクラスが変更できるのは 1 セグメントの解釈方法のみで、区切り方は変更できないため、`/` で始まるカスタムセグメントもまず正規表現として形を取られます。

ルールツリーキャッシュのフィンガープリントにはパーサの識別情報が含まれるため、**同じパターンテキストでも異なるパーサ下では意味が異なっても互いに汚染しません**。

## ルールツリーキャッシュ

同一のパターンの組（順序も含む）は 1 回だけコンパイルされ、以降はフィンガープリントで再利用されます。置換内容はキャッシュに入らないため、
同じパターンで値だけ変えても毎回反映されます。既定では最大 64 個のルールツリーをキャッシュし、上限を超えると全体を破棄して再構築します。

```php
use Qisen\PathFilter\RuleTreeStore;

RuleTreeStore::setLimit(256);   // ルール集合が多い常駐プロセスでは引き上げる
RuleTreeStore::count();         // 現在のキャッシュ件数
RuleTreeStore::clear();         // 明示的に解放
```

## 性能

同一マシン（PHP 8.1.34 CLI、Windows）での 1 ラウンドの実測値。比較対象は「ルールごとにキーを 1 つずつ線形比較する」旧実装です：

| シナリオ | 線形の旧実装 | 本ライブラリ |
| --- | --- | --- |
| 4000 行 × 5 ルール | 0.019s | 0.016s |
| 4000 行 × 16 ルール | 0.033s | 0.014s |
| 4000 行 × 31 ルール | 0.058s | 0.023s |
| 小データ 20000 回呼び出し | 0.078s | 0.058s |

差はルール数に応じて広がります。旧実装は線形ですが、本ライブラリでは同一データに対して 16 ルールと 31 ルールの所要時間がほぼ同じです。
`has()` と `first()` はヒット時点で即停止するため、小データ 20000 回呼び出しは約 0.031s で、マスキング後の最終確認に向いています。

## テスト

```bash
composer install
composer test        # php tests/run.php と同等
php tests/run.php Remove   # クラス名に Remove を含むケースのみ実行
```

テストは PHPUnit に依存せず、`php tests/run.php` は composer を導入していないリポジトリでもそのまま実行できます
（`tests/bootstrap.php` が PSR-4 でフォールバック読み込みします）。ケースには 3700+ 件の境界アサーションと、
`tests/Reference.php` の線形参照実装とのランダム差分照合が含まれます。

## ディレクトリ構成

```
src/
  SegmentType.php        セグメント型の定数
  PatternParser.php      DSL 解析の中核（継承ポイントはここ）
  DefaultPatternParser.php  組み込みの * \d \w /正規表現/ 構文
  RuleSet.php            1 組のルール：パターン列表、置換内容、キャッシュのフィンガープリント
  RuleTree.php           ルールツリーのコンパイルと分枝マージ
  RuleTreeStore.php      フィンガープリントでルールツリーをキャッシュ
  PathTraverser.php      走査と変更時コピー（内部使用）
  PathProcessor.php      インスタンス API
  PathFilter.php         静的ファサード
  Exception/InvalidPatternException.php
```

## ライセンス

[Apache-2.0](LICENSE)
