<?php

namespace LinkAdmin\AddonEngine\Exceptions;

use RuntimeException;

/** 插件卸载阶段异常。stage: guard / disable / fs / db。 */
class AddonUninstallException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $stage = 'unknown',
    ) {
        parent::__construct($message);
    }
}
