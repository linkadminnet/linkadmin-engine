<?php

namespace LinkAdmin\AddonEngine\Events;

/** 插件卸载事件 —— `php artisan addon:uninstall <name>` 删菜单 + 软删后触发；监听器可清临时文件 / 通知依赖插件 / 写审计日志。 */
class AddonUninstalled
{
    public function __construct(public string $name) {}
}
