<?php

namespace LinkAdmin\AddonEngine\Engine;

/**
 * 插件配置播种器 —— 把 `addons/<name>/config.php` 的字段定义写进配置存储（`sys_addon_config`）。⚠️ 播种策略「**只补缺、不覆盖已有值**」：`value` 已有就不覆盖（管理员改过的值）。
 * ⚠️ **元数据不落库** —— 字段定义（类型 / 标题 / 候选项 / 分组 / 顺序）以插件的 `config.php` 为唯一真源；schema 不是值 —— 插件升级改了字段类型，表里的老值按**新类型**重新 cast。
 */
final class AddonConfigSeeder
{
    /** 不入表的字段类型 —— 纯提示文本，没有值。 */
    public const NON_VALUE_TYPES = ['notice'];

    /** @var array<string, AddonConfigDefinition> 进程内缓存（同一请求内不重复 require 配置文件） */
    private static array $cache = [];

    /**
     * 读插件的配置定义（`addons/<name>/config.php`）。⚠️ 这里直接 require（不靠 `mergeConfigFrom`）：`config:cache` 时 Laravel 会跳过它 → `config('addons.<name>')` 为空。
     */
    public static function definition(string $addonPath): AddonConfigDefinition
    {
        if (! isset(self::$cache[$addonPath])) {
            self::$cache[$addonPath] = AddonConfigDefinition::parse($addonPath);
        }

        return self::$cache[$addonPath];
    }

    /**
     * 归一化后的字段列表。
     *
     * @return array<int, array<string, mixed>>
     */
    public static function fields(string $addonPath): array
    {
        return self::definition($addonPath)->fields();
    }

    /**
     * 过滤出「可入表的字段」—— 排除纯提示类型（notice）。
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<int, array<string, mixed>>
     */
    public static function seedable(array $fields): array
    {
        $out = [];
        foreach ($fields as $field) {
            if (in_array((string) ($field['type'] ?? ''), self::NON_VALUE_TYPES, true)) {
                continue;
            }
            if (! isset($field['name']) || (string) $field['name'] === '') {
                continue;
            }
            $out[] = $field;
        }

        return $out;
    }

    /**
     * 播种一个插件：把 `config.php` 的字段定义写进配置存储。
     *
     * @param  bool  $force  true = 用文件默认值覆盖已有的值（恢复默认）
     * @return int 实际写入（新增或覆盖）的行数
     */
    public static function seed(AddonManager $manager, HostContracts $host, string $name, bool $force = false): int
    {
        $store = $host->configStore();
        if ($store === null) {
            return 0;   // 宿主没提供配置存储 → 无处可写
        }

        $fields = self::seedable(self::fields($manager->path($name)));
        if ($fields === []) {
            return 0;
        }

        return $store->seed($name, $fields, $force);
    }
}
