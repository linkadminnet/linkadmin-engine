<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use LinkAdmin\AddonEngine\Events\CacheCleared;
use LinkAdmin\AddonEngine\Exceptions\AddonInstallException;
use RuntimeException;
use Throwable;

/**
 * 插件「注册流程」的唯一实现 —— addon:install（CLI）与 AddonLifecycleService::upgrade() 共用；迁移 / 种子 / 配置播种 / 规则同步 / 资源发布 / 清缓存 / 入口加载 / 事件原先在两处各写一遍已漂移过，现在都调这里的方法。⚠️ 流程顺序与失败策略仍由各自调用方决定（安装要「已装早退 + status=0」，升级要「保持启用 + 种子失败不阻断」）；除 migrate() 外本类的方法不吞异常 —— 要不要兜底、怎么提示由调用方按自己的策略处理。
 */
final class AddonRegistrar
{
    public function __construct(
        private readonly AddonManager $manager,
        private readonly HostContracts $host,
    ) {}

    /**
     * ① 迁移：先作废「台账说已跑、表却不在」的记录，再只跑本插件的迁移。⚠️ 必须查退出码 —— Artisan::call 失败不抛异常（异常被 console 吞掉），漏判会让「迁移失败」被当成「迁移成功」→ 装/升照样成功 → 表一张没建。
     * @return string[] 被作废的迁移名
     * @throws AddonInstallException 迁移失败（code = 'migrate'）
     */
    public function migrate(string $name): array
    {
        $dir = $this->manager->path($name).'/database/migrations';
        if (! is_dir($dir)) {
            return [];
        }

        $stale = $this->forgetStaleMigrationRecords($dir);

        try {
            $exit = Artisan::call('migrate', ['--path' => $dir, '--realpath' => true, '--force' => true]);
            if ($exit !== 0) {
                throw new RuntimeException(trim(Artisan::output()));
            }
        } catch (Throwable $e) {
            throw new AddonInstallException(__('linkadmin-engine::addon.Database migration failed: :detail', [
                'detail' => $e->getMessage(),
            ]), 'migrate');
        }

        return $stale;
    }

    /**
     * ② 基线种子（扫 database/seeders/，只跑实现 BaselineSeeder 的）。
     * @param  callable(string):void|null  $onMessage  每跑完一个种子的回调（CLI 用来打细节行）
     * @return array{ok:int, failed:array<int,string>} 异常照抛 —— 阻断还是告警由调用方定
     */
    public function seedBaseline(string $name, string $studlyName, ?callable $onMessage = null): array
    {
        return app(AddonSeedRunner::class)->run($this->manager->path($name), $studlyName, $onMessage);
    }

    /** ③ 写 `sys_addon` 行（安装 = 0 已装未启用；升级 = 1 保持启用）。 */
    public function upsertRow(string $name, int $status): void
    {
        $existing = DB::table('sys_addon')->where('name', $name)->first();

        DB::table('sys_addon')->updateOrInsert(
            ['name' => $name],
            [
                'status' => $status,
                // ⚠️ `sys_addon.created_at/updated_at` 是 **datetime** 列（不是 timestamp）
                'updated_at' => now(),
                'created_at' => $existing?->created_at ?: now(),
            ],
        );
    }

    /** ④ 配置播种（把 config.php 的字段补进 `sys_addon_config`，**只补不存在的 key**）。@return int 播种条数 */
    public function seedConfig(string $name): int
    {
        return AddonConfigSeeder::seed($this->manager, $this->host, $name);
    }

    /**
     * ⑤ 规则同步（菜单 + 权限 + 内置角色 + 内置用户组 → RuleRegistrar）。
     * @return array{menus:int, permissions:int, roles:int, groups:int}|null 没有任何声明时返回 null
     * @throws \LinkAdmin\AddonEngine\Exceptions\AddonRuleFormatException 规则文件格式错（**不兜底**：否则菜单静默消失）
     */
    public function syncRules(string $name): ?array
    {
        $dir = $this->manager->path($name);
        $rules = AddonRulesDefinition::parse($dir, $name);
        $roles = AddonRulesDefinition::parseRoles($dir, $name);
        $groups = AddonRulesDefinition::parseGroups($dir, $name);
        if ($rules === [] && $roles === [] && $groups === []) {
            return null;
        }

        $registrar = $this->host->ruleRegistrar();
        if ($registrar === null) {
            return null;
        }

        $registrar->syncAddon($name, $rules, $roles, $groups);
        $menus = count(array_filter($rules, fn ($r) => ! empty($r['is_menu'])));

        return [
            'menus' => $menus,
            'permissions' => count($rules) - $menus,
            'roles' => count($roles),
            'groups' => count($groups),
        ];
    }

    /**
     * ⑥ 静态资源落地（`addons/<name>/public` → `public/addons/<name>`；优先外链）。
     * @return array{ok:bool, skipped:bool, message:string}
     */
    public function publishAssets(string $name, bool $force = false): array
    {
        return app(AddonAssetPublisher::class)->publishOrLink($name, force: $force);
    }

    /** ⑦ 清引擎缓存 + 后台菜单树缓存（规则 / 菜单刚动过，不清要等 TTL 才生效）。 */
    public function flushCaches(): void
    {
        $this->manager->flushCache();
        $this->host->menuCache()?->flush();
    }

    /** ⑦.1 清框架缓存（`optimize:clear`）—— 失败只告警。@return string|null 失败原因（null = 成功） */
    public function optimizeClear(): ?string
    {
        try {
            $exit = Artisan::call('optimize:clear');
            if ($exit !== 0) {
                return 'exit code '.$exit;
            }

            return null;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    /**
     * ⑧ 主动 `require_once` 插件的 `plugin.php` —— 让 plugin 里的 Event::listen 立即注册。
     * @param  string|null  $entry  addon.json 的 `entry` 段（null = 没有入口文件 → 跳过）
     * @return string|null 失败原因（null = 成功 / 无需加载）
     */
    public function requireEntry(string $name, ?string $entry): ?string
    {
        if (! $entry) {
            return null;
        }

        // ⚠️ 入口文件必须落在插件目录之内 —— 引擎代为 require，声明值不受约束 ⇒ "entry": "../../../../.env" 会被原样 require（内容进响应体 ⇒ 密钥泄露）。
        $file = AddonManager::resolveInsidePlugin($this->manager->path($name), $entry);
        if ($file === null) {
            Log::warning("[addon-entry] {$name}: 入口文件 {$entry} 越出插件目录，已跳过");

            return null;
        }
        if (! is_file($file)) {
            return null;
        }

        try {
            require_once $file;
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return null;
    }

    /** ⑨ 派发「缓存已清」事件 —— 插件据此重建自己的缓存。⚠️ 必须在插件入口加载之后派。 */
    public function dispatchCacheCleared(string $source, ?string $addon = null): ?string
    {
        return $this->dispatch(new CacheCleared($source, $addon, ['optimize:clear']));
    }

    /** 派发生命周期事件。@return string|null 失败原因（null = 成功） */
    public function dispatch(object $event): ?string
    {
        try {
            event($event);
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * 作废「台账说已跑、表却不在」的迁移记录。⚠️ sys_migration 是台账，Laravel 只看它决定要不要跑迁移；表被 purge / 手工删掉后台账还在 → 迁移永远不跑。
     * @return string[] 被作废的迁移名
     */
    private function forgetStaleMigrationRecords(string $migrationsDir): array
    {
        $repository = app('migrator')->getRepository();
        $ran = $repository->getRan();
        if ($ran === []) {
            return [];
        }

        // 扫描范围：插件自己的迁移 + 宿主的框架迁移（框架级迁移可能 drop / rename 掉插件的表 → 那些表不该被复活）
        $files = array_merge(
            glob($migrationsDir.'/*.php') ?: [],
            glob(base_path('database/migrations/*.php')) ?: [],
        );

        $creates = [];
        $droppedBy = [];
        $renamedFrom = [];
        foreach ($files as $file) {
            $migration = basename($file, '.php');
            if (preg_match('/_create_(.+)_table$/', $migration, $mm)) {
                $creates[$migration] = $mm[1];
            }
            $source = (string) @file_get_contents($file);
            if (preg_match_all('/Schema::drop(?:IfExists)?\(\s*[\'"]([^\'"]+)[\'"]/', $source, $dm)) {
                foreach ($dm[1] as $table) {
                    $droppedBy[$table][] = $migration;
                }
            }
            if (preg_match_all('/Schema::rename\(\s*[\'"]([^\'"]+)[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]/', $source, $rm)) {
                foreach ($rm[1] as $from) {
                    $renamedFrom[$from] = true;
                }
            }
        }

        $stale = [];
        foreach ($creates as $migration => $table) {
            if (! in_array($migration, $ran, true)) {
                continue;                     // 没跑过 → 让 migrate 正常跑
            }
            // ⚠️ 必须是「别的」迁移：create 迁移自己的 down() 里就有 dropIfExists($table)，把自己算进去会把每一条 create 都误判成「已被删」。
            $others = array_diff($droppedBy[$table] ?? [], [$migration]);
            if ($others !== []) {
                continue;
            }
            if (isset($renamedFrom[$table])) {
                continue;                     // 被改名了 → 旧表不该复活
            }
            if (Schema::hasTable($table)) {
                continue;                     // 表还在 → 一切正常
            }
            $stale[] = $migration;
        }

        foreach ($stale as $migration) {
            // ⚠️ Laravel 13 的 delete() 收的是 `{migration: string}` **对象**，不是字符串
            $repository->delete((object) ['migration' => $migration]);
        }

        return $stale;
    }
}
