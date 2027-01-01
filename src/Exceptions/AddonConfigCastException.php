<?php

namespace LinkAdmin\AddonEngine\Exceptions;

use RuntimeException;

/**
 * 配置值类型转换失败。
 * ⚠️ 转换不了就抛，不兜底 —— 兜底（转成 0 / false / []）会让「填错了」和「填了 0」同结果：页面看着正常，业务算出来是错的且零报错。
 */
class AddonConfigCastException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $key = '',
        public readonly string $type = '',
        public readonly mixed $value = null,
    ) {
        parent::__construct($message);
    }
}
