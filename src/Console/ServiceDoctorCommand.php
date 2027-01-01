<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;
use LinkAdmin\AddonEngine\Contracts\AddonRuleInspector;
use LinkAdmin\AddonEngine\Engine\HostContracts;
use LinkAdmin\AddonEngine\Service\AddonService;
use LinkAdmin\AddonEngine\Service\Deny;
use LinkAdmin\AddonEngine\Service\Mask;
use LinkAdmin\AddonEngine\Service\MaskTarget;
use Symfony\Component\Console\Attribute\AsCommand;

/** ⚠️ 这里的每一条都是「不报错、只是结果不对」的隐患：静默覆盖、无效遮罩、boot 期解析 —— 必须能被查出来。 */
#[AsCommand(name: 'ext:doctor')]
class ServiceDoctorCommand extends Command
{
    protected $signature = 'ext:doctor';

    protected $description = 'Diagnose service conflicts, broken masks and boot-time resolution hazards';

    public function handle(AddonService $addonService, Mask $mask, Deny $deny): int
    {
        $errors = 0;
        $warnings = 0;

        // ── ① 被拒绝的扩展 ──
        // ⚠️ 「实现类不存在」「未实现接口」在 provide() 注册时就拦了（fail-open + 记 error）→ 这里只把被拒的列出来，不重复做静态校验。
        foreach ($addonService->rejected() as $r) {
            $this->error(__('linkadmin-engine::service.The extension for service [:key] was rejected: :reason (:impl, source: :source)', [
                'key' => $r['key'],
                'reason' => $r['reason'],
                'impl' => $r['impl'],
                'source' => $r['source'] ?? 'unknown',
            ]));
            $errors++;
        }

        // ── ② boot 期被解析（替换可能失效）──
        foreach ($addonService->keys() as $key) {
            if ($addonService->has($key) && app()->resolved($key)) {
                $this->error(__('linkadmin-engine::service.Service [:key] was resolved before bindAll() was called, so the container instance is cached and later provide() calls may not take effect. Do not resolve services inside boot() or register().', [
                    'key' => $key,
                ]));
                $errors++;
            }
        }

        // ── ③ 同优先级冲突 ──
        foreach ($addonService->allConflicts() as $c) {
            $this->warn(__('linkadmin-engine::service.Conflict: :describe → please set priority explicitly', [
                'describe' => $c->describe(),
            ]));
            $warnings++;
        }

        // ── ③' 重复 define ──
        foreach ($addonService->duplicateDefines() as $key => $later) {
            $this->error(__('linkadmin-engine::service.The default implementation of service [:key] was defined more than once (the first one is kept, later ones: :later)', [
                'key' => $key,
                'later' => implode(' / ', $later),
            ]));
            $errors++;
        }

        // ── ④ 遮罩体检 ──
        $routeNames = $this->routeNames();
        // ⚠️ 规则名与「是不是框架核心菜单」都问宿主 —— 引擎包零 App\ 引用，查不到宿主的规则表；宿主没提供 inspector → 这两项检查跳过（不猜）。
        $inspector = app(HostContracts::class)->ruleInspector();
        $ruleNames = $this->ruleNames($inspector);

        foreach ($mask->all() as $target => $list) {
            foreach ($list as $m) {
                $id = $m['id'];

                if ($target === MaskTarget::Route->value) {
                    if ($routeNames !== null && ! in_array($id, $routeNames, true)) {
                        $this->warn(__('linkadmin-engine::service.A route name that does not exist was disabled: :id (the route may have been renamed or overridden)', [
                            'id' => $id,
                        ]));
                        $warnings++;
                    }
                }

                if ($target === MaskTarget::Menu->value) {
                    if ($ruleNames !== null && ! in_array($id, $ruleNames, true)) {
                        $this->warn(__('linkadmin-engine::service.A menu rule name that does not exist was disabled: :id (the menu rule is not in the database)', [
                            'id' => $id,
                        ]));
                        $warnings++;
                    }

                    // ⚠️ 框架核心菜单（`admin.<资源>.menu`）—— 判据由宿主给（命名规范是宿主的事）
                    if ($this->isFrameworkMenuRule($inspector, $id)) {
                        $this->warn(__('linkadmin-engine::service.A core framework menu was disabled: :id → the admin sidebar may show an empty branch', [
                            'id' => $id,
                        ]));
                        $warnings++;
                    }
                }
            }
        }

        // ── ⑤ 收回的权限 ──
        foreach ($deny->all() as $id => $d) {
            if ($ruleNames !== null && ! in_array($id, $ruleNames, true)) {
                $this->warn(__('linkadmin-engine::service.A permission rule name that does not exist was revoked: :id (the rule is not in the database)', [
                    'id' => $id,
                ]));
                $warnings++;
            }
        }

        // ── ⑤' 收了权限但没关路由 → 路由仍在（超管仍能进）──
        // ⚠️ **按来源判定** —— 多插件场景下不能全局判（「A 插件收权限」与「B 插件关了路由」无关）。
        $routeMaskSources = [];
        foreach ($mask->masksFor(MaskTarget::Route) as $m) {
            $routeMaskSources[(string) ($m['source'] ?? '')] = true;
        }
        foreach ($deny->all() as $d) {
            $source = (string) ($d['source'] ?? '');
            if (isset($routeMaskSources[$source])) {
                continue;
            }
            $this->warn(__('linkadmin-engine::service.Permissions were revoked by :source but no route was disabled by the same source → the matching route is still reachable (the super administrator can still enter)', [
                'source' => $source !== '' ? $source : '(unknown)',
            ]));
            $warnings++;
        }

        if ($errors === 0 && $warnings === 0) {
            $this->info(__('linkadmin-engine::service.All good: no conflicts, no broken masks, no boot-time resolution.'));

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line(__('linkadmin-engine::service.Check finished: :errors errors, :warnings warnings', [
            'errors' => $errors,
            'warnings' => $warnings,
        ]));

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<int, string>|null null = 取不到（表未迁移等） */
    private function routeNames(): ?array
    {
        try {
            $names = [];
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $n = $route->getName();
                if ($n) {
                    $names[] = $n;
                }
            }

            return $names;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 库里全部规则名 —— 由宿主回答（引擎包不认 `App\` 命名空间）；宿主没提供 `AddonRuleInspector` → 返回 null → 相关检查跳过。
     *
     * @return array<int, string>|null
     */
    private function ruleNames(?AddonRuleInspector $inspector): ?array
    {
        if ($inspector === null) {
            return null;
        }

        try {
            return $inspector->ruleNames();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 是不是宿主框架的核心菜单规则 —— 宿主没提供 → false（不猜）。 */
    private function isFrameworkMenuRule(?AddonRuleInspector $inspector, string $ruleName): bool
    {
        if ($inspector === null) {
            return false;
        }

        try {
            return $inspector->isFrameworkMenuRule($ruleName);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
