<?php

namespace LinkAdmin\AddonEngine\Events;

/**
 * 缓存清除完成事件。⚠️ 派发点在缓存真清完之后；清失败（抛异常）时不派发 —— 否则插件会拿旧缓存重建出一份新的。两条清理路径的命令集合故意不同（引擎走 `optimize:clear`，后台按钮逐条跑），`$commands` 带上实际跑过哪些命令。
 */
class CacheCleared
{
    /**
     * @param  string  $source  触发源：'install' / 'enable' / 'disable' / 'uninstall'（引擎命令）· 'admin'（后台清缓存按钮）
     * @param  string|null  $addon  关联插件名（引擎命令路径 = 插件名；后台按钮路径 = null）
     * @param  array<int,string>  $commands  实际执行过的 artisan 命令
     */
    public function __construct(
        public string $source,
        public ?string $addon = null,
        public array $commands = [],
    ) {}
}
