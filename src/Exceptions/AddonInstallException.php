<?php

namespace LinkAdmin\AddonEngine\Exceptions;

use RuntimeException;
use Throwable;

/** 插件安装阶段异常（校验 / 落地 / migrate 失败）—— 失败时 lifecycle service 会清掉中间产物（staging / 已解压目录）。 */
class AddonInstallException extends RuntimeException
{
    /**
     * @param  string  $message  面向用户的中文原因
     * @param  string  $stage  失败阶段：extract / validate / migrate / fs / market / guard / compat / dependency / register
     * @param  mixed  $context  附加上下文（如市场返回的原始数据）
     * @param  Throwable|null  $previous  原始异常（保留 cause 链，便于排查）
     */
    public function __construct(
        string $message,
        public readonly string $stage = 'unknown',
        public readonly mixed $context = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
