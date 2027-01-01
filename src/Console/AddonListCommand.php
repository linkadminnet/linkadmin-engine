<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use Symfony\Component\Console\Attribute\AsCommand;

/** ⚠️ 目录不在的插件不会出现在这里 —— `AddonManager::all()` 只扫有 addon.json 的目录。 */
#[AsCommand(name: 'addon:list')]
class AddonListCommand extends Command
{
    protected $signature = 'addon:list';

    protected $description = 'List all discovered addons with install/enable/disable state';

    public function handle(AddonManager $manager): int
    {
        $addons = $manager->all();

        if ($addons->isEmpty()) {
            $this->info(__('linkadmin-engine::addon.No addons found under addons/.'));

            return self::SUCCESS;
        }

        // ⚠️ 一次取全表再按名查 —— 别在 map 里逐个 `where('name')->first()`（N+1）。
        $addonRows = DB::table('sys_addon')->get()->keyBy('name')->all();

        $rows = $addons->map(function ($a) use ($addonRows) {
            $row = $addonRows[$a->name] ?? null;

            if (! $row) {
                // ⚠️ sys_addon 没有软删列 → 卸载即删行 → 缺行按 not-registered；但 `system: true` 的插件恒装载、不占行 → 记「已安装」。
                $state = $a->system ? 'installed' : 'not-registered';
            } else {
                // ⚠️ `sys_addon.status` 是二值（0=停用 / 1=启用），行存在即已登记；2 = 旧版遗留值 → 同样按停用显示。
                $state = match ((int) $row->status) {
                    1 => 'enabled',
                    0, 2 => 'disabled',
                    default => 'unknown',
                };
            }

            // version 直接从 addon.json 读，不依赖 sys_addon.release_version
            return [
                'name' => $a->name,
                'title' => $a->displayName(),
                'version' => $a->version,
                'state' => $state,
                'system' => $a->platform['system'] ?? '—',
                'path' => $a->path,
            ];
        })->all();

        $this->table(
            [
                __('linkadmin-engine::addon.Name'),
                __('linkadmin-engine::addon.Title'),
                __('linkadmin-engine::addon.Version'),
                __('linkadmin-engine::addon.State'),
                __('linkadmin-engine::addon.System'),
                __('linkadmin-engine::addon.Path'),
            ],
            $rows,
        );

        $summary = collect($rows)->groupBy('state')->map->count();
        $this->line('');
        $this->info(__('linkadmin-engine::addon.Summary:'));
        foreach (['enabled', 'disabled', 'installed', 'not-registered', 'unknown'] as $s) {
            $count = $summary->get($s, 0);
            if ($count > 0) {
                $this->line("  {$s}: {$count}");
            }
        }

        return self::SUCCESS;
    }
}
