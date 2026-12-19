<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Mcp;

use Closure;
use Kanboard\Model\TaskModel;
use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Server;
use McpServerVendor\PHPAgents\Mcp\Server\Tool;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use PicoDb\Table;
use Pimple\Container;

/** Local dispatch only. The HTTP registry, token and current user session never participate. */
final class BosunProfile
{
    private readonly Server $server;

    public function __construct(private readonly Container $container)
    {
        $registry = new ToolRegistry();
        $registry->add(self::readTool(
            'whoami', 'Show the assignment and its read scope.', [],
            static fn (array $args, CallContext $ctx): array => $ctx->user,
        ));
        $registry->add(self::readTool(
            'search_tasks', 'Page through open tasks in ascending ID order.', [
                'after' => ['type' => 'integer', 'minimum' => 0],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ],
            function (array $args, CallContext $ctx): array {
                $tasks = $this->tasks($ctx)->eq('is_active', TaskModel::STATUS_OPEN)
                    ->gt('id', $args['after'])->asc('id')->limit($args['limit'])->findAll();
                return ['tasks' => array_map(self::row(...), $tasks)];
            },
        ));
        $registry->add(self::readTool(
            'get_task', 'Read the current task status in the assigned project.', [
                'task_id' => ['type' => 'integer', 'minimum' => 1],
            ],
            function (array $args, CallContext $ctx): array {
                $task = $this->tasks($ctx)->eq('id', $args['task_id'])->findOne();
                return ['task' => $task ? self::row($task) : null];
            },
        ));
        $this->server = new Server($registry);
    }

    private function tasks(CallContext $ctx): Table
    {
        return $this->container['db']->table(TaskModel::TABLE)
            ->eq('project_id', $ctx->user['project_id'])
            ->columns('id', 'project_id', 'title', 'date_due', 'is_active');
    }

    private static function row(array $task): array
    {
        return [
            'id' => (int) $task['id'],
            'project_id' => (int) $task['project_id'],
            'title' => (string) $task['title'],
            'date_due' => (int) $task['date_due'],
            'is_active' => (int) $task['is_active'],
        ];
    }

    private static function readTool(string $name, string $description, array $properties, Closure $handler): Tool
    {
        return new Tool(
            $name,
            $description,
            [
                'type' => 'object', 'properties' => $properties ?: new \stdClass(),
                'required' => array_keys($properties), 'additionalProperties' => false,
            ],
            static function (array $args, CallContext $ctx) use ($properties, $handler): array {
                // The vendored schema validator checks required keys but ignores additionalProperties.
                if (array_diff_key($args, $properties)) {
                    throw new ToolError('Invalid arguments');
                }
                return $handler($args, $ctx);
            },
            outputSchema: ['type' => 'object'],
            annotations: ['readOnlyHint' => true, 'destructiveHint' => false],
            profiles: ['bosun'],
        );
    }

    public function listTools(int $assignmentId, int $generation): array
    {
        $response = $this->server->dispatch([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        ], $this->context($assignmentId, $generation));
        return $response['result']['tools'] ?? throw new ToolError('Bosun tool discovery failed');
    }

    public function call(int $assignmentId, int $generation, string $tool, array $args): array
    {
        $context = $this->context($assignmentId, $generation);
        // The local contract only takes PHP integers. JSON Schema also admits integral floats.
        if (!array_all($args, static fn (mixed $value): bool => is_int($value))) {
            throw new ToolError('Bosun tool call failed');
        }
        $response = $this->server->dispatch([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => (object) $args],
        ], $context);
        if (($response['result']['isError'] ?? true) !== false) {
            throw new ToolError('Bosun tool call failed');
        }
        $output = $response['result']['structuredContent'];
        return $tool === 'get_task' ? ($output['task'] ?? []) : $output;
    }

    private function context(int $assignmentId, int $generation): CallContext
    {
        $grant = ($this->container['bosun'] ?? null)?->authorize($assignmentId, $generation);
        if (($grant['kind'] ?? null) !== 'bosun') {
            throw new ToolError('Access denied');
        }
        $identity = [];
        foreach (['owner_id', 'agent_id', 'project_id'] as $field) {
            if (!is_int($grant[$field] ?? null) || $grant[$field] <= 0) {
                throw new ToolError('Access denied');
            }
            $identity[$field] = $grant[$field];
        }
        return new CallContext($identity + ['kind' => 'bosun', 'scope' => 'read'], 'bosun');
    }
}
