<?php

namespace LinkAdmin\AddonEngine\Market;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use LinkAdmin\AddonEngine\Exceptions\MarketException;

/**
 * 插件市场 HTTP 客户端（`{code,msg,data}` 协议）。⚠️ 凭据只有两把、且只走请求头：`X-Token`（市场会话，全端点通用）/ `X-Api-Key`（机器凭据，只给 `/info` `/download` `/valid` 机器口；PC 后台的 `/user` `/list` `/my-addons` 不受理）—— 没有 uid（token 本身就指向用户）。
 */
class AddonMarketClient
{
    protected readonly MarketConfig $config;

    /**
     * ⚠️ 市场地址写死（见 {@see MarketConfig::BASE_URL}）⇒ 构造期永不抛异常；「市场不可达」是**远端调用时**的 MarketException —— 本地安装 / 启停 / 卸载照常可用。
     */
    public static function make(): self
    {
        return new self(MarketConfig::current());
    }

    // ─────────────── 目录筛选（下推） ───────────────

    /**
     * 筛选条件 → 请求体（**只带非空的那几个**）。⚠️ 键名 = 市场端的协议字段（`kw` / `category` / `price` / `type`）—— 改一边要改另一边；老版本市场端不认这些键 ⇒ **调用方仍要自己兜底过滤**；`show`（市场 / 本地）不下推 —— 那是框架本地的概念。
     *
     * @param  array<string,mixed>  $filters
     * @return array<string,string>
     */
    protected function filterBody(array $filters): array
    {
        $out = [];
        foreach (['kw', 'category', 'price', 'type'] as $key) {
            $value = trim((string) ($filters[$key] ?? ''));
            if ($value !== '') {
                $out[$key] = $value;
            }
        }

        // ★ **分页** —— 不带这两个 = 市场端返全量（老客户端 / 「本地插件」视图用）。
        foreach (['page', 'size'] as $key) {
            $value = (int) ($filters[$key] ?? 0);
            if ($value > 0) {
                $out[$key] = $value;
            }
        }

        // ★ **数组型**（`names` 只要这几个插件 / `sort` 远程排序 / `installed` 已装版本表 / `local_rows` 本地独有插件的行）—— 空值不带。
        foreach (['names', 'sort', 'installed', 'local_rows'] as $key) {
            $value = $filters[$key] ?? null;
            if (is_array($value) && $value !== []) {
                $out[$key] = $value;
            }
        }

        // ★ **站点语言** → 市场端按站点语言返目录字段与消息（目录暂无多语言列 → 暂时同义）。
        $locale = trim((string) ($filters['locale'] ?? ''));
        if ($locale !== '') {
            $out['locale'] = $locale;
        }

        return $out;
    }

    // ─────────────── 鉴权 ───────────────

    /**
     * @param  string|null  $captchaToken  图形验证码（形如 `<key>:<字符>`，来自 `captcha()`）
     * @return array{uid:int|string, token:string, username:string, avatar?:string, expires_in?:int}
     */
    public function login(string $account, string $password, ?string $captchaToken = null): array
    {
        $body = [
            'account' => $account,
            'password' => $password,
        ];

        if ($captchaToken !== null && $captchaToken !== '') {
            $body['captcha_token'] = $captchaToken;
        }

        $json = $this->callJson('/login', $body);

        $data = $this->unwrapData($json, 'login failed');

        // ⚠️ 成功但没 data（`{code:0,data:null}`）也要翻成 MarketException —— 签名是 :array（账号不存在 / 密码错是 `code:1`，已在 unwrapData 抛出）。
        if ($data === null) {
            $msg = (string) ($json['message'] ?? '账号或密码错误');
            throw new MarketException($msg, $json, 401, fromEnvelope: true);
        }

        return $data;
    }

    /**
     * 校验浏览器侧保存的 token 是否还有效。⚠️ **只认 `X-Token`** —— 这是 PC 后台页面的口（市场端同口径：机器凭据 `X-Api-Key` 在这个口不受理）。
     *
     * @return array{uid, account, username, avatar}|null null 表示未登录 / 已过期
     */
    public function user(?string $token): ?array
    {
        $json = $this->callJson('/user', null, $token);

        // ⚠️ **信封 code ≠ 0 要抛，别一律当「没 data」** —— 401/403 = 登录过期，1/500 = 市场不可用；一律返 null 会把后者也当成「登录过期」⇒ 市场一挂就催用户重新登录（而登录也需要市场 → 死锁）。
        $code = array_key_exists('code', $json) ? (int) $json['code'] : 0;
        if ($code !== 0) {
            throw new MarketException(
                'user failed: '.(string) ($json['message'] ?? 'unknown'),
                $json,
                $code >= 400 ? $code : 200,
                fromEnvelope: true,
            );
        }

        if (! is_array($json['data'] ?? null)) {
            return null;
        }

        return $json['data'];
    }

    /**
     * **吊销这枚市场会话** —— 吊销权归市场端自己，客户端只转发（会话的身份域是市场插件自己的）。⚠️ **幂等**：token 已过期 / 已吊销 → 市场端照样返成功（客户端只想知道「这枚还能不能用」）。
     *
     * @param  string|null  $token  市场会话明文（走 `X-Token` 头）；空串 → 市场端直接返「已登出」
     * @return bool true = 这枚会话已不可用
     * @throws MarketException 市场端返 code≠0（= 吊销失败，**不静默当成功**）
     */
    public function logout(?string $token): bool
    {
        $json = $this->callJson('/logout', null, $token);

        $this->unwrapData($json, 'logout failed');

        return true;
    }

    /**
     * 取**图形验证码**（图片 base64 + form_token）。⚠️ 免密端点（出题不需要身份）· 市场端自己出题自己验。
     *
     * @return array{form_token:string, image:string} image = `data:image/png;base64,…`
     */
    public function captcha(): array
    {
        $json = $this->callJson('/captcha');
        $data = $this->unwrapData($json, 'captcha failed');
        $data = is_array($data) ? $data : [];

        return [
            'form_token' => (string) ($data['form_token'] ?? ''),
            'image' => (string) ($data['image'] ?? ''),
        ];
    }

    // ─────────────── 免密 · 站点级信息 ───────────────

    /**
     * 市场站点级信息（**免密**）：站点地址 + 注册地址 + 插件分类。⚠️ 市场不可达 / marketplace 插件没装 / 端点不存在 → **返回空数组**（不抛异常），调用方按「市场没给」处理：**不做本地兜底**。
     *
     * @return array{site_url:string, register_url:string, my_addons_url:string,
     *               developer_url_prefix:string, categories:array<int,string>}
     */
    public function marketConfig(): array
    {
        // ★ my_addons_url = 「已购插件」列表页的**绝对地址**（市场给的）—— 后台「会员信息」弹窗里那个数字点它就跳这儿；★ developer_url_prefix = 开发者个人主页的**地址前缀**（市场给的，形如「中心站/u/」）—— 后台「插件管理」的「开发者」列点它跳个人主页。
        $empty = ['site_url' => '', 'register_url' => '', 'categories' => [], 'my_addons_url' => '', 'developer_url_prefix' => ''];

        try {
            $json = $this->callJson('/config');
            $data = $this->unwrapData($json, 'market config failed');
        } catch (MarketException $e) {
            Log::warning('[market] 取站点信息失败: '.$e->getMessage());

            return $empty;
        }

        if (! is_array($data)) {
            return $empty;
        }

        return [
            'site_url' => trim((string) ($data['site_url'] ?? '')),
            'register_url' => trim((string) ($data['register_url'] ?? '')),
            'my_addons_url' => trim((string) ($data['my_addons_url'] ?? '')),
            'developer_url_prefix' => trim((string) ($data['developer_url_prefix'] ?? '')),
            'categories' => array_values(array_filter(
                array_map(fn ($c) => trim((string) $c), (array) ($data['categories'] ?? [])),
                fn ($c) => $c !== '',
            )),
        ];
    }

    // ─────────────── 浏览 / 详情 ───────────────

    /**
     * 拉 catalog（**带筛选条件时市场端只返命中的那批**）。⚠️ 已购名单**不再由客户端上报**（`X-Owned-Addons` 已删）—— 市场端按 token 查库算 `owned` / `allowed`；**只认 `X-Token`**（PC 后台页面的口，机器凭据 `X-Api-Key` 不受理）。
     *
     * @param  string  $domain  当前 host；mock 用作 demo 字段
     * @param  array<string,mixed>  $filters  筛选条件（**下推给市场端在 SQL 层过滤 + 切页**）——
     *                                    键：`kw` / `category` / `price` / `type` / `page` / `size` /
     *                                    `names` / `sort`；空值 = 不过滤（不带 `page`/`size` = 不分页）
     * @return array{total:int, rows:array<int,array<string,mixed>>, domain:string}
     */
    public function list(
        ?string $token,
        string $domain,
        ?string $systemVersion = null,
        array $filters = [],
    ): array {
        $body = ['domain' => $domain] + $this->filterBody($filters);

        // framework 版本走 X-System-Version header（marketplace 端用 $request->header() 读）。
        $extraHeaders = [];
        if ($systemVersion !== null && $systemVersion !== '') {
            $extraHeaders['X-System-Version'] = $systemVersion;
        }

        $json = $this->callJson(
            '/list',
            $body,
            $token,
            $extraHeaders ?: null,
        );

        $data = $this->unwrapData($json, 'list failed');

        return [
            'total' => (int) ($data['total'] ?? 0),
            'rows' => (array) ($data['rows'] ?? []),
            // ★ **分页元信息必须透传** —— 调用方靠 `per_page > 0` 判断「市场端已经切好页」（老版本市场端不返这三个键 → 调用方走「自己筛 + 自己切页」的兜底流程）。
            'page' => (int) ($data['page'] ?? 0),
            'last_page' => (int) ($data['last_page'] ?? 0),
            'per_page' => (int) ($data['per_page'] ?? 0),
            'domain' => (string) ($data['domain'] ?? $domain),
        ];
    }

    /**
     * **查**（元数据 + 展示用结论）：不传 $version → 完整 catalog 行（含 releaselist）。
     *
     * @param  string  $localVersion  本站**已装**的这个插件的版本（空 = 没装）——
     *   ⚠️ 市场端要靠它判「这一版能不能从当前已装版本升上来」（那一维已折进 `allowed`）。
     * @return array<string,mixed>
     */
    public function info(string $name, ?string $token, ?string $version = null, ?string $apiKey = null, string $localVersion = ''): array
    {
        $body = ['name' => $name];
        if ($version !== null && $version !== '') {
            $body['version'] = $version;
        }

        // ⚠️ 空值不带 —— 市场端拿不到已装版本时判不了「升级来源」那一维
        if ($localVersion !== '') {
            $body['local_version'] = $localVersion;
        }

        try {
            // ⚠️ **带上本站框架版本** —— 市场端要靠它判「平台版本兼容」那一维（不给它 → 市场端的 `allowed` 与 `/list` 口径不一致）
            $json = $this->callJson('/info', $body, $token, $this->systemVersionHeader(), $apiKey);
            $data = $this->unwrapData($json, 'info failed');
        } catch (MarketException $e) {
            // ⚠️ 市场里没这个插件 → 统一成「空数组」；**HTTP 恒 200**（全站一条口径）→ 靠 **code=404** 判（`unwrapData` 把 code 映射成 httpStatus）；判据 = 响应体是**带 code/message 的 JSON 信封**（证明请求确实打到了市场）；裸 404（base_url 路径段配错）继续当「市场不可达」抛。
            if ($e->httpStatus === 404 && $this->isEnvelope($e->response)) {
                return [];
            }

            throw $e;
        }

        // 成功但没 data（`{code:0,data:null}`）→ 直接 return 会撞 `: array` 的 TypeError
        return is_array($data) ? $data : [];
    }

    /**
     * 本站框架版本 → `X-System-Version` 头。⚠️ 走头不走 body —— 与 `/list` 同一口径（市场端判平台版本兼容要靠它）。
     *
     * @return array<string,string>
     */
    protected function systemVersionHeader(): array
    {
        $version = trim((string) (system_version() ?? ''));

        return $version === '' ? [] : ['X-System-Version' => $version];
    }

    /** 响应体是不是 `{code,message,data}` 信封（区分「市场说没有」与「压根没打到市场」）。 */
    protected function isEnvelope(mixed $response): bool
    {
        if (! is_array($response)) {
            return false;
        }

        return array_key_exists('code', $response) || array_key_exists('message', $response);
    }

    // ─────────────── 已购插件清单 ───────────────

    /**
     * 「**已购插件**」清单。⚠️ **要鉴权**（token 校验通过）—— 免密就能列别人的已购清单；**只认 `X-Token`**（PC 后台页面的口，机器凭据 `X-Api-Key` 不受理）。
     *
     * @param  array<string,mixed>  $filters  筛选条件（**下推给市场端在 SQL 层过滤 + 切页**）—— 与 list() 同口径
     * @return array{rows:array<int,array<string,mixed>>, total:int}
     */
    public function myAddons(?string $token, array $filters = []): array
    {
        // ⚠️ 筛选条件走 body（空值不带这个键 —— 老市场端收到也不认，无害）。
        $body = $this->filterBody($filters);

        $json = $this->callJson('/my-addons', $body, $token);

        $data = $this->unwrapData($json, 'my-addons failed');

        return [
            'rows' => (array) ($data['rows'] ?? []),
            'total' => (int) ($data['total'] ?? 0),
            // ★ 分页元信息（与 list() 同口径）
            'page' => (int) ($data['page'] ?? 0),
            'last_page' => (int) ($data['last_page'] ?? 0),
            'per_page' => (int) ($data['per_page'] ?? 0),
        ];
    }

    // ─────────────── 下载 + 校验 ───────────────

    /**
     * **免密**取**免费插件**的包 —— 与 `download()` 分工（两个口，别混）：不需要凭据 → **只有免费插件**；`/download` 要凭据 → 免费 / 已购 / 已授权。⚠️ **免密只剩安装向导一条路**（2026-12-26）—— 命令行装 / 升级插件必须带 API Key；市场端对 `cli` / `upgrade` 渠道的免密取包直接 401。
     *
     * @param  string  $channel  安装渠道（cli / wizard / …）—— 除**下载量按渠道统计**外，还决定**这个渠道要不要凭据**。
     *
     * @return array{url:string, sha256:string, size:int, name:string, version:string}
     *
     * @throws MarketException 下载失败 / 协议错误 / URL 为空
     */
    public function freeDownload(string $name, string $version, string $channel = ''): array
    {
        $response = $this->callJson('/free-download', [
            'name' => $name,
            'version' => $version,
            'channel' => $channel,
        ]);

        $data = $this->unwrapData($response, 'free-download failed');
        $data = is_array($data) ? $data : [];

        $url = (string) ($data['url'] ?? '');
        if ($url === '') {
            throw new MarketException(
                "下载失败 ({$name}@{$version}): 远端未返回包链接",
                $response,
                0,
            );
        }

        return [
            'name' => (string) ($data['name'] ?? $name),
            'version' => (string) ($data['version'] ?? $version),
            'url' => $url,
            'size' => (int) ($data['size'] ?? 0),
            'sha256' => (string) ($data['sha256'] ?? ''),
        ];
    }

    /**
     * 返 JSON envelope {url, sha256, size, name, version}；framework 拿 URL 自己 cURL GET 拉 ZIP（跳过 302 重定向）。
     *
     * @param  string  $channel  安装渠道（admin / cli / wizard / upgrade / local）—— 只作**下载量按渠道统计**的标签，**不参与鉴权**。
     *
     * @return array{url:string, sha256:string, size:int, version:string, name:string}
     *
     * @throws MarketException 下载失败 / 协议错误 / URL 为空
     */
    public function download(string $name, string $version, ?string $token = null, ?string $apiKey = null, string $channel = ''): array
    {
        $response = $this->callJson('/download', [
            'name' => $name,
            'version' => $version,
            'channel' => $channel,
        ], $token, null, $apiKey);

        // ⚠️ 用 unwrapData 统一解信封（成功 = `code === 0`），别在这里自己判 code。
        $data = $this->unwrapData($response, 'download failed');
        $data = is_array($data) ? $data : [];

        $url = (string) ($data['url'] ?? '');
        if ($url === '') {
            throw new MarketException(
                "下载失败 ({$name}@{$version}): 远端未返回包链接",
                $response,
                0,
            );
        }

        return [
            'name' => (string) ($data['name'] ?? $name),
            'version' => (string) ($data['version'] ?? $version),
            'url' => $url,
            'size' => (int) ($data['size'] ?? 0),
            'sha256' => (string) ($data['sha256'] ?? ''),
        ];
    }

    /**
     * **执行时的唯一裁决**（落地前的兜底校验）—— 市场端回的是「合不合规」，不合规 → 客户端**阻断安装**。⚠️ **`$version` 可空 = 当前发布版**（市场端负责「定版」，响应 `data.version` 回已解析的版本）；**`$sha256`** = 客户端手上这个包的**实际**哈希 → 市场端拿它跟库里登记的值比（完整性兜底）。
     *
     * @param  string  $channel  安装渠道（local / cli / wizard / admin / upgrade）→ 市场端按它查自己的开关
     * @param  string|null  $sha256  客户端手上这个包的 sha256（可空 —— 命令行装本地文件夹时没有）
     * @param  string  $localVersion  本站已装的这个插件的版本（空 = 没装 → 升级来源那一维不判）
     * @return array{ok:bool, message:string, reason:string, version:string}
     *                              `message` = 市场端的阻断文案（网络/协议层失败时为空串 → 调用方用自己的兜底文案）
     *                              `reason`  = 机器可读的原因码（`sha256_mismatch` / `no_permission` / …）
     */
    public function valid(
        string $name,
        string $version,
        string $channel,
        ?string $sha256 = null,
        ?string $token = null,
        ?string $apiKey = null,
        string $localVersion = '',
    ): array {
        $body = [
            'name' => $name,
            'version' => $version,
            'sha256' => $sha256,
            'channel' => $channel,
        ];
        if ($localVersion !== '') {
            $body['local_version'] = $localVersion;
        }

        try {
            // ⚠️ **带上本站框架版本** —— 市场端要靠它判「平台版本兼容」那一维
            $json = $this->callJson('/valid', $body, $token, $this->systemVersionHeader(), $apiKey);
        } catch (MarketException $e) {
            // ⚠️ 网络 / 协议层失败 → **不算「合法」**（fail closed）→ 调用方阻断并用自己的兜底文案
            return ['ok' => false, 'message' => '', 'reason' => 'market_unreachable', 'version' => $version];
        }

        $data = is_array($json['data'] ?? null) ? $json['data'] : [];

        // ⚠️ 判成功只能 `=== 0`（别写 `(bool) $json['code'] === true`：strict compare to bool 恒 false，会让校验闸门静默失败、全部安装/升级被误拒）；缺 code 一律失败。
        if (! array_key_exists('code', $json) || (int) $json['code'] !== 0) {
            return [
                'ok' => false,
                'message' => (string) ($json['message'] ?? ''),
                'reason' => (string) ($data['reason'] ?? ''),
                'version' => (string) ($data['version'] ?? $version),
            ];
        }

        return [
            'ok' => true,
            'message' => '',
            'reason' => (string) ($data['reason'] ?? 'ok'),
            'version' => (string) ($data['version'] ?? $version),
        ];
    }

    // ─────────────── 底层 HTTP 封装 ───────────────

    /**
     * 调任意端点，断言 HTTP 200，把响应解为 array；业务级 code 校验由 unwrapData() 处理，同源走 Laravel 内部 kernel 派发（避开 dev server 单线程死锁），跨源走真实 HTTP。
     *
     * @return array<string,mixed> 解码后的 JSON
     */
    protected function callJson(
        string $path,
        ?array $body = null,
        ?string $token = null,
        ?array $extraHeaders = null,
        ?string $apiKey = null,
    ): array {
        // extraHeaders 覆盖 auth 头（让 caller 能传 X-System-Version 等）
        $headers = array_merge($this->authHeaders($token, $apiKey), $extraHeaders ?? []);
        $timeout = $this->config->timeout;

        $this->primeCsrf($this->csrfProbeUrl());
        if ($this->csrfToken !== null) {
            $headers['X-XSRF-TOKEN'] = urldecode($this->csrfToken);
        }

        // 同源短路：直接走 kernel 派发（避开 dev 单进程 server 死锁）
        if ($this->isSameHost()) {
            return $this->dispatchLocal($path, $body ?? [], $headers);
        }

        Log::warning(
            '[market] cross-host cURL (may deadlock on dev server) for POST '.$path
            .' — cur='.$this->getCachedCur().' scheme='.($this->cachedCur['scheme'] ?? '?')
            .' base='.$this->config->baseUrl
        );

        $url = $this->config->baseUrl.$path;
        try {
            $pending = $this->http()
                ->withHeaders($headers)
                ->timeout($timeout)
                ->connectTimeout(min(5, $timeout));

            $response = $pending->post($url, $body ?? []);
        } catch (\Throwable $e) {
            throw new MarketException(
                "HTTP 调用失败 (POST {$path}): ".$e->getMessage(),
                null, 0,
            );
        }

        if (! $response->successful()) {
            throw new MarketException(
                "HTTP {$response->status()} (POST {$path})",
                $response->json() ?? $response->body(),
                $response->status(),
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new MarketException(
                "HTTP 响应不是 JSON (POST {$path})",
                $response->body(),
                $response->status(),
            );
        }

        return $json;
    }

    /** base_url 与当前请求的 host 是否同源（避免 dev 单进程 server 自调死锁）；用当前请求 host 比较（不读 APP_URL），CLI 时 fallback 默认端口。 */
    protected function isSameHost(): bool
    {
        $base = parse_url($this->config->baseUrl);
        // host 缺失说明 base_url 写坏了（常量写死，正常不会；这里兜底 false）
        if (! isset($base['host'])) {
            return false;
        }

        // 用 cachedCur 拿外层原始 host:port（不被 kernel->handle() 替换 app('request') 影响）
        $cached = $this->getCachedCur();
        if ($cached === '' || $cached === 'NO_REQUEST' || strpos($cached, ':') === false) {
            return false;  // CLI / 异常：与 base_url host 必不同 → 走 cURL
        }
        [$curHost, $curPortStr] = explode(':', $cached, 2);
        $curPort = (int) $curPortStr;
        $curScheme = $this->cachedCur['scheme'] ?? 'http';

        $baseScheme = $base['scheme'] ?? 'http';
        $basePort = (int) ($base['port'] ?? ($baseScheme === 'https' ? 443 : 80));

        // ⚠️ 放宽 host 比对：同机部署时 base_url 可能是 127.0.0.1 而请求走 0.0.0.0 / localhost / IPv6 任一 host，走 cURL 自调会撞 dev server 单线程死锁。
        $loopbackHosts = ['127.0.0.1', '0.0.0.0', 'localhost', '::1'];
        $isLoopbackMatch = in_array($curHost, $loopbackHosts, true)
            && in_array(($base['host'] ?? ''), $loopbackHosts, true);

        return ($base['host'] === $curHost || $isLoopbackMatch)
            && $baseScheme === $curScheme
            && $basePort === $curPort;
    }

    /**
     * 同源调用：走 kernel->handle() 进程内 dispatch 调 marketplace addon 的 controllers。⚠️ middleware 照常跑（`kernel->handle()` 不绕过）—— 靠 addon `api` 端的默认中间件（无 session / CSRF）保证 inner response 的 Set-Cookie 不污染外层 admin session。
     */
    protected function dispatchLocal(string $path, array $body, array $headers): array
    {
        $url = $this->config->baseUrl.$path;
        $parsed = parse_url($url);
        $pathOnly = $parsed['path'] ?? '/';

        $query = [];
        if (! empty($parsed['query'])) {
            parse_str($parsed['query'], $query);
        }
        // body 用 form params（controller 用 $request->input() 读）
        $query = array_merge($query, $body);

        $server = $this->filterHeaders($headers);

        $request = Request::create(
            $pathOnly,
            'POST',
            $query,
            [],
            [],
            $server,
            null,
        );
        // 标记 JSON Accept，让 controller 返 JSON
        $request->headers->set('Accept', 'application/json');

        $json = $this->callLocalController($pathOnly, $request);

        if (! is_array($json)) {
            throw new MarketException(
                '本地调用返回非 JSON: '.var_export($json, true),
                $json,
                500,
            );
        }

        return $json;
    }

    /**
     * 进程内派发 —— 派发完**还原外层 request 绑定**。⚠️ `kernel->handle()` 会把 `app('request')` 换成**子请求**；不还原的话，之后新建的 `AddonMarketClient` 会从子请求里取 host（子请求没有 Host 头）。
     */
    protected function handleLocally(Request $request): mixed
    {
        $outer = app('request');

        try {
            return app(Kernel::class)->handle($request);
        } finally {
            if ($outer instanceof Request) {
                app()->instance('request', $outer);
            }
        }
    }

    /**
     * 根据 path 路由到本地 controller 方法。⚠️ plugin 边界：不直接调 `app('marketplace.service')`（addon 是黑盒）—— 用 kernel->handle() 进程内 dispatch，由 routing 匹配 controller。
     */
    protected function callLocalController(string $path, Request $request): array
    {
        // path 仅用于错误信息可读（实际路由由 kernel 根据 $request->path() 处理）
        $segments = array_values(array_filter(explode('/', $path)));
        $action = end($segments) ?: '';

        // framework → Request::create → kernel->handle → marketplace addon controller，走与 prod 相同的 routing 路径（不创建 TCP socket）。
        $response = $this->handleLocally($request);

        if (! $response instanceof JsonResponse) {
            throw new MarketException(
                'local callLocalController 返非 JsonResponse: '.get_class($response).", action={$action}",
                ['action' => $action, 'path' => $path],
                $response->getStatusCode() ?: 500,
            );
        }

        // ⚠️ **状态码要先看** —— 同源派发时 HTTP 状态码本来会被丢掉：市场端返 500（服务端故障）时，body 是 Laravel 默认的 `{"message":"Server Error"}`（**没有 code 键**）→ 直接丢给 unwrapData 会被当成「业务拒绝」(httpStatus=200) → 宿主分不清「服务的问题」还是「业务的问题」。
        $status = $response->getStatusCode();
        if ($status !== 200) {
            $data = $response->getData(true);

            throw new MarketException(
                "HTTP {$status} (local {$path})",
                is_array($data) ? $data : null,
                $status,
                // ⚠️ body **本身就是信封**（老市场端直接用 HTTP 401/403 说「会话过期」）→ 仍算业务判定；否则（非 2xx 且不是信封）= **服务端故障**；⚠️ 判「是不是信封」要看 **code 键**（协议的标记）—— Laravel 默认的 500 body 有 message 键，用 message 判会把服务端故障误当成业务拒绝。
                fromEnvelope: is_array($data) && array_key_exists('code', $data),
            );
        }

        return $response->getData(true) ?? [];
    }

    /** HTTP 头过滤：Symfony Request::create 的 server 参数需 HTTP_ 前缀。 */
    protected function filterHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $name => $value) {
            $normalized = 'HTTP_'.strtoupper(str_replace('-', '_', $name));
            // Content-Type 例外：CONTENT_TYPE
            if (strtolower($name) === 'content-type') {
                $normalized = 'CONTENT_TYPE';
            }
            $out[$normalized] = $value;
        }

        return $out;
    }

    /**
     * 把 {code,message,data} 响应解开为 data 数组；⚠️ 信封与框架接口同口径：`code = 0` 成功、非 0 失败、缺 `code` 键一律判失败（抛 MarketException）。
     *
     * @return mixed
     */
    protected function unwrapData(array $json, string $contextLabel)
    {
        $code = array_key_exists('code', $json) ? (int) $json['code'] : null;

        if ($code !== 0) {
            $msg = (string) ($json['message'] ?? 'unknown');
            throw new MarketException(
                "{$contextLabel}: {$msg}",
                $json,
                $code !== null && $code >= 400 ? $code : 200,
                // ⚠️ **fromEnvelope = true** —— 这条 401/403 是**市场自己说的**（会话过期），与「网关层 401」区分开（宿主据此决定：提示重登 vs 判市场不可用）。
                fromEnvelope: true,
            );
        }

        return $json['data'] ?? null;
    }

    /**
     * 构造鉴权 headers —— **凭据只走请求头**（不塞 query / body，避免落进 access log）。
     * ⚠️ 两套凭据**互斥但可并存**：`X-Token` = 市场会话（后台登录市场账号）；`X-Api-Key` = 机器凭据（CLI `--apiKey=`）；服务端任一校验通过即认身份；**没有 `X-Uid`** —— token 本身就指向用户。
     */
    protected function authHeaders(?string $token = null, ?string $apiKey = null): array
    {
        $headers = [
            'Accept' => 'application/json',
            'X-Requested-With' => 'XMLHttpRequest',
        ];

        if ($apiKey !== null && $apiKey !== '') {
            $headers['X-Api-Key'] = $apiKey;
        }

        if ($token !== null && $token !== '') {
            $headers['X-Token'] = $token;
        }

        return $headers;
    }

    /** Laravel HTTP 客户端（Http facade 根实例，非新建）。 */
    protected function http(): HttpFactory
    {
        return Http::getFacadeRoot();
    }

    /**
     * CSRF：先 GET 一次拿 XSRF-TOKEN cookie，POST 时回送 —— Laravel web 中间件组对 POST/PUT/PATCH/DELETE 做 CSRF 校验，这里在 PHP 端模拟浏览器 axios withCredentials 的行为。
     */
    protected ?string $csrfToken = null;

    protected bool $csrfPrimed = false;

    /**
     * 缓存**构造时**的外层原始 host:port —— kernel->handle() 会把 app('request') 换成子请求，SERVER_PORT 还可能被 TrustProxies 改回 80。⚠️ 快照必须发生在**构造时**、第一次 isSameHost() 之前。
     */
    protected ?array $cachedCur = null;

    /** 构造时的请求根快照（构造期取，之后不变）。 */
    private ?string $capturedRoot = null;

    public function __construct(MarketConfig $config)
    {
        $this->config = $config;
        // 此刻 app('request') 一定是**外层真实请求** —— 没人会在构造 AddonMarketClient 的同时去跑 dispatchLocal()。
        try {
            if (app()->bound('request')) {
                $req = app('request');
                if ($req) {
                    // ⚠️ `root()` 不是 `getRoot()`：后者在 Symfony 7 已移除（抛异常被 catch 吞掉）→ 快照留 null → isSameHost() 恒 false → 每次都走真 cURL。
                    $this->capturedRoot = $req->root();
                    $this->cachedCur = [
                        'host' => (string) $req->getHost(),
                        'port' => (int) ($req->getPort() ?: ($req->getScheme() === 'https' ? 443 : 80)),
                        'scheme' => $req->getScheme() ?: 'http',
                    ];
                }
            }
        } catch (\Throwable $e) {
            // CLI / 无请求上下文：留给 getCachedCur() 兜底
        }
    }

    protected function getCachedCur(): string
    {
        if ($this->cachedCur !== null) {
            return $this->cachedCur['host'].':'.$this->cachedCur['port'];
        }
        // 还没快照到（构造时无请求上下文）→ 从当前 app('request') 兜底
        try {
            if (app()->bound('request')) {
                $req = app('request');
                if ($req) {
                    $this->cachedCur = [
                        'host' => (string) $req->getHost(),
                        'port' => (int) ($req->getPort() ?: ($req->getScheme() === 'https' ? 443 : 80)),
                        'scheme' => $req->getScheme() ?: 'http',
                    ];
                }
            }
        } catch (\Throwable $e) {
            return 'NO_REQUEST';
        }

        return $this->cachedCur
            ? $this->cachedCur['host'].':'.$this->cachedCur['port']
            : 'NO_REQUEST';
    }

    protected function primeCsrf(string $url): void
    {
        if ($this->csrfPrimed) {
            return;
        }

        try {
            // 同源：mock 端点已在 validateCsrfTokens(except) 跳过 CSRF，不需要 token；跨源：必须从远端拿 XSRF-TOKEN cookie
            if (! $this->isSameHost()) {
                $resp = $this->http()
                    ->withHeaders($this->authHeaders())
                    ->timeout($this->config->timeout)
                    ->post($url);

                $cookies = $resp->cookies();
                foreach ($cookies as $cookie) {
                    if ($cookie->getName() === 'XSRF-TOKEN') {
                        $this->csrfToken = $cookie->getValue();
                        break;
                    }
                }
            }
        } catch (\Throwable $e) {
            // 探针失败（404 / 500）不影响后续 —— 只是没有 CSRF token，POST 可能 419
            return;
        } finally {
            $this->csrfPrimed = true;
        }
    }

    /** 拿 XSRF-TOKEN 用的 probe URL —— 必须能响应（401 也算响应，能拿到 cookie）。 */
    protected function csrfProbeUrl(): string
    {
        return $this->config->baseUrl.'/user';
    }
}
