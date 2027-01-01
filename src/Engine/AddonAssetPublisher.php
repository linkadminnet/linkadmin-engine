<?php

namespace LinkAdmin\AddonEngine\Engine;

/**
 * addon 静态资源发布器 —— 把 `addons/<name>/public` 落到 `public/addons/<name>`。⚠️ 引擎装载流程不含 publish → 装完插件后 CSS / JS / mod 全部 404；发布失败不阻断安装。
 * ⚠️ **外链（link）与发布（publish）是两套机制**：外链只做「把 public/ 链过去」，物理副本发布是「建不成软链」时的回落形态；**两者都不判断内容**。
 */
class AddonAssetPublisher
{
    /**
     * 发布一个 addon 的静态资源（物理副本形态）。
     *
     * @param  string  $name  addon 名（kebab-case）
     * @param  bool  $force  覆盖已存在的文件
     * @param  bool  $withFrontend  是否顺带发布 frontend/dist 产物
     * @return array{ok: bool, skipped: bool, copied: int, skipped_files: int, failed: array<int,string>, message: string}
     */
    public function publish(string $name, bool $force = false, bool $withFrontend = true): array
    {
        $addonPath = base_path('addons/'.$name);
        $source = $addonPath.'/public';
        $target = public_path('addons/'.$name);

        $result = [
            'ok' => true,
            'skipped' => false,
            'mode' => 'copy',
            'copied' => 0,
            'skipped_files' => 0,
            'failed' => [],
            'message' => '',
        ];

        if (! is_dir($source)) {
            $result['skipped'] = true;
            $result['message'] = __('linkadmin-engine::lifecycle.addons/:name has no public/ directory, asset publishing skipped', [
                'name' => $name,
            ]);

            return $result;
        }

        // 已是外链形态：资源通过软链直接可见,别往源目录里复制（自复制）。
        if (is_link($target)) {
            $result['skipped'] = true;
            $result['message'] = __('linkadmin-engine::lifecycle.public/addons/:name is a symlink, the assets are already visible, publishing skipped', [
                'name' => $name,
            ]);

            return $result;
        }

        if (! is_dir($target) && ! @mkdir($target, 0755, true) && ! is_dir($target)) {
            $result['ok'] = false;
            $result['message'] = __('linkadmin-engine::lifecycle.Cannot create the directory public/addons/:name', [
                'name' => $name,
            ]);

            return $result;
        }

        $copy = $this->copyTree($source, $target, $force);
        $result['copied'] += $copy['copied'];
        $result['skipped_files'] += $copy['skipped'];
        $result['failed'] = array_merge($result['failed'], $copy['failed']);

        if ($withFrontend) {
            $f = $this->publishFrontend($addonPath, $target, $force);
            $result['copied'] += $f['copied'];
            $result['skipped_files'] += $f['skipped'];
            $result['failed'] = array_merge($result['failed'], $f['failed']);
        }

        $result['ok'] = $result['failed'] === [];
        $result['message'] = $result['ok']
            ? __('linkadmin-engine::lifecycle.Files published to public/addons/:name: :copied:details', [
                'copied' => $result['copied'],
                'name' => $name,
                'details' => $this->publishDetails($result),
            ])
            : __('linkadmin-engine::lifecycle.Files failed to publish (:count): :files', [
                'count' => count($result['failed']),
                'files' => implode(', ', array_slice($result['failed'], 0, 3)),
            ]);

        return $result;
    }

    /** 发布结果的补充说明（跳过）—— 空串 = 没有补充。 */
    protected function publishDetails(array $result): string
    {
        $details = '';

        if ($result['skipped_files'] > 0) {
            $details .= __('linkadmin-engine::lifecycle. (skipped existing files: :count)', [
                'count' => $result['skipped_files'],
            ]);
        }

        return $details;
    }

    /**
     * 把插件的 public/ 外链到 `public/addons/<name>/`（相对软链）。⚠️ **只做外链，不判断内容**：插件的 public/ 里有什么就链什么（用户搞错了是他的事）。
     *
     * @return array{ok: bool, skipped: bool, mode: string, copied: int,
     *     skipped_files: int, failed: array<int,string>, message: string}
     */
    public function link(string $name): array
    {
        $addonPath = base_path('addons/'.$name);
        $source = $addonPath.'/public';
        $target = public_path('addons/'.$name);

        $result = [
            'ok' => true,
            'skipped' => false,
            'mode' => 'link',
            'copied' => 0,
            'skipped_files' => 0,
            'failed' => [],
            'message' => '',
        ];

        if (! is_dir($source)) {
            $result['skipped'] = true;
            $result['message'] = __('linkadmin-engine::lifecycle.addons/:name has no public/ directory, asset linking skipped', [
                'name' => $name,
            ]);

            return $result;
        }

        // 已经是外链 → 无需再动（重复 install / enable 幂等）
        if (is_link($target)) {
            $result['skipped'] = true;
            $result['message'] = __('linkadmin-engine::lifecycle.public/addons/:name is already a symlink, the assets are already visible', [
                'name' => $name,
            ]);

            return $result;
        }

        // ⚠️ 顺序很重要：先在同目录建临时软链，成功了才动旧目录 —— 反过来（先删旧目录再建链）一旦建链失败，插件资源就两头落空（404）。
        $parent = dirname($target);
        if (! is_dir($parent) && ! @mkdir($parent, 0755, true) && ! is_dir($parent)) {
            $result['ok'] = false;
            $result['message'] = __('linkadmin-engine::lifecycle.Cannot create the directory public/addons/');

            return $result;
        }

        // 相对软链：整站目录搬家 / 换机器不断链（绝对软链会指向另一台机器的老路径）
        $relative = $this->relativePath($parent, $source);
        $tmpLink = $parent.'/.'.$name.'.link-tmp-'.getmypid();

        if (! @symlink($relative, $tmpLink)) {
            $result['ok'] = false;
            $result['message'] = __('linkadmin-engine::lifecycle.Cannot create the symlink public/addons/:name -> :target', [
                'name' => $name,
                'target' => $relative,
            ]);

            return $result;
        }

        if (is_dir($target) && ! $this->removeTree($target)) {
            @unlink($tmpLink);
            $result['ok'] = false;
            $result['message'] = __('linkadmin-engine::lifecycle.Cannot clean the published directory public/addons/:name, it was not replaced with a symlink', [
                'name' => $name,
            ]);

            return $result;
        }

        if (! @rename($tmpLink, $target)) {
            @unlink($tmpLink);
            $result['ok'] = false;
            $result['message'] = __('linkadmin-engine::lifecycle.Cannot switch the symlink to public/addons/:name', [
                'name' => $name,
            ]);

            return $result;
        }

        // 前端产物：外链形态下写进 `$target` 等于写进**插件自己的 public/** —— 产物归根到底属于插件，不属于发布产物（与物理副本模式落位一致）。
        $f = $this->publishFrontend($addonPath, $target, false);
        $result['copied'] += $f['copied'];
        $result['skipped_files'] += $f['skipped'];
        $result['failed'] = array_merge($result['failed'], $f['failed']);

        $result['message'] = __('linkadmin-engine::lifecycle.public/addons/:name is now linked to addons/:name/public (relative symlink)', [
            'name' => $name,
        ]);

        return $result;
    }

    /**
     * 落地插件静态资源：优先外链，建不成才回落物理副本。安装 / 启用 / 市场升级三条路径的统一入口 —— 诉求一致：「插件源码目录是唯一真源，装完即生效、升级即更新」。
     *
     * @return array{ok: bool, skipped: bool, mode: string, copied: int,
     *     skipped_files: int, failed: array<int,string>, message: string}
     */
    public function publishOrLink(string $name, bool $force = false): array
    {
        $link = $this->link($name);

        // 外链成功（或本来就已经是外链）→ 到此为止。
        if ($link['ok']) {
            return $link;
        }

        // 建不成软链（文件系统不支持）→ 回落物理副本。
        return $this->publish($name, force: $force);
    }

    /**
     * 发布前端 SPA 产物：`frontend/dist/{admin,web,assets}` → `$target/{admin/app,web/app,assets}`。⚠️ 落位以 addon.json 的 `frontend` 段为准（buildDir / 各 publish 子目录都可配）—— 写死路径表的话，插件改了子目录名就会发到错地方。
     *
     * @return array{copied: int, skipped: int, failed: array<int,string>}
     */
    protected function publishFrontend(string $addonPath, string $target, bool $force): array
    {
        $out = ['copied' => 0, 'skipped' => 0, 'failed' => []];

        $spec = $this->frontendSpec($addonPath);

        $distDir = $spec !== null
            ? $spec->absoluteBuildDir($addonPath)
            : $addonPath.'/frontend/dist';

        if (! is_dir($distDir)) {
            return $out;
        }

        $subpaths = [
            'admin' => $spec?->adminPublishSubpath() ?? 'admin/app',
            'web' => $spec?->webPublishSubpath() ?? 'web/app',
            'assets' => $spec?->assetsPublishSubpath() ?? 'assets',
        ];
        foreach ($subpaths as $sub => $rel) {
            $src = $distDir.'/'.$sub;
            if (! is_dir($src)) {
                continue;
            }
            $c = $this->copyTree($src, $target.'/'.$rel, $force);
            $out['copied'] += $c['copied'];
            $out['skipped'] += $c['skipped'];
            $out['failed'] = array_merge($out['failed'], $c['failed']);
        }

        return $out;
    }

    /**
     * 算 `$from` 目录 → `$to` 路径的相对路径（用于建相对软链）。⚠️ 不用 `realpath()`：目标可能还不存在（首次安装时 public/addons 还没建）。
     */
    protected function relativePath(string $from, string $to): string
    {
        $fromParts = explode('/', trim(rtrim($from, '/'), '/'));
        $toParts = explode('/', trim(rtrim($to, '/'), '/'));

        $common = 0;
        while (isset($fromParts[$common], $toParts[$common]) && $fromParts[$common] === $toParts[$common]) {
            $common++;
        }

        $up = count($fromParts) - $common;
        $down = implode('/', array_slice($toParts, $common));

        return str_repeat('../', $up).$down;
    }

    /**
     * 递归删目录 —— 软链只 unlink 本身，绝不递归进去。⚠️ 外链形态下 `public/addons/<name>` 指向插件自己的 public/，顺着它删 = 把插件资源删了（不可逆）。
     */
    protected function removeTree(string $dir): bool
    {
        if (is_link($dir)) {
            return @unlink($dir);
        }
        if (! is_dir($dir)) {
            return true;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            if ($item->isLink()) {
                @unlink($item->getPathname());

                continue;
            }
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        return @rmdir($dir);
    }

    /** 读插件 addon.json 里的 `frontend` 段（读不到 / 没声明 → null）。 */
    protected function frontendSpec(string $addonPath): ?FrontendSpec
    {
        try {
            return AddonManifest::fromPath($addonPath)->frontend;
        } catch (\Throwable $e) {
            return null;   // addon.json 读不了 → 回落默认落位
        }
    }

    /**
     * 递归复制目录（只复制文件，目录自动建）。
     *
     * @return array{copied: int, skipped: int, failed: array<int,string>}
     */
    private function copyTree(string $src, string $dst, bool $force): array
    {
        $copied = 0;
        $skipped = 0;
        $failed = [];

        if (! is_dir($src)) {
            return compact('copied', 'skipped', 'failed');
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($items as $item) {
            $rel = ltrim(substr($item->getPathname(), strlen($src)), '/');
            $target = $dst.'/'.$rel;

            if ($item->isDir()) {
                if (! is_dir($target)) {
                    @mkdir($target, 0755, true);
                }

                continue;
            }

            if (! $item->isFile()) {
                continue;
            }

            // 已存在且没开 force → 跳过（不覆盖站点上被改过的文件）
            if (is_file($target) && ! $force) {
                $skipped++;

                continue;
            }

            $dir = dirname($target);
            if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
                $failed[] = $rel;

                continue;
            }

            if (@copy($item->getPathname(), $target)) {
                $copied++;
            } else {
                $failed[] = $rel;
            }
        }

        return compact('copied', 'skipped', 'failed');
    }
}
