<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use Closure;

final readonly class FoldSpec
{
    /**
     * Each action gives its procedure or handler, required and optional argument names,
     * and a map from tool argument names to their destination parameter names.
     *
     * @param array<string, array{string|Closure(array, CallContext): mixed, list<string>, list<string>, array<string, string>}> $actions
     * @param array<string, array<string, mixed>> $argumentSchemas
     * @param array<string, bool> $annotations
     * @param list<string> $profiles
     * @param bool $readTokens a provider tool that read-only tokens may call
     * @param ?string $confirm the argument whose value a destructive tool's caller must repeat as `confirm`
     * @param ?string $title words for clients that do not split a snake_case name when they search
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $actions,
        public array $argumentSchemas = [],
        public array $annotations = [],
        public array $profiles = ['full'],
        public bool $readTokens = false,
        public ?string $confirm = null,
        public ?string $title = null,
    ) {}

    public function inputSchema(): array
    {
        $properties = [
            'action' => [
                'type' => 'string',
                'enum' => array_keys($this->actions),
                'description' => 'Action to run',
            ],
        ];
        $usage = [];
        foreach ($this->actions as $action => [, $required, $optional]) {
            foreach ($required as $argument) {
                $usage[$argument][] = "$action (required)";
            }
            foreach ($optional as $argument) {
                $usage[$argument][] = "$action (optional)";
            }
        }
        foreach ($usage as $argument => $actions) {
            $schema = $this->argumentSchemas[$argument] ?? [];
            $description = $schema['description'] ?? '';
            $schema['description'] = trim($description . ' Used by ' . implode(', ', $actions) . '.');
            $properties[$argument] = $schema;
        }

        $required = ['action'];
        if ($this->confirm !== null) {
            $properties['confirm'] = ['type' => 'string', 'description' => "Repeat the value of $this->confirm to confirm."];
            $required[] = 'confirm';
        }

        return ['type' => 'object', 'properties' => $properties, 'required' => $required];
    }
}
