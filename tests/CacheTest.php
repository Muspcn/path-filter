<?php

declare(strict_types=1);

/**
 * path-filter — 按路径模式对嵌套数组做删除、替换与查询
 *
 * @author  琦森 <admin@musp.cn>
 * @license https://opensource.org/licenses/Apache-2.0 Apache-2.0
 */

namespace Qisen\PathFilter\Tests;

use Qisen\PathFilter\PathFilter;
use Qisen\PathFilter\RuleTreeStore;

/**
 * 规则树缓存用例
 *
 * 缓存按规则集指纹复用编译结果，这里验证跨调用复用不改变行为、
 * 相近规则集不互相污染、替换内容不进缓存，以及上限与主动清理。
 */
final class CacheTest extends TestCase
{
    /**
     * 执行用例
     *
     * @return void
     */
    public function run(): void
    {
        $this->ruleCacheReuse();
        $this->cacheKeyDistinguishesRuleSets();
        $this->replaceValuesOutsideCache();
        $this->storeCountAndClear();
        $this->storeLimitEvicts();
    }

    /**
     * 规则树缓存跨调用复用且不污染结果
     *
     * @return void
     */
    private function ruleCacheReuse(): void
    {
        $patterns = ['list.\d.phone', 'list.\d.secret'];

        // 同一规则集换一批数据，缓存的规则树与合并分支必须给出一致结果
        for ($i = 0; $i < 30; $i++) {
            $data = ['list' => [['phone' => 'p' . $i, 'secret' => 's' . $i, 'id' => $i]], 'uid' => 'u'];
            $this->assertSame(
                ['list' => [0 => ['id' => $i]], 'uid' => 'u'],
                PathFilter::remove($data, $patterns),
                "缓存复用第 {$i} 轮"
            );
        }

        // 根键同时命中精确规则与通配规则，反复执行验证合并分支缓存不改变树语义
        $overlapped = ['*.token', 'token'];
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(
                ['sub' => []],
                PathFilter::remove(['token' => 'root', 'sub' => ['token' => 'x']], $overlapped),
                '精确与通配同层合并复用'
            );
        }

        // 同层既有继续下钻的规则也有终止规则时，终止规则优先，整棵删除
        $this->assertSame(
            [],
            PathFilter::remove(['token' => 'root', 'sub' => ['token' => 'x']], ['*.token', 'token', '/^sub$/']),
            '同层正则终点规则优先'
        );
    }

    /**
     * 规则集指纹必须区分 ["a.b"] 与 ["a","b"]
     *
     * @return void
     */
    private function cacheKeyDistinguishesRuleSets(): void
    {
        $data = ['a' => ['b' => 1, 'c' => 2]];
        $nested = PathFilter::remove($data, ['a.b']);
        $flat = PathFilter::remove($data, ['a', 'b']);

        $this->assertSame(['a' => ['c' => 2]], $nested, '两段规则');
        $this->assertSame([], $flat, '同一片段拆成两条规则时缓存键不同、结果不同');
        $this->assertTrue($nested !== $flat, '两种规则集结果不应互相污染');
    }

    /**
     * 替换的缓存复用：规则树可共用，替换内容不得进缓存
     *
     * @return void
     */
    private function replaceValuesOutsideCache(): void
    {
        $this->assertSame(
            ['a' => ['b' => 'x']],
            PathFilter::replace(['a' => ['b' => 1]], ['a.b' => 'x']),
            '首次调用编译规则树'
        );
        $this->assertSame(
            ['a' => ['b' => 'y']],
            PathFilter::replace(['a' => ['b' => 1]], ['a.b' => 'y']),
            '同规则集换替换内容仍得到新值'
        );
        $this->assertSame(
            ['a' => []],
            PathFilter::remove(['a' => ['b' => 1]], ['a.b']),
            '共用缓存后删除入口不受替换调用影响'
        );
        $this->assertSame(
            ['a' => ['c' => 1]],
            PathFilter::remove(['a' => ['b' => 1, 'c' => 1]], ['a.b']),
            '数据不同的同规则集结果各自正确'
        );
        $this->assertSame(
            ['a' => ['b' => 'x', 'c' => '跳过']],
            PathFilter::replace(['a' => ['b' => 1, 'c' => 1]], ['a.c' => '跳过', 'a.b' => 'x']),
            '不同规则顺序各自生效'
        );
    }

    /**
     * 缓存条目随规则集增长，清理后归零
     *
     * @return void
     */
    private function storeCountAndClear(): void
    {
        PathFilter::clearCache();
        $this->assertSame(0, RuleTreeStore::count(), '清理后缓存为空');

        // 删除与查询共用同一份规则树，因此两类入口合计只占一条
        $patterns = ['a.b', '*.c'];
        PathFilter::remove(['a' => ['b' => 1]], $patterns);
        PathFilter::paths(['a' => ['b' => 1]], $patterns);
        $this->assertSame(1, RuleTreeStore::count(), '同规则集复用一条缓存');

        PathFilter::remove(['a' => ['b' => 1]], ['a.b']);
        $this->assertSame(2, RuleTreeStore::count(), '规则条数不同视为另一个规则集');

        PathFilter::clearCache();
        $this->assertSame(0, RuleTreeStore::count(), '再次清理归零');
    }

    /**
     * 达到上限后整体清空，不影响后续结果
     *
     * @return void
     */
    private function storeLimitEvicts(): void
    {
        $previous = RuleTreeStore::DEFAULT_LIMIT;
        RuleTreeStore::setLimit(2);
        PathFilter::clearCache();

        // 三组互不相同的规则集，第三组写入前会触发整体清空
        PathFilter::remove(['a' => 1], ['a']);
        PathFilter::remove(['a' => 1], ['b']);
        PathFilter::remove(['a' => 1], ['c']);
        $this->assertSame(1, RuleTreeStore::count(), '超过上限后重建，只保留最新一组');

        // 清空重建后同规则集仍得到同样结果
        $this->assertSame([], PathFilter::remove(['a' => 1], ['a']), '重建后行为不变');

        RuleTreeStore::setLimit($previous);
        PathFilter::clearCache();
        $this->assertSame(0, RuleTreeStore::count(), '恢复默认上限');

        // 上限小于 1 时按 1 处理
        RuleTreeStore::setLimit(0);
        PathFilter::remove(['a' => 1], ['a']);
        PathFilter::remove(['a' => 1], ['b']);
        $this->assertSame(1, RuleTreeStore::count(), '上限最小为 1');
        RuleTreeStore::setLimit($previous);
        PathFilter::clearCache();
    }
}
