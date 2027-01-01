<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Support\Facades\Log;

/**
 * 声明式配置投影器 —— 插件在 `config.php` 的字段里声明 `related`（目标 config 路径），引擎在 boot 期把插件后台配置（`sys_addon_config` 的值 → 插件 `config.php` 的出厂默认）投影到那条路径上。⇒ 插件要让某个 vendor 包的 config 由后台可配，只要「`Config/<根>.php` + 字段加 `related`」。
 * ⚠️ **路径是绝对的**（如 `pay.wechat.default.mch_id`）—— **第一段 = 目标 config 根**（插件的 `Config/<根>.php` 由本类 merge 进 `config('<根>')`，**已有值优先**）；插件侧默认「**空串算配了**」（与框架侧相反，声明 `'empty_is_value' => false` 可改回）；**出厂值参与投影**（与框架侧「出厂值不参与投影」故意不同，别顺手统一）；**落盘标志（`internal` / `private` / `local`）的字段 → 值还原成绝对路径**（认不出类别段就**原样**）。
 */
final class AddonConfigDeclarativeProjector
{
    /** 插件 SP 上的**可选**钩子名 —— 投影完成后调用（签名：`projectConfigAfter(array $target): void`）。 */
    public const HOOK = 'projectConfigAfter';

    public function __construct(
        private readonly string $addon,
        private readonly string $addonPath,
        /** 取值器：`fn(string $plugin): array` → 该插件的「合并视图」（DB 值优先，缺行回落出厂默认）。 */
        private readonly \Closure $viewResolver,
    ) {}

    /**
     * 执行投影（幂等 —— 重复调用只是把同一批值再写一遍）。
     *
     * @param  array<int, object>  $providers  插件已注册的服务提供者（用来调钩子）
     * @return array<string, array{value: mixed, source: string}> 目标路径 → 投影结果（调试用）
     */
    public function apply(array $providers = []): array
    {
        $groups = [];

        foreach (AddonConfigDefinition::parse($this->addonPath)->fields() as $field) {
            $relation = self::relation($field);

            if ($relation === null) {
                continue;
            }

            $groups[$relation['root']][] = ['field' => $field, 'relation' => $relation];
        }

        if ($groups === []) {
            return [];
        }

        $applied = [];

        foreach ($groups as $root => $items) {
            try {
                $applied += $this->projectRoot((string) $root, $items, $providers);
            } catch (\Throwable $e) {
                // ⚠️ 一个插件的配置投影失败**不该拖垮整站** —— 表现成「这个插件的配置没生效」。
                Log::warning("[addon-config] {$this->addon} 投影到 config('{$root}') 失败：".$e->getMessage());
            }
        }

        return $applied;
    }

    /**
     * 投影到一个目标根（`config('<根>')`）。
     *
     * @param  array<int, array{field: array<string, mixed>, relation: array<string, mixed>}>  $items
     * @param  array<int, object>  $providers
     * @return array<string, array{value: mixed, source: string}>
     */
    protected function projectRoot(string $root, array $items, array $providers): array
    {
        // ⚠️ **目标 config 根必须存在** —— 建不出这个根 → 投影**整段跳过**；这里显式告警，否则表现成「声明了 related 却什么都没生效」，零报错。
        $existing = config($root);

        if (! is_array($existing) || $existing === []) {
            Log::warning("[addon-config] {$this->addon} 声明要投影到 config('{$root}')，"
                ."但这个 config 根不存在或为空（vendor 包没提供？插件缺 Config/{$root}.php？）→ 已跳过投影");

            return [];
        }

        $projector = new AddonConfigProjector($this->addon, $root, $this->viewResolver);

        foreach ($items as $item) {
            $field = $item['field'];
            $relation = $item['relation'];

            $cast = self::castOf($field);
            $storage = self::isStorageField($field);

            if ($relation['sources'] !== []) {
                // ⚠️ **多来源链**：插件自己的字段排第一，后面是别的来源；空串**不算配**（除非声明写 `empty_is_value`）→ 继续找下一个来源。
                $sources = array_merge(
                    [$this->addon.':'.$field['name']],
                    $relation['sources'],
                );

                $projector->project(
                    $relation['path'],
                    $sources,
                    $cast,
                    $storage,
                    $relation['empty_is_value'],
                );

                continue;
            }

            $projector->map(
                $field['name'],
                $relation['path'],
                $cast,
                $storage,
                $relation['empty_is_value'],
            );
        }

        $target = $projector->apply();

        $this->callHook($providers, $target);

        return $projector->projected();
    }

    /**
     * 插件的可选钩子 —— 投影完成后调用。
     * ⚠️ **为什么需要**：vendor 包在 **register 期**就把 config 快照进自己的容器了（Laravel 的自动发现 provider **先于**应用自己的 provider 注册），而 DB 值只能在 boot 期才拿到 ⇒ 投影完必须让 SDK 重新读一次。
     */
    protected function callHook(array $providers, array $target): void
    {
        foreach ($providers as $provider) {
            if (! is_object($provider) || ! method_exists($provider, self::HOOK)) {
                continue;
            }

            try {
                $provider->{self::HOOK}($target);
            } catch (\Throwable $e) {
                // ⚠️ 钩子失败不阻断启动 —— 表现成「这个插件的 SDK 还在用旧配置」。
                Log::warning("[addon-config] {$this->addon} 的 ".self::HOOK."() 钩子失败：".$e->getMessage());
            }
        }
    }

    /**
     * 本插件**提供的 config 根** —— 扫 `Config/` 目录下的文件名（去重）。
     * ⚠️ **不再由 `related` 决定** —— `related` 只管「哪个后台字段 → 哪个 config 路径」，与「插件提供了哪些 config 根」是两件事；绑在一起会让没被 `related` 指到的 `Config/<根>.php` 变成**死文件**（永不 merge → `config('<根>')` 不存在 → 插件读它恒 null，零报错）。
     *
     * @return array<int, string>
     */
    public function roots(): array
    {
        $roots = [];

        foreach (glob($this->addonPath.'/Config/*.php') ?: [] as $file) {
            $roots[basename($file, '.php')] = true;
        }

        return array_keys($roots);
    }

    /**
     * 插件的 `Config/<根>.php` → `config('<根>')`（**已有值优先**）。⚠️ 插件名与根名可以不同（`Config/bar.php` → `config('bar')`）—— 文件名跟的是**目标根**，不是插件名。
     */
    public function mergePluginConfig(string $root): void
    {
        $file = $this->addonPath.'/Config/'.$root.'.php';

        if (! is_file($file)) {
            return;
        }

        $defaults = require $file;

        if (! is_array($defaults)) {
            return;
        }

        config([
            $root => array_replace_recursive($defaults, (array) config($root, [])),
        ]);
    }

    /**
     * 归一化字段的 `related` 声明 —— 两种形态：`'related' => 'pay.wechat.default.mch_id'`（只有路径）/ `'related' => ['path' => …, 'sources' => [...], 'empty_is_value' => …]`。
     *
     * @return array{root: string, path: string, sources: array<int, string>, empty_is_value: bool}|null
     */
    public static function relation(array $field): ?array
    {
        $related = $field['related'] ?? null;

        if ($related === null || $related === '' || $related === []) {
            return null;
        }

        if (is_string($related)) {
            $related = ['path' => $related];
        }

        if (! is_array($related)) {
            return null;
        }

        $path = trim((string) ($related['path'] ?? ''));

        if ($path === '') {
            return null;
        }

        // ⚠️ **第一段 = 目标 config 根**（`pay.wechat.default.mch_id` → 根 `pay`）
        $segments = explode('.', $path);
        $root = (string) array_shift($segments);

        if ($root === '' || $segments === []) {
            return null;
        }

        return [
            'root' => $root,
            'path' => implode('.', $segments),
            'sources' => array_values(array_filter((array) ($related['sources'] ?? []), 'is_string')),
            // ⚠️ 插件侧默认「**空串算配了**」（清掉 vendor 自带的默认值，避免两套值并存）；**不用 `(bool)` 直接转** —— 字符串 `'false'` 在 PHP 里是真值。
            'empty_is_value' => array_key_exists('empty_is_value', $related)
                ? filter_var($related['empty_is_value'], FILTER_VALIDATE_BOOLEAN)
                : true,
        ];
    }

    /**
     * 字段的 cast —— 显式声明的 `cast` ?? 字段的 `type`。⚠️ 类型不在引擎词表里（如 `certfile` 之外的控件）→ 不传 cast（**原样透传**，不猜）。
     */
    protected static function castOf(array $field): ?string
    {
        $cast = trim((string) ($field['cast'] ?? ''));

        if ($cast === '') {
            $cast = trim((string) ($field['type'] ?? ''));
        }

        if ($cast === '' || ! in_array($cast, AddonConfigDefinition::TYPES, true)) {
            return null;
        }

        return $cast;
    }

    /** 这个字段的值是不是「**存储路径**」（落盘标志）→ 投影时还原成绝对路径。 */
    protected static function isStorageField(array $field): bool
    {
        return (bool) ($field['internal'] ?? false)
            || (bool) ($field['private'] ?? false)
            || (bool) ($field['local'] ?? false);
    }
}
