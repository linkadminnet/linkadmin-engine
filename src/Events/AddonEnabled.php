<?php

namespace LinkAdmin\AddonEngine\Events;

/** 插件启用事件 —— `php artisan addon:enable <name>` 写库后触发；监听器可注入初始配置 / 级联初始化 / 预热脚本。 */
class AddonEnabled
{
    public function __construct(
        public string $name,
        public string $version,
    ) {}
}
