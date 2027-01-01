<?php

namespace LinkAdmin\AddonEngine\Console;

use Illuminate\Console\Command;
use LinkAdmin\AddonEngine\Service\AddonService;
use LinkAdmin\AddonEngine\Service\Deny;
use LinkAdmin\AddonEngine\Service\Mask;
use Symfony\Component\Console\Attribute\AsCommand;

/** ⚠️ 只读元数据，不实例化任何服务（避免命令本身触发副作用）。 */
#[AsCommand(name: 'ext:list')]
class ServiceListCommand extends Command
{
    protected $signature = 'ext:list {--key= : 只看某个服务}';

    protected $description = 'List replaceable services and active masks';

    public function handle(AddonService $addonService, Mask $mask, Deny $deny): int
    {
        $only = $this->option('key');
        $keys = $addonService->keys();

        if ($only !== null && $only !== '') {
            $keys = array_values(array_filter($keys, fn (string $k): bool => $k === $only || str_contains($k, (string) $only)));

            if ($keys === []) {
                $this->warn(__('linkadmin-engine::service.No service matches [:only].', [
                    'only' => $only,
                ]));
                $this->line(__('linkadmin-engine::service.Defined services: :list', [
                    'list' => $addonService->keys() === []
                        ? __('linkadmin-engine::service.(none)')
                        : implode(', ', $addonService->keys()),
                ]));

                return self::SUCCESS;
            }
        }

        $candidateCount = 0;
        $interceptCount = 0;
        $rows = [];

        foreach ($keys as $key) {
            $candidates = $addonService->candidates($key);
            $candidateCount += count($candidates);
            $interceptCount += count($addonService->interceptors($key));

            $winner = $candidates[0] ?? null;

            $rows[] = [
                $key,
                $winner['source'] ?? '-',
                ($winner['priority'] ?? null) === null ? __('linkadmin-engine::service.Default') : (string) $winner['priority'],
                (string) count($candidates),
                (string) count($addonService->interceptors($key)),
                (string) count($addonService->conflicts($key)),
                $winner['describe'] ?? '',
            ];
        }

        $this->info(__('linkadmin-engine::service.Services: :services · Candidates: :candidates · Interceptors: :interceptors · Disabled: :disabled · Revoked permissions: :denied · Conflicts: :conflicts', [
            'services' => count($keys),
            'candidates' => $candidateCount,
            'interceptors' => $interceptCount,
            'disabled' => $mask->count(),
            'denied' => $deny->count(),
            'conflicts' => count($addonService->allConflicts()),
        ]));

        if ($rows !== []) {
            $this->table(
                [
                    __('linkadmin-engine::service.Service'),
                    __('linkadmin-engine::service.Current provider'),
                    __('linkadmin-engine::service.Priority'),
                    __('linkadmin-engine::service.Candidates'),
                    __('linkadmin-engine::service.Interceptors'),
                    __('linkadmin-engine::service.Conflicts'),
                    __('linkadmin-engine::service.Description'),
                ],
                $rows,
            );
        } else {
            $this->line(__('linkadmin-engine::service.(No replaceable services yet)'));
        }

        $masks = $mask->all();
        if ($masks !== []) {
            $this->newLine();
            $this->line(__('linkadmin-engine::service.Disabled (nobody can access them):'));
            foreach ($masks as $target => $list) {
                foreach ($list as $m) {
                    $this->line(sprintf(
                        '  %-11s %-45s %s  %s',
                        $target,
                        $m['id'],
                        $m['source'] ?? '-',
                        $m['reason'] ?? '',
                    ));
                }
            }
        }

        $denied = $deny->all();
        if ($denied !== []) {
            $this->newLine();
            $this->line(__('linkadmin-engine::service.Revoked permissions (not even the super administrator can use them; the route is still there):'));
            foreach ($denied as $d) {
                $this->line(sprintf(
                    '  %-11s %-45s %s  %s',
                    'permission',
                    $d['id'],
                    $d['source'] ?? '-',
                    $d['reason'] ?? '',
                ));
            }
        }

        $conflicts = $addonService->allConflicts();
        if ($conflicts !== []) {
            $this->newLine();
            $this->warn(__('linkadmin-engine::service.Conflicts found: :count', [
                'count' => count($conflicts),
            ]));
            foreach ($conflicts as $c) {
                $this->line('  '.$c->describe());
            }
            $this->line('  → '.__('linkadmin-engine::service.When priorities are equal the later registration wins and the order depends on the plugin loading order; set priority explicitly to remove the ambiguity'));
        }

        return self::SUCCESS;
    }
}
