<?php

namespace LinkAdmin\AddonEngine\Engine;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

/**
 * 配置投影器 —— 把插件后台配置（权威值在 `sys_addon_config` 表，出厂默认在插件 `config.php`）投影到 vendor 包读的那份 config。
 * ⚠️ 取值走**取值器**（合并视图：表里值 → 出厂默认），**不经 `config('addons.*')`** —— 那个命名空间不存在。
 */
final class AddonConfigProjector
{
    /**
     * cast 别名 → 引擎的字段类型词汇。⚠️ 复用 `AddonConfigDefinition::castValue()` 的语义（不自己写一套 cast）—— `'0'` 是 PHP 真值这类坑，引擎那边已经踩平了。
     */
    private const CAST_ALIASES = [
        'int' => 'integer',
        'float' => 'number',
        'bool' => 'switch',
    ];

    /** @var array<string, array{sources: array<int, string>, cast: ?string, storage: bool, emptyIsValue: bool}> */
    private array $rules = [];

    /** @var array<string, array{value: mixed, source: string}> 上一次 apply() 实际投影了什么 */
    private array $projected = [];

    /**
     * @param  string  $addon  插件名（取值来源前缀：`<addon>:`）
     * @param  string  $target  目标 config 键（如 `pay` —— vendor 包读的那份）
     * @param  Closure  $viewResolver  取值器：`fn(string $plugin): array` → 该插件的「合并视图」
     *                                 （DB 值优先，缺行回落插件 `config.php` 的出厂默认）。
     */
    public function __construct(
        private readonly string $addon,
        private readonly string $target,
        private readonly Closure $viewResolver,
    ) {}

    // ─────────────────────────── 登记规则 ───────────────────────────

    /**
     * 登记一条「插件自身的配置 key → 目标 dot 路径」的映射。
     *
     * @param  string  $key  插件配置 key（自动补 `<addon>:` 前缀）
     * @param  string  $path  目标 config 里的 dot 路径（`wechat.default.mch_id`）
     * @param  string|null  $cast  类型：`int` / `float` / `bool` / `string`（null = 原样透传）
     * @param  bool  $storagePath  值以 `/storage/` 开头时还原成绝对路径（证书 / 密钥文件）
     * @param  bool  $emptyIsValue  空串算「配了」（false = 空串当没配，保留 vendor 默认值）
     */
    public function map(
        string $key,
        string $path,
        ?string $cast = null,
        bool $storagePath = false,
        bool $emptyIsValue = false,
    ): self {
        return $this->project($path, [$this->addon.':'.$key], $cast, $storagePath, $emptyIsValue);
    }

    /**
     * 登记一条「任意来源 → 目标 dot 路径」的映射（跨插件取值也用它）。
     *
     * @param  array<int, string>  $sources  来源标识（`<插件>:<键>`）或 config 路径（完整路径，如 `pay.wechat.default.mch_id`）
     */
    public function project(
        string $path,
        array $sources,
        ?string $cast = null,
        bool $storagePath = false,
        bool $emptyIsValue = false,
    ): self {
        $this->rules[$path] = [
            'sources' => array_values(array_map('strval', $sources)),
            'cast' => $this->normalizeCast($cast),
            'storage' => $storagePath,
            'emptyIsValue' => $emptyIsValue,
        ];

        return $this;
    }

    // ─────────────────────────── 执行 ───────────────────────────

    /**
     * 执行投影：把登记的规则应用到目标 config 上。
     *
     * @return array<string, mixed> 目标 config 的最终值（一条都没投影上 → 返回原值）
     */
    public function apply(): array
    {
        $this->projected = [];

        // ⚠️ 一次取全量 —— 后面按「字面量 key 优先」的规则自己取（见 lookup()）。
        $items = config()->all();
        $target = self::lookup($items, $this->target);

        // 目标 config 不存在 / 不是数组 → **vendor 包没装**（或它没提供 config）→ 原样不动，不报错。
        if (! is_array($target) || $target === []) {
            return [];
        }

        $applied = 0;

        foreach ($this->rules as $path => $rule) {
            $resolved = $this->resolve($items, $rule);
            if ($resolved === null) {
                continue;   // 所有来源都没值 → 保留 vendor 自己的默认值（不覆盖成 null）
            }

            $value = $resolved['value'];

            if ($rule['cast'] !== null) {
                // ⚠️ **boot 期宽松**（转不了 → 保留原值）—— 这里是 boot 期：转不了就抛 = **整个站点起不来**。严格转换在**取值时**做（`addon_config()` / `setting()`）。
                $value = AddonConfigDefinition::castValue($value, $rule['cast'], '', false);
            }

            if ($rule['storage']) {
                $value = self::expandStoragePath($value);
            }

            Arr::set($target, $path, $value);
            $this->projected[$path] = ['value' => $value, 'source' => $resolved['source']];
            $applied++;
        }

        // 一条都没投影上 → 不写回（避免无谓的 config 变更）
        if ($applied > 0) {
            config([$this->target => $target]);
        }

        return $target;
    }

    /**
     * 上一次 `apply()` 实际投影了哪些值（path => 值 + 取值来源）—— 给插件记日志 / 排查「这个值到底从哪来的」用。
     *
     * @return array<string, array{value: mixed, source: string}>
     */
    public function projected(): array
    {
        return $this->projected;
    }

    // ─────────────────────────── 内部 ───────────────────────────

    /**
     * 按来源链取值 —— 第一个「有值」的来源生效。
     *
     * @param  array{sources: array<int, string>, cast: ?string, storage: bool, emptyIsValue: bool}  $rule
     * @return array{value: mixed, source: string}|null
     */
    private function resolve(array $items, array $rule): ?array
    {
        foreach ($rule['sources'] as $source) {
            $value = $this->sourceValue($items, (string) $source);

            if ($value === null) {
                continue;   // 这个来源没配 → 试下一个
            }

            // ⚠️ 字符串值统一 **trim** —— 后台表单里手抖多打的空格不该进 SDK（商户号 / appid / 证书路径多一个空格就是「配置看起来对、调用就是失败」）。
            if (is_string($value)) {
                $value = trim($value);
            }

            // ⚠️ 空串**默认当没配** —— 后台播种的默认值就是 ''，把它当「配了」会把 vendor 的默认值顶成空串（静默失效）。
            if (! $rule['emptyIsValue'] && $value === '') {
                continue;
            }

            return ['value' => $value, 'source' => $source];
        }

        return null;
    }

    /**
     * 取某个来源的值 —— **`<插件>:<键>` 走取值器，其余走 config()**。
     * ⚠️ **`<插件>:<键>` 只是「某插件的某字段」的标识**，不是 config 命名空间 —— 插件配置经取值器取（表里值 → 出厂默认），**不经 `config('addons.*')`**（那个命名空间不存在）；**插件名与字段名都不含冒号** → 按第一个冒号切分即安全。
     *
     * @param  array<string, mixed>  $items  config 全量（非 `<插件>:<键>` 形态的来源用）
     */
    protected function sourceValue(array $items, string $source): mixed
    {
        $parsed = self::parseAddonSource($source);

        if ($parsed !== null) {
            $view = ($this->viewResolver)($parsed[0]);

            return is_array($view) ? ($view[$parsed[1]] ?? null) : null;
        }

        return self::lookup($items, $source);
    }

    /**
     * 解析 `<插件>:<键>` → [插件名, 键]；不是这个形态就返回 null（走 config 路径读法）。
     * ⚠️ **这不是 config 路径** —— 它只是「某插件的某字段」的标识（旧的 `addons.<插件>.<键>` 形态长得像可读路径却不可读，已改成不误导的 `<插件>:<键>`）。
     *
     * @return array{0: string, 1: string}|null
     */
    protected static function parseAddonSource(string $source): ?array
    {
        $sep = strpos($source, ':');

        if ($sep === false || $sep === 0) {
            return null;
        }

        $plugin = substr($source, 0, $sep);
        $key = substr($source, $sep + 1);

        if ($plugin === '' || $key === '') {
            return null;
        }

        return [$plugin, $key];
    }

    /**
     * 按点号路径取值 —— 每一级都先试「字面量 key」。⚠️ Laravel 的 `config('addons.pay.a.b')` 只逐段下钻 → 插件配置里带点的字面量 key 必须先按整段查一次。
     */
    private static function lookup(array $items, string $path): mixed
    {
        $segments = explode('.', $path);
        $node = $items;

        while ($segments !== []) {
            if (! is_array($node)) {
                return null;
            }

            $rest = implode('.', $segments);
            if (array_key_exists($rest, $node)) {
                return $node[$rest];
            }

            $segment = array_shift($segments);
            if (! array_key_exists($segment, $node)) {
                return null;
            }

            $node = $node[$segment];
        }

        return $node;
    }

    /**
     * 把「存储路径」还原成绝对路径（证书 / 密钥文件类字段用）。⚠️ SDK 用 `file_get_contents()` 读证书 → 相对路径会失败；只认裸 path（`sys_attachment.path` 原值），不带 `/storage/` 前缀。
     */
    private static function expandStoragePath(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        $path = ltrim($value, '/');

        // 「强制留在本地」标记段 —— 物理磁盘上没有这一段
        $marker = trim((string) config('upload.local_prefix', 'local'), '/');
        if ($marker !== '' && str_starts_with($path, $marker.'/')) {
            $path = ltrim(substr($path, strlen($marker) + 1), '/');
        }

        $first = explode('/', $path)[0] ?? '';
        if ($first === '' || ! in_array($first, self::storageCategories(), true)) {
            return $value;   // 不是附件路径（管理员手填的任意相对路径）→ 原样
        }

        // 公开目录在 public 盘根下；私有 / 内部直接在 storage/app 下
        $root = $first === trim((string) config('upload.public_dir', 'uploads'), '/')
            ? storage_path('app/public')
            : storage_path('app');

        return $root.'/'.$path;
    }

    /** 已知的附件类别目录名（`uploads` / `private` / `internal`）。 */
    private static function storageCategories(): array
    {
        $out = [];

        foreach (['public_dir', 'private_dir', 'internal_dir'] as $key) {
            $dir = trim((string) config('upload.'.$key, ''), '/');
            if ($dir !== '') {
                $out[] = $dir;
            }
        }

        return $out;
    }

    /** 归一化 cast 类型 —— 认引擎的字段类型词汇（`integer` / `number` / `switch` / `string` …）；不认识的类型按原样透传并记一条告警（不静默改类型）。 */
    private function normalizeCast(?string $cast): ?string
    {
        if ($cast === null || trim($cast) === '') {
            return null;
        }

        $cast = strtolower(trim($cast));
        $cast = self::CAST_ALIASES[$cast] ?? $cast;

        if (! in_array($cast, AddonConfigDefinition::TYPES, true)) {
            Log::warning('[addon-config] 未知的投影类型「'.$cast.'」→ 按原样透传');

            return null;
        }

        return $cast;
    }
}
