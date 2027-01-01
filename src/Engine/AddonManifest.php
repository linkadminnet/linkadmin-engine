<?php

namespace LinkAdmin\AddonEngine\Engine;

use LinkAdmin\AddonEngine\Exceptions\AddonRuleFormatException;
use RuntimeException;

/** 单个 addon 的 addon.json 解析 DTO。AddonManifest::fromPath() 装载构造。 */
class AddonManifest
{
    /**
     * 插件名白名单（= 插件目录名）—— kebab-case；⚠️ 必须严格：name 会直接拼进路径并写进 DB，宽松的写法等于开放路径穿越。
     */
    public const NAME_PATTERN = '/^[a-z0-9][a-z0-9-]*$/';

    /**
     * 版本号白名单 —— semver 风格（1.2.3 / 1.2.3-beta.1 / v1.2）；⚠️ 版本号也进路径（staging / 备份目录），version = "../../x" 同样是路径穿越。
     */
    public const VERSION_PATTERN = '/^[0-9A-Za-z][0-9A-Za-z._+-]*$/';

    public static function isValidName(string $name): bool
    {
        return $name !== '' && (bool) preg_match(self::NAME_PATTERN, $name);
    }

    /**
     * 插件名合法性断言 —— 不合法直接抛（fail loud，别静默继续）。
     * @throws RuntimeException
     */
    public static function assertValidName(string $name): void
    {
        if (! self::isValidName($name)) {
            throw new RuntimeException(
                "插件名非法（只允许小写字母 / 数字 / `-`，且必须字母或数字开头）: {$name}"
            );
        }
    }

    public static function isValidVersion(string $version): bool
    {
        return $version !== '' && (bool) preg_match(self::VERSION_PATTERN, $version);
    }

    /**
     * @throws RuntimeException
     */
    public static function assertValidVersion(string $version): void
    {
        if (! self::isValidVersion($version)) {
            throw new RuntimeException(
                "插件版本号非法（只允许字母 / 数字 / `.` `_` `+` `-`）: {$version}"
            );
        }
    }

    /**
     * @param  string  $title  addon.json `title` 段：**中文显示名**；缺省回落到 `name`
     * @param  string  $description  addon.json `description` 段
     * @param  array<string,string>  $requires  硬依赖「插件名 => 版本约束」（空约束 = 不限版本）
     * @param  array<string, array<string, string|null|array<int,string>|null>>  $routeOverrides  per-area 覆盖项（url_prefix 等）
     * @param  bool  $system  标 `system: true` 时始终装载（install wizard 用）
     * @param  array<string,mixed>|null  $assets  `assets` 段**原始数组**（不转 DTO —— 引擎只搬运）
     * @param  array<string,string>  $styles  area => 该 area 的 tailwind 入口（相对 addon 根）
     * @param  array<string,string>|null  $icons  插件**自有图标集**（相对 addon 的 public/）；null = 没有
     * @param  array<string,string>  $platform  运行环境约束（linkadmin / php / laravel）；空 = 不约束
     * @param  string  $developer  addon.json `author` 段（可选，缺省空串）
     * @param  array<int,string>  $exclusiveGroups  **互斥组**（同组只能同时启用一个）
     * @param  array<string,string>  $abilities  插件**提供的能力**「能力名 => 版本」
     * @param  array<string,string>  $abilityRequires  插件**需要的能力**「能力名 => 版本约束」
     * @param  array{base_keys: array<int,string>, template: string|null}|null  $storageDisk  存储插件的磁盘声明（公有基址规则）
     * @param  string  $compatible  addon.json `compatible` 段：**本版本兼容哪些旧版本**（升级来源版本约束）；空串 = 不约束
     */
    public function __construct(
        public string $name,
        public string $studlyName,
        public string $version,
        public string $path,
        public string $title = '',
        public string $description = '',
        public array $requires = [],
        public array $providers = [],
        public ?string $entry = null,
        public ?FrontendSpec $frontend = null,
        public array $routeOverrides = [],
        public ?array $assets = null,
        public bool $system = false,
        public array $styles = [],
        public ?array $icons = null,
        public array $platform = [],
        public string $developer = '',
        public array $exclusiveGroups = [],
        /**
         * 插件提供的能力（addon.json 的 abilities 段）—— ⚠️ 与 requires 的区别：requires 点名依赖哪个插件，这里只声明「我能提供哪种能力」。
         * @var array<string, string>
         */
        public array $abilities = [],
        /**
         * 插件需要的能力（addon.json 的 ability_requires 段）—— ⚠️ 谁来提供由运行时决定（不必点名具体插件）。
         * @var array<string, string>
         */
        public array $abilityRequires = [],
        /** 存储插件的磁盘声明（`base_keys` / `template`）—— 解析见 `parseStorageDisk()`。 */
        public ?array $storageDisk = null,
        /**
         * 插件声明的自定义端（addon.json 的 areas 段）—— ⚠️ 与 routeOverrides 的区别：后者是覆盖框架三端，这里是新增一个端（自己的 URL 空间 / 中间件 / 规则分区）。
         * @var array<string, array<string, mixed>>
         */
        public array $areas = [],
        /**
         * 插件声明的升级兼容来源版本（addon.json 的 compatible 段）—— ⚠️ 语义 = 「本版本兼容哪些旧版本」→ 已装版本必须满足它才允许升上来；空串 = 不约束。
         * @var string
         */
        public string $compatible = '',
    ) {}

    public static function fromPath(string $addonPath): self
    {
        $manifestFile = $addonPath.'/addon.json';
        if (! is_file($manifestFile)) {
            throw new RuntimeException("Addon manifest not found: {$manifestFile}");
        }

        $raw = file_get_contents($manifestFile);
        $data = json_decode($raw, true);

        if (! is_array($data) || empty($data['name']) || empty($data['version'])) {
            throw new RuntimeException("Invalid addon.json at {$manifestFile}: name and version are required");
        }

        $frontend = null;
        if (isset($data['frontend']) && is_array($data['frontend'])) {
            $frontend = FrontendSpec::fromArray($data['frontend']);
        }

        // 解析 per-area url_prefix / name_prefix / middleware 覆盖
        $routeOverrides = [];
        if (isset($data['routes']) && is_array($data['routes'])) {
            foreach ($data['routes'] as $area => $cfg) {
                if (! is_array($cfg) || ! in_array($area, ['admin', 'web', 'api'], true)) {
                    continue;
                }

                $urlPrefix = array_key_exists('url_prefix', $cfg)
                    ? (string) $cfg['url_prefix']
                    : (! empty($cfg['no_prefix']) ? '' : null);
                $namePrefix = array_key_exists('name_prefix', $cfg)
                    ? (string) $cfg['name_prefix']
                    : null;

                // ⚠️ 空数组 = 不覆盖（用引擎默认的 area 组）—— 写 [] 想「不要任何中间件」是做不到的（引擎还会追加 AddonContext）；要改就写 ["web"] 这种替换语义。
                $middleware = null;
                if (isset($cfg['middleware']) && is_array($cfg['middleware'])) {
                    $list = array_values(array_filter(
                        array_map(static fn ($m) => (string) $m, $cfg['middleware']),
                        static fn (string $m): bool => $m !== '',
                    ));
                    if ($list !== []) {
                        $middleware = $list;
                    }
                }

                if ($urlPrefix !== null || $namePrefix !== null || $middleware !== null) {
                    $routeOverrides[$area] = [
                        'url_prefix' => $urlPrefix,
                        'name_prefix' => $namePrefix,
                        'middleware' => $middleware,
                    ];
                }
            }
        }

        return new self(
            name: $data['name'],
            studlyName: self::toStudly($data['name']),
            version: (string) $data['version'],
            path: $addonPath,
            title: (string) ($data['title'] ?? $data['name']),
            description: (string) ($data['description'] ?? ''),
            requires: self::parseRequires($data['requires'] ?? [], (string) ($data['name'] ?? '')),
            providers: (array) ($data['providers'] ?? []),
            entry: isset($data['entry']) ? (string) $data['entry'] : null,
            frontend: $frontend,
            routeOverrides: $routeOverrides,
            assets: self::parseAssets($data),
            system: (bool) ($data['system'] ?? false),
            styles: self::parseStyles($data),
            icons: self::parseIcons($data),
            platform: AddonPlatform::parse($data),
            developer: self::parseDeveloper($data),
            exclusiveGroups: self::parseExclusiveGroups($data),
            abilities: self::parseAbilities($data['abilities'] ?? [], (string) ($data['name'] ?? '')),
            abilityRequires: self::parseAbilityRequires($data['ability_requires'] ?? [], (string) ($data['name'] ?? '')),
            storageDisk: self::parseStorageDisk($data),
            areas: self::parseAreas($data, (string) $data['name']),
            compatible: self::parseCompatible($data),
        );
    }

    /**
     * 解析 addon.json 的 compatible 段 —— 本版本兼容哪些旧版本（升级来源版本约束）。⚠️ 两种写法都认：字符串（">=1.0.0 <2.0.0"）/ 对象（{"from": ">=1.0.0"}）—— 对象形态是预留扩展位（将来要加别的兼容维度时不必破坏性改字段名）。
     * @return string 约束串；空串 = 不约束（任何已装版本都能升上来）
     */
    protected static function parseCompatible(array $data): string
    {
        $raw = $data['compatible'] ?? '';

        if (is_array($raw)) {
            $raw = $raw['from'] ?? '';
        }

        if (! is_scalar($raw)) {
            return '';
        }

        return trim((string) $raw);
    }

    /**
     * 解析 addon.json 的 areas 段 —— 插件声明自己的端；⚠️ 规则名的首段 = 端名 → 端同时是规则表 guard_name 列的值；规则落哪张表由宿主的端注册表按 domain 决定。
     * @return array<string, array<string, mixed>>
     */
    protected static function parseAreas(array $data, string $addonName): array
    {
        $out = [];

        if (! isset($data['areas']) || ! is_array($data['areas'])) {
            return $out;
        }

        foreach ($data['areas'] as $area => $cfg) {
            if (! is_string($area) || $area === '' || ! is_array($cfg)) {
                continue;
            }

            $middleware = null;
            if (isset($cfg['middleware']) && is_array($cfg['middleware'])) {
                $list = array_values(array_filter(
                    array_map(static fn ($m) => (string) $m, $cfg['middleware']),
                    static fn (string $m): bool => $m !== '',
                ));
                if ($list !== []) {
                    $middleware = $list;
                }
            }

            $out[$area] = [
                // 用哪套账户体系（admin 体系 / user 体系）—— 决定规则落哪张表
                'domain' => (string) ($cfg['domain'] ?? 'user'),
                // 规则名的首段 = 规则表 guard_name 列的值（默认 = 端名）
                'guard' => (string) ($cfg['guard'] ?? $area),
                'middleware' => $middleware,
                'url_prefix' => (string) ($cfg['url_prefix'] ?? $area),
                'routes' => (string) ($cfg['routes'] ?? ucfirst($area).'/Routes/'.$area.'.php'),
                'namespace_dir' => (string) ($cfg['namespace_dir'] ?? ucfirst($area)),
                // ⚠️ 端开关的 env 名 —— 插件自己声明，宿主据此读 env 并固化进 config（端开关不入库；Laravel 在 config 缓存时跳过 .env → 必须在缓存前固化，运行期不许覆盖已固化的值，否则 config:cache 下端开关会静默失效）。
                'enabled_env' => isset($cfg['enabled_env']) ? (string) $cfg['enabled_env'] : null,
            ];
        }

        return $out;
    }

    /**
     * 解析 addon.json 的 author 段 —— 开发者名称（可选）；⚠️ 沿用上游 info.ini 的 author 约定 —— 插件借此声明「我是谁开发的」。
     */
    private static function parseDeveloper(array $data): string
    {
        $author = $data['author'] ?? '';

        return is_string($author) ? trim($author) : '';
    }

    /**
     * 解析 addon.json 的 exclusive_groups 段 —— 互斥组（可多个）；⚠️ 值是组标识（slug），不是展示名。
     * @param  array<string,mixed>  $data
     * @return array<int,string>
     */
    private static function parseExclusiveGroups(array $data): array
    {
        $raw = $data['exclusive_groups'] ?? null;

        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        // 数组是正规写法（可声明多个组）；单值字符串也接受 —— 归一成 list
        $items = is_array($raw) ? $raw : [$raw];

        $out = [];
        foreach ($items as $item) {
            if (! is_string($item)) {
                continue;
            }
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            $out[] = $item;
        }

        return array_values(array_unique($out));
    }

    /**
     * 解析 addon.json 的 storage_disk 段 —— 存储插件的磁盘声明；⚠️ 引擎只搬运，不解释厂商语义 —— base_keys / template 里的键名由插件自己定，框架按「取第一个非空 / 填模板」的统一规则用。
     * @return array{base_keys: array<int,string>, template: string|null}|null
     */
    private static function parseStorageDisk(array $data): ?array
    {
        $raw = $data['storage_disk'] ?? null;

        if (! is_array($raw)) {
            return null;
        }

        $baseKeys = [];
        foreach ((array) ($raw['base_keys'] ?? []) as $key) {
            if (! is_string($key)) {
                continue;
            }
            $key = trim($key);
            if ($key !== '') {
                $baseKeys[] = $key;
            }
        }

        $template = $raw['template'] ?? null;
        $template = is_string($template) && trim($template) !== '' ? trim($template) : null;

        if ($baseKeys === [] && $template === null) {
            return null;
        }

        return [
            'base_keys' => array_values(array_unique($baseKeys)),
            'template' => $template,
        ];
    }

    /**
     * 解析 addon.json 的 icons 段（可选）；⚠️ 自有图标集与框架全局子集必须靠互不相交的 unicode-range 互补 → 与加载顺序无关。
     * @return array<string,string>|null
     */
    private static function parseIcons(array $data): ?array
    {
        if (! isset($data['icons']) || ! is_array($data['icons'])) {
            return null;
        }

        $out = [];
        foreach ($data['icons'] as $key => $rel) {
            if (! is_string($rel) || $rel === '') {
                continue;
            }
            // 只认引擎认识的键 —— 防止拼错静默生效
            if (! in_array($key, ['css', 'font'], true)) {
                continue;
            }
            $out[$key] = ltrim($rel, '/');
        }

        return $out !== [] ? $out : null;
    }

    /**
     * 解析 addon.json 的 styles 段（可选）—— 声明该 addon 在哪些 area 有自己的 tailwind 产物（框架 CSS 不自动扫描）。
     * @return array<string,string> area => 相对 addon 根的入口路径
     */
    private static function parseStyles(array $data): array
    {
        if (! isset($data['styles']) || ! is_array($data['styles'])) {
            return [];
        }

        $out = [];
        foreach ($data['styles'] as $area => $rel) {
            if (! is_string($rel) || $rel === '') {
                continue;
            }
            // 只认引擎认识的 area —— 防止拼错 area 名静默生效
            if (! in_array($area, ['admin', 'web'], true)) {
                continue;
            }
            $out[$area] = ltrim($rel, '/');
        }

        return $out;
    }

    /**
     * 解析 addon.json 的 assets 段 —— 保留原始数组，不转成宿主 DTO；⚠️ 引擎不定义「资源长什么样」：怎么注入是宿主的事（框架侧 AddonAssets），引擎只负责把原始数据搬过去。
     */
    private static function parseAssets(array $data): ?array
    {
        if (! isset($data['assets']) || ! is_array($data['assets'])) {
            return null;
        }

        $assets = $data['assets'];

        // 三个键恒定存在（缺省空数组）—— 宿主不用到处判 isset
        $assets['css_files'] = array_values((array) ($assets['css_files'] ?? []));
        $assets['js_libs'] = array_values((array) ($assets['js_libs'] ?? []));
        $assets['js_files'] = array_values((array) ($assets['js_files'] ?? []));

        return $assets;
    }

    public static function toStudly(string $value): string
    {
        return str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $value)));
    }

    /**
     * 显示名 —— 中文名优先，缺省回落 name；⚠️ name 是别名 / slug（kebab-case，用于目录 / 命名空间 / 路由前缀），不适合直接展示给人看。
     */
    public function displayName(): string
    {
        return $this->title !== '' ? $this->title : $this->name;
    }

    /**
     * 开发者名称 —— addon.json 的 author 段（可选，缺省空串）；⚠️ 与市场侧那个「开发者」不是同一份数据：市场列表的 author 来自 center_addon_owner.name（开发者主体，DB 概念）。
     */
    public function developerName(): string
    {
        return $this->developer;
    }

    /**
     * 解析 requires 段 → 插件名 => 版本约束。⚠️ 只有对象写法（{"pay": "^1.0"}）—— 旧的字符串数组（["pay"]）直接报错 → manifest 装载失败 → 引擎跳过该插件。
     * @return array<string,string>
     */
    protected static function parseRequires(mixed $raw, string $addonName): array
    {
        if (is_array($raw) && $raw !== [] && array_is_list($raw)) {
            throw new AddonRuleFormatException(
                "[addon-requires] {$addonName}: `requires` 段用的是旧写法（字符串数组），"
                .'请改成对象 map（"插件名": "版本约束"）'
            );
        }

        return AddonRequires::parse($raw);
    }

    /**
     * 解析 addon.json 的 abilities 段 —— 插件提供的能力「能力名 => 版本」。⚠️ 旧写法（字符串数组）直接报错 —— 落到 {@see AddonAbilities::parseAbilities()} 会被当成「键是 0/1 的 map」，能力名必然非法。
     * @return array<string,string>
     */
    protected static function parseAbilities(mixed $raw, string $addonName): array
    {
        if (is_array($raw) && $raw !== [] && array_is_list($raw)) {
            throw new AddonRuleFormatException(
                "[addon-abilities] {$addonName}: `abilities` 段用的是字符串数组，"
                .'请改成对象 map（"能力名": "版本"）'
            );
        }

        return AddonAbilities::parseAbilities($raw);
    }

    /**
     * 解析 addon.json 的 ability_requires 段 —— 插件需要的能力「能力名 => 版本约束」。
     * @return array<string,string>
     */
    protected static function parseAbilityRequires(mixed $raw, string $addonName): array
    {
        if (is_array($raw) && $raw !== [] && array_is_list($raw)) {
            throw new AddonRuleFormatException(
                "[addon-abilities] {$addonName}: `ability_requires` 段用的是字符串数组，"
                .'请改成对象 map（"能力名": "版本约束"）'
            );
        }

        return AddonAbilities::parseRequires($raw);
    }

    public function hasFrontend(): bool
    {
        return $this->frontend !== null && $this->frontend->hasAnyChannel();
    }

    /**
     * 这个插件是不是一个编辑器插件；⚠️ 判据 = exclusive_groups 段里含 editor。
     */
    public function isEditor(): bool
    {
        return in_array('editor', $this->exclusiveGroups, true);
    }
}
