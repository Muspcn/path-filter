<?php

declare(strict_types=1);

/**
 * path-filter — 按路径模式对嵌套数组做删除、替换与查询
 *
 * @author  琦森 <admin@musp.cn>
 * @license https://opensource.org/licenses/Apache-2.0 Apache-2.0
 */

namespace Qisen\PathFilter\Exception;

use InvalidArgumentException;

/**
 * 路径模式非法异常
 *
 * 继承 `InvalidArgumentException`，调用方无需为本库单独调整已有的参数异常处理分支。
 */
final class InvalidPatternException extends InvalidArgumentException
{
}
