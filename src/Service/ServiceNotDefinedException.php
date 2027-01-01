<?php

namespace LinkAdmin\AddonEngine\Service;

/**
 * 服务未定义 —— 既没有默认实现，也没有任何 provide。
 * ⚠️ 这是**编程错误**（key 拼错 / 该定义的地方没定义）→ 直接抛，不静默返 null。
 */
class ServiceNotDefinedException extends \RuntimeException
{
    public static function forKey(string $key): self
    {
        return new self("服务 [{$key}] 未定义：既没有默认实现，也没有任何 provide");
    }
}
