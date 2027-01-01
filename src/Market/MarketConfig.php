<?php

namespace LinkAdmin\AddonEngine\Market;

/**
 * 插件市场配置 —— **市场地址写死**（不再走环境变量）；⚠️ **本机联调**临时改 {@see BASE_URL} **改完不要提交**（提交前必须改回生产地址）。
 * ⚠️ **为什么写死**：市场地址是**产品的对外契约**（账号密码 / `X-Token` / `X-Api-Key` 全经它过网）—— 交给 .env 自由配置 = 允许把 base_url 指到 `http://` 或第三方主机 ⇒ 凭据明文外发 / 外流；地址固定在 {@see BASE_URL}，**没有「未配置」这回事**。
 */
final class MarketConfig
{
    /**
     * 市场地址 —— **唯一的开关**。
     * ⚠️ 路径段必须等于 marketplace 插件的 `url_prefix`（`v1/market`）—— 后面直接拼端点路径（/login /list …），两边只改一边 = 404。
     */
    public const BASE_URL = 'https://api.linkadmin.cn/v1/market';

    public function __construct(
        public readonly string $baseUrl,
        public readonly string $systemVersion,
        public readonly int $timeout,
        public readonly int $maxUploadMb,
    ) {}

    /**
     * **代码级**地址覆盖 —— 只给**测试 / 本机联调**用；生产代码**不调它**（生产的市场地址只有 {@see BASE_URL} 一个值）。⚠️ 这就是「本机联调临时改代码」的可测试形态：改这一处即可，**不用还原**。
     */
    private static ?string $baseUrlOverride = null;

    /**
     * 覆盖市场地址（传 `null` = 恢复默认）。⚠️ **测试进程内是静态的** —— 每个用例要在 tearDown 里传 `null` 复位，否则会漏到下一个用例。
     */
    public static function overrideBaseUrl(?string $url): void
    {
        $url = trim((string) $url);
        self::$baseUrlOverride = $url === '' ? null : rtrim($url, '/');
    }

    /**
     * 当前生效的市场配置 —— 地址写死在 {@see BASE_URL}，**永不抛异常**。⚠️ 市场真不可达时由 HTTP 层抛 MarketException，那才是「市场挂了」的语义（调用方统一用这个，别自己判可达性）。
     */
    public static function current(): self
    {
        return new self(
            baseUrl: self::$baseUrlOverride ?? rtrim(self::BASE_URL, '/'),
            systemVersion: self::systemVersion(),
            timeout: self::timeout(),
            maxUploadMb: self::maxUploadMb(),
        );
    }

    /**
     * **系统版本号** —— 宿主应用（LinkAdmin）的版本，市场端据此算插件兼容性。⚠️ 真源 = `bootstrap/version.php`（`system_version()` 读它），**没有兜底**。
     */
    protected static function systemVersion(): string
    {
        return (string) system_version();
    }

    /** 单次市场请求超时（秒）。 */
    protected static function timeout(): int
    {
        return (int) env('ADDON_MARKET_TIMEOUT', 5);
    }

    /** 离线 ZIP 上传上限（MB）。 */
    protected static function maxUploadMb(): int
    {
        return (int) env('ADDON_MARKET_MAX_UPLOAD_MB', 50);
    }

    /**
     * 市场 **API Key**（机器凭据）—— 命令行装 / 升级插件用；⚠️ **命令行不再支持免密装插件**（`addon:marketplace-install` / `addon:marketplace-upgrade` 必须带一把 key，`--apiKey=` 优先，其次本项）。
     * ⚠️ **只从 env 读**（`.env` 的 `ADDON_MARKET_API_KEY`）—— 写命令行会进 shell 历史 / `ps` 输出；**`config:cache` 下 .env 不加载** → 生产要么用**真实环境变量**，要么给 `--apiKey=`（不受影响）；空串 = 没配（调用方据此报错，不**降级成匿名**）。
     */
    public static function apiKey(): ?string
    {
        $key = trim((string) env('ADDON_MARKET_API_KEY', ''));

        return $key === '' ? null : $key;
    }
}
