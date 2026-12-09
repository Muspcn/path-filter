# 更新日志

本项目遵循 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.1.0/) 与语义化版本。

## [Unreleased]

### 变更

- 许可协议由 MIT 改为 Apache-2.0。

## [1.0.0] - 2026-10-22

首个版本，从内部项目 `PathPatternFilter` 单文件工具拆分而来。

### 新增

- `PathFilter` 静态门面与 `PathProcessor` 实例入口，提供三类共 7 个方法：
  - 变更：`remove()` 删除命中节点、`replace()` 把命中节点整体换成指定内容
  - 查询：`matches()` 取「键路径 => 值」、`collect()` 取命中值列表、`paths()` 取命中的具体键路径
  - 判断：`has()` 是否存在命中、`first()` 取首个命中值，两者命中即停止遍历
- `PatternParser` 抽象类作为 DSL 扩展点：继承 `DefaultPatternParser` 覆写 `parseSegment()`
  即可叠加自定义片段写法，`*`、`\d`、`\w`、`/正则/` 等内置语法保持可用；
  规则树缓存指纹带解析器标识，不同解析器同文本互不污染。
- `RuleTreeStore` 按规则集指纹缓存编译结果，支持 `setLimit()`、`count()`、`clear()`。
- 零依赖测试套件 `tests/run.php`：3700+ 条断言，含与 `tests/Reference.php` 线性参照实现的随机差分对照。
- 示例脚本 `examples/mask-order.php`。

### 特性说明

- 规则编译为共享前缀的规则树，单个键的匹配耗时与规则总条数无关。
- 三类入口共用同一次遍历与同一套键匹配逻辑，口径完全一致。
- 未命中规则的分支直接复用原数组，只在发生改动的层复制；入参不会被修改。
- 键顺序、键类型、值类型保持原样；对象值按同一实例复用且不进入下一层。
- 替换为相同值时不产生新数组，重复调用幂等。
