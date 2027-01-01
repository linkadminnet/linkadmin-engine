<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** `addons/` 扫描 + DB `sys_addon` 状态追踪 + 依赖拓扑排序，供 `AddonEngineServiceProvider::boot()` 装载插件。 */
class AddonManager
{
    /**
     * 启用名单的缓存 key（不带版本号后缀 —— 系统升级会清掉全部缓存，旧结构不会残留）。
     */
    public const CACHE_KEY = 'addons:enabled';

    /**
     * 启用名单的缓存 key —— 按数据库分桶；⚠️ sys_addon 是每库一份，而 file 驱动的缓存是整个文件系统共享的 → 不分桶会串库。
     */
    public function enabledCacheKey(): string
    {
        $db = (string) config('database.connections.'.config('database.default').'.database', '');

        return self::CACHE_KEY.':'.($db !== '' ? md5($db) : 'default');
    }

    /** 启用名单缓存 TTL（秒）。 */
    public const CACHE_TTL = 60;

    /**
     * manifest（解析后的 addon.json）缓存 key；⚠️ 与 CACHE_KEY 分开（那个缓存启用名单）；同样不带版本号后缀。
     */
    public const MANIFEST_CACHE_KEY = 'addons:manifest';

    /** manifest 缓存 TTL（秒）。 */
    public const MANIFEST_CACHE_TTL = 300;

    /**
     * SQLSTATE「表不存在」（Base table or view not found）；⚠️ 只有这一种能静默返空（全新安装期），其它 SQLSTATE（列不存在 / 连接断 / 权限不足）都是真故障，要报出来。
     */
    private const SQLSTATE_MISSING_TABLE = '42S02';

    /** 请求内 memo：discover() 的结果 —— boot 里 systemAddons() 和 enabled() 各调一次 discover()，有了这个只扫一次盘。 */
    protected ?Collection $discovered = null;

    /** 当前请求用的 manifest 缓存载荷 —— 派生数据写回时复用。 */
    protected ?array $manifestPayload = null;

    /** 请求内 memo：插件派生数据（`[$插件名][$kind]`）。 */
    protected array $derived = [];

    /** 本请求有没有新算的派生数据要写回缓存。 */
    protected bool $derivedDirty = false;

    public function __construct(
        protected string $basePath,
    ) {}

    public static function make(): self
    {
        return new self(base_path());
    }

    public function basePath(): string
    {
        return $this->basePath.'/addons';
    }

    /**
     * 插件目录绝对路径 —— 落点必须在 addons/ 之内；⚠️ 之所以断言：name 会直接拼进路径，而它可能来自不可信的 ZIP（addon.json 里的 name）或用户输入。
     * @throws \InvalidArgumentException 名字会越出 `addons/` 时
     */
    public function path(string $name): string
    {
        $base = $this->basePath();
        $dir = $base.'/'.$name;

        if (! self::isInsideDir($base, $dir)) {
            throw new \InvalidArgumentException(
                "插件名非法（会越出 addons 目录）: {$name}"
            );
        }

        return $dir;
    }

    /**
     * $candidate 是否在 $base 之内（词法判定，不碰文件系统）；⚠️ 为什么要词法而不是 realpath：目标目录可能还不存在（安装时先算路径再落地），realpath 返 false 就没法判了。
     */
    public static function isInsideDir(string $base, string $candidate): bool
    {
        $base = rtrim(self::normalizePath($base), '/');
        $cand = self::normalizePath($candidate);

        return $cand === $base || str_starts_with($cand, $base.'/');
    }

    /**
     * 插件自己声明的相对路径（areas.<端>.routes / entry）→ 绝对路径；越出插件目录则 null。⚠️ 引擎会 require 插件声明的路径，而声明值不受约束 ⇒ "routes": "../../../../.env" 会被原样 require（.env 里没有 PHP 标签 ⇒ 内容原样进响应体 ⇒ 密钥泄露）。
     */
    public static function resolveInsidePlugin(string $pluginDir, string $relative): ?string
    {
        $relative = ltrim((string) $relative, '/');

        if ($relative === '') {
            return null;
        }

        $path = rtrim($pluginDir, '/').'/'.$relative;

        return self::isInsideDir($pluginDir, $path) ? $path : null;
    }

    /** 词法路径归一：统一分隔符 → 消掉 `.` / `..` / 空段（不解 symlink）。 */
    private static function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $parts = [];

        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $seg;
        }

        return '/'.implode('/', $parts);
    }

    /** View namespace（addons-<name> 单 token；用 addons::<name> 会被 Laravel 在首个 :: 拆开，造成 hint path 歧义）。 */
    public function viewNamespace(string $name): string
    {
        return 'addons-'.$name;
    }

    /**
     * 各 area 路由 URL prefix；⚠️ URL 单数 / 命名空间复数拆分：避免 publish 目录与 URL 路径撞名。
     */
    public function routePrefix(string $name, string $area, ?AddonManifest $manifest = null): string
    {
        // ⚠️ 插件声明的自定义端（addon.json 的 areas 段）→ 用它自己的 url_prefix
        if ($manifest !== null && isset($manifest->areas[$area]['url_prefix'])) {
            return (string) $manifest->areas[$area]['url_prefix'];
        }

        if ($manifest !== null
            && isset($manifest->routeOverrides[$area]['url_prefix'])
            && $manifest->routeOverrides[$area]['url_prefix'] !== null
        ) {
            return $manifest->routeOverrides[$area]['url_prefix'];
        }

        return match ($area) {
            'admin' => 'admin/addon/'.$name,
            'api' => 'api/addon/'.$name,
            'web' => 'addon/'.$name,
            default => 'addon/'.$name,
        };
    }

    /**
     * 各 area 路由 name prefix —— 段序 <端>.addon.<插件名>.，与插件规则名同形（「规则名 = 路由名」这条不变式在插件侧也成立）。⚠️ 归属标识 addon. 在第 2 段不在首段（首段是「端」不是「归属」）—— 框架侧 RuleNaming::addonOf() 也按「第 2 段 == addon」解析插件归属。
     */
    public function routeName(string $name, string $area, ?AddonManifest $manifest = null): string
    {
        if ($manifest !== null
            && isset($manifest->routeOverrides[$area]['name_prefix'])
            && $manifest->routeOverrides[$area]['name_prefix'] !== null
        ) {
            return $manifest->routeOverrides[$area]['name_prefix'];
        }

        return "{$area}.addon.{$name}.";
    }

    /** 磁盘上所有 addon（不查 enabled 状态）。 */
    public function all(): Collection
    {
        return $this->discover()->values();
    }

    /**
     * 标 system: true 的 addon（绕开 sys_addon DB 查询，install wizard 在 fresh DB 时必需）；由 AddonEngineServiceProvider::boot() 在 DB 检查前调。
     */
    public function systemAddons(): Collection
    {
        return $this->resolveDependencies(
            $this->discover()->filter(fn (AddonManifest $m) => $m->system)
        );
    } 

    /** 已启用 addon（按 `requires` 拓扑排序，缓存 `CACHE_TTL` 秒）。 */
    public function enabled(): Collection
    {
        $enabledNames = $this->enabledNames();

        return $this->resolveDependencies(
            $this->discover()->filter(
                fn (AddonManifest $m) => in_array($m->name, $enabledNames, true)
            )
        )->values();
    }

    /**
     * 已启用插件的名清单（sys_addon.status = 1），缓存 CACHE_TTL 秒（key 按库分桶）。
     * ⚠️ 「读名单 + 缺表判定」只有这一份实现 —— enabled() 与两个 Checker（能力 / 互斥组）都走它，免得三处各查一次库、各写一份 isMissingTableError()。
     * @return array<int,string>
     */
    public function enabledNames(): array
    {
        $cacheKey = $this->enabledCacheKey();

        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {
            // 缓存后端未就绪（全新安装期）→ 落到查库
        }

        $enabledNames = array_map('strval', $this->fetchEnabledFromDb());

        try {
            Cache::put($cacheKey, $enabledNames, self::CACHE_TTL);
        } catch (\Throwable $e) {
            // 忽略 —— 下次调用会重试
        }

        return $enabledNames;
    }

    /**
     * 直接读 sys_addon 表取已启用 addon 名。容错：表未迁移 / 库连不上时返空。⚠️ 读库失败不能静默降级成「一个插件都没启用」—— 那会让「插件全都不生效」；只有「表还没迁移」「库还没就绪」（全新安装向导期）可以静默返空，其余失败必须 Log::error 留痕。
     */
    protected function fetchEnabledFromDb(): array
    {
        try {
            return DB::table('sys_addon')
                ->where('status', 1)
                ->pluck('name')
                ->all();
        } catch (\Throwable $e) {
            // 表还没迁移 / 库还没就绪（全新安装向导期）→ 返空是对的；其它失败（schema 漂移 / 权限不足）必须 Log::error，否则无从排查；⚠️ 「连不上库」只在「系统还没装完」时才降级为 debug（已装站点连不上库是真故障）⇒ 照旧 Log::error。
            if ($this->isMissingTableError($e)) {
                Log::debug('[addon-enabled] sys_addon 表还没就绪（安装向导期）→ 已启用插件名单按空处理：'.$e->getMessage());
            } elseif (! $this->isInstalled() && $this->isDatabaseUnreachable($e)) {
                Log::debug('[addon-enabled] 连不上库（安装向导期）→ 已启用插件名单按空处理：'.$e->getMessage());
            } else {
                Log::error(
                    '[addon-enabled] 读取 sys_addon 失败 → 已启用插件名单按空处理'
                    .'（本次请求不会有任何插件被装载，插件管理页却仍会显示「已启用」）：'
                    .$e->getMessage()
                );
            }

            return [];
        }
    }

    /**
     * 系统是否已装完 —— 两个物理标记任一命中即「已装完」；⚠️ 判据必须与宿主的 App\Common\Support\Env\InstallState 一致 —— 引擎包零 App\ 引用（包边界）⇒ 两边各写一份，改一处要同步改另一处；不读 env()（config:cache 之后 env() 恒返默认值 ⇒ 判据失效）。
     */
    protected function isInstalled(): bool
    {
        if (is_file(storage_path('install.lock'))) {
            return true;
        }

        $env = base_path('.env');
        if (is_file($env)) {
            $contents = @file_get_contents($env);
            if ($contents !== false && preg_match('/^INSTALL_COMPLETED=(true|1)\s*$/m', $contents)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 异常是否只是「库还没就绪」（安装向导期：.env 还没有 ⇒ 连不上）；⚠️ 判据只看消息文本 —— QueryException 的 getCode() 恒为 0，真 SQLSTATE 只在消息里。
     */
    protected function isDatabaseUnreachable(\Throwable $e): bool
    {
        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'access denied')
            || str_contains($msg, 'connection refused')
            || str_contains($msg, 'could not connect')
            || str_contains($msg, 'no such host')
            || str_contains($msg, 'timed out')
            || str_contains($msg, 'connection reset')
            || str_contains($msg, 'lost connection');
    }

    /**
     * 异常是否只是「表还不存在」（全新安装期的正常状态）；判据 = SQLSTATE 42S02，其余 SQLSTATE（列不存在 42S22 / 连接断 / 权限不足）都是真故障，要报出来。
     */
    protected function isMissingTableError(\Throwable $e): bool
    {
        if ((string) $e->getCode() === self::SQLSTATE_MISSING_TABLE) {
            return true;
        }

        // ⚠️ SQLSTATE 不是所有驱动都一致（MySQL / PostgreSQL 报 42S02，SQLite 恒为 HY000）→ 真信息只在消息文本里，下面按消息兜底；否则 SQLite 上「表还没迁移」被当成真故障，每次跑测试都刷一屏 ERROR。
        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'no such table')        // SQLite
            || str_contains($msg, 'base table or view not found')  // MySQL 消息文本
            || str_contains($msg, 'undefined table');    // 其它驱动
    }

    public function isEnabled(string $name): bool
    {
        return $this->enabled()->contains(fn (AddonManifest $m) => $m->name === $name);
    }

    public function flushCache(): void
    {
        // 请求内 memo 也要清 —— 否则同一进程里 install 完仍读到旧的 enabled 列表
        $this->discovered = null;
        $this->manifestPayload = null;
        $this->derived = [];
        $this->derivedDirty = false;

        try {
            Cache::forget($this->enabledCacheKey());
        } catch (\Throwable $e) {
            // 忽略
        }

        // manifest 缓存也要清 —— addon:install 之后新插件的 addon.json 必须立刻被读到（否则 TTL 内它的路由 / 视图 / 配置都不生效）；派生数据（中间件别名表 / config 根列表）并在这份载荷里 → 一并失效。
        try {
            Cache::forget(self::MANIFEST_CACHE_KEY);
        } catch (\Throwable $e) {
            // 忽略
        }
    }

    /**
     * 插件的派生数据（中间件别名表 / config 根列表）—— 并进 manifest 缓存，boot 期不必每请求重扫盘 + 反射；⚠️ 指纹含中间件目录 / Config/ 的 mtime（见 {@see fingerprint()}）→ 文件增删会换指纹重算，不会读到过期值。
     * @param  \Closure(): array<array-key, mixed>  $compute  缓存未命中时怎么算
     * @return array<array-key, mixed>
     */
    public function derived(AddonManifest $m, string $kind, \Closure $compute): array
    {
        if (isset($this->derived[$m->name][$kind])) {
            return $this->derived[$m->name][$kind];
        }

        $cached = $this->manifestPayload['derived'][$m->name][$kind] ?? null;

        if (is_array($cached)) {
            return $this->derived[$m->name][$kind] = $cached;
        }

        $value = $compute();
        $this->derived[$m->name][$kind] = $value;

        if ($this->manifestPayload !== null) {
            $this->manifestPayload['derived'][$m->name][$kind] = $value;
            $this->derivedDirty = true;
        }

        return $value;
    }

    /** 把本请求新算的派生数据写回 manifest 缓存（boot 末尾调一次，别每个插件各 put 一遍）。 */
    public function persistDerived(): void
    {
        if (! $this->derivedDirty || $this->manifestPayload === null) {
            return;
        }

        $this->derivedDirty = false;

        try {
            Cache::put(self::MANIFEST_CACHE_KEY, $this->manifestPayload, self::MANIFEST_CACHE_TTL);
        } catch (\Throwable $e) {
            // cache 不可用 — 下次请求重算
        }
    }

    /**
     * 扫 addons/<name>/addon.json；⚠️ flushCache() 必须同时清掉 manifest 缓存 —— 否则 addon:install 之后还读到旧清单。
     */
    protected function discover(): Collection
    {
        if ($this->discovered !== null) {
            return $this->discovered;
        }

        $root = $this->basePath();
        if (! is_dir($root)) {
            return $this->discovered = collect();
        }

        // 1) 目录清单 + 每个 addon.json 的 mtime → 指纹（stat，不读内容）
        $entries = [];
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $addonPath = $root.'/'.$entry;
            if (! is_dir($addonPath)) {
                continue;
            }

            $manifestFile = $addonPath.'/addon.json';
            if (! is_file($manifestFile)) {
                Log::warning("[addons] Skipping {$entry}: addon.json missing");

                continue;
            }

            $entries[$entry] = $addonPath;
        }
        ksort($entries);

        $fingerprint = $this->fingerprint($entries);

        $cached = $this->readManifestCache();
        if ($cached !== null && ($cached['fingerprint'] ?? null) === $fingerprint) {
            $this->manifestPayload = $cached;

            return $this->discovered = collect($cached['manifests']);
        }

        $found = collect();
        foreach ($entries as $entry => $addonPath) {
            try {
                $found->push(AddonManifest::fromPath($addonPath));
            } catch (\Throwable $e) {
                Log::warning('[addons] Failed to load manifest', [
                    'addon' => $entry,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->manifestPayload = $this->writeManifestCache($fingerprint, $found->all());

        return $this->discovered = $found;
    }

    /**
     * 指纹：addon 目录名 + addon.json 的 mtime + 派生数据依赖的目录 mtime；⚠️ 用 mtime 而不是文件内容 hash —— N 次 filemtime() 只是 stat，比读 N 个文件再 json_decode 便宜一个数量级。
     */
    protected function fingerprint(array $entries): string
    {
        $parts = [];
        foreach ($entries as $name => $path) {
            $parts[] = $name.'@'.(int) @filemtime($path.'/addon.json').'@'.self::derivedSignature($path);
        }

        return md5(implode('|', $parts));
    }

    /**
     * 派生数据（中间件别名表 / config 根列表）只跟「目录里有哪些文件」有关 → 取目录 mtime 即可；⚠️ 少了这一段：开发期新增一个中间件文件 / Config/<根>.php 而不跑 addon:*，缓存里的派生数据会过期最多 MANIFEST_CACHE_TTL 秒（表现为「新中间件别名没注册」这种静默失败）。
     */
    private static function derivedSignature(string $path): string
    {
        $sig = [(int) @filemtime($path.'/Config')];

        foreach (glob($path.'/*/Middleware') ?: [] as $dir) {
            $sig[] = (int) @filemtime($dir);
        }

        return implode(',', $sig);
    }

    /**
     * 读 manifest 缓存。反序列化失败（类结构变了）时丢弃缓存并返 null。
     * @return array{fingerprint:string, manifests:array<int,AddonManifest>, derived?:array<string, array<string, array<array-key, mixed>>>}|null
     */
    protected function readManifestCache(): ?array
    {
        try {
            $cached = Cache::get(self::MANIFEST_CACHE_KEY);
        } catch (\Throwable $e) {
            return null;   // cache 后端未就绪（fresh install）
        }

        if (! is_array($cached) || ! isset($cached['fingerprint'], $cached['manifests'])) {
            return null;
        }

        // 类结构变了 → 老缓存反序列化会炸 → 丢掉重扫
        foreach ($cached['manifests'] as $m) {
            if (! $m instanceof AddonManifest) {
                return null;
            }

            // ⚠️ 新增的 typed 属性在老缓存里是「未初始化」的（unserialize 不跑构造器、也不补声明默认值）→ 直接读会抛致命错误「Typed property AddonManifest::$compatible must not be accessed before initialization」；判据用 isset()：未初始化的 typed 属性返 false（且不会触发那个错）。
            if (! isset($m->compatible)) {
                return null;
            }

            // 同款：老缓存里的 frontend 对象没有 hasAdmin / hasWeb 两个属性（还会带着已删除的 FrontendChannel 实例）→ 丢弃重扫。
            if (isset($m->frontend) && ! isset($m->frontend->hasAdmin)) {
                return null;
            }
        }

        return $cached;
    }

    /** 写 manifest 缓存（返回刚写出去的载荷 —— 派生数据要往里追加）。 */
    protected function writeManifestCache(string $fingerprint, array $manifests): array
    {
        $payload = [
            'fingerprint' => $fingerprint,
            'manifests' => $manifests,
            'derived' => [],
        ];

        try {
            Cache::put(self::MANIFEST_CACHE_KEY, $payload, self::MANIFEST_CACHE_TTL);
        } catch (\Throwable $e) {
            // cache 不可用 — 下次请求重扫
        }

        return $payload;
    }

    /** 按 `requires` 拓扑排序（依赖在前）。 */
    protected function resolveDependencies(Collection $addons): Collection
    {
        $byName = $addons->keyBy('name');

        // ⚠️ 成员判定走哈希集合（`isset`）而不是 `in_array` 线性扫 —— 插件多了每次排序是几千次字符串比较。
        $visited = [];
        $stack = [];
        $inStack = [];
        $ordered = collect();

        $visit = function (AddonManifest $m) use (&$visit, &$visited, &$stack, &$inStack, &$ordered, $byName) {
            if (isset($visited[$m->name])) {
                return;
            }
            if (isset($inStack[$m->name])) {
                throw new RuntimeException('Addon dependency cycle detected: '.implode(' -> ', $stack).' -> '.$m->name);
            }

            $stack[] = $m->name;
            $inStack[$m->name] = true;

            foreach (array_keys($m->requires) as $depName) {
                $depName = (string) $depName;
                if ($depName === '' || ! $byName->has($depName)) {
                    continue;
                }
                $visit($byName->get($depName));
            }

            array_pop($stack);
            unset($inStack[$m->name]);
            $visited[$m->name] = true;
            $ordered->push($m);
        };

        foreach ($addons as $m) {
            $visit($m);
        }

        return $ordered;
    }
}
