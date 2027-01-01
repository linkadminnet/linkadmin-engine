<?php

namespace LinkAdmin\AddonEngine\Contracts;

/**
 * 编辑器注册器 —— 把「编辑器插件」交给宿主的编辑器注册表。
 * ⚠️ 编辑器身份判据 = addon.json 的 `exclusive_groups` 含 `editor`。
 */
interface AddonEditorRegistrar
{
    /**
     * @param  string  $addonName  插件名（= 编辑器名 = adapter 的注册键）
     * @param  array  $assets  addon.json `assets` 段的原始数组（css_files / js_libs / js_files）
     */
    public function register(string $addonName, array $assets): void;
}
