<?php

namespace LinkAdmin\AddonEngine\Contracts;

/** 菜单派生缓存清理器 —— 插件的菜单 / 权限变更后，宿主侧可能缓存了「按用户展开的菜单树」，引擎负责在变更后通知宿主清一次。 */
interface AddonMenuCache
{
    /** 菜单 / 权限变更后清掉派生缓存。 */
    public function flush(): void;
}
