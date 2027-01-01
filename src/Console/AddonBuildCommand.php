<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Process\Process;

/** 构建插件前端产物：admin / web 两个独立子工程，缺 node_modules 时各跑一次 npm install。 */
#[AsCommand(name: 'addon:build')]
class AddonBuildCommand extends Command
{
    protected $signature = 'addon:build
        {addon : Addon name (kebab-case)}
        {--install : Force `npm install` in every subproject, even if node_modules exists}
        {--skip-install : Skip `npm install` step (assumes deps already installed)}
        {--watch : Run build in dev/watch mode instead of one-shot build}
        {--channel=* : Restrict to specific channel (admin|web); default = both}';

    protected $description = 'Build each frontend subproject under addons/<name>/frontend/{admin,web}/';

    public function handle(AddonManager $manager): int
    {
        $name = (string) $this->argument('addon');
        $addonPath = $manager->path($name);

        if (! is_dir($addonPath)) {
            $this->error(__('linkadmin-engine::build.Addon [:name] not found at :path', [
                'name' => $name,
                'path' => $addonPath,
            ]));

            return self::FAILURE;
        }

        $manifest = $manager->all()->first(fn ($m) => $m->name === $name);
        if (! $manifest) {
            $this->error(__('linkadmin-engine::build.Addon [:name] addon.json missing or invalid', [
                'name' => $name,
            ]));

            return self::FAILURE;
        }

        if (! $manifest->hasFrontend()) {
            $this->warn(__('linkadmin-engine::build.Addon [:name] has no `frontend` block in addon.json — skipping build.', [
                'name' => $name,
            ]));

            return self::SUCCESS;
        }

        $frontendDir = $addonPath.'/frontend';
        if (! is_dir($frontendDir)) {
            $this->error(__('linkadmin-engine::build.Addon [:name] declares frontend but frontend/ is missing', [
                'name' => $name,
            ]));

            return self::FAILURE;
        }

        $only = $this->option('channel') ?: ['admin', 'web'];
        $only = array_intersect($only, ['admin', 'web']);
        if (empty($only)) {
            $this->error(__('linkadmin-engine::build.--channel must be one or more of: admin, web'));

            return self::FAILURE;
        }

        $channels = [];
        foreach ($only as $side) {
            $channelDir = $frontendDir.'/'.$side;
            if (is_dir($channelDir) && is_file($channelDir.'/package.json')) {
                $channels[$side] = $channelDir;
            }
        }

        if (empty($channels)) {
            $this->error(__('linkadmin-engine::build.Addon [:name] frontend/ has no admin/ or web/ subproject with package.json', [
                'name' => $name,
            ]));
            $this->line(__('linkadmin-engine::build.Each subproject must have its own package.json (separate npm package).'));

            return self::FAILURE;
        }

        foreach ($channels as $side => $channelDir) {
            $needsInstall = $this->option('install')
                || (! $this->option('skip-install') && ! is_dir($channelDir.'/node_modules'));

            if ($needsInstall) {
                $this->info(__('linkadmin-engine::build.→ npm install in :path (:side)', [
                    'path' => $channelDir,
                    'side' => $side,
                ]));
                $install = $this->runProcess(['npm', 'install', '--no-audit', '--no-fund'], $channelDir);
                if ($install !== 0) {
                    return $install;
                }
            }
        }

        // watch 模式只跑第一个 channel 的 dev server
        if ($this->option('watch')) {
            $firstSide = array_key_first($channels);
            $this->info(__('linkadmin-engine::build.→ watching (dev mode): npm run dev in :path (:side)', [
                'path' => $channels[$firstSide],
                'side' => $firstSide,
            ]));

            return $this->runProcess(['npm', 'run', 'dev'], $channels[$firstSide]);
        }

        foreach ($channels as $side => $channelDir) {
            $pkgName = json_decode(file_get_contents($channelDir.'/package.json'), true)['name'] ?? $side;
            $this->info(__('linkadmin-engine::build.→ npm run build in :path (:package)', [
                'path' => $channelDir,
                'package' => $pkgName,
            ]));
            $exit = $this->runProcess(['npm', 'run', 'build'], $channelDir);
            if ($exit !== 0) {
                return $exit;
            }

            $indexHtml = $channelDir.'/dist/index.html';
            if (! is_file($indexHtml)) {
                $this->warn(__('linkadmin-engine::build.Build succeeded but [:side] index.html not found at :path', [
                    'side' => $side,
                    'path' => $indexHtml,
                ]));

                return self::FAILURE;
            }
            $this->info(__('linkadmin-engine::build.✓ :side: :path', [
                'side' => $side,
                'path' => $indexHtml,
            ]));
        }

        $this->syncBuildArtifacts($addonPath, $frontendDir, array_keys($channels));

        $this->info(__('linkadmin-engine::build.Build complete.'));

        return self::SUCCESS;
    }

    /** Sync 每个 channel 的 dist → `addons/<name>/public/{side}/app/`（入口 HTML + assets）；base URL 隔离：admin → `/addons/<name>/admin/app/`、web → `/addons/<name>/web/app/`。 */
    protected function syncBuildArtifacts(string $addonPath, string $frontendDir, array $sides): void
    {
        $publicRoot = $addonPath.'/public';

        foreach ($sides as $side) {
            $indexSrc = $frontendDir.'/'.$side.'/dist/index.html';
            $indexDst = $publicRoot.'/'.$side.'/app/index.html';
            if (is_file($indexSrc)) {
                if (! is_dir(dirname($indexDst))) {
                    @mkdir(dirname($indexDst), 0755, true);
                }
                if (! copy($indexSrc, $indexDst)) {
                    $this->error(__('linkadmin-engine::build.  ↳ dev-sync failed (cannot write :path)', [
                        'path' => $indexDst,
                    ]));

                    continue;
                }
                $this->info(__('linkadmin-engine::build.  ↳ dev-synced: :src → :dst', [
                    'src' => $indexSrc,
                    'dst' => $indexDst,
                ]));
            }

            // assets → public/<side>/app/assets/（整个 app/ 是完整 SPA 包）
            $assetsSrc = $frontendDir.'/'.$side.'/dist/assets';
            $assetsDst = $publicRoot.'/'.$side.'/app/assets';
            if (is_dir($assetsSrc)) {
                if (! is_dir($assetsDst)) {
                    @mkdir($assetsDst, 0755, true);
                }
                $this->rsyncDir($assetsSrc, $assetsDst);
                $this->info(__('linkadmin-engine::build.  ↳ dev-synced: :src → :dst', [
                    'src' => $assetsSrc,
                    'dst' => $assetsDst,
                ]));
            }
        }
    }

    protected function rsyncDir(string $src, string $dst): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $rel = substr($item->getPathname(), strlen($src) + 1);
            $target = $dst.DIRECTORY_SEPARATOR.$rel;
            if ($item->isDir()) {
                if (! is_dir($target)) {
                    @mkdir($target, 0755, true);
                }
            } else {
                if (! copy($item->getPathname(), $target)) {
                    $this->error(__('linkadmin-engine::build.  ↳ dev-sync failed (cannot write :path)', [
                        'path' => $target,
                    ]));
                }
            }
        }
    }

    protected function runProcess(array $cmd, string $cwd): int
    {
        $process = new Process($cmd, $cwd, null, null, 0);
        $process->setTty(false);
        $process->run(function ($type, $buffer) {
            $this->output->write($buffer);
        });

        return $process->getExitCode() ?? self::FAILURE;
    }
}
