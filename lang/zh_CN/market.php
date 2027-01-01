<?php

/**
 * 引擎 —— 插件市场命令（marketplace install / upgrade）的文案。
 * ⚠️ **占位符用 Laravel 约定 `:name`**（小写，与传入数组的键一致）—— key 与译文的**占位符集合必须完全一致**。
 */
return [
    // ── addon:marketplace-install ──
    'Installing addon [:name] from the marketplace: :url' => '从插件市场安装插件「:name」：:url',
    'Installation failed: :msg' => '安装失败：:msg',
    'Market error: :msg' => '市场错误：:msg',
    'Market configuration error: :msg' => '市场配置错误：:msg',
    'Addon [:name]@:version installed (source: :source)' => '插件「:name」:version 安装完成（来源：:source）',
    'Missing dependency addons: :list (the CLI does not install dependencies automatically, please install them yourself)' => '缺少依赖插件：:list（CLI 不自动装依赖，请自行补齐）',
    'An API key is required to install plugins from the command line (use --apiKey=<key>, or set ADDON_MARKET_API_KEY in .env; password-free installs are only available for the installation wizard)' => '命令行安装插件必须提供 API Key（用 --apiKey=<key>，或在 .env 里配 ADDON_MARKET_API_KEY；免密安装仅保留给安装向导）',

    // ── addon:marketplace-upgrade ──
    'Failed to fetch the marketplace addon list: :msg' => '拉取市场插件列表失败：:msg',
    'Failed to fetch the marketplace addon info: :msg' => '拉取市场插件信息失败：:msg',
    'The marketplace does not have addon [:name] — use --to=<version> to specify the target version' => '市场里没有插件「:name」，请用 --to=<版本> 指定目标版本',
    'Latest marketplace version: :version' => '市场最新版本：:version',
    'Upgrade failed: :msg' => '升级失败：:msg',
    'Addon [:name] upgraded from :from to :to' => '插件「:name」已从 :from 升级到 :to',
    'An API key is required to upgrade plugins from the command line (use --apiKey=<key>, or set ADDON_MARKET_API_KEY in .env; password-free installs are only available for the installation wizard)' => '命令行升级插件必须提供 API Key（用 --apiKey=<key>，或在 .env 里配 ADDON_MARKET_API_KEY；免密安装仅保留给安装向导）',

];
