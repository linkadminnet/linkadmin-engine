<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use LinkAdmin\AddonEngine\Exceptions\AddonInstallException;
use LinkAdmin\AddonEngine\Exceptions\MarketException;
use LinkAdmin\AddonEngine\Market\AddonLifecycleService;
use LinkAdmin\AddonEngine\Market\MarketConfig;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * ⚠️ 必须带 API Key（`--apiKey=` 或 `.env` 的 `ADDON_MARKET_API_KEY`）—— 免密那条路只留给安装向导；免费插件也要带 —— 免的是「身份」，不是「权限」。
 * 本地包不走这条路：本地目录 / ZIP 用 `php artisan addon:install <路径>`。
 */
#[AsCommand(name: 'addon:marketplace-install')]
class AddonMarketplaceInstallCommand extends Command
{
    protected $signature = 'addon:marketplace-install
        {name : Addon name (kebab-case) as published in the marketplace}
        {--to= : Target version (default = the version the marketplace says is installable)}
        {--apiKey= : Marketplace API key — REQUIRED (the command line no longer supports password-free installs; can also be set via the ADDON_MARKET_API_KEY environment variable)}';

    protected $description = 'Install an addon from the marketplace (an API key is required)';

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        // ⚠️ `--to` = 装哪一版 —— 给了就**直接取包**（不再问市场定版）。
        $to = $this->option('to');
        $to = is_string($to) ? trim($to) : '';

        // ⚠️ 凭据 = `--apiKey` 优先，其次 `.env` 的 `ADDON_MARKET_API_KEY`；两处都没有直接失败，**绝不降级成匿名**（匿名只留给安装向导，权限照样要判）。
        $apiKey = $this->option('apiKey');
        $apiKey = is_string($apiKey) ? trim($apiKey) : '';
        if ($apiKey === '') {
            $apiKey = (string) (MarketConfig::apiKey() ?? '');
        }
        if ($apiKey === '') {
            $this->error(__('linkadmin-engine::market.An API key is required to install plugins from the command line (use --apiKey=<key>, or set ADDON_MARKET_API_KEY in .env; password-free installs are only available for the installation wizard)'));

            return self::FAILURE;
        }

        $service = AddonLifecycleService::make();

        try {
            $config = MarketConfig::current();

            $this->info(__('linkadmin-engine::market.Installing addon [:name] from the marketplace: :url', [
                'name' => $name,
                'url' => $config->baseUrl,
            ]));

            $result = $service->installFromMarket(
                $name,
                null,
                // ⚠️ 版本已指定（`--to`）→ 原样用；没指定 → 引擎问市场定版（`/info`）。
                $to !== '' ? $to : null,
                // ⚠️ CLI **不自动装依赖** —— 只提示缺哪些（用户在后台弹窗里装，或逐条跑本命令）。
                AddonLifecycleService::DEP_PLAN_NONE,
                false,
                $apiKey,
                // ⚠️ **安装渠道 = cli** —— 市场端按渠道决定要不要走包的合规校验
                AddonLifecycleService::CHANNEL_CLI,
            );
        } catch (AddonInstallException $e) {
            $this->error(__('linkadmin-engine::market.Installation failed: :msg', [
                'msg' => $e->getMessage(),
            ]));

            return self::FAILURE;
        } catch (MarketException $e) {
            $this->error(__('linkadmin-engine::market.Market error: :msg', [
                'msg' => $e->getMessage(),
            ]));

            return self::FAILURE;
        } catch (\RuntimeException $e) {
            // ⚠️ 配置 / 运行环境类错误也要说人话 —— RuntimeException 直接穿透会吐整段栈追踪，用户只看到异常名。
            $this->error(__('linkadmin-engine::market.Market configuration error: :msg', [
                'msg' => $e->getMessage(),
            ]));

            return self::FAILURE;
        }

        $this->info(__('linkadmin-engine::market.Addon [:name]@:version installed (source: :source)', [
            'name' => $result['name'],
            'version' => $result['version'],
            'source' => $result['source'],
        ]));

        $missing = (array) ($result['missing_dependencies'] ?? []);
        if ($missing !== []) {
            $this->warn(__('linkadmin-engine::market.Missing dependency addons: :list (the CLI does not install dependencies automatically, please install them yourself)', [
                'list' => implode('、', array_values($missing)),
            ]));
        }

        return self::SUCCESS;
    }
}
