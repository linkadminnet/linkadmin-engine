<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Support\Facades\Route;

/** 把 addon 的 routes 文件包进 middleware / prefix / name 组；⚠️ 空 prefix / name 要跳过对应 group，否则 URL 会拼上空串。 */
class AddonLoader
{
    /** @param  string|array  $middleware  addon 路由要挂的中间件 */
    public static function load(
        string $file,
        string|array $middleware,
        string $prefix,
        string $name,
    ): void {
        if (! is_file($file)) {
            return;
        }

        $router = Route::middleware($middleware);
        if ($prefix !== '') {
            $router = $router->prefix($prefix);
        }
        if ($name !== '') {
            $router = $router->name($name);
        }
        $router->group(function () use ($file) {
            require $file;
        });
    }
}
