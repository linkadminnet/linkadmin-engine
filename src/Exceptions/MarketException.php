<?php

namespace LinkAdmin\AddonEngine\Exceptions;

use RuntimeException;

/**
 * 插件市场通用异常（鉴权 / 网络 / 协议错误）。触发：网络失败、HTTP 非 2xx、响应非 JSON、响应不符合 `{code,msg,data}`、鉴权相关。
 */
class MarketException extends RuntimeException
{
    /**
     * @param  bool  $fromEnvelope  true = 市场端返回的 `{code:401/403}` 信封（会话过期）；false = HTTP 层拦截（网关 / WAF / 鉴权代理，市场不可用）
     *
     * ⚠️ 必须区分：市场挂鉴权代理或维护模式时也返 401/403，一律当「会话过期」→ 弹登录框 + 清空插件列表，用户既登不上又点不到本地插件。
     */
    public function __construct(
        string $message,
        public readonly mixed $response = null,
        public readonly ?int $httpStatus = null,
        public readonly bool $fromEnvelope = false,
    ) {
        parent::__construct($message, $httpStatus ?? 0);
    }
}
