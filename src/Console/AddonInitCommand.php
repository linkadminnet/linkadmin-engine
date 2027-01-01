<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Engine\AddonManifest;
use LinkAdmin\AddonEngine\Engine\AddonTemplateChecker;
use LinkAdmin\AddonEngine\Engine\AddonTemplateRenderer;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * ⚠️ 模板只覆盖「独立型」插件 —— 装上就自成一体，不依附任何其它插件在场；生成的 `addon.json` 的 `requires` 恒为空。
 * ⚠️ 落盘前先在临时目录自检 —— 自检不过就删掉临时目录并报错，绝不留下半成品。
 */
#[AsCommand(name: 'addon:init')]
class AddonInitCommand extends Command
{
    /** 带子选项的模板组 —— `<组名>-<子项>` 才是真正的模板目录名。 */
    private const GROUPS = [
        'capability' => ['option' => 'kind', 'values' => ['editor', 'storage', 'sms']],
        'spa' => ['option' => 'frontend', 'values' => ['vue3', 'uniapp']],
    ];

    protected $signature = 'addon:init
        {name? : 插件名（kebab-case，如 my-plugin）}
        {--template= : 模板名（--list 看清单；默认 blank）}
        {--kind= : capability 模板的种类（editor|storage|sms）}
        {--frontend= : spa 模板的前端工程（vue3|uniapp）}
        {--title= : 中文标题（默认由插件名生成）}
        {--description= : 插件描述}
        {--author= : 作者}
        {--addon-version=0.1.0 : 版本号}
        {--path= : 产物目录（默认 addons/<name>）}
        {--area=portal : 自定义端的标识（custom-guard 模板用）}
        {--no-migration : 不生成建表迁移}
        {--no-config : 不生成 config.php}
        {--no-rbac : 不生成 rbac.php}
        {--force : 目标目录已存在时覆盖}
        {--dry-run : 只打印将要生成的文件，不落盘}
        {--list : 列出可用模板}';

    protected $description = 'Generate a plugin skeleton from a template (admin / web / api / multi / custom-guard / sdk / capability / spa)';

    public function handle(AddonManager $manager): int
    {
        if ($this->option('list')) {
            return $this->listTemplates();
        }

        $name = (string) $this->argument('name');

        // ⚠️ **没给参数就引导** —— 别让用户去翻文档才知道有哪些模板。
        if ($name === '') {
            if (! $this->input->isInteractive()) {
                $this->line(__('linkadmin-engine::addon.Usage: php artisan addon:init <name> [--template=<tpl>] [--kind=<k>] [--frontend=<f>]', []));
                $this->newLine();

                return $this->listTemplates();
            }

            $answers = $this->guide();

            if ($answers === null) {
                return self::FAILURE;
            }

            $name = $answers['name'];
            $this->input->setOption('template', $answers['template']);
            $this->input->setOption('title', $answers['title']);
            $this->input->setOption('author', $answers['author']);
            $this->input->setOption('description', $answers['description']);
        }

        if (! $this->isUsableName($name)) {
            $this->error(__('linkadmin-engine::addon.Invalid plugin name: :name (lowercase letters / digits / dashes only; must start with a letter and must not be a PHP reserved word)', [
                'name' => $name,
            ]));

            return self::FAILURE;
        }

        // ⚠️ 自定义端的标识会变成**命名空间段**（`Addons\Foo\Portal\…`）—— 保留字同样不行。
        $area = (string) ($this->option('area') ?: 'portal');

        if (! $this->isUsableArea($area)) {
            $this->error(__('linkadmin-engine::addon.Invalid area identifier: :area (it becomes a namespace segment — no digits at the front, no PHP reserved words)', [
                'area' => $area,
            ]));

            return self::FAILURE;
        }

        try {
            $template = $this->resolveTemplate();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($template === null) {
            return self::FAILURE;
        }

        $target = $this->resolveTarget($manager, $name);
        $vars = $this->buildVars($name);

        if ($this->option('dry-run')) {
            $this->info(__('linkadmin-engine::addon.Files that would be generated under :path', ['path' => $target]));

            foreach (AddonTemplateRenderer::preview($template, $vars, $this->buildExcludes()) as $file) {
                $this->line('  '.$file);
            }

            return self::SUCCESS;
        }

        if (is_dir($target) && ! $this->option('force') && (array) scandir($target) !== ['.', '..']) {
            $this->error(__('linkadmin-engine::addon.Target directory already exists and is not empty: :path (use --force to overwrite)', [
                'path' => $target,
            ]));

            return self::FAILURE;
        }

        // ⚠️ **先落临时目录、自检通过再就位** —— 不留半成品。
        $staging = $target.'.init-tmp-'.substr((string) bin2hex(random_bytes(4)), 0, 8);

        try {
            $written = AddonTemplateRenderer::render($template, $vars, $staging, true, $this->buildExcludes());
        } catch (\Throwable $e) {
            $this->removeDir($staging);
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $problems = AddonTemplateChecker::check($staging, $name, dirname($target), [$target]);

        if ($problems !== []) {
            $this->removeDir($staging);
            $this->error(__('linkadmin-engine::addon.Template self-check failed: :reason', [
                'reason' => implode('; ', $problems),
            ]));

            return self::FAILURE;
        }

        // ⚠️ `--force` 是「整个目录换掉」—— 旧内容先清空再就位。
        if (is_dir($target)) {
            $this->warn(__('linkadmin-engine::addon.Existing directory replaced: :path', ['path' => $target]));
        }

        $this->removeDir($target);

        if (! rename($staging, $target)) {
            $this->removeDir($staging);
            $this->error(__('linkadmin-engine::addon.Failed to move the generated files into place: :path', ['path' => $target]));

            return self::FAILURE;
        }

        $this->info(__('linkadmin-engine::addon.Plugin skeleton generated at :path', ['path' => $target]));
        $this->line(__('linkadmin-engine::addon.Generated files', []));
        $this->line('  '.implode("\n  ", $written));

        $this->newLine();
        $this->line(__('linkadmin-engine::addon.Next steps', []));
        $this->line('  1. php artisan addon:link '.$name);
        $this->line('  2. composer dump-autoload');
        $this->line('  3. php artisan addon:install '.$name.' && php artisan addon:enable '.$name);
        $this->line('     （想带示例数据：第 3 步加 --with-demo-data）');
        $this->line('  4. php artisan route:list | grep '.$name);

        return self::SUCCESS;
    }

    /**
     * PHP 保留字 —— 不能做类名 / 命名空间段。
     * ⚠️ 插件名会变成裸类名（模型就是 `{{ addon_studly }}` 本身）⇒ `final` 这种名字生成的模型类是 `class Final {}` —— 语法错误。
     */
    private const RESERVED_WORDS = [
        'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class', 'clone',
        'const', 'continue', 'declare', 'default', 'do', 'echo', 'else', 'elseif', 'empty',
        'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'enum', 'eval',
        'exit', 'extends', 'final', 'finally', 'fn', 'for', 'foreach', 'function', 'global',
        'goto', 'if', 'implements', 'include', 'include_once', 'instanceof', 'insteadof',
        'interface', 'isset', 'list', 'match', 'namespace', 'new', 'or', 'print', 'private',
        'protected', 'public', 'readonly', 'require', 'require_once', 'return', 'static',
        'switch', 'throw', 'trait', 'try', 'unset', 'use', 'var', 'while', 'xor', 'yield',
        'int', 'float', 'string', 'bool', 'void', 'iterable', 'object', 'mixed', 'never',
        'null', 'true', 'false', 'self', 'parent', 'die', 'goto',
    ];

    /**
     * ⚠️ 除了引擎的命名规则，还要看「类名」 —— 插件名会变成命名空间段与类名（`my-plugin` → `Addons\MyPlugin\Providers\MyPluginServiceProvider`），而 PHP 类名不能以数字开头、也不能是保留字 ⇒ `1plugin` / `final` 这种名字会生成一堆语法错误的文件。
     */
    protected function isUsableName(string $name): bool
    {
        if (! AddonManifest::isValidName($name)) {
            return false;
        }

        $studly = Str::studly($name);

        if (! preg_match('/^[A-Za-z]/', $studly)) {
            return false;
        }

        return ! in_array(strtolower($studly), self::RESERVED_WORDS, true);
    }

    /**
     * 自定义端的标识能不能用 —— 它会变成**命名空间段**（`Addons\Foo\Portal\…`）与目录名。
     */
    protected function isUsableArea(string $area): bool
    {
        $studly = Str::studly($area);

        if (! preg_match('/^[A-Za-z]/', $studly)) {
            return false;
        }

        return ! in_array(strtolower($studly), self::RESERVED_WORDS, true);
    }

    /**
     * 引导 —— 用户没给参数时一步步问。
     *
     * @return array{name: string, template: string, title: string, author: string, description: string}|null
     */
    protected function guide(): ?array
    {
        $this->info(__('linkadmin-engine::addon.Let us create a plugin — answer a few questions (Ctrl+C to abort).', []));

        // ① 名字
        $name = '';

        while ($name === '') {
            $raw = $this->ask(__('linkadmin-engine::addon.Plugin name (kebab-case, e.g. my-plugin)', []));

            // ⚠️ **null = 输入流到头了**（管道 / EOF / --no-interaction）—— 再问下去是死循环。
            if ($raw === null) {
                $this->error(__('linkadmin-engine::addon.Aborted.', []));
                $this->line(__('linkadmin-engine::addon.Usage: php artisan addon:init <name> [--template=<tpl>] [--kind=<k>] [--frontend=<f>]', []));

                return null;
            }

            $answer = trim((string) $raw);

            if ($answer === '') {
                continue;
            }

            if (! $this->isUsableName($answer)) {
                $this->error(__('linkadmin-engine::addon.Invalid plugin name: :name (lowercase letters / digits / dashes only; must start with a letter and must not be a PHP reserved word)', [
                    'name' => $answer,
                ]));

                continue;
            }

            $name = $answer;
        }

        // ② 模板（平铺列出 —— 比「先选组再选子项」少一轮）
        $labels = [];
        $map = [];

        foreach (AddonTemplateRenderer::templates() as $key => $meta) {
            $label = $key.' — '.$meta['title'];
            $labels[] = $label;
            $map[$label] = $key;
        }

        $picked = (string) $this->choice(__('linkadmin-engine::addon.Which template?', []), $labels, 0);
        $template = $map[$picked] ?? 'blank';

        // ③ 标题（默认由名字生成）
        $title = trim((string) $this->ask(
            __('linkadmin-engine::addon.Title', []),
            $this->defaultTitle($name)
        ));

        // ④ 作者 / 描述（可留空）
        $author = trim((string) $this->ask(__('linkadmin-engine::addon.Author (optional)', []), ''));
        $description = trim((string) $this->ask(__('linkadmin-engine::addon.Description (optional)', []), ''));

        return [
            'name' => $name,
            'template' => $template,
            'title' => $title,
            'author' => $author,
            'description' => $description,
        ];
    }

    /**
     * 解析模板名 —— `--kind` / `--frontend` 是分组模板的子选项。
     *
     * @throws \RuntimeException 选项非法
     */
    protected function resolveTemplate(): ?string
    {
        $template = (string) ($this->option('template') ?: 'blank');
        $kind = (string) ($this->option('kind') ?: '');
        $frontend = (string) ($this->option('frontend') ?: '');

        if ($kind !== '' && $frontend !== '') {
            throw new \RuntimeException(__('linkadmin-engine::addon.--kind and --frontend cannot be used together', []));
        }

        if ($kind !== '') {
            if (! in_array($kind, self::GROUPS['capability']['values'], true)) {
                throw new \RuntimeException(__('linkadmin-engine::addon.Unknown template kind: :kind (available: :list)', [
                    'kind' => $kind,
                    'list' => implode('|', self::GROUPS['capability']['values']),
                ]));
            }

            if ($template !== 'blank' && $template !== 'capability') {
                throw new \RuntimeException(__('linkadmin-engine::addon.--kind cannot be combined with --template=:template', [
                    'template' => $template,
                ]));
            }

            $template = 'capability-'.$kind;
        }

        if ($frontend !== '') {
            if (! in_array($frontend, self::GROUPS['spa']['values'], true)) {
                throw new \RuntimeException(__('linkadmin-engine::addon.Unknown frontend type: :frontend (available: :list)', [
                    'frontend' => $frontend,
                    'list' => implode('|', self::GROUPS['spa']['values']),
                ]));
            }

            if ($template !== 'blank' && $template !== 'spa') {
                throw new \RuntimeException(__('linkadmin-engine::addon.--frontend cannot be combined with --template=:template', [
                    'template' => $template,
                ]));
            }

            $template = 'spa-'.$frontend;
        }

        if (AddonTemplateRenderer::template($template) === null) {
            // ⚠️ **分组名要说清要带哪个子选项** —— 只报「模板不存在」等于让人自己猜。
            if (isset(self::GROUPS[$template])) {
                $this->error(__('linkadmin-engine::addon.Template :name needs a sub-option: --:option=:values', [
                    'name' => $template,
                    'option' => self::GROUPS[$template]['option'],
                    'values' => implode('|', self::GROUPS[$template]['values']),
                ]));
            } else {
                $this->error(__('linkadmin-engine::addon.Template does not exist: :name', ['name' => $template]));
            }

            return null;
        }

        return $template;
    }

    /**
     * 产物目录 —— 默认落在 `addons/<name>`（框架仓根下）。
     */
    protected function resolveTarget(AddonManager $manager, string $name): string
    {
        $path = (string) ($this->option('path') ?: '');

        if ($path !== '') {
            return rtrim($path, '/');
        }

        return $manager->path($name);
    }

    /**
     * @return array<string, string>
     */
    protected function buildVars(string $name): array
    {
        $studly = Str::studly($name);
        // ⚠️ Str::snake 不动连字符 —— 'demo-admin' 会原样留下 → 表名 / 目录名带横线就废了。
        $snake = str_replace('-', '_', Str::snake($name));
        $area = Str::kebab((string) ($this->option('area') ?: 'portal'));

        return [
            'addon' => $name,
            'addon_studly' => $studly,
            'addon_snake' => $snake,
            'addon_camel' => Str::camel($name),
            'addon_namespace' => 'Addons\\'.$studly,
            'addon_title' => (string) ($this->option('title') ?: $this->defaultTitle($name)),
            'addon_description' => (string) ($this->option('description') ?: ''),
            'addon_author' => (string) ($this->option('author') ?: ''),
            'addon_version' => (string) ($this->option('addon-version') ?: '0.1.0'),
            'addon_table' => $snake.'_items',
            // 自定义端（custom-guard 模板用）
            'addon_area' => $area,
            'addon_area_studly' => Str::studly($area),
            'addon_guard' => $snake.'_'.$area,
            'addon_env_prefix' => strtoupper($snake).'_'.strtoupper($area),
            // ⚠️ **不带端**的 env 前缀（sdk / capability 这类没有端的模板用）
            'addon_env' => strtoupper($snake),
            'addon_timestamp' => date('Y_m_d_His'),
            'addon_date' => date('Y_m_d'),
        ];
    }

    /**
     * 排除规则（相对路径的 fnmatch 模式）—— 对应 `--no-migration` / `--no-config` / `--no-rbac`。
     *
     * @return array<int, string>
     */
    protected function buildExcludes(): array
    {
        $exclude = [];

        if ($this->option('no-migration')) {
            $exclude[] = 'database/migrations/*';
            // ⚠️ 表都没有，种子必失败（表不存在）⇒ 一起排除
            $exclude[] = 'database/seeders/*';
        }

        if ($this->option('no-config')) {
            $exclude[] = 'config.php';
        }

        if ($this->option('no-rbac')) {
            $exclude[] = 'rbac.php';
        }

        return $exclude;
    }

    /** 插件名 → 默认中文标题（连字符拆词）。 */
    protected function defaultTitle(string $name): string
    {
        $parts = explode('-', $name);
        $parts = array_map(static fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)).mb_substr($p, 1), $parts);

        return implode('', $parts);
    }

    protected function listTemplates(): int
    {
        $rows = [];

        foreach (AddonTemplateRenderer::templates() as $name => $meta) {
            $label = $name;

            // 分组模板显示成「组名（子项）」，与命令行的 --kind / --frontend 对得上
            foreach (self::GROUPS as $group => $conf) {
                if (str_starts_with($name, $group.'-')) {
                    $sub = substr($name, strlen($group) + 1);
                    $label = $group.' ('.$conf['option'].'='.$sub.')';
                }
            }

            $rows[] = [$label, $meta['title'], $meta['summary']];
        }

        $this->table(['模板', '名称', '说明'], $rows);

        return self::SUCCESS;
    }

    /** 递归删目录。⚠️ 软链只 unlink 本身 —— 顺着删会把插件仓源码删掉。 */
    protected function removeDir(string $dir): void
    {
        if (is_link($dir)) {
            @unlink($dir);

            return;
        }
        if (! is_dir($dir)) {
            return;
        }

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($it as $file) {
            if ($file->isLink()) {
                @unlink($file->getPathname());

                continue;
            }
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }

        @rmdir($dir);
    }
}
