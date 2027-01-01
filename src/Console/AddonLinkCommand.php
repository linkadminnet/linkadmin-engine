<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use LinkAdmin\AddonEngine\Engine\AddonAssetPublisher;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use Symfony\Component\Console\Attribute\AsCommand;

/** ⚠️ 软链用相对路径 —— 整站目录搬家 / 换机器后绝对路径会失效。 */
#[AsCommand(name: 'addon:link')]
class AddonLinkCommand extends Command
{
    protected $signature = 'addon:link
        {addon? : Addon name (kebab-case); omit when using --all}
        {--all : Link every discovered addon that has a public/ dir}
        {--force : Replace an existing published directory with the symlink}';

    protected $description = "Symlink an addon's public/ dir into public/addons/<name>/";

    public function handle(AddonManager $manager): int
    {
        $name = (string) ($this->argument('addon') ?? '');
        $all = (bool) $this->option('all');

        if ($all && $name !== '') {
            $this->error(__('linkadmin-engine::build.Addon name and --all cannot be used together.'));
            $this->line(__('linkadmin-engine::build.  Example: php artisan addon:link ai'));
            $this->line(__('linkadmin-engine::build.      php artisan addon:link --all --force'));

            return self::FAILURE;
        }

        if (! $all && $name === '') {
            $this->error(__('linkadmin-engine::build.Please specify an addon name, or use --all to link all addons.'));
            $this->line(__('linkadmin-engine::build.  Example: php artisan addon:link ai'));
            $this->line(__('linkadmin-engine::build.      php artisan addon:link --all'));

            return self::FAILURE;
        }

        return $all ? $this->linkAll($manager) : $this->linkOne($manager, $name);
    }

    private function linkOne(AddonManager $manager, string $name): int
    {
        if (! is_dir($manager->path($name))) {
            $this->error(__('linkadmin-engine::build.Addon [:name] not found at :path', [
                'name' => $name,
                'path' => $manager->path($name),
            ]));

            return self::FAILURE;
        }

        // 目标是实体目录（publish 快照）→ 不加 --force 不擅自替换
        $target = public_path('addons/'.$name);
        if (is_dir($target) && ! is_link($target) && ! $this->option('force')) {
            $this->error(__('linkadmin-engine::build.public/addons/:name already exists as a real directory (publish snapshot) — not replaced automatically; add --force to confirm.', [
                'name' => $name,
            ]));

            return self::FAILURE;
        }

        $result = app(AddonAssetPublisher::class)->link($name);

        if (! $result['ok']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        $this->line('- '.$result['message']);

        return self::SUCCESS;
    }

    /** 只有带 `public/` 目录的 addon 才值得外链。 */
    private function linkAll(AddonManager $manager): int
    {
        $manifests = $manager->all();
        if ($manifests->isEmpty()) {
            $this->warn(__('linkadmin-engine::build.No addons found under the addons/ directory'));

            return self::SUCCESS;
        }

        $rows = [];
        $failed = 0;

        foreach ($manifests as $manifest) {
            $name = $manifest->name;

            if (! is_dir($manager->path($name).'/public')) {
                $rows[] = [$name, '—', __('linkadmin-engine::build.No public/ directory')];

                continue;
            }

            $target = public_path('addons/'.$name);
            if (is_dir($target) && ! is_link($target) && ! $this->option('force')) {
                $failed++;
                $rows[] = [$name, '✗', __('linkadmin-engine::build.A real directory already exists (add --force to replace it)')];

                continue;
            }

            $result = app(AddonAssetPublisher::class)->link($name);
            if (! $result['ok']) {
                $failed++;
                $rows[] = [$name, '✗', $result['message']];

                continue;
            }

            $rows[] = [$name, '✓', $result['message']];
        }

        $this->newLine();
        $this->table([
            'addon',
            __('linkadmin-engine::build.Status'),
            __('linkadmin-engine::build.Description'),
        ], $rows);

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
