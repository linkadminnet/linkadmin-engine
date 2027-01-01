<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Support\Facades\Log;

/**
 * 插件互斥组检查器 —— addon.json 的 exclusive_groups 段（可声明多个）。⚠️ DB 读失败 → fail open（放行启用，只记 warning）—— 与「boot 期装载失败不阻断站点」同策略。
 */
final class AddonExclusiveGroupChecker
{
    public function __construct(
        private readonly AddonManager $manager,
    ) {}

    /**
     * 只认 addon.json 的 exclusive_groups 声明，没声明 = 不参与任何互斥。
     * @return array<int,string>
     */
    public function groupsOf(AddonManifest $manifest): array
    {
        return array_values(array_unique($manifest->exclusiveGroups));
    }

    /**
     * 与本插件同组且已启用的其它插件；判据 = sys_addon.status = 1（已启用）且行存在。
     * @return array<int, array{name: string, label: string}>
     */
    public function conflicts(string $addonName, AddonManifest $manifest): array
    {
        $groups = $this->groupsOf($manifest);

        if ($groups === []) {
            return [];
        }

        $enabled = $this->enabledAddonNames();

        if ($enabled === []) {
            return [];
        }

        $out = [];

        foreach ($this->manager->all() as $other) {
            if ($other->name === $addonName) {
                continue;
            }
            if (! in_array($other->name, $enabled, true)) {
                continue;
            }

            // ⚠️ 只判「有没有同组」—— 不记是哪个组（提示语不点组名），且同组多命中时合并成一条：一个插件只报一次。
            if (array_intersect($this->groupsOf($other), $groups) === []) {
                continue;
            }

            $out[] = [
                'name' => $other->name,
                'label' => $this->label($other->name),
            ];
        }

        return $out;
    }

    /**
     * 互斥冲突的提示语 —— 单行，插件展示名；只说「同类插件」不点组名（组名是机器标识，写死称呼表会让新增组必须改引擎代码）。⚠️ 整条走 __()（跟随站点语言）—— 别拆成「翻译前缀 + 原样拼接」，否则英文站会变成「英文前缀 + 中文尾巴」。
     * @param  string  $addonLabel  本插件的展示名（提示语里用它，不用别名）
     * @param  array<int, array{name: string, label: string}>  $conflicts
     */
    public function conflictMessage(string $addonLabel, array $conflicts): string
    {
        if ($conflicts === []) {
            return '';
        }

        $first = $conflicts[0];

        return __('linkadmin-engine::lifecycle.Cannot enable plugin :addon: a plugin of the same kind (:conflict) is already enabled (only one plugin of the same kind can be enabled, please disable it first)', [
            'addon' => $addonLabel,
            'conflict' => $first['label'],
        ]);
    }

    /**
     * 插件的展示名（addon.json 的 title）—— 提示语里一律用它，不是别名；与 {@see AddonDependencyChecker::label()} 同口径（别名是内部标识，用户看不懂）。
     */
    public function label(string $name): string
    {
        $manifest = $this->manager->all()->first(fn (AddonManifest $m) => $m->name === $name);

        return $manifest?->displayName() ?: $name;
    }

    /**
     * 已启用的插件名清单（sys_addon.status = 1）—— 取数委派给 {@see AddonManager::enabledNames()}（带缓存）。⚠️ 这里保留自己的 catch：fail open（放行启用 + 只记 warning）—— 互斥校验读不到名单就不该拦住任何插件。
     * @return array<int,string>
     */
    protected function enabledAddonNames(): array
    {
        try {
            return $this->manager->enabledNames();
        } catch (\Throwable $e) {
            Log::warning('[addon-exclusive-group] 读取已启用插件清单失败，互斥校验跳过：'.$e->getMessage());

            return [];
        }
    }
}
