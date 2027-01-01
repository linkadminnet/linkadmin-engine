<?php

namespace LinkAdmin\AddonEngine;

use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use LinkAdmin\AddonEngine\Console\AddonBackupPruneCommand;
use LinkAdmin\AddonEngine\Console\AddonBootstrapCommand;
use LinkAdmin\AddonEngine\Console\AddonBuildCommand;
use LinkAdmin\AddonEngine\Console\AddonDisableCommand;
use LinkAdmin\AddonEngine\Console\AddonEnableCommand;
use LinkAdmin\AddonEngine\Console\AddonInitCommand;
use LinkAdmin\AddonEngine\Console\AddonInstallCommand;
use LinkAdmin\AddonEngine\Console\AddonLinkCommand;
use LinkAdmin\AddonEngine\Console\AddonListCommand;
use LinkAdmin\AddonEngine\Console\AddonMarketplaceInstallCommand;
use LinkAdmin\AddonEngine\Console\AddonMarketplaceUpgradeCommand;
use LinkAdmin\AddonEngine\Console\AddonRbacSyncCommand;
use LinkAdmin\AddonEngine\Console\AddonReloadCommand;
use LinkAdmin\AddonEngine\Console\AddonUninstallCommand;
use LinkAdmin\AddonEngine\Console\ServiceDoctorCommand;
use LinkAdmin\AddonEngine\Console\ServiceListCommand;
use LinkAdmin\AddonEngine\Contracts\AddonAbilityLabelResolver;
use LinkAdmin\AddonEngine\Engine\AddonAbilityChecker;
use LinkAdmin\AddonEngine\Engine\AddonCommandScanner;
use LinkAdmin\AddonEngine\Engine\AddonConfigDeclarativeProjector;
use LinkAdmin\AddonEngine\Engine\AddonContext;
use LinkAdmin\AddonEngine\Engine\AddonDependencyChecker;
use LinkAdmin\AddonEngine\Engine\AddonExclusiveGroupChecker;
use LinkAdmin\AddonEngine\Engine\AddonLoader;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Engine\AddonManifest;
use LinkAdmin\AddonEngine\Engine\HostContracts;
use LinkAdmin\AddonEngine\Service\AddonService;
use LinkAdmin\AddonEngine\Service\Deny;
use LinkAdmin\AddonEngine\Service\Mask;

/** Addon 引擎：注册 `AddonManager` 单例 + console 命令；boot() 为每个 enabled addon 装载 config / views / 迁移 / 路由 / plugin.php。⚠️ `syncAddon` / `syncAddonMenus` 由 install / enable 命令主动调 —— 避免每请求跑 N 条 SQL。 */
class AddonEngineServiceProvider extends ServiceProvider
{
    /** 当前进程是不是 console（artisan / queue / scheduler）。⚠️ Artisan 命令的自动发现只在 console 下做 —— web/api/admin 请求里一次文件遍历都不发生。 */
    protected bool $runningInConsole = false;

    public function register(): void
    {
        $this->app->singleton(AddonManager::class, fn () => AddonManager::make());

        $this->app->singleton(AddonDependencyChecker::class, fn ($app) => new AddonDependencyChecker(
            $app->make(AddonManager::class),
        ));

        $this->app->singleton(AddonExclusiveGroupChecker::class, fn ($app) => new AddonExclusiveGroupChecker(
            $app->make(AddonManager::class),
        ));

        // ⚠️ 展示名解析器延迟到调用时才问容器 —— 宿主的绑定顺序与引擎无关。
        $this->app->singleton(AddonAbilityChecker::class, fn ($app) => new AddonAbilityChecker(
            $app->make(AddonManager::class),
            $app->bound(AddonAbilityLabelResolver::class)
                ? fn (string $ability): string => $app->make(AddonAbilityLabelResolver::class)->labelOf($ability)
                : null,
        ));

        $this->app->singleton(HostContracts::class, fn () => new HostContracts($this->app));

        // 服务实现注册表（可替换实现的唯一裁决点）+ 屏蔽表
        $this->app->singleton(AddonService::class, fn ($app) => new AddonService($app));
        $this->app->singleton(Mask::class, fn () => new Mask);
        $this->app->singleton(Deny::class, fn () => new Deny);

        $this->commands([
            AddonListCommand::class,
            AddonInitCommand::class,
            AddonInstallCommand::class,
            AddonUninstallCommand::class,
            AddonEnableCommand::class,
            AddonDisableCommand::class,
            AddonReloadCommand::class,
            AddonBuildCommand::class,
            AddonLinkCommand::class,
            AddonMarketplaceInstallCommand::class,
            AddonMarketplaceUpgradeCommand::class,
            AddonRbacSyncCommand::class,
            AddonBootstrapCommand::class,
            AddonBackupPruneCommand::class,
            ServiceListCommand::class,
            ServiceDoctorCommand::class,
        ]);
    }

    public function boot(): void
    {
        // ★ 引擎自带多语言包（命名空间 `linkadmin-engine`），key 用英文原文（查不到译文时回退英文）；⚠️ 宿主覆写 `loadNamespaced()` 时必须继续调 `loadNamespaceOverrides()`，否则覆盖静默失效。
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'linkadmin-engine');

        /** @var AddonManager $mgmt */
        $mgmt = $this->app->make(AddonManager::class);

        // ⚠️ 只算一次：web/api/admin 请求里这个判断恒为 false → 插件命令的目录扫描在非 console 环境下一次都不发生。
        $this->runningInConsole = $this->app->runningInConsole();

        // system addon（addon.json 标 system: true）：先无条件装载（fresh DB 也行）；⚠️ 逐个插件隔离：单个插件装载期抛异常只跳过它自己 + 记 error，不许把整个 boot 带走（boot 期 fail open）。
        foreach ($mgmt->systemAddons() as $manifest) {
            $this->loadAddonSafely($manifest, $mgmt);
        }

        foreach ($mgmt->enabled() as $manifest) {
            $this->loadAddonSafely($manifest, $mgmt);
        }

        // 本请求新算的插件派生数据（中间件别名表 / config 根列表）写回 manifest 缓存 —— 攒到 boot 末尾一次写。
        $mgmt->persistDerived();

        // ★ 所有插件都装载完之后，把「谁提供哪个实现」的裁决结果绑进容器；⚠️ 必须最后做（任何插件都可能在 boot 期 provide 实现）；用闭包绑定 → 容器解析时才裁决，boot 期不实例化任何服务。
        try {
            $this->app->make(AddonService::class)->bindAll();
        } catch (\Throwable $e) {
            Log::warning('[ext-service] 服务绑定失败：'.$e->getMessage());
        }
    }

    /** 装载单个插件，异常不外泄。⚠️ 引擎契约：boot 期 fail open —— 插件坏了只影响它自己，不该让整站不可用。 */
    protected function loadAddonSafely(AddonManifest $m, AddonManager $mgmt): void
    {
        try {
            $this->loadAddon($m, $mgmt);
        } catch (\Throwable $e) {
            Log::error("[addon-boot] {$m->name} 装载失败，已跳过该插件：".$e->getMessage());
        }
    }

    /**
     * 注册插件命令（实例已带好前缀后的最终名字）。⚠️ 不用 `$this->commands([...])`（走 `Application::resolve()` 会按 `#[AsCommand]` 属性里的名字注册 → 前缀失效）；撞名（两个插件给出同一个最终名）→ Symfony 静默覆盖 → 这里显式告警。
     * @param  array<int,Command>  $commands
     */
    protected function registerAddonCommands(array $commands): void
    {
        // ⚠️ 用 ConsoleApplication 类（不是 `Artisan` 门面 —— 门面解析到的是 Kernel，没有 starting()）—— 与 `ServiceProvider::commands()` 同一口径。
        ConsoleApplication::starting(function ($artisan) use ($commands) {
            foreach ($commands as $command) {
                $name = (string) $command->getName();

                if ($artisan->has($name)) {
                    Log::warning("[addon-commands] 命令名 {$name} 已被占用 —— 本插件这条命令被覆盖（换个业务名）");
                }

                $artisan->add($command);
            }
        });
    }

    protected function loadAddon(AddonManifest $m, AddonManager $mgmt): void
    {
        // ⚠️ 依赖的版本约束告警（fail open —— 只 warning，不阻断装载）：零 DB 查询，比对版本取自磁盘上依赖插件的 addon.json；装没装 / 启没启用在 install / enable 时已阻断，boot 再查是白花钱。
        foreach (app(AddonDependencyChecker::class)->versionUnsatisfied($m->requires) as $problem) {
            Log::warning("[addon-dependency] {$m->name}: {$problem}");
        }

        // ⚠️ 能力声明的写法告警（同款 fail open）—— 能力名写错 / 版本写不成时，消费方只会看到「没人提供这个能力」→ 提示语指向错误的方向。
        foreach (app(AddonAbilityChecker::class)->declarationProblems($m) as $problem) {
            Log::warning("[addon-ability] {$m->name}: {$problem}");
        }

        // ⚠️ 声明式投影的配置根 merge（插件的 `Config/<根>.php` → `config('<根>')`，已有值优先）必须在插件 SP 注册**之前**；全量 merge 扫 `Config/` 目录（不由 `related` 决定 —— 否则没被 `related` 指到的根永不 merge，插件读它恒 null，零报错）。
        $declarative = new AddonConfigDeclarativeProjector($m->name, $m->path, $this->viewResolver());

        // ⚠️ 根列表并进 manifest 缓存（指纹含 `Config/` 目录 mtime）—— 不必每请求 glob 一遍。
        $roots = $mgmt->derived($m, 'config_roots', fn (): array => $declarative->roots());

        foreach ($roots as $root) {
            $declarative->mergePluginConfig((string) $root);
        }

        if (is_dir($m->path.'/resources/views')) {
            $this->loadViewsFrom($m->path.'/resources/views', $mgmt->viewNamespace($m->name));
        }

        // ⚠️ Translations：`addons/<name>/lang/{locale}/{group}.php` → `__('addons-<name>::{group}.{key}')`；不强制（addon.json 不声明语言，跑的是目录里实际有的语言）；用 PHP 数组语言包而不是 JSON（`loadJsonTranslationsFrom()` 没有 namespace 参数，多个 addon 的同名 key 必然互相覆盖）。
        if (is_dir($m->path.'/lang')) {
            $this->loadTranslationsFrom($m->path.'/lang', $mgmt->viewNamespace($m->name));
        }

        // ⚠️ Artisan 命令（Console/Commands/）—— 引擎自动发现，只在 console 下扫盘（对三端性能零影响）；命令名统一加插件名前缀（见 `AddonCommandScanner::commandName()`）：Artisan 命令名是全局一张表，不加前缀会跟框架 / 别的插件命令静默撞名。
        if ($this->runningInConsole) {
            $classes = AddonCommandScanner::scan($m->path, $m->name);

            if ($classes !== []) {
                $this->registerAddonCommands(AddonCommandScanner::prefixedInstances($classes, $m->name));
            }
        }

        if (is_dir($m->path.'/database/migrations')) {
            $this->loadMigrationsFrom($m->path.'/database/migrations');
        }

        // Static assets（`addon:install` / `addon:enable` 自动外链到 `public/addons/<name>/`）
        if (is_dir($m->path.'/public')) {
            $this->publishes([
                $m->path.'/public' => public_path('addons/'.$m->name),
            ], 'addons-'.$m->name);
        }

        // Frontend SPA bundle（addon.json 的 `frontend` 块声明）
        if ($m->hasFrontend()) {
            $distDir = $m->frontend->absoluteBuildDir($m->path);
            if (is_dir($distDir)) {
                $base = 'addons-'.$m->name;
                foreach ([
                    'admin' => $m->frontend->adminPublishSubpath(),
                    'web' => $m->frontend->webPublishSubpath(),
                    'assets' => $m->frontend->assetsPublishSubpath(),
                ] as $sub => $rel) {
                    $src = $distDir.'/'.$sub;
                    if (is_dir($src)) {
                        $this->publishes([
                            $src => public_path('addons/'.$m->name.'/'.$rel),
                        ], $base.'-frontend-'.$sub);
                    }
                }
            }
        }

        $this->registerMiddlewareAliases($m, $mgmt);

        // 注册 addon.json providers[] 里声明的 SP（register 而非 boot，避免 array_walk 二次 boot）
        $providers = [];

        foreach ($m->providers as $providerClass) {
            if (! class_exists($providerClass)) {
                Log::warning("[addon-providers] {$m->name} declared provider class not found: {$providerClass}");

                continue;
            }
            $providers[] = $this->app->register($providerClass);
        }

        // ⚠️ 声明式投影必须在插件 SP 注册**之后**（SP 的 register() 可能自己写了 `config('<根>')`，投影在后面跑 → DB 值赢）；vendor 包在 register 期快照了 config → 钩子（`projectConfigAfter()`）让它重新读一次。
        $declarative->apply($providers);

        // ⚠️ 把插件声明的自定义端写进宿主的端注册表（规则落哪张表、语言分区、路径判端全靠它）；必须在路由注册之前 —— 路由的中间件组 / URL 前缀也从端声明来。
        if ($m->areas !== []) {
            $areaRegistrar = $this->app->make(HostContracts::class)->areaRegistrar();

            if ($areaRegistrar === null) {
                Log::warning("[addon-areas] {$m->name} 声明了自定义端（".implode(' / ', array_keys($m->areas)).'），但宿主没提供端注册器 → 这些端只有路由，没有端语义');
            } else {
                foreach ($m->areas as $area => $attrs) {
                    // ⚠️ 带上插件名 —— 给宿主做归属标记；端开关只认 `entry.*`（见 areaEnabled()），注册表按自己的字段白名单留存。
                    $areaRegistrar->registerArea($area, $attrs + ['addon' => $m->name]);
                }
            }
        }

        // ⚠️ 引擎不再给 admin 区默认挂 `admin.auth` —— 闸由插件自己在路由文件里挂（显式才在）；漏挂 = 该路由公开（fail-open），插件仓的守门脚本查这个。
        // ⚠️ 路由已缓存时不 require 路由文件 —— 无条件 require 会被 `setCompiledRoutes()` 整个替换掉；只跳过路由这一段（entry / editor 照跑）。
        $routesCached = $this->app instanceof CachesRoutes
            && $this->app->routesAreCached();

        if (! $routesCached) {
            // ⚠️ 文件名 = area 名（admin → admin.php）：目录名已表面积，文件名再叫 web.php 会与 Web 区混淆。
            // ⚠️ 端表 = 框架三端 + `areas` 段声明的自定义端；规则落哪张表由宿主端注册表按 `domain` 决定（引擎不判表）。
            $areaTable = [
                // ⚠️ `file` 一律相对**插件根**（自定义端的 `routes` 也是这个口径）；三区都只有 session / 上下文中间件，没有鉴权闸 —— 鉴权一律由路由自己声明。
                'admin' => ['middleware' => ['web'], 'file' => 'Admin/Routes/admin.php', 'area' => 'admin'],
                'web' => ['middleware' => ['web'], 'file' => 'Web/Routes/web.php', 'area' => 'web'],
                'api' => ['middleware' => ['api'], 'file' => 'Api/Routes/api.php', 'area' => 'api'],
            ];

            foreach ($m->areas as $customArea => $attrs) {
                $areaTable[$customArea] = [
                    'middleware' => (is_array($attrs['middleware'] ?? null) && $attrs['middleware'] !== [])
                        ? $attrs['middleware']
                        : $this->defaultMiddlewareForDomain(),
                    'file' => (string) $attrs['routes'],
                    'area' => $customArea,
                ];
            }

            foreach ($areaTable as $area => $conf) {
                // ⚠️ 三端入口开关（宿主契约 · config/entry.php）：宿主声明「关掉这一端」→ 插件的该 area 路由一起不注册，否则插件入口成了绕过开关的后门；宿主没声明这个键 → 缺省全开。
                if (! $this->areaEnabled($area)) {
                    continue;
                }

                $middleware = $conf['middleware'];

                // ⚠️ 插件可用 addon.json 的 `routes.<area>.middleware` 替换该 area 的中间件组（典型：api 区默认组没有 StartSession，浏览器调用的接口覆盖成 `["web"]`）；URL 前缀与中间件组是两回事 —— 覆盖中间件不影响接口地址（仍是 /api/…）。
                if (isset($m->routeOverrides[$area]['middleware']) && is_array($m->routeOverrides[$area]['middleware'])) {
                    $middleware = $m->routeOverrides[$area]['middleware'];
                }

                // 给请求打上「本请求属于哪个 addon / 哪个 area」的标记（框架 CSS 改白名单后，页面要加载哪份插件 CSS 只有引擎知道）；⚠️ 参数分隔符是逗号不是冒号（`Pipeline::parsePipeString` 先按 `:` 切类名+参数串，再按 `,` 切参数）。
                $middleware[] = AddonContext::class.':'.$m->name.','.$area;
                $file = $conf['file'];
                $areaKey = $conf['area'];
                // ⚠️ 必须先证明路由文件在插件目录之内 —— 引擎会 require 插件声明的路径，而声明值不受约束 ⇒ `"routes": "../../../../.env"` 会被原样 require（密钥进响应体）。
                $path = AddonManager::resolveInsidePlugin($m->path, $file);
                if ($path === null) {
                    Log::warning("[addon-routes] {$m->name}: 路由文件 {$file} 越出插件目录，已跳过");

                    continue;
                }

                if (! is_file($path)) {
                    continue;
                }

                AddonLoader::load(
                    $path,
                    $middleware,
                    $mgmt->routePrefix($m->name, $area, $m),
                    $mgmt->routeName($m->name, $area, $m),
                );
            }
        }

        // ⚠️ Entry script（默认 plugin.php）—— 可选，addon.json 不声明 `entry` 就不加载；两个方向都要告警，否则都是静默失效：① 声明了 entry 但文件不在 → 入口逻辑永不执行；② 文件在但没声明 entry → 文件永远不被 require。
        if ($m->entry) {
            // ⚠️ 同上：入口文件也必须落在插件目录之内（boot 期就 require）。
            $entry = AddonManager::resolveInsidePlugin($m->path, $m->entry);
            if ($entry === null) {
                Log::warning("[addon-entry] {$m->name}: 入口文件 {$m->entry} 越出插件目录，已跳过");
            } elseif (is_file($entry)) {
                require_once $entry;
            } else {
                Log::warning("[addon-entry] {$m->name}: addon.json 声明的入口文件 {$m->entry} 不存在，已跳过（插件入口逻辑不会执行）");
            }
        } elseif (is_file($m->path.'/plugin.php')) {
            Log::warning("[addon-entry] {$m->name}: 存在 plugin.php 但 addon.json 未声明 entry（\"entry\": \"plugin.php\"）—— 该文件永远不会被加载");
        }

        // ⚠️ 注册编辑器插件（booted 后确保宿主注册器已就绪）：编辑器身份 = `exclusive_groups` 含 `editor` —— 资源清单在 addon.json 的 `assets` 段。
        if ($m->isEditor()) {
            $this->app->booted(function () use ($m) {
                try {
                    $registrar = $this->app->make(HostContracts::class)->editorRegistrar();
                    if ($registrar === null) {
                        return;
                    }

                    $registrar->register($m->name, (array) $m->assets);
                } catch (\Throwable $e) {
                    Log::warning("[addon-editor] {$m->name} register failed: ".$e->getMessage());
                }
            });
        }
    }

    /** 自定义端的默认中间件组（插件没在 `areas` 段显式声明时）。⚠️ 两域都只给 `web`（session / 上下文）—— 不带鉴权闸；自定义端的闸也由插件自己在路由文件里声明（跟三端一个口径）。 */
    protected function defaultMiddlewareForDomain(): array
    {
        return ['web'];
    }

    /** 某一端（admin / web / api）的入口是否开启。⚠️ 缺省全开（宿主没声明 → true）；这里只关路由，不关插件的能力（配置 / 视图 / 迁移 / 中间件别名 / 事件监听照旧装载）。 */
    protected function areaEnabled(string $area): bool
    {
        // ① 宿主统一开关优先（`config/entry.php` 的 `enabled.<端>`）—— 站点管理员可以一键关掉某个端（含插件声明的端），不必改插件。
        if (config()->has('entry.enabled.'.$area)) {
            return (bool) config('entry.enabled.'.$area);
        }

        // ② 插件自定义端的开关（`entry.areas.<端>`）—— 由插件自己在 SP::register() 里按 `enabled_env` 读 env 固化（早于路由注册）；⚠️ 端开关不入库（插件的 config.php 会被播种进 sys_addon_config）→ 走 env。
        if (config()->has('entry.areas.'.$area)) {
            return (bool) config('entry.areas.'.$area);
        }

        return true;
    }

    /** 插件配置的「合并视图」取值器 —— `fn(string $plugin): array`。⚠️ 视图 = 插件 `config.php` 的出厂默认值 + `sys_addon_config` 的表里值（表里为准），与插件自己读值（`addon_config()`）同源；表里值原样覆盖、不 cast；视图只算一次（按插件名 memo）。 */
    protected function viewResolver(): \Closure
    {
        /** @var array<string, array<string, mixed>> $memo */
        $memo = [];

        return function (string $addon) use (&$memo): array {
            if (isset($memo[$addon])) {
                return $memo[$addon];
            }

            $memo[$addon] = $this->mergedConfigView($addon);

            return $memo[$addon];
        };
    }

    /**
     * 某插件的「当前配置视图」—— 交给宿主算（= `addon_config()` / `addon_configs()` 的那条链）。⚠️ 引擎不自己算合并 —— 自己算一份 = 与插件读值的链分叉，迟早对不上；表未迁移 / DB 故障 → 宿主那边兜底（只给出厂默认值），这里拿不到就返回空（什么都不投影）。
     * @return array<string, mixed>
     */
    protected function mergedConfigView(string $addon): array
    {
        try {
            $store = $this->app->make(HostContracts::class)->configStore();

            return $store?->mergedValues($addon) ?? [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 扫 `addons/<name>/{Common,Admin,Web,Api}/Middleware/*.php`，自动注册为别名 `<name>.<短名 kebab>`（例：`demo.common-guard`）。⚠️ 别名表（`别名 => FQCN`）并进 manifest 缓存（{@see AddonManager::derived()}）—— 指纹含中间件目录 mtime，新增中间件文件会换指纹重扫；缓存命中时不再每请求 glob + class_exists + 反射。
     */
    protected function registerMiddlewareAliases(AddonManifest $m, AddonManager $mgmt): void
    {
        $router = $this->app['router'];

        $aliases = $mgmt->derived($m, 'middleware_aliases', fn (): array => $this->scanMiddlewareAliases($m));

        foreach ($aliases as $alias => $class) {
            $router->aliasMiddleware((string) $alias, (string) $class);
        }
    }

    /**
     * 扫插件的中间件目录 → `别名 => FQCN`（不碰 router）。
     *
     * @return array<string, string>
     */
    protected function scanMiddlewareAliases(AddonManifest $m): array
    {
        $aliases = [];

        // ⚠️ 目录列表动态 —— 框架三端 + 插件声明的自定义端（自定义端的中间件放在 `<端目录>/Middleware/`，别名 `<插件名>.<kebab>`）。
        $middlewareDirs = [
            $m->path.'/Common/Middleware',
            $m->path.'/Admin/Middleware',
            $m->path.'/Web/Middleware',
            $m->path.'/Api/Middleware',
        ];

        foreach ($m->areas as $attrs) {
            $middlewareDirs[] = $m->path.'/'.(string) ($attrs['namespace_dir'] ?? '').'/Middleware';
        }

        foreach ($middlewareDirs as $dir) {
            if (! is_dir($dir)) {
                continue;
            }

            foreach (glob($dir.'/*.php') ?: [] as $file) {
                $class = $this->classFromMiddlewareFile($file, $m);
                if (! $class || ! class_exists($class)) {
                    continue;
                }

                $short = (new \ReflectionClass($class))->getShortName();
                $key = preg_replace('/Middleware$/', '', $short) ?: $short;

                $aliases[$m->name.'.'.Str::kebab($key)] = $class;
            }
        }

        return $aliases;
    }

    /**
     * 插件的中间件目录名（框架三端 + 自定义端）。
     *
     * @return array<int, string>
     */
    protected function middlewareAreaDirs(AddonManifest $m): array
    {
        $dirs = ['Common', 'Admin', 'Web', 'Api'];

        foreach ($m->areas as $attrs) {
            $dir = (string) ($attrs['namespace_dir'] ?? '');
            if ($dir !== '' && ! in_array($dir, $dirs, true)) {
                $dirs[] = $dir;
            }
        }

        return $dirs;
    }

    protected function classFromMiddlewareFile(string $file, AddonManifest $m): ?string
    {
        $base = basename($file, '.php');
        foreach ($this->middlewareAreaDirs($m) as $area) {
            $needle = '/'.ucfirst($area).'/Middleware/'.$base.'.php';
            if (str_ends_with($file, $needle)) {
                return "Addons\\{$m->studlyName}\\{$area}\\Middleware\\{$base}";
            }
        }

        return null;
    }
}
