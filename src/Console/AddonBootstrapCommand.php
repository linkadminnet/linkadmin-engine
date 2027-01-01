<?php

namespace LinkAdmin\AddonEngine\Console;

use FilesystemIterator;
use Illuminate\Console\Command;
use LinkAdmin\AddonEngine\Engine\AddonAssetPublisher;
use LinkAdmin\AddonEngine\Engine\AddonPackageIo;
use LinkAdmin\AddonEngine\Market\MarketConfig;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * ⚠️ 不能换成 `addon:marketplace-install`：那条跑迁移 + 写 `sys_addon` 行，在表还没建的 fresh clone 上会炸；本命令零 DB 依赖，反复执行必须完全无副作用。⚠️ `--force` 只做一件事：强制重新下载市场最新版并覆盖 `addons/install/`（含拆掉开发态的软链）；它**不改动任何跳过判据**。
 */
#[AsCommand(name: 'addon:bootstrap')]
class AddonBootstrapCommand extends Command
{
    /** 插件名（也是 addon.json 的 name）。 */
    private const ADDON_NAME = 'install';

    protected $signature = 'addon:bootstrap
                            {--force : 已存在 addons/install 时也重新下载并覆盖（用市场最新版）}';

    protected $description = '取回「安装向导」插件到 addons/install/（源码安装第一步；零 DB 依赖）';

    public function handle(): int
    {
        try {
            $this->bootstrap();
        } catch (Throwable $e) {
            // ⚠️ 拿不到就算失败 —— 部署脚本按退出码判断「向导已就位」，实际没生成 → 新站开出来只有 404；按目录是否已存在分开提示。
            $landed = is_dir(base_path('addons/'.self::ADDON_NAME));
            $this->error($landed
                ? '  ✗ 安装向导获取过程中出错（包已落地到 addons/'.self::ADDON_NAME.'，但后续步骤未完成）：'.$e->getMessage()
                : '  ✗ 安装向导下载失败，未下载成功（addons/'.self::ADDON_NAME.' 不存在）：'.$e->getMessage());
            $this->manualSteps('自动获取没成功，请手工执行下面的步骤');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    // ── 主流程 ──

    protected function bootstrap(): void
    {
        $this->line('  检查安装向导插件（'.self::ADDON_NAME.'）…');

        $force = (bool) $this->option('force');

        if ($this->shouldSkip()) {
            return;
        }

        $addonDir = $this->addonDir();

        // ⚠️ 插件已就位 → 只补 classmap（不重复下载）；`--force` 不走这条：用户要的是「用市场最新的覆盖现有那份」→ 重新下载并落地。
        if (! $force && is_file($addonDir.'/addon.json')) {
            if (AddonPackageIo::classmapHasAddon(self::ADDON_NAME)) {
                $this->line('  安装向导已就位（addons/'.self::ADDON_NAME.'）—— 跳过。');
                $this->ensureAssetsLinked();

                return;
            }
            $this->line('  安装向导已就位但 classmap 里没有它 —— 补一次 dump-autoload。');
            $this->dumpAutoload()
                ? $this->line('  ✓ classmap 已更新。')
                : $this->warn('  ⚠ dump-autoload 失败，请手工执行：composer dump-autoload');

            $this->ensureAssetsLinked();

            return;
        }

        $pkg = $this->resolvePackage();

        $tmpZip = tempnam(sys_get_temp_dir(), 'la-addon-').'.zip';
        $tmpDir = sys_get_temp_dir().'/la-addon-'.bin2hex(random_bytes(4));

        try {
            $this->downloadTo($pkg['url'], $tmpZip);

            if (! is_file($tmpZip) || filesize($tmpZip) === 0) {
                throw new RuntimeException('下载到的包是空的');
            }

            // ⚠️ 完整性裁决交给市场端 `/valid` —— 不能拿 `/free-download` 返回的 sha256 自己比（那个值跟包同源 → 自比等于没比）。
            $localSha = (string) hash_file('sha256', $tmpZip);
            $this->assertPackageValid($pkg['name'], $pkg['version'], $localSha);
            $this->line('  ✓ sha256 校验通过（市场端 /valid 核对）');

            AddonPackageIo::extractZip($tmpZip, $tmpDir);

            $addonRoot = AddonPackageIo::locateAddonRoot($tmpDir);
            if ($addonRoot === null) {
                throw new RuntimeException('包里找不到 addon.json');
            }

            // 校验 manifest 的 name —— 防止把别的插件当向导装上
            $manifest = json_decode((string) file_get_contents($addonRoot.'/addon.json'), true);
            $manifestName = (string) ($manifest['name'] ?? '');
            if ($manifestName !== self::ADDON_NAME) {
                throw new RuntimeException(
                    "包内 addon.json 的 name 是「{$manifestName}」，期望「".self::ADDON_NAME.'」'
                );
            }
            $manifestVersion = (string) ($manifest['version'] ?? '?');

            $this->land($addonRoot, $addonDir);

            $this->line('  ✓ 安装向导已落地：addons/'.self::ADDON_NAME.' (v'.$manifestVersion.')');

            // ⚠️ 插件走 root composer.json 的 classmap（addons/ 目录）：composer install 阶段的 autoload dump 发生在 post-install-cmd 之前 → 刚下载的插件不在 classmap 里 → 必须再 dump 一次。
            $this->dumpAutoload()
                ? $this->line('  ✓ classmap 已更新')
                : $this->warn('  ⚠ dump-autoload 失败，请手工执行：composer dump-autoload');

            $this->ensureAssetsLinked();

            $this->line('');
            $this->line('  接下来：');
            $this->line('    php artisan serve      （或用 nginx 指向 public/）');
            $this->line('    浏览器打开 /install     （安装向导入口）');
        } finally {
            if (is_file($tmpZip)) {
                @unlink($tmpZip);
            }
            if (is_dir($tmpDir)) {
                AddonPackageIo::removeDirectory($tmpDir);
            }
        }
    }

    // ── 静态资源外链 ──

    /** 把插件 public/ 外链到 `public/addons/<name>/`（相对软链）。⚠️ 必须做：向导的样式全挂在 `/addons/install/**` 下 → 没有软链 = 页面没样式（插件自编的产物与图标集都在 public/ 的**子目录**里，nginx 直接发文件）。 */
    protected function ensureAssetsLinked(): void
    {
        if (! is_dir(base_path('addons/'.self::ADDON_NAME.'/public'))) {
            return;
        }

        $result = app(AddonAssetPublisher::class)->link(self::ADDON_NAME);

        if ($result['ok'] && is_link(public_path('addons/'.self::ADDON_NAME))) {
            $this->line('  ✓ 静态资源已外链：public/addons/'.self::ADDON_NAME);

            return;
        }

        $this->warn('  ⚠ 静态资源没外链成功（'.$result['message'].'）');
        $this->warn('  ⚠ 请手工执行：php artisan addon:link '.self::ADDON_NAME);
    }

    // ── 判据 ──

    protected function shouldSkip(): bool
    {
        // ⚠️ 读 .env 文件内容，不读 env() —— config:cache 之后 Laravel 不再加载 .env，`env()` 一律返默认值 → 「已装」判据失效 → 每次 composer install 都重下一遍。
        $flag = $this->envFileValue('INSTALL_ADDON_BOOTSTRAP');
        if ($flag !== '' && in_array(strtolower($flag), ['0', 'false', 'off', 'no'], true)) {
            $this->line('  安装向导自动获取已关闭（INSTALL_ADDON_BOOTSTRAP=0）—— 跳过。');

            return true;
        }

        if (is_file(storage_path('install.lock'))) {
            $this->line('  系统已安装（storage/install.lock 存在）—— 跳过。');

            return true;
        }

        if (in_array(strtolower($this->envFileValue('INSTALL_COMPLETED')), ['true', '1'], true)) {
            $this->line('  系统已安装（.env INSTALL_COMPLETED=true）—— 跳过。');

            return true;
        }

        return false;
    }

    /**
     * 读 .env 文件里的某个键（不经过 env()）。
     *
     * @return string 没写 / 读不到 = 空串
     */
    protected function envFileValue(string $key): string
    {
        $file = base_path('.env');
        if (! is_file($file) || ! is_readable($file)) {
            return '';
        }

        $contents = @file_get_contents($file);
        if ($contents === false) {
            return '';
        }

        if (preg_match('/^'.preg_quote($key, '/').'=(.*)$/m', $contents, $m) !== 1) {
            return '';
        }

        return trim(trim($m[1]), "\"'");
    }

    // ── 取包 ──

    /**
     * 解析 zip 包：**预装接口给版本 → 免密取包口给地址**；⚠️ 预装接口不再直发直链（免密口才发包地址）→ 少一条「绕过取包闸门」的旁路。
     *
     * @return array{name:string, version:string, url:string}
     */
    protected function resolvePackage(): array
    {
        // ⚠️ 市场地址的**唯一真源** = 引擎自己的 `MarketConfig`（写死在 `MarketConfig::BASE_URL`）。
        $base = MarketConfig::current()->baseUrl;

        $bootstrap = $this->bootstrapFromInstallable($base);
        if ($bootstrap === null) {
            throw new RuntimeException('市场预装接口没有返回安装向导的版本信息（data.bootstrap 为空）');
        }

        $name = $bootstrap['name'];
        $version = $bootstrap['version'];

        // ⚠️ 包地址一律走免密取包口（只给免费插件的包 → 安装向导必须免费公开）；`channel=wizard` → 市场端按渠道决定要不要走包校验（`valid_wizard`）。
        $json = $this->marketPost($base.'/free-download', [
            'name' => $name,
            'version' => $version,
            'channel' => 'wizard',
        ]);
        $data = (array) ($json['data'] ?? []);
        $url = trim((string) ($data['url'] ?? ''));
        if ($url === '') {
            throw new RuntimeException('市场免密取包接口没有返回包地址（data.url 为空）');
        }

        return ['name' => $name, 'version' => $version, 'url' => $url];
    }

    /**
     * 走预装接口取安装向导的**版本信息**（不再含包直链）。
     *
     * @return array{name:string, version:string}|null null = 市场没给（走手动路径）
     */
    protected function bootstrapFromInstallable(string $base): ?array
    {
        $json = $this->marketPost($base.'/installable');
        $data = (array) ($json['data'] ?? []);

        $boot = (array) ($data['bootstrap'] ?? []);
        $name = trim((string) ($boot['name'] ?? ''));
        $version = trim((string) ($boot['version'] ?? ''));
        if ($name === '' || $version === '') {
            return null;
        }

        return ['name' => $name, 'version' => $version];
    }

    /**
     * **包的合规裁决**（`POST /v1/market/valid`）—— 拿本地文件算出的 sha256 去比市场端登记的值。⚠️ 这是唯一的完整性校验点：不能拿取包响应里的 sha256 自比（那个值跟包同源 → 自比等于没比）；`channel=wizard` → 市场端按渠道决定这一渠道要不要校验（开关在 marketplace 的 config.php：`valid_wizard`）。
     */
    protected function assertPackageValid(string $name, string $version, string $sha256): void
    {
        $base = MarketConfig::current()->baseUrl;

        // ⚠️ `throwOnFail=false` —— 不合规则 code≠0，但**原因在 data.reason**（要带出来）
        $json = $this->marketPost($base.'/valid', [
            'name' => $name,
            'version' => $version,
            'sha256' => $sha256,
            'channel' => 'wizard',
        ], throwOnFail: false);

        $data = (array) ($json['data'] ?? []);
        if ((bool) ($data['valid'] ?? false)) {
            return;
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        $msg = trim((string) ($json['message'] ?? ''));

        throw new RuntimeException(
            '市场端未通过包校验'.($reason !== '' ? '（'.$reason.'）' : ($msg !== '' ? '：'.$msg : ''))
        );
    }

    /**
     * 打一个市场端点（POST），解出 `{code,msg,data}` 信封。
     *
     * @param  array<string,mixed>  $body  表单参数（市场端按 `$request->input()` 读）
     * @param  bool  $throwOnFail  code≠0 时是否抛（`/valid` 传 false —— 原因在 data.reason，要自己判）
     *
     * @return array<string,mixed>
     */
    protected function marketPost(string $url, array $body = [], bool $throwOnFail = true): array
    {
        $res = $this->httpPostString($url, 15, $body);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException('市场请求失败：HTTP '.$res['status'].' ('.$url.')');
        }

        $json = json_decode($res['body'], true);
        if (! is_array($json)) {
            // ⚠️ 市场不可用时常见返回是 HTML 错误页 / 停服页（HTTP 200 + <!doctype html>）→ 这里报「不是 JSON」，比报「插件不存在」更接近真相。
            throw new RuntimeException('市场返回的不是 JSON（站点不可用 / 返回了 HTML 错误页？）');
        }

        // 信封与框架接口同口径：code 0 = 成功，非 0 = 失败（401 = 登录过期），缺 code 一律失败
        $code = array_key_exists('code', $json) ? (int) $json['code'] : null;
        if ($code !== 0 && $throwOnFail) {
            throw new RuntimeException('市场返回业务失败：'.(string) ($json['message'] ?? ('code='.json_encode($code))));
        }

        return $json;
    }

    // ── HTTP / 解包 / 落地 ──

    /**
     * POST 一个 URL，返回 body + status。
     *
     * @param  array<string,mixed>  $params  表单参数（空 = 不带 body）
     *
     * @return array{body:string, status:int}
     */
    protected function httpPostString(string $url, int $timeout, array $params = []): array
    {
        // ⚠️ 市场端按 `$request->input()` 读参数 → **表单编码**即可（不是 JSON）。
        $encoded = $params === [] ? '' : http_build_query($params);

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $encoded,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
                CURLOPT_USERAGENT => 'linkadmin-bootstrap/1.0',
                // ⚠️ 带 body 时必须显式给 Content-Type —— 市场端按 `$request->input()` 读参数，少了这个头 → PHP 不填 `$_POST` → 参数读不到 → 校验报「name is required」。（curl 传 POSTFIELDS 时默认会带这个头，但别依赖默认。）
                CURLOPT_HTTPHEADER => ['Accept: */*', 'Content-Type: application/x-www-form-urlencoded'],
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($body === false) {
                throw new RuntimeException('HTTP 请求失败：'.$err);
            }

            return ['body' => (string) $body, 'status' => $status];
        }

        // ⚠️ **回退路径（无 curl）也要带 Content-Type** —— 同上：少了它 PHP 不填 `$_POST` → 参数读不到。
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'timeout' => $timeout,
            'header' => "Accept: */*\r\nContent-Type: application/x-www-form-urlencoded\r\nUser-Agent: linkadmin-bootstrap/1.0\r\n",
            'content' => $encoded,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            throw new RuntimeException('HTTP 请求失败：'.$url);
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }

        return ['body' => (string) $body, 'status' => $status];
    }

    /**
     * GET 一个 URL，返回 body + status。
     *
     * @return array{body:string, status:int}
     */
    protected function httpGetString(string $url, int $timeout): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
                CURLOPT_USERAGENT => 'linkadmin-bootstrap/1.0',
                CURLOPT_HTTPHEADER => ['Accept: */*'],
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($body === false) {
                throw new RuntimeException('HTTP 请求失败：'.$err);
            }

            return ['body' => (string) $body, 'status' => $status];
        }

        $ctx = stream_context_create(['http' => [
            'timeout' => $timeout,
            'header' => "Accept: */*\r\nUser-Agent: linkadmin-bootstrap/1.0\r\n",
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            throw new RuntimeException('HTTP 请求失败：'.$url);
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $status = (int) $m[1];
            }
        }

        return ['body' => (string) $body, 'status' => $status];
    }

    /** 下载 zip 到本地文件（走磁盘，不进内存）。 */
    protected function downloadTo(string $url, string $target): void
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $fp = fopen($target, 'wb');
            if ($fp === false) {
                throw new RuntimeException('无法写临时文件：'.$target);
            }
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fp,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_USERAGENT => 'linkadmin-bootstrap/1.0',
                CURLOPT_HTTPHEADER => ['Accept: */*'],
            ]);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            fclose($fp);

            if ($ok === false) {
                throw new RuntimeException('下载失败：'.$err);
            }
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException('下载失败：HTTP '.$status);
            }

            return;
        }

        $res = $this->httpGetString($url, 120);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException('下载失败：HTTP '.$res['status']);
        }
        if (file_put_contents($target, $res['body']) === false) {
            throw new RuntimeException('无法写临时文件：'.$target);
        }
    }

    /** 落到 `addons/<name>/`（软链与已存在目录分别处理）。 */
    protected function land(string $addonRoot, string $addonDir): void
    {
        // ⚠️ 开发环境 `addons/install` 是指向插件仓真身的软链 —— 绝不能顺着它写（会把插件仓真身搞乱）。
        if (is_link($addonDir)) {
            if (! $this->option('force')) {
                throw new RuntimeException(
                    'addons/'.self::ADDON_NAME.' 是软链（开发环境指向插件仓）—— 跳过自动落地，请手工确认'
                );
            }
            $this->warn('  ⚠ addons/'.self::ADDON_NAME.' 是软链 —— 按 --force 拆掉软链，改为落地市场下载的副本。');
            @unlink($addonDir);
        } elseif (is_dir($addonDir)) {
            if (! $this->option('force')) {
                throw new RuntimeException('addons/'.self::ADDON_NAME.' 已存在（要覆盖请加 --force）');
            }
            $this->warn('  ⚠ addons/'.self::ADDON_NAME.' 已存在 —— 按 --force 覆盖为市场下载的副本。');
            AddonPackageIo::removeDirectory($addonDir);
        }

        if (! is_dir(dirname($addonDir)) && ! @mkdir(dirname($addonDir), 0755, true) && ! is_dir(dirname($addonDir))) {
            throw new RuntimeException('无法创建 addons/ 目录');
        }

        $this->moveDirectory($addonRoot, $addonDir);
    }

    /** 递归移动目录（rename 跨设备失败时兜底复制）。 */
    protected function moveDirectory(string $from, string $to): void
    {
        if (@rename($from, $to)) {
            return;
        }

        if (! is_dir($to) && ! @mkdir($to, 0755, true) && ! is_dir($to)) {
            throw new RuntimeException('无法创建目标目录：'.$to);
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $rel = substr($item->getPathname(), strlen($from) + 1);
            if ($item->isDir()) {
                @mkdir($to.'/'.$rel, 0755, true);
            } else {
                @mkdir(dirname($to.'/'.$rel), 0755, true);
                if (! @copy($item->getPathname(), $to.'/'.$rel)) {
                    throw new RuntimeException('复制失败：'.$rel);
                }
            }
        }

        AddonPackageIo::removeDirectory($from);
    }

    /** 跑 `composer dump-autoload`（`--no-scripts` 防递归）。 */
    protected function dumpAutoload(): bool
    {
        return AddonPackageIo::runComposer(['dump-autoload', '--no-interaction'], noScripts: true, timeout: 120) === true;
    }

    // ── 杂项 ──

    protected function addonDir(): string
    {
        return base_path('addons/'.self::ADDON_NAME);
    }

    /** 统一的「手动兜底步骤」—— 任何失败路径都打它，用户照着做就能继续。 */
    protected function manualSteps(string $reason): void
    {
        $this->warn('  ⚠ '.$reason);
        $this->line('  手动获取安装向导（等价路径）：');
        $this->line('    1. 下载「安装向导 install」插件包（ZIP，官方整包 / 插件市场均可）');
        $this->line('    2. 解压到 '.base_path('addons/'.self::ADDON_NAME).'/   ← 包内第一层要有 addon.json');
        $this->line('    3. composer dump-autoload');
        $this->line('    4. php artisan addon:link '.self::ADDON_NAME.'   ← 外链静态资源（不外链 = 页面没样式、JS 不加载）');
        $this->line('    5. php artisan serve 后访问 /install');
    }
}
