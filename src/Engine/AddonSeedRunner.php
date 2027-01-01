<?php

namespace LinkAdmin\AddonEngine\Engine;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * 种子执行器 —— 扫 addon 的 `database/seeders/` 目录。⚠️ **演示种子默认不跑** —— 客户库里出现 `developer/123456` 这种弱密码账号。
 *
 * @see BaselineSeeder / DemoSeeder  种子标记接口
 */
class AddonSeedRunner
{
    /**
     * 扫 addon 的 seeders 目录，跑其中的**基线**种子。
     *
     * @param  string  $addonPath  addon 目录绝对路径（`addons/<name>`）
     * @param  string  $studlyName  addon 名的 StudlyCase（`Addons\<Studly>` 前缀用）
     * @param  callable|null  $log  可选回调，每条进度消息一个参数（CLI 用它 `$this->line()`）
     * @return array{ok:int, failed:array<int,string>}
     */
    public function run(string $addonPath, string $studlyName, ?callable $log = null): array
    {
        return $this->seedClasses($this->discover($addonPath, $studlyName, $log), $log);
    }

    /**
     * 跑 addon 的**演示（测试）数据**种子 —— ⚠️ 只有用户明确点了「导入测试数据」才会走到这里，默认不跑。
     *
     * @return array{ok:int, failed:array<int,string>, imported:array<int,string>}
     */
    public function runDemo(string $addonPath, string $studlyName, ?callable $log = null): array
    {
        $classes = array_map(
            static fn (array $s): string => $s['class'],
            $this->discoverDemo($addonPath, $studlyName, $log),
        );

        $result = $this->seedClasses($classes, $log);
        $result['imported'] = $result['ok'] > 0 ? $classes : [];

        return $result;
    }

    /**
     * 列出 addon 的**演示（测试）数据**种子 —— 不执行只报告；判定 = 没实现 `BaselineSeeder` 的种子（与基线互斥）。
     *
     * @return array<int,array{class:string, name:string, label:string, marked:bool}>
     */
    public function discoverDemo(string $addonPath, string $studlyName, ?callable $log = null): array
    {
        $dir = rtrim($addonPath, '/').'/database/seeders';
        if (! is_dir($dir)) {
            return [];
        }

        $files = glob($dir.'/*.php') ?: [];
        sort($files);

        $out = [];
        foreach ($files as $file) {
            $class = $this->classFromSeederFile($file, $studlyName);
            if ($class === null) {
                continue;
            }

            if (! $this->resolveSeederClass($file, $class, $studlyName, $log)) {
                continue;
            }

            if (! is_subclass_of($class, Seeder::class)) {
                continue;
            }

            // ⚠️ **基线优先** —— 既是基线又是演示（自相矛盾）时按基线处理
            if (in_array(BaselineSeeder::class, class_implements($class) ?: [], true)) {
                continue;
            }

            $marked = in_array(DemoSeeder::class, class_implements($class) ?: [], true);

            $out[] = [
                'class' => $class,
                'name' => basename($file, '.php'),
                'label' => $this->demoLabel($class),
                'marked' => $marked,
            ];
        }

        return $out;
    }

    /** 演示种子的**展示名** —— ① 种子自己声明（实现 `DemoSeeder` 且有 `public static function demoLabel(): string`）。 */
    public function demoLabel(string $class): string
    {
        if (method_exists($class, 'demoLabel')) {
            try {
                $label = $class::demoLabel();
                if (is_string($label) && $label !== '') {
                    return $label;
                }
            } catch (\Throwable $e) {
                Log::warning("[addon-seeders] {$class}::demoLabel() 抛错：".$e->getMessage());
            }
        }

        $base = basename(str_replace('\\', '/', $class));
        if (str_ends_with($base, 'Seeder')) {
            $base = substr($base, 0, -strlen('Seeder'));
        }

        return $base !== '' ? $base : $class;
    }

    /**
     * 扫 `addons/<name>/database/seeders/*.php`，挑出实现了 `BaselineSeeder` 的那些；FQCN 从**文件路径**推导，不靠 addon.json 声明。
     *
     * @return array<int,string> 基线种子 FQCN 列表（字母序）
     */
    protected function discover(string $addonPath, string $studlyName, ?callable $log = null): array
    {
        $dir = rtrim($addonPath, '/').'/database/seeders';
        if (! is_dir($dir)) {
            return [];
        }

        $files = glob($dir.'/*.php') ?: [];
        sort($files);   // 字母序 → 执行顺序确定（基线之间互不依赖）

        $out = [];
        foreach ($files as $file) {
            $class = $this->classFromSeederFile($file, $studlyName);
            if ($class === null) {
                continue;
            }

            if (! $this->resolveSeederClass($file, $class, $studlyName, $log)) {
                continue;
            }

            // 没实现标记接口 → 演示种子，不跑
            if (! in_array(BaselineSeeder::class, class_implements($class) ?: [], true)) {
                continue;
            }

            // 实现了标记但不是 Seeder 子类 → 契约用错了，跳过 + warn
            if (! is_subclass_of($class, Seeder::class)) {
                $this->log($log, "  → seeder must extend Illuminate\\Database\\Seeder, skipped: {$class}");
                Log::warning("[addon-seeders] {$studlyName} baseline seeder is not a Seeder: {$class}");

                continue;
            }

            $out[] = $class;
        }

        return $out;
    }

    /**
     * 让种子类**可加载** —— false 表示不是可用的种子；⚠️ require 失败（语法错 / 父类缺失）→ 跳过 + 记日志，不阻断。
     */
    protected function resolveSeederClass(string $file, string $class, string $studlyName, ?callable $log = null): bool
    {
        if (class_exists($class)) {
            return true;
        }

        try {
            require_once $file;
        } catch (\Throwable $e) {
            $this->log($log, "  → seeder file not loadable, skipped: {$class} — ".$e->getMessage());
            Log::warning("[addon-seeders] {$studlyName} seeder file not loadable: {$class} — ".$e->getMessage());

            return false;
        }

        if (! class_exists($class, false)) {
            $this->log($log, "  → seeder class not autoloadable, skipped: {$class}");
            Log::warning("[addon-seeders] {$studlyName} seeder class not autoloadable: {$class}");

            return false;
        }

        return true;
    }

    /**
     * 真正执行一批种子。⚠️ 单个种子失败不阻断（只 warn + 记日志）—— 与「菜单同步失败不阻断」同策略。
     *
     * @param  array<int,string>  $classes  FQCN 列表
     * @return array{ok:int, failed:array<int,string>}
     */
    protected function seedClasses(array $classes, ?callable $log = null): array
    {
        $ok = 0;
        $failed = [];

        foreach ($classes as $class) {
            try {
                Artisan::call('db:seed', [
                    '--class' => $class,
                    '--force' => true,
                ], new BufferedOutput);

                $ok++;
                $this->log($log, "  → seeded {$class}");
            } catch (\Throwable $e) {
                // ⚠️ 不阻断安装：基线数据可以事后手工补跑
                $failed[] = $class;
                $this->log($log, "  → seeder failed (ignored): {$class} — ".$e->getMessage());
                Log::warning("[addon-seeders] seeder failed: {$class} — ".$e->getMessage());
            }
        }

        return ['ok' => $ok, 'failed' => $failed];
    }

    /** 从 seeder 文件路径推 FQCN：`addons/<name>/database/seeders/X.php` → `Addons\<Studly>\Database\Seeders\<X>`。 */
    protected function classFromSeederFile(string $file, string $studlyName): ?string
    {
        $base = basename($file, '.php');
        if ($base === '') {
            return null;
        }

        return "Addons\\{$studlyName}\\Database\\Seeders\\{$base}";
    }

    private function log(?callable $log, string $message): void
    {
        if ($log !== null) {
            $log($message);
        }
    }
}
