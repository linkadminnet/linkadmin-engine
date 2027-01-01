<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use LinkAdmin\AddonEngine\Engine\AddonPackageIo;
use LinkAdmin\AddonEngine\Market\AddonLifecycleService;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * ⚠️ 备份是卸载 / 升级中途失败后**唯一**的人工恢复源 → 只删「每个插件最近 N 份之外」与「超过 D 天」的，其余一律留着；不挂任何定时任务，清理由运维自己决定。
 */
#[AsCommand(name: 'addon:backup-prune')]
class AddonBackupPruneCommand extends Command
{
    protected $signature = 'addon:backup-prune
        {--keep=3 : How many newest backups to keep per addon}
        {--days=30 : Delete backups older than this many days}';

    protected $description = 'Prune old addon backups under storage/app/addons-backup';

    public function handle(): int
    {
        $keep = max(0, (int) $this->option('keep'));
        $days = max(0, (int) $this->option('days'));

        $root = storage_path(AddonLifecycleService::BACKUP_DIR);
        if (! is_dir($root)) {
            $this->info('No backup directory — nothing to prune.');

            return self::SUCCESS;
        }

        // 备份目录名里带时间戳（`<version>-<Ymd-His>`），但年龄一律按 mtime 判 —— 目录被拷过 / 解压过也不怕
        $cutoff = time() - ($days * 86400);
        $deleted = 0;

        foreach (scandir($root) ?: [] as $addon) {
            if ($addon === '.' || $addon === '..') {
                continue;
            }
            $addonDir = $root.'/'.$addon;
            if (! is_dir($addonDir)) {
                continue;
            }

            $backups = [];
            foreach (scandir($addonDir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $addonDir.'/'.$entry;
                if (is_dir($path)) {
                    $backups[] = ['path' => $path, 'mtime' => (int) @filemtime($path)];
                }
            }

            usort($backups, fn (array $a, array $b): int => $b['mtime'] <=> $a['mtime']);

            foreach ($backups as $i => $backup) {
                $beyondKeep = $i >= $keep;
                $tooOld = $backup['mtime'] < $cutoff;
                if (! $beyondKeep && ! $tooOld) {
                    continue;
                }

                // ⚠️ 走软链安全的删除 —— 备份目录里若混进软链，绝不能顺着删到别处去
                AddonPackageIo::removeDirectory($backup['path']);
                $deleted++;
                $this->line('  - '.$backup['path']);
            }
        }

        $this->info('Pruned '.$deleted.' backup(s).');

        return self::SUCCESS;
    }
}
