<?php

namespace LinkAdmin\AddonEngine\Engine;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * 插件骨架模板的发现 / 渲染器。⚠️ 模板只覆盖「独立型」插件（不依附任何其它插件在场）⇒ 生成的 `addon.json` 的 `requires` 恒为空。
 */
final class AddonTemplateRenderer
{
    /** 模板根目录（相对引擎包根）。 */
    public const STUB_DIR = 'stubs/addon';

    /** 分层模板目录前缀 —— 以 `_` 开头的目录是「层」，不是可选模板。 */
    public const LAYER_PREFIX = '_';

    /** 模板元信息文件名（每个模板目录一个：标题 / 摘要 / 继承的层）。 */
    public const META_FILE = 'template.json';

    /** 产物文件后缀 —— 只有带这个后缀的模板文件会被复制。 */
    public const STUB_SUFFIX = '.stub';

    public static function packageRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function stubRoot(): string
    {
        return self::packageRoot().'/'.self::STUB_DIR;
    }

    /**
     * 列出可选模板（跳过 `_` 开头的层目录）。⚠️ 元信息坏了也要列得出来 —— 真正的拦截在 `template()`（用它生成时才抛）。
     *
     * @return array<string, array{title: string, summary: string, dir: string, extends: array<int, string>}>
     */
    public static function templates(): array
    {
        $root = self::stubRoot();

        if (! is_dir($root)) {
            return [];
        }

        $out = [];

        foreach ((array) scandir($root) as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with((string) $entry, self::LAYER_PREFIX)) {
                continue;
            }

            $dir = $root.'/'.$entry;

            if (! is_dir($dir)) {
                continue;
            }

            try {
                $meta = self::readMeta($dir);
            } catch (RuntimeException) {
                $meta = [];
            }

            $out[(string) $entry] = [
                'title' => (string) ($meta['title'] ?? $entry),
                'summary' => (string) ($meta['summary'] ?? ''),
                'dir' => $dir,
                'extends' => array_values((array) ($meta['extends'] ?? ['_base'])),
            ];
        }

        ksort($out);

        return $out;
    }

    /**
     * 取一个模板的元信息；模板不存在返回 null。⚠️ 元信息损坏在这里抛（不走 `templates()` 的容错路径）—— 用到一个坏模板必须炸，不能悄悄降级成残缺的插件。
     *
     * @return array{title: string, summary: string, dir: string, extends: array<int,string>}|null
     *
     * @throws RuntimeException
     */
    public static function template(string $name): ?array
    {
        $root = self::stubRoot();
        $dir = $root.'/'.$name;

        if (str_starts_with($name, self::LAYER_PREFIX) || ! is_dir($dir)) {
            return null;
        }

        $meta = self::readMeta($dir);

        return [
            'title' => (string) ($meta['title'] ?? $name),
            'summary' => (string) ($meta['summary'] ?? ''),
            'dir' => $dir,
            'extends' => array_values((array) ($meta['extends'] ?? ['_base'])),
        ];
    }

    /**
     * 渲染一个模板到目标目录。⚠️ 同名文件由靠后的层覆盖靠前的层 —— 层序 = 继承的层 → 模板自身 → 模板内子目录。
     *
     * @param  array<string, string>  $vars  占位符取值
     * @param  string  $targetDir  产物目录（绝对路径）
     * @param  bool  $force  目标已存在时是否覆盖
     * @param  array<int, string>  $exclude  排除规则（fnmatch 模式，匹配相对路径）
     * @return array<int, string> 相对目标目录的产物文件列表
     *
     * @throws RuntimeException 占位符缺失 / 目标已存在
     */
    public static function render(string $template, array $vars, string $targetDir, bool $force = false, array $exclude = []): array
    {
        $meta = self::template($template);

        if ($meta === null) {
            throw new RuntimeException("模板不存在: {$template}");
        }

        if (is_dir($targetDir) && ! $force && (array) scandir($targetDir) !== ['.', '..']) {
            throw new RuntimeException("目标目录已存在且非空: {$targetDir}");
        }

        $written = [];

        foreach (self::sourceMap($template) as $relPath => $sourcePath) {
            $outRel = self::replace(self::stripStubSuffix($relPath), $vars);

            if (self::excluded($outRel, $exclude)) {
                continue;
            }

            $outAbs = rtrim($targetDir, '/').'/'.$outRel;

            if (! is_dir(dirname($outAbs))) {
                mkdir(dirname($outAbs), 0755, true);
            }

            file_put_contents($outAbs, self::replace((string) file_get_contents($sourcePath), $vars));
            $written[] = $outRel;
        }

        sort($written);

        return $written;
    }

    /**
     * 相对路径是否命中排除规则。
     *
     * @param  array<int, string>  $exclude
     */
    private static function excluded(string $relPath, array $exclude): bool
    {
        foreach ($exclude as $pattern) {
            if (fnmatch($pattern, $relPath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 预览一个模板会产出哪些文件（不落盘）。
     *
     * @param  array<string, string>  $vars
     * @param  array<int, string>  $exclude  排除规则（fnmatch 模式，匹配相对路径）
     * @return array<int, string> 相对目标目录的产物文件列表
     */
    public static function preview(string $template, array $vars, array $exclude = []): array
    {
        $out = [];

        foreach (self::sourceMap($template) as $relPath => $sourcePath) {
            $outRel = self::replace(self::stripStubSuffix($relPath), $vars);

            if (self::excluded($outRel, $exclude)) {
                continue;
            }

            $out[] = $outRel;
        }

        sort($out);

        return $out;
    }

    /**
     * 模板的源文件映射 —— 相对路径为键，值为源文件绝对路径（后层覆盖前层）。
     *
     * @return array<string, string>
     */
    public static function sourceMap(string $template): array
    {
        $meta = self::template($template);

        if ($meta === null) {
            return [];
        }

        // 层序：继承的层 → 模板自身（模板自身优先级最高）
        $layers = [];

        foreach ($meta['extends'] as $layer) {
            $dir = self::stubRoot().'/'.ltrim((string) $layer, '/');

            if (is_dir($dir)) {
                $layers[] = $dir;
            }
        }

        $layers[] = $meta['dir'];

        return self::collectFiles($layers);
    }

    /**
     * 收集各层的模板文件 —— 相对路径为键（后层覆盖前层）。
     *
     * @param  array<int, string>  $layerDirs
     * @return array<string, string>
     */
    private static function collectFiles(array $layerDirs): array
    {
        $files = [];

        foreach ($layerDirs as $dir) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($it as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $rel = ltrim(substr($file->getPathname(), strlen($dir)), '/');

                // ⚠️ 只有 `.stub` 文件进产物 —— 目录里的 README / 元信息文件是模板自身的说明，不进产物。
                if (! str_ends_with($rel, self::STUB_SUFFIX)) {
                    continue;
                }

                $files[$rel] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * 读模板的元信息文件。⚠️ 缺失或损坏都直接抛 —— 静默回落成「只有 `_base`」会产出残缺的插件，而命令还报「生成成功」。
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException
     */
    private static function readMeta(string $dir): array
    {
        $file = $dir.'/'.self::META_FILE;

        if (! is_file($file)) {
            throw new RuntimeException('模板缺少 '.self::META_FILE.": {$dir}");
        }

        $data = json_decode((string) file_get_contents($file), true);

        if (! is_array($data)) {
            throw new RuntimeException('模板的 '.self::META_FILE." 不是合法 JSON: {$file}");
        }

        return $data;
    }

    private static function stripStubSuffix(string $path): string
    {
        return str_ends_with($path, self::STUB_SUFFIX)
            ? substr($path, 0, -strlen(self::STUB_SUFFIX))
            : $path;
    }

    /**
     * 替换 `{{ key }}` 占位符。⚠️ 未知占位符直接抛异常（fail loud）—— 留着 `{{ foo }}` 在产物里等于埋雷。
     *
     * @param  array<string, string>  $vars
     *
     * @throws RuntimeException
     */
    public static function replace(string $text, array $vars): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            function (array $m) use ($vars): string {
                $key = $m[1];

                if (! array_key_exists($key, $vars)) {
                    throw new RuntimeException("模板占位符未定义: {{ {$key} }}");
                }

                return (string) $vars[$key];
            },
            $text
        );
    }
}
