<?php

namespace LinkAdmin\AddonEngine\Events;

/**
 * 插件安装事件。`php artisan addon:install <name>` 完成 migrations + menu sync + 写 status=0 后触发。
 * 与 AddonEnabled 的区别：install 仅代表代码已注册到系统，不代表已启用。
 */
class AddonInstalled
{
    public function __construct(
        public string $name,
        public string $version,
    ) {}
}
