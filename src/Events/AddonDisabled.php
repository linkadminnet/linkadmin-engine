<?php

namespace LinkAdmin\AddonEngine\Events;

/** 插件禁用事件。`php artisan addon:disable <name>` 写库后触发。 */
class AddonDisabled
{
    public function __construct(public string $name) {}
}
