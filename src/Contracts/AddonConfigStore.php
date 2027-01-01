<?php

namespace LinkAdmin\AddonEngine\Contracts;

/** 插件配置存储 —— 承载插件的配置（`sys_addon_config`）。 */
interface AddonConfigStore
{
    /**
     * 某插件的「当前配置视图」—— 出厂默认 + 表里的值（按字段类型 cast）；即 `addon_config()` / `addon_configs()` 的取值链。⚠️ 投影器取源也用它，否则插件读到的值与投影给 vendor 包的值会分叉。
     * @return array<string, mixed> 键 => 值
     */
    public function mergedValues(string $addon): array;

    /**
     * 读插件的字段类型（`sys_addon_config.type` 列）。⚠️ 类型以表为准 —— 老值按表里的 `type` 重新 cast，别拿文件默认值的类型当模板。
     * @return array<string, string> key => type
     */
    public function getTypes(string $addon): array;

    /**
     * 用配置文件（`addons/<name>/config.php`）初始化插件配置。⚠️ `value` 只补不存在的 key（已有的是管理员改过的值）；`$force` 才覆盖。
     * @param  array<int, array<string, mixed>>  $fields  归一化后的字段定义（name/title/type/value/group/rule/tip/content/sort）
     * @param  bool  $force  true = 用文件默认值覆盖已有的值（恢复默认）
     * @return int 实际写入的行数
     */
    public function seed(string $addon, array $fields, bool $force = false): int;

    /** 清掉该插件的全部配置。返回受影响行数。 */
    public function purge(string $addon): int;
}
