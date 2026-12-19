<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools;

use McpServerVendor\PHPAgents\Mcp\Server\CallContext;
use McpServerVendor\PHPAgents\Mcp\Server\Tool;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;
use McpServerVendor\PHPAgents\Mcp\Server\ToolRegistry;
use ChatParts\Model\Part\TextPart;
use InvalidArgumentException;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\AgentChat\Model\AccessPolicy;
use Kanboard\Plugin\AgentChat\Model\InboxModel;
use Kanboard\Plugin\AgentChat\Model\LeaseModel;
use Kanboard\Plugin\AgentChat\Model\MessageModel;
use Kanboard\Plugin\AgentChat\Model\ParentSlotModel;
use Kanboard\Plugin\AgentChat\Model\ParticipantResolver;
use Kanboard\Plugin\AgentChat\Model\RoomModel;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use Kanboard\Plugin\McpServer\Mcp\Scrub;
use Pimple\Container;

/**
 * Chat and lease tools over AgentChat's models: send_message and read_inbox (hot), chat_read and chat_write
 * (grouped). They are registered only while AgentChat is loaded; without it McpServer serves everything else.
 */
final class Chat
{
    // Leases gained their project in schema 7, the newest change these tools rely on.
    private const SCHEMA_VERSION = 7;
    private const PREVIEW_CHARS = 200;

    public static function available(Container $container): bool
    {
        if (!class_exists(ParentSlotModel::class) || !class_exists(LeaseModel::class)) {
            return false;
        }
        if (isset($container['pluginLoader']) && !array_key_exists('AgentChat', $container['pluginLoader']->getPlugins())) {
            return false;
        }
        return (new SchemaHandler($container))->getSchemaVersion('AgentChat') >= self::SCHEMA_VERSION;
    }

    public static function register(ToolRegistry $registry, Container $container): void
    {
        if (!self::available($container)) {
            return;
        }

        self::hot($registry, 'send_message', 'Post a chat message in a project room (room "project:<id>") as yourself. Names in to are @mentioned, '
            . 'which rings those agents. An agent posts only from the session holding its parent slot (claim it '
            . 'with chat_write claim_project) and passes that session as sender_session. Your post in the room '
            . 'closes your open tasks there. At most 8,000 characters. Returns the message id and the agents it '
            . 'rang. To comment on a task, use create_comment.', [
            'room' => ['type' => 'string', 'description' => 'The project room, "project:<id>"'],
            'body' => ['type' => 'string', 'description' => 'Message text'],
            'to' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Usernames to @mention (and so ring), e.g. carmelo.claude.2'],
            'sender_session' => ['type' => 'string', 'description' => 'Your current chat ID. Required on every agent post in a project room: it must hold your parent slot.'],
        ], ['room', 'body'], static fn (array $args, CallContext $context): array => self::send($container, $args, $context));

        self::hot($registry, 'read_inbox', 'Read your unread chat messages from project rooms, due re-rings and open tasks; each carries its '
            . 'room. Project messages reach only the session holding your parent slot, so pass it as session. Marks '
            . 'the returned messages read unless ack is false. Answer with send_message in the same room. For older '
            . 'messages, use chat_read.', [
            'session' => ['type' => 'string', 'description' => 'Your current chat ID (the one holding your parent slot)'],
            'ack' => ['type' => 'boolean', 'description' => 'Mark the returned messages read (default true)'],
        ], [], static fn (array $args, CallContext $context): array => self::inbox($container, $args, $context));

        $schemas = [
            'room' => ['type' => 'string', 'description' => 'The project room, "project:<id>".'],
            'before' => ['type' => 'integer', 'description' => 'List messages older than this id (a previous page\'s next_before).'],
            'limit' => ['type' => 'integer', 'description' => 'How many previews (default 5, at most 20).'],
            'id' => ['type' => 'integer', 'description' => 'room: return this one message in full. release_paths: the lease id.'],
            'repo' => ['type' => 'string', 'description' => 'The repo\'s Git common dir (git rev-parse --path-format=absolute --git-common-dir), so every worktree shares one scope.'],
            'paths' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Repo-relative paths, folders or resource names; a folder covers everything below it.'],
            'ttl_s' => ['type' => 'integer', 'description' => 'Seconds until the lease lapses (default and cap 3600).'],
            'reason' => ['type' => 'string', 'description' => 'Why, e.g. the Kanboard ticket.'],
            'idempotency_key' => ['type' => 'string', 'description' => 'A retry with the same key and paths returns the same live lease. Omitted, it derives from the repo and paths.'],
            'project_id' => ['type' => 'integer', 'description' => 'The Kanboard project; its room is project:<id>. reserve_paths: the project the work is for (you need post rights there). leases: list only this project.'],
            'session' => ['type' => 'string', 'description' => 'Your current chat ID.'],
        ];

        $caller = new ProcedureCaller($container);
        Folded::register($registry, $caller, new FoldSpec(
            'chat_read',
            'Look back through the chat of a project room, or list the live path leases (files agents have '
                . 'reserved) in projects you can view. room returns the newest messages first as 200-character '
                . 'previews, 5 by default and 20 at most; page with before = next_before, or pass id for one '
                . 'message in full. For unread messages, use read_inbox.',
            [
                'room' => [static fn (array $args, CallContext $context): array => self::room($container, $args, $context), ['room'], ['before', 'limit', 'id'], []],
                'leases' => [static fn (array $args, CallContext $context): array => self::leases($container, $args, $context), [], ['project_id'], []],
            ],
            $schemas,
            profiles: ['full', 'admin'],
        ));

        Folded::register($registry, $caller, new FoldSpec(
            'chat_write',
            'Reserve paths in a repo so other agents know you are working there, release one of your leases, '
                . 'or claim your parent slot in a project so its chat room reaches this session. reserve_paths is '
                . 'advisory: at most 3600 s and 20 live leases each, and refused with the holders of overlapping '
                . 'leases in that project, or "held in another project". release_paths ends your own lease (admins: '
                . 'any lease). An agent needs claim_project before it can post with send_message.',
            [
                'reserve_paths' => [static fn (array $args, CallContext $context): array => self::reserve($container, $args, $context), ['project_id', 'repo', 'paths'], ['ttl_s', 'reason', 'idempotency_key'], []],
                'release_paths' => [static fn (array $args, CallContext $context): array => self::release($container, $args, $context), ['id'], [], []],
                'claim_project' => [static fn (array $args, CallContext $context): array => self::claim($container, $args, $context), ['project_id', 'session'], [], []],
            ],
            $schemas,
            profiles: ['full', 'admin'],
        ));
    }

    private static function hot(ToolRegistry $registry, string $name, string $description, array $properties, array $required, \Closure $handler): void
    {
        $schema = ['type' => 'object', 'properties' => $properties];
        if ($required !== []) {
            $schema['required'] = $required;
        }
        $registry->add(new Tool(
            $name,
            $description,
            $schema,
            static function (array $args, CallContext $context) use ($handler, $properties): mixed {
                if (isset($args['target_session']) || ($args['task'] ?? true) === false) {
                    throw new ToolError('AgentChat supports project rooms only. Use T3 for session delivery.', -32602);
                }
                return Scrub::secrets($handler(array_intersect_key($args, $properties), $context));
            },
            annotations: ['readOnlyHint' => false, 'destructiveHint' => false],
            profiles: ['core', 'full', 'admin'],
        ));
    }

    private static function send(Container $container, array $args, CallContext $context): array
    {
        $userId = self::userId($container, $context);
        $projectId = self::projectOf($args['room']);
        if (!(new AccessPolicy($container))->canPost($userId, $projectId)) {
            throw new ToolError('Access denied');
        }
        $body = $args['body'];
        if (strlen($body) > MessageModel::MAX_REQUEST_BYTES) {
            throw new ToolError('body is too long', -32602);
        }

        // AgentChat rings @mentions in the body, so each name in to that the body does not mention yet is prefixed.
        $mentioned = [];
        foreach ($args['to'] ?? [] as $name) {
            if (!is_string($name) || !preg_match('/^[A-Za-z0-9_.-]+$/D', $name)) {
                throw new ToolError('to must list usernames', -32602);
            }
            if (!preg_match('/(?<![\w.-])@' . preg_quote($name, '/') . '(?![\w-])/i', $body)) {
                $mentioned[] = '@' . $name;
            }
        }
        if ($mentioned !== []) {
            $body = implode(' ', array_unique($mentioned)) . ' ' . $body;
        }

        $participant = (new ParticipantResolver($container))->forUser($userId);
        $options = [];
        if ($participant->kind === 'agent') {
            // The parent-slot gate: MessageModel checks this session holds the agent's slot inside the save.
            $session = $args['sender_session'] ?? null;
            if (!is_string($session) || $session === '') {
                throw new ToolError("sender_session is required for an agent post in project:$projectId: pass the session holding your parent slot", -32602);
            }
            $options['sender_session'] = $session;
        }

        $room = (new RoomModel($container))->forProject($projectId);
        try {
            $saved = (new MessageModel($container))->createWithRings(
                (int) $room['id'],
                $participant,
                [new TextPart('t' . bin2hex(random_bytes(8)), $body)],
                $options,
            );
        } catch (InvalidArgumentException $error) {
            throw new ToolError($error->getMessage(), -32602, previous: $error);
        }

        // Rang user ids stay inside: Task 5's hints name them, never the message text.
        return ['id' => $saved['id'], 'room' => "project:$projectId", 'rang' => self::usernames($container, $saved['rang'])];
    }

    private static function inbox(Container $container, array $args, CallContext $context): array
    {
        $userId = self::userId($container, $context);
        $session = $args['session'] ?? '';
        if (!is_string($session)) {
            throw new ToolError('session must be a string', -32602);
        }
        try {
            $inbox = (new ParentSlotModel($container))->readInbox($userId, $session, ack: ($args['ack'] ?? true) !== false);
        } catch (InvalidArgumentException $error) {
            throw new ToolError($error->getMessage(), -32602, previous: $error);
        }
        $inbox['messages'] = array_map(static fn (array $message): array => array_replace($message, ['created_at' => self::iso($message['created_at'])]), $inbox['messages']);
        // Preserve the epoch value alongside the human-readable ISO timestamp.
        $inbox['open'] = array_map(static fn (array $open): array => $open + ['next_ring_at_iso' => self::iso((int) $open['next_ring_at'])], $inbox['open']);
        return $inbox;
    }

    private static function room(Container $container, array $args, CallContext $context): array
    {
        $userId = self::userId($container, $context);
        $room = $args['room'];
        $projectId = self::projectOf($room);
        if (!(new AccessPolicy($container))->canView($userId, $projectId)) {
            throw new ToolError('Access denied');
        }

        $inbox = new InboxModel($container);
        $id = (int) ($args['id'] ?? 0);
        if ($id > 0) {
            $rows = $inbox->readRoom($userId, $projectId, $id + 1, 1);
            if (count($rows) !== 1 || $rows[0]['id'] !== $id) {
                throw new ToolError("no message $id in $room");
            }
            return ['room' => $room] + array_replace($rows[0], ['created_at' => self::iso($rows[0]['created_at'])]);
        }

        $limit = (int) ($args['limit'] ?? 5);
        $limit = $limit < 1 ? 5 : min($limit, 20);
        $before = (int) ($args['before'] ?? 0);
        $rows = $inbox->readRoom($userId, $projectId, $before > 0 ? $before : null, $limit);
        $out = ['room' => $room, 'messages' => []];
        foreach (array_reverse($rows) as $row) {
            $chars = mb_strlen($row['body'], 'UTF-8');
            $out['messages'][] = [
                'id' => $row['id'],
                'from' => $row['from'],
                'created_at' => self::iso($row['created_at']),
                'preview' => $chars > self::PREVIEW_CHARS ? mb_substr($row['body'], 0, self::PREVIEW_CHARS, 'UTF-8') . '…' : $row['body'],
                'chars' => $chars,
            ];
        }
        if (count($rows) === $limit) {
            $out['next_before'] = $rows[0]['id'];
        }
        return $out;
    }

    private static function reserve(Container $container, array $args, CallContext $context): array
    {
        $userId = self::userId($container, $context);
        $projectId = (int) $args['project_id'];
        $repo = $args['repo'];
        $paths = $args['paths'];
        if (!is_string($repo) || !is_array($paths) || !array_is_list($paths)) {
            throw new ToolError('repo must be a string and paths a list', -32602);
        }
        $key = $args['idempotency_key'] ?? null;
        if ($key === null || $key === '') {
            // As the Go client did: the same reserve retried returns the same live lease.
            $sorted = $paths;
            sort($sorted, SORT_STRING);
            $key = 'paths-' . substr(hash('sha256', $projectId . "\0" . $repo . "\0" . implode("\0", array_map('strval', $sorted))), 0, 24);
        }
        if (!is_string($key) || strlen($key) > 200) {
            throw new ToolError('idempotency_key must be a string of 1-200 chars', -32602);
        }
        $reason = $args['reason'] ?? '';
        if (!is_string($reason) || strlen($reason) > 500) {
            throw new ToolError('reason must be a string of at most 500 chars', -32602);
        }

        try {
            $result = (new LeaseModel($container))->reserve(
                $userId, $projectId, $repo, $paths, (int) ($args['ttl_s'] ?? LeaseModel::DEFAULT_TTL), $reason, $key,
            );
        } catch (InvalidArgumentException $error) {
            throw new ToolError($error->getMessage(), -32602, previous: $error);
        }

        if (isset($result['error'])) {
            $detail = match (true) {
                ($result['holders'] ?? []) !== [] => ['holders' => array_map(self::lease(...), $result['holders']), 'held_elsewhere' => $result['held_elsewhere']],
                isset($result['lease']) => ['lease' => self::lease($result['lease'])],
                default => null,
            };
            // A holder in another project, an access refusal or the holder limit carry no detail.
            throw new ToolError($detail === null ? $result['error'] : $result['error'] . ' ' . json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        $out = ['lease' => self::lease($result['lease'])];
        if ($result['existing'] ?? false) {
            $out['existing'] = true;
        }
        return $out;
    }

    private static function leases(Container $container, array $args, CallContext $context): array
    {
        $projectId = isset($args['project_id']) ? (int) $args['project_id'] : null;
        return ['leases' => array_map(self::lease(...), (new LeaseModel($container))->listLive(self::userId($container, $context), $projectId))];
    }

    private static function release(Container $container, array $args, CallContext $context): array
    {
        $result = (new LeaseModel($container))->release(self::userId($container, $context), (int) $args['id']);
        if (isset($result['error'])) {
            throw new ToolError($result['error']);
        }
        return $result;
    }

    private static function claim(Container $container, array $args, CallContext $context): array
    {
        $userId = self::userId($container, $context);
        $projectId = (int) $args['project_id'];
        if (!(new AccessPolicy($container))->canView($userId, $projectId)) {
            throw new ToolError('Access denied');
        }
        try {
            $result = (new ParentSlotModel($container))->claim($projectId, $userId, (string) $args['session']);
        } catch (InvalidArgumentException $error) {
            throw new ToolError($error->getMessage(), -32602, previous: $error);
        }
        if (isset($result['error'])) {
            $parent = $result['parent'];
            throw new ToolError(sprintf(
                '%s by session %s (last seen %s). It frees once that session is idle for an hour, or a person switches it.',
                $result['error'], $parent['session'], self::iso($parent['last_seen']),
            ));
        }
        return $result;
    }

    private static function userId(Container $container, CallContext $context): int
    {
        if (!$container['userSession']->isLogged()) {
            throw new ToolError('not authenticated');
        }
        return (int) $context->user['id'];
    }

    private static function projectOf(mixed $room): int
    {
        if (!is_string($room) || !preg_match('/^project:([1-9][0-9]{0,9})$/D', $room, $match)) {
            throw new ToolError('room must be a project room, "project:<id>"', -32602);
        }
        $id = (int) $match[1];
        if ($id > 2147483647) {
            throw new ToolError('Access denied');
        }
        return $id;
    }

    private static function lease(array $lease): array
    {
        return array_replace($lease, ['created_at' => self::iso($lease['created_at']), 'expires_at' => self::iso($lease['expires_at'])]);
    }

    /** Unix seconds as the Node chat server wrote them: ISO 8601 UTC with milliseconds. */
    private static function iso(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', $time);
    }

    /** @param list<int> $ids */
    private static function usernames(Container $container, array $ids): array
    {
        $names = [];
        foreach ($ids as $id) {
            $user = $container['userModel']->getById($id);
            $names[] = $user['username'] ?? "user:$id";
        }
        return $names;
    }
}
