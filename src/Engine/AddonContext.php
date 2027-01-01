<?php

namespace LinkAdmin\AddonEngine\Engine;

use Closure;
use Illuminate\Http\Request;

/** addon 上下文中间件 —— ⚠️ 不能靠路由名反推归属：addon 可在 addon.json 的 routes 段覆盖路由名 / 前缀，只有中间件参数可靠。 */
class AddonContext
{
    public const ATTR_NAME = 'addon:name';

    /** request attribute：area（admin / web / api） */
    public const ATTR_AREA = 'addon:area';

    public function handle(Request $request, Closure $next, string $name = '', string $area = ''): mixed
    {
        if ($name !== '') {
            $request->attributes->set(self::ATTR_NAME, $name);
        }
        if ($area !== '') {
            $request->attributes->set(self::ATTR_AREA, $area);
        }

        return $next($request);
    }
}
