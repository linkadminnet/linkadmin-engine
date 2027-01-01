<?php

/**
 * 引擎 —— 插件市场命令（marketplace install / upgrade）的文案（英文站）。
 * ⚠️ **恒等包**：value 与 key 完全相同 —— 兼作「key 登记表」。
 */
return [
    'Installing addon [:name] from the marketplace: :url' => 'Installing addon [:name] from the marketplace: :url',
    'Installation failed: :msg' => 'Installation failed: :msg',
    'Market error: :msg' => 'Market error: :msg',
    'Market configuration error: :msg' => 'Market configuration error: :msg',
    'Addon [:name]@:version installed (source: :source)' => 'Addon [:name]@:version installed (source: :source)',
    'Missing dependency addons: :list (the CLI does not install dependencies automatically, please install them yourself)' => 'Missing dependency addons: :list (the CLI does not install dependencies automatically, please install them yourself)',
    'An API key is required to install plugins from the command line (use --apiKey=<key>, or set ADDON_MARKET_API_KEY in .env; password-free installs are only available for the installation wizard)' => 'An API key is required to install plugins from the command line (use --apiKey=<key>, or set ADDON_MARKET_API_KEY in .env; password-free installs are only available for the installation wizard)',
    'Failed to fetch the marketplace addon list: :msg' => 'Failed to fetch the marketplace addon list: :msg',
    'Failed to fetch the marketplace addon info: :msg' => 'Failed to fetch the marketplace addon info: :msg',
    'The marketplace does not have addon [:name] — use --to=<version> to specify the target version' => 'The marketplace does not have addon [:name] — use --to=<version> to specify the target version',
    'Latest marketplace version: :version' => 'Latest marketplace version: :version',
    'Upgrade failed: :msg' => 'Upgrade failed: :msg',
    'Addon [:name] upgraded from :from to :to' => 'Addon [:name] upgraded from :from to :to',
    'An API key is required to upgrade plugins from the command line (use --apiKey=<key>, or set ADDON_MARKET_API_KEY in .env; password-free installs are only available for the installation wizard)' => 'An API key is required to upgrade plugins from the command line (use --apiKey=<key>, or set ADDON_MARKET_API_KEY in .env; password-free installs are only available for the installation wizard)',
];
