<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use LinkAdmin\AddonEngine\Exceptions\AddonInstallException;
use LinkAdmin\AddonEngine\Exceptions\MarketException;
use LinkAdmin\AddonEngine\Market\AddonLifecycleService;
use LinkAdmin\AddonEngine\Market\AddonMarketClient;
use LinkAdmin\AddonEngine\Market\MarketConfig;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'addon:marketplace-upgrade')]
class AddonMarketplaceUpgradeCommand extends Command
{
    protected $signature = 'addon:marketplace-upgrade
        {name : Addon name (kebab-case)}
        {--to= : Target version (default = latest from market)}
        {--apiKey= : Marketplace API key — REQUIRED (the command line no longer supports password-free upgrades; can also be set via the ADDON_MARKET_API_KEY environment variable)}';

    protected $description = 'Upgrade an installed addon to a specific (or latest) version (an API key is required)';

    public function handle(): int
    {
        $name = (string) $this->argument('name');
        $to = $this->option('to');

        // ⚠️ **凭据 = `--apiKey` 优先，其次 `.env` 的 `ADDON_MARKET_API_KEY`** —— 两处都没有 = 直接失败。
        //    ⚠️ **绝不降级成匿名**：升级与安装同口径（免密那条路只留给安装向导）。
        $apiKey = $this->option('apiKey');
        $apiKey = is_string($apiKey) ? trim($apiKey) : '';
        if ($apiKey === '') {
            $apiKey = (string) (MarketConfig::apiKey() ?? '');
        }
        if ($apiKey === '') {
            $this->error(__('linkadmin-engine::market.An API key is required to upgrade plugins from the command line (use --apiKey=<key>, or set ADDON_MARKET_API_KEY in .env; password-free installs are only available for the installation wizard)'));

            return self::FAILURE;
        }

        $service = AddonLifecycleService::make();
        $client = AddonMarketClient::make();

        if (! $to) {
            // 没指定 --to → 问市场端「当前发布版是哪一版」
            // ⚠️ **用 `/info`（单插件）而不是 `/list`（整目录）** —— 命令行只关心一个插件，
            //    拉全目录既慢又没必要（`/info` 的顶层 `version` 就是当前发布版）。
            // ⚠️ `info()` 把「市场里没这个插件」转成**空数组**（不抛）→ 这里判空即可。
            try {
                $info = $client->info($name, null, null, $apiKey);
                $to = $info['version'] ?? null;
            } catch (\Throwable $e) {
                $this->error(__('linkadmin-engine::market.Failed to fetch the marketplace addon info: :msg', [
                    'msg' => $e->getMessage(),
                ]));

                return self::FAILURE;
            }
            if (! $to) {
                $this->error(__('linkadmin-engine::market.The marketplace does not have addon [:name] — use --to=<version> to specify the target version', [
                    'name' => $name,
                ]));

                return self::FAILURE;
            }
            $this->info(__('linkadmin-engine::market.Latest marketplace version: :version', [
                'version' => $to,
            ]));
        }

        try {
            // ⚠️ **渠道 = cli**（不是 upgrade）—— 命令行**没有浏览器的登录态**，
            //    只能靠 `--apiKey` 认身份 → 取包走 `/download`（要凭据的那个口）。
            //    ⚠️ 渠道同时决定**取包口**：只有 `wizard`（安装向导）才允许免密取包；
            //    后台的升级走 `upgrade` 渠道 + 浏览器会话 token。
            $result = $service->upgrade(
                $name,
                (string) $to,
                null,
                AddonLifecycleService::DEP_PLAN_NONE,
                $apiKey,
                AddonLifecycleService::CHANNEL_CLI,
            );
        } catch (AddonInstallException $e) {
            $this->error(__('linkadmin-engine::market.Upgrade failed: :msg', [
                'msg' => $e->getMessage(),
            ]));

            return self::FAILURE;
        } catch (MarketException $e) {
            $this->error(__('linkadmin-engine::market.Market error: :msg', [
                'msg' => $e->getMessage(),
            ]));

            return self::FAILURE;
        }

        $this->info(__('linkadmin-engine::market.Addon [:name] upgraded from :from to :to', [
            'name' => $result['name'],
            'from' => $result['from'],
            'to' => $result['to'],
        ]));

        return self::SUCCESS;
    }
}
