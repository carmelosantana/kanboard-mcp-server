<?php

namespace Kanboard\Plugin\McpLive;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Plugin\Base;
use RuntimeException;

/** A provider that uses every part of the 0.7.0 contract. Test/e2e/mcp.sh mounts it into a throwaway Kanboard. */
class Plugin extends Base
{
    public function initialize()
    {
    }

    public function isMcpToolEnabled(string $tool): bool
    {
        return $tool !== 'mcplive_hidden';
    }

    public function getMcpHandlers(): array
    {
        return [
            'echo' => static fn (array $args): array => $args,
            'day' => static fn (): array => ['day' => date('Y-m-d', gmmktime(23, 30, 0, 12, 18, 2026))],
            'fail' => static fn (array $args): never => throw match ($args['how']) {
                'invalid' => new InvalidArgumentException('the profile does not exist'),
                'denied' => new AccessDeniedException('owned by someone else'),
                'crash' => new RuntimeException('private detail'),
            },
            'removeItem' => function (array $args): array {
                $this->configModel->save(['mcplive_removed' => (string) $args['item_id']]);
                return ['removed' => $args['item_id']];
            },
            'state' => fn (): array => [
                'removed' => $this->fresh('mcplive_removed'),
                'run' => $this->fresh('mcplive_run'),
            ],
            'startRun' => function (): array {
                $this->container['mcpServerAfterResponse'](static function (): void {
                    throw new RuntimeException('private detail');
                });
                $this->container['mcpServerAfterResponse'](function (): void {
                    sleep(2);
                    $this->configModel->save(['mcplive_run' => 'done by ' . $this->userSession->getUsername()]);
                });
                return ['run_id' => 1];
            },
        ];
    }

    private function fresh(string $name): ?string
    {
        $value = $this->db->table('settings')->eq('option', $name)->findOneColumn('value');
        return $value === false ? null : $value;
    }

    public function getPluginName()
    {
        return 'McpLive';
    }

    public function getPluginVersion()
    {
        return '1.0.0';
    }
}
