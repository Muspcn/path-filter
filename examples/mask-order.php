<?php

declare(strict_types=1);

/**
 * 示例：订单列表脱敏
 *
 * 演示三类入口在同一份数据上的用法：先查命中、再替换成本字段、最后校验敏感键是否清干净。
 * 运行：`php examples/mask-order.php`
 *
 * @author  琦森 <admin@musp.cn>
 * @license https://opensource.org/licenses/Apache-2.0 Apache-2.0
 */

namespace Qisen\PathFilter\Examples;

use Qisen\PathFilter\PathFilter;

$composerAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require $composerAutoload;
} else {
    require dirname(__DIR__) . '/tests/bootstrap.php';
}

$order = [
    'order_list' => [
        '74' => [
            'basic' => [
                'order_sn' => 'Y20261022001',
                'cost_goods_money' => 125.4,
                'goods_money' => 158.0,
            ],
            'buyer' => [
                'name' => '张三',
                'phone' => '13800001234',
                'open_id' => 'oX9sKd-jk2l',
            ],
            'goods_data' => [
                '284751' => [
                    'goods_name' => '商品甲',
                    'cost_price' => '125.40',
                    'price' => '158.00',
                    'nums' => 2,
                ],
            ],
        ],
        '75' => [
            'basic' => [
                'order_sn' => 'Y20261022002',
                'cost_goods_money' => 66.0,
                'goods_money' => 99.0,
            ],
            'buyer' => [
                'name' => '李四',
                'phone' => '13900005678',
                'open_id' => 'oAbCdEf-GhI',
            ],
            'goods_data' => [
                '300001' => [
                    'goods_name' => '商品乙',
                    'cost_price' => '66.00',
                    'price' => '99.00',
                    'nums' => 1,
                ],
            ],
        ],
    ],
    'page' => 1,
];

// 成本字段分布在两层结构里，正则片段一次覆盖两种键名
$costRules = [
    'order_list.\d.goods_data.\d./(cost_price|cost_goods_money)/' => '***',
    'order_list.\d.basic.cost_goods_money' => '***',
];

// 买家隐私整棵子树抹平，保留键名以便前端结构不变
$privacyRules = [
    'order_list.\d.buyer.phone' => '***',
    'order_list.\d.buyer.open_id' => '***',
    'order_list.\d.buyer.name' => '匿名买家',
];

echo '=== 1. 规则写错时命中为 0，可直接用来排查 ===' . PHP_EOL;
$wrong = ['order_list.\d.goods_data.\d.(cost_price|cost_goods_money)'];
var_dump(PathFilter::paths($order, $wrong));

echo PHP_EOL . '=== 2. 改成 /正则/ 片段后命中的具体路径 ===' . PHP_EOL;
print_r(PathFilter::paths($order, array_keys($costRules)));

echo PHP_EOL . '=== 3. 脱敏结果 ===' . PHP_EOL;
$masked = PathFilter::replace($order, $costRules + $privacyRules);
echo json_encode($masked, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;

echo PHP_EOL . '=== 4. 脱敏后复查敏感键是否残留 ===' . PHP_EOL;
// 删除语义下 has() 为 false 才说明规则真的覆盖到了
$stripped = PathFilter::remove($order, array_keys($costRules + $privacyRules));
var_dump(PathFilter::has($stripped, array_keys($costRules + $privacyRules)));
// 替换语义保留键名，因此命中的是路径本身，被替换的只是值
var_dump(PathFilter::has($masked, array_keys($costRules)));

echo PHP_EOL . '=== 5. 只取值不做改动 ===' . PHP_EOL;
print_r(PathFilter::collect($order, ['order_list.\d.buyer.phone']));

echo PHP_EOL . '=== 6. remove() 是删键，replace(=>null) 是留键置空 ===' . PHP_EOL;
print_r(PathFilter::remove($order['order_list']['74'], ['basic.cost_goods_money']));
print_r(PathFilter::replace($order['order_list']['74'], ['basic.cost_goods_money' => null]));

echo PHP_EOL . '=== 7. 入参不被修改 ===' . PHP_EOL;
var_dump($order['order_list']['74']['basic']['cost_goods_money'] === 125.4);
