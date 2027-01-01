<?php

namespace LinkAdmin\AddonEngine\Service;

/**
 * 可被**关掉**的目标类型。
 * ⚠️ **只认这两种** —— 它们的效果都是「**谁也访问不到**」。
 */
enum MaskTarget: string
{
    /** 菜单节点 —— 标识 = 规则名（`admin.addon.center.forum`） */
    case Menu = 'menu';

    /** 路由 —— 标识 = 路由名（`admin.addon.center.forum.index`） */
    case Route = 'route';
}
