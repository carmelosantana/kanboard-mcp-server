<?php

declare(strict_types=1);

namespace McpServerTests;

use Closure;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Exception\ResponseException;
use Kanboard\Core\Log\Logger;
use Kanboard\Plugin\McpServer\Mcp\ProcedureCaller;
use McpServerVendor\PHPAgents\Mcp\Server\ToolError;

require_once __DIR__ . '/ControllerTest.php';

/** The provider contract added in 0.7.0: read tokens, confirmed destructive tools, schemas, errors and opt-outs. */
final class ProviderContractTest extends McpRequestTestCase
{
    private Logger $logger;
    /** @var array<string, object> */
    private array $plugins = [];
    private array $directories = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['logger'] = $this->logger = KanboardFixture::recordingLogger();
        $this->container['pluginLoader'] = new class($this->plugins) {
            public function __construct(private array &$plugins)
            {
            }

            public function getPlugins(): array
            {
                return $this->plugins;
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            unlink($directory . '/mcp-tools.json');
            rmdir($directory);
        }
        parent::tearDown();
    }

    /** The manifests released before 0.7.0 list exactly what McpServer 0.6.1 listed (fixture recorded from it). */
    public function testReleasedManifestsListTheSameDefinitionsAs061(): void
    {
        $fixtures = __DIR__ . '/fixtures/manifests';
        $names = [];
        foreach (['Packet', 'Agents', 'Deploy', 'Primer', 'Herbarium'] as $plugin) {
            $json = file_get_contents("$fixtures/$plugin.json");
            $manifest = json_decode($json, flags: JSON_THROW_ON_ERROR);
            $handlers = [];
            foreach ($manifest->tools as $tool) {
                $names[] = $tool->name;
                foreach ($tool->actions as $action) {
                    if (isset($action->handler)) {
                        $handlers[$action->handler] = static fn (array $args): array => $args;
                    }
                }
            }
            $this->provide($manifest, $handlers, 'Mcp' . $plugin . 'Fixture');
        }

        $listed = [];
        foreach (['/mcp', '/mcp/core', '/mcp/admin'] as $path) {
            $listed[$path] = array_intersect_key($this->tools($path, $this->adminHeader), array_flip($names));
        }
        self::assertSame([], $this->logger->messages);
        self::assertCount(count($names), $listed['/mcp'] + $listed['/mcp/admin']);
        if (getenv('RECORD_MANIFEST_FIXTURE')) {
            file_put_contents("$fixtures/listed.json", json_encode($listed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }
        self::assertSame(json_decode(file_get_contents("$fixtures/listed.json"), true, flags: JSON_THROW_ON_ERROR), $listed);

        // None of them opted in, so a read token still sees none of them.
        $read = $this->tools('/mcp/admin', $this->mcpTokenAuthorization('route-admin', 'read'));
        self::assertSame([], array_intersect(array_keys($read), $names));
    }

    public function testReadTokenCallsOnlyTheLocalReadsThatOptIn(): void
    {
        $seen = [];
        $this->provide($this->manifest(
            $this->tool('fixture_reports', ['annotations' => ['readOnlyHint' => true], 'readTokens' => true]),
            $this->tool('fixture_private', ['annotations' => ['readOnlyHint' => true]]),
            $this->tool('fixture_declined', ['annotations' => ['readOnlyHint' => true], 'readTokens' => false]),
            $this->tool('fixture_update'),
        ), ['run' => static function (array $args) use (&$seen): array {
            $seen[] = $args;
            return ['done' => true];
        }]);
        $read = $this->mcpTokenAuthorization('route-member', 'read');

        $provided = static fn (array $tools): array => array_values(preg_grep('/^fixture_/', array_keys($tools)));
        self::assertSame(['fixture_reports'], $provided($this->tools('/mcp', $read)));
        self::assertSame(
            ['fixture_reports', 'fixture_private', 'fixture_declined', 'fixture_update'],
            $provided($this->tools('/mcp', $this->memberHeader)),
        );
        self::assertSame(['done' => true], $this->value('fixture_reports', ['item_id' => 7], $read));
        self::assertSame([['item_id' => 7]], $seen);
        foreach (['fixture_private', 'fixture_declined', 'fixture_update'] as $name) {
            self::assertSame('unknown tool', $this->call($name, ['item_id' => 7], $read)['content'][0]['text'], $name);
        }
        self::assertCount(1, $seen);
    }

    public function testUnknownTokenScopeGetsOnlyWhatAReadTokenGets(): void
    {
        $this->provide($this->manifest(
            $this->tool('fixture_reports', ['annotations' => ['readOnlyHint' => true], 'readTokens' => true]),
            $this->tool('fixture_update'),
        ));
        $header = $this->mcpTokenAuthorization('route-member', 'read');
        $this->container['db']->table('mcpserver_tokens')->eq('scope', 'read')->update(['scope' => 'WRITE']);

        $tools = $this->tools('/mcp', $header);
        self::assertArrayHasKey('fixture_reports', $tools);
        self::assertArrayNotHasKey('fixture_update', $tools);
    }

    public static function readTokenEvasions(): array
    {
        $readOnly = ['annotations' => ['readOnlyHint' => true], 'readTokens' => true];
        $action = static fn (array $overrides): array => $overrides
            + ['name' => 'other', 'params' => ['required' => [], 'optional' => []], 'errors' => []];
        return [
            'no readOnlyHint' => [['annotations' => [], 'readTokens' => true]],
            'readOnlyHint false' => [['annotations' => ['readOnlyHint' => false], 'readTokens' => true]],
            'readOnlyHint as a string' => [['annotations' => ['readOnlyHint' => 'true'], 'readTokens' => true]],
            'readOnlyHint as an integer' => [['annotations' => ['readOnlyHint' => 1], 'readTokens' => true]],
            'a name ending in _read is not a declaration' => [['name' => 'fixture_read', 'annotations' => [], 'readTokens' => true]],
            'readTokens as a string' => [['readTokens' => 'true'] + $readOnly],
            'readTokens as an integer' => [['readTokens' => 1] + $readOnly],
            'readTokens null' => [['readTokens' => null] + $readOnly],
            'readTokens as an object' => [['readTokens' => (object) []] + $readOnly],
            'a procedure action' => [['actions' => [$action(['procedure' => 'getMe'])]] + $readOnly],
            'a local action mixed with a procedure' => [
                ['actions' => [$action(['name' => 'run', 'handler' => 'run']), $action(['procedure' => 'createTask'])]] + $readOnly,
            ],
            'an action naming both' => [['actions' => [$action(['handler' => 'run', 'procedure' => 'createTask'])]] + $readOnly],
            'a destructive action name' => [['actions' => [$action(['name' => 'purge', 'handler' => 'run'])]] + $readOnly],
            'also destructive' => [['annotations' => ['readOnlyHint' => true, 'destructiveHint' => true], 'confirm' => 'item_id', 'readTokens' => true]],
            'also destructive without a confirm' => [['annotations' => ['readOnlyHint' => true, 'destructiveHint' => true], 'readTokens' => true]],
        ];
    }

    /** @dataProvider readTokenEvasions */
    #[\PHPUnit\Framework\Attributes\DataProvider('readTokenEvasions')]
    public function testReadTokensOnAnUnsafeToolRefusesTheWholeManifest(array $overrides): void
    {
        $this->provide($this->manifest($this->tool('fixture_safe'), $this->tool('fixture_bad', $overrides)));

        self::assertRefused($this->tools('/mcp', $this->memberHeader));
        self::assertRefused($this->tools('/mcp', $this->mcpTokenAuthorization('route-member', 'read')));
        self::assertStringContainsString('refused provider McpContractFixture', implode("\n", $this->logger->messages));
    }

    public function testReadHandlerStillMeetsTheReadProcedureList(): void
    {
        $container = $this->container;
        $admin = $container['userModel']->getByUsername('route-admin');
        $project = (int) $container['projectModel']->create(['name' => 'Scope fixture'], (int) $admin['id'], true);
        $this->provide($this->manifest($this->tool('fixture_reports', ['annotations' => ['readOnlyHint' => true], 'readTokens' => true])), [
            'run' => static function (array $args) use ($container, $project): mixed {
                $caller = new ProcedureCaller($container);
                return $args['item_id'] === 1 ? $caller->call('getMe', [])['username']
                    : $caller->call('createTask', ['project_id' => $project, 'title' => 'Write scope required']);
            },
        ]);
        $read = $this->mcpTokenAuthorization('route-admin', 'read');

        self::assertSame('route-admin', $this->value('fixture_reports', ['item_id' => 1], $read));
        $refused = $this->call('fixture_reports', ['item_id' => 2], $read);
        self::assertTrue($refused['isError']);
        self::assertSame('read-only token', $refused['content'][0]['text']);
        self::assertSame(0, $container['db']->table('tasks')->count());
        self::assertGreaterThan(0, $this->value('fixture_reports', ['item_id' => 2], $this->adminHeader));
    }

    private function removal(array $overrides = []): array
    {
        return $this->tool('fixture_removal', $overrides + [
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true],
            'confirm' => 'item_id',
            'actions' => [[
                'name' => 'delete_item', 'handler' => 'removeItem',
                'params' => ['required' => ['item_id'], 'optional' => ['note']], 'errors' => [],
            ]],
        ]);
    }

    /** @return array{0: array<string, Closure>, 1: object} Handlers, and an object whose `calls` lists what reached them. */
    private function removalHandlers(): array
    {
        $log = (object) ['calls' => []];
        return [['removeItem' => static function (array $args) use ($log): array {
            $log->calls[] = $args;
            return ['removed' => true];
        }], $log];
    }

    public function testDestructiveToolIsPublishedWithItsRealHintsAndARequiredConfirm(): void
    {
        $this->provide($this->manifest($this->removal(), $this->tool('fixture_update')), $this->removalHandlers()[0] + ['run' => static fn () => []]);
        $tools = $this->tools('/mcp', $this->memberHeader);

        $tool = $tools['fixture_removal'];
        self::assertTrue($tool['annotations']['destructiveHint']);
        self::assertFalse($tool['annotations']['readOnlyHint']);
        self::assertSame(['action', 'confirm'], $tool['inputSchema']['required']);
        self::assertSame('string', $tool['inputSchema']['properties']['confirm']['type']);
        self::assertStringContainsString('item_id', $tool['inputSchema']['properties']['confirm']['description']);
        self::assertFalse($tools['fixture_update']['annotations']['destructiveHint']);
        self::assertArrayNotHasKey('confirm', $tools['fixture_update']['inputSchema']['properties']);
        self::assertArrayNotHasKey('fixture_removal', $this->tools('/mcp', $this->mcpTokenAuthorization('route-member', 'read')));
    }

    /** The name alone makes other grouped tools read-only; it must not do so for a destructive one. */
    public function testDestructiveToolNamedLikeAReadIsNeverPublishedAsReadOnly(): void
    {
        $this->provide($this->manifest($this->removal(['name' => 'fixture_read', 'annotations' => ['destructiveHint' => true]])), $this->removalHandlers()[0]);

        $tool = $this->tools('/mcp', $this->memberHeader)['fixture_read'];
        self::assertFalse($tool['annotations']['readOnlyHint']);
        self::assertTrue($tool['annotations']['destructiveHint']);
        self::assertArrayNotHasKey('fixture_read', $this->tools('/mcp', $this->mcpTokenAuthorization('route-member', 'read')));
    }

    public function testConfirmMustRepeatTheArgumentAsAString(): void
    {
        [$handlers, $log] = $this->removalHandlers();
        $this->provide($this->manifest($this->removal()), $handlers);
        $refused = [
            'missing' => ['item_id' => 7],
            'null' => ['item_id' => 7, 'confirm' => null],
            'another value' => ['item_id' => 7, 'confirm' => '8'],
            'empty' => ['item_id' => 7, 'confirm' => ''],
            'the same integer, not a string' => ['item_id' => 7, 'confirm' => 7],
            'true' => ['item_id' => 7, 'confirm' => true],
            'a list' => ['item_id' => 7, 'confirm' => ['7']],
            'numerically equal' => ['item_id' => 7, 'confirm' => '7.0'],
            'zero-padded' => ['item_id' => 7, 'confirm' => '07'],
            'exponent' => ['item_id' => 100, 'confirm' => '1e2'],
            'trailing space' => ['item_id' => 7, 'confirm' => '7 '],
            'the argument name' => ['item_id' => 7, 'confirm' => 'item_id'],
            'argument missing' => ['confirm' => ''],
            'argument missing, confirm given' => ['confirm' => '7'],
        ];
        foreach ($refused as $case => $arguments) {
            self::assertSame(-32602, $this->errorCode('fixture_removal', $arguments + ['action' => 'delete_item']), $case);
        }
        self::assertSame([], $log->calls);

        self::assertSame(['removed' => true], $this->value('fixture_removal', [
            'action' => 'delete_item', 'item_id' => 7, 'confirm' => '7', 'note' => 'old',
        ]));
        self::assertSame([['item_id' => 7, 'note' => 'old']], $log->calls, 'confirm stays with the server');
    }

    public function testConfirmComparesStringArgumentsExactly(): void
    {
        [$handlers, $log] = $this->removalHandlers();
        $this->provide($this->manifest($this->removal(['argumentSchemas' => ['item_id' => ['type' => 'string']]])), $handlers);

        // PHP's == treats the first two pairs as equal numbers.
        foreach ([['1e1', '10'], ['07', '7'], ['Nightly', 'nightly'], ['nightly', 'nightly '], ['nightly', 'night']] as [$value, $confirm]) {
            self::assertSame(-32602, $this->errorCode('fixture_removal', ['action' => 'delete_item', 'item_id' => $value, 'confirm' => $confirm]), $value);
        }
        self::assertSame(-32602, $this->errorCode('fixture_removal', ['action' => 'delete_item', 'item_id' => 7, 'confirm' => '7']));
        self::assertSame([], $log->calls);
        $this->value('fixture_removal', ['action' => 'delete_item', 'item_id' => '07', 'confirm' => '07']);
        self::assertSame([['item_id' => '07']], $log->calls);
    }

    /** Without a declared type the argument can be any JSON value, and null or [] would cast to a guessable string. */
    public function testConfirmRefusesAnUntypedArgumentThatIsNotTextOrANumber(): void
    {
        [$handlers, $log] = $this->removalHandlers();
        $this->provide($this->manifest($this->removal(['argumentSchemas' => (object) []])), $handlers);

        foreach ([[null, ''], [false, ''], [true, '1'], [[], 'Array'], [['7'], '7']] as [$value, $confirm]) {
            self::assertSame(-32602, $this->errorCode('fixture_removal', [
                'action' => 'delete_item', 'item_id' => $value, 'confirm' => $confirm,
            ]), json_encode($value));
        }
        self::assertSame([], $log->calls);
        $this->value('fixture_removal', ['action' => 'delete_item', 'item_id' => 7, 'confirm' => '7']);
        self::assertCount(1, $log->calls);
    }

    public static function destructiveEvasions(): array
    {
        $action = static fn (array $overrides = []): array => $overrides + [
            'name' => 'delete_item', 'handler' => 'removeItem',
            'params' => ['required' => ['item_id'], 'optional' => []], 'errors' => [],
        ];
        return [
            'no confirm' => [['confirm' => null], 'confirm'],
            'confirm not a string' => [['confirm' => true], 'confirm'],
            'confirm as a list' => [['confirm' => ['item_id']], 'confirm'],
            'confirm empty' => [['confirm' => ''], 'confirm'],
            'confirm names the action' => [['confirm' => 'action'], 'confirm'],
            'confirm names itself' => [['confirm' => 'confirm'], 'confirm'],
            'confirm names a missing argument' => [['confirm' => 'other_id'], 'confirm'],
            'confirm names an optional argument' => [
                ['actions' => [$action(['params' => ['required' => [], 'optional' => ['item_id']]])]], 'confirm',
            ],
            'one action lacks the confirmed argument' => [
                ['actions' => [$action(), $action(['name' => 'purge_all', 'params' => ['required' => [], 'optional' => []]])]], 'confirm',
            ],
            'one action makes the confirmed argument optional' => [
                ['actions' => [$action(), $action(['name' => 'purge_all', 'params' => ['required' => [], 'optional' => ['item_id']]])]], 'confirm',
            ],
            'an action declares its own confirm' => [
                ['actions' => [$action(['params' => ['required' => ['item_id', 'confirm'], 'optional' => []]])]], 'confirm',
            ],
            'an action declares its own optional confirm' => [
                ['actions' => [$action(['params' => ['required' => ['item_id'], 'optional' => ['confirm']]])]], 'confirm',
            ],
            'a boolean argument' => [['argumentSchemas' => ['item_id' => ['type' => 'boolean']]], 'confirm'],
            'also read-only' => [['annotations' => ['readOnlyHint' => true, 'destructiveHint' => true]], 'read-only'],
            'confirm without the hint' => [['annotations' => ['readOnlyHint' => false]], 'destructive'],
            'confirm with the hint false' => [['annotations' => ['destructiveHint' => false]], 'destructive'],
            'the hint as a string' => [['annotations' => ['destructiveHint' => 'true']], 'invalid'],
            'the hint as an integer' => [['annotations' => ['destructiveHint' => 1]], 'invalid'],
            'the hint outside annotations' => [['annotations' => [], 'destructiveHint' => true], 'destructive'],
            'the short flag outside annotations' => [['annotations' => [], 'destructive' => true], 'destructive'],
            'a flagged action' => [['actions' => [$action(['destructive' => true])]], 'destructive'],
            'a delete procedure, which skips the checks of the delete tool' => [
                ['actions' => [['procedure' => 'removeProject'] + array_diff_key($action(), ['handler' => 1])]], 'destructive',
            ],
        ];
    }

    /** @dataProvider destructiveEvasions */
    #[\PHPUnit\Framework\Attributes\DataProvider('destructiveEvasions')]
    public function testUnconfirmedDestructiveToolRefusesTheWholeManifest(array $overrides, string $reason): void
    {
        $tool = $this->removal($overrides);
        if (array_key_exists('confirm', $overrides) && $overrides['confirm'] === null) {
            unset($tool['confirm']);
        }
        $this->provide($this->manifest($this->tool('fixture_safe'), $tool), $this->removalHandlers()[0] + ['run' => static fn () => []]);

        self::assertRefused($this->tools('/mcp', $this->memberHeader));
        self::assertStringContainsString($reason, implode("\n", $this->logger->messages));
    }

    /** A confirmed tool does not open destructive names to the other tools of the same manifest. */
    public function testDestructiveNamesStayRefusedOutsideTheConfirmedTool(): void
    {
        foreach ([['name' => 'purge_items', 'handler' => 'run'], ['name' => 'tidy', 'handler' => 'removeItem']] as $names) {
            $action = $names + ['params' => ['required' => ['item_id'], 'optional' => []], 'errors' => []];
            $this->provide(
                $this->manifest($this->removal(), $this->tool('fixture_update', ['actions' => [$action]])),
                $this->removalHandlers()[0] + ['run' => static fn () => []],
            );
            self::assertRefused($this->tools('/mcp', $this->memberHeader));
        }
    }

    public function testArgumentLimitsArePublishedAndEnforcedBeforeTheHandler(): void
    {
        $calls = 0;
        $schemas = [
            'kind' => ['type' => 'string', 'enum' => ['bug', 'idea'], 'description' => 'Report kind.'],
            'level' => ['type' => 'integer', 'enum' => [1, 2]],
            'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90],
            'ratio' => ['type' => 'number', 'minimum' => 0.25, 'maximum' => 0.75],
            'title' => ['type' => 'string', 'maxLength' => 5],
            'flag' => ['type' => 'boolean', 'enum' => [true]],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 4, 'enum' => ['red', 'blue']], 'maxItems' => 2],
            'days_off' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 7]],
        ];
        $this->provide($this->manifest($this->tool('fixture_report', [
            'argumentSchemas' => $schemas,
            'actions' => [['name' => 'run', 'handler' => 'run', 'params' => ['required' => [], 'optional' => array_keys($schemas)], 'errors' => []]],
        ])), ['run' => static function (array $args) use (&$calls): array {
            ++$calls;
            return $args;
        }]);

        $listed = $this->tools('/mcp', $this->memberHeader)['fixture_report']['inputSchema']['properties'];
        self::assertSame('Report kind. Used by run (optional).', $listed['kind']['description']);
        foreach ($schemas as $name => $schema) {
            unset($listed[$name]['description'], $schema['description']);
            self::assertSame($schema, $listed[$name], $name);
        }

        $refused = [
            ['kind' => 'Bug'], ['kind' => ''], ['level' => 3], ['level' => '1'],
            ['days' => 0], ['days' => 91], ['days' => '30'], ['ratio' => 0.2], ['ratio' => 0.8],
            ['title' => 'sixsix'], ['title' => 'ééééééé'], ['flag' => false],
            ['tags' => 'red'], ['tags' => ['a' => 'red']], ['tags' => ['green']], ['tags' => [1]], ['tags' => [['red']]],
            ['tags' => ['red', 'blue', 'red']], ['tags' => [null]],
            ['days_off' => [0]], ['days_off' => [1, 8]], ['days_off' => ['1']],
        ];
        foreach ($refused as $arguments) {
            self::assertSame(-32602, $this->errorCode('fixture_report', $arguments + ['action' => 'run']), json_encode($arguments));
        }
        self::assertSame(0, $calls);

        $accepted = ['kind' => 'idea', 'level' => 2, 'days' => 90, 'ratio' => 0.75, 'title' => 'ééééé', 'flag' => true, 'tags' => ['red', 'blue'], 'days_off' => [1, 7]];
        self::assertSame($accepted, $this->value('fixture_report', $accepted));
        self::assertSame(['tags' => []], $this->value('fixture_report', ['tags' => []]));
    }

    public static function invalidSchemas(): array
    {
        $strings = ['type' => 'array', 'items' => ['type' => 'string']];
        return [
            'no type' => [['enum' => ['a']]],
            'unknown type' => [['type' => 'object']],
            'type list' => [['type' => ['string', 'null']]],
            'unknown keyword' => [['type' => 'string', 'pattern' => '^a']],
            'empty enum' => [['type' => 'string', 'enum' => []]],
            'enum object' => [['type' => 'string', 'enum' => ['a' => 'b']]],
            'enum null' => [['type' => 'string', 'enum' => null]],
            'enum of another type' => [['type' => 'string', 'enum' => ['a', 1]]],
            'enum of numeric strings' => [['type' => 'integer', 'enum' => ['1']]],
            'enum with null' => [['type' => 'string', 'enum' => ['a', null]]],
            'enum of lists' => [['type' => 'string', 'enum' => [['a']]]],
            'enum on an array' => [['enum' => [['a']]] + $strings],
            'maximum as a string' => [['type' => 'integer', 'maximum' => '9']],
            'maximum null' => [['type' => 'integer', 'maximum' => null]],
            'maximum fraction on an integer' => [['type' => 'integer', 'maximum' => 1.5]],
            'maximum on a string' => [['type' => 'string', 'maximum' => 9]],
            'maximum below minimum' => [['type' => 'integer', 'minimum' => 9, 'maximum' => 1]],
            'minimum null' => [['type' => 'integer', 'minimum' => null]],
            'maxLength as a string' => [['type' => 'string', 'maxLength' => '9']],
            'maxLength zero' => [['type' => 'string', 'maxLength' => 0]],
            'maxLength null' => [['type' => 'string', 'maxLength' => null]],
            'maxLength on an integer' => [['type' => 'integer', 'maxLength' => 9]],
            'array without items' => [['type' => 'array', 'maxItems' => 3]],
            'items as a list' => [['type' => 'array', 'items' => [['type' => 'string']]]],
            'items without a type' => [['type' => 'array', 'items' => (object) []]],
            'nested arrays' => [['type' => 'array', 'items' => $strings]],
            'items object' => [['type' => 'array', 'items' => ['type' => 'object']]],
            'invalid item limit' => [['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => '9']]],
            'maxItems zero' => [['maxItems' => 0] + $strings],
            'maxItems null' => [['maxItems' => null] + $strings],
            'maxItems on a string' => [['type' => 'string', 'maxItems' => 2]],
            'items on a string' => [['type' => 'string', 'items' => ['type' => 'string']]],
        ];
    }

    /** @dataProvider invalidSchemas */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSchemas')]
    public function testInvalidArgumentSchemaRefusesTheWholeManifest(array $schema): void
    {
        $this->provide($this->manifest($this->tool('fixture_safe'), $this->tool('fixture_bad', ['argumentSchemas' => ['item_id' => $schema]])));

        self::assertRefused($this->tools('/mcp', $this->memberHeader));
        self::assertStringContainsString('schema', implode("\n", $this->logger->messages));
    }

    /** A confirmed argument is one value: a list cannot be repeated as a string. */
    public function testConfirmCannotNameAList(): void
    {
        $schema = ['type' => 'array', 'items' => ['type' => 'integer']];
        $this->provide($this->manifest($this->removal(['argumentSchemas' => ['item_id' => $schema]])), $this->removalHandlers()[0]);

        self::assertRefused($this->tools('/mcp', $this->memberHeader));
        self::assertStringContainsString('confirm', implode("\n", $this->logger->messages));
    }

    public static function handlerFailures(): array
    {
        $generic = ['content' => [['type' => 'text', 'text' => 'tool failed']], 'isError' => true];
        $tool = static fn (string $text, ?int $code = null): array => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true]
            + ($code === null ? [] : ['structuredContent' => ['code' => $code, 'message' => $text, 'data' => null]]);
        return [
            'invalid argument' => [static fn () => throw new \InvalidArgumentException('days must be a weekday'), $tool('days must be a weekday', -32602), false],
            'access denied' => [static fn () => throw new AccessDeniedException('project 12 belongs to alice'), $tool('Access denied'), false],
            'a tool error, as Agents throws' => [static fn () => throw new ToolError('Ask the owner.', -32602), $tool('Ask the owner.', -32602), false],
            'runtime failure' => [static fn () => throw new \RuntimeException('secret /var/www/app/data'), $generic, true],
            'type error' => [static fn (array $args): int => count($args['item_id']), $generic, true],
            'another JSON-RPC error' => [static fn () => throw new ResponseException('internal detail', -32099), $generic, true],
            // Pimple's exception extends InvalidArgumentException, but a missing service is a bug, not bad input.
            'missing service' => [static fn () => throw new \Pimple\Exception\UnknownIdentifierException('vaultKeyModel'), $generic, true],
        ];
    }

    /** @dataProvider handlerFailures */
    #[\PHPUnit\Framework\Attributes\DataProvider('handlerFailures')]
    public function testLocalHandlerFailuresReachTheCallerAsTheContractSays(Closure $handler, array $expected, bool $logged): void
    {
        $this->provide($this->manifest($this->tool('fixture_report', ['argumentSchemas' => ['item_id' => ['type' => 'string']]])), ['run' => $handler]);

        $result = $this->call('fixture_report', ['item_id' => 'private-argument']);
        self::assertEquals($expected, $result);
        $log = implode("\n", $this->logger->messages);
        if (!$logged) {
            self::assertSame('', $log);
            return;
        }
        self::assertStringContainsString('McpContractFixture', $log);
        self::assertStringContainsString('fixture_report', $log);
        self::assertStringContainsString('run', $log);
        self::assertStringContainsString(basename(__FILE__), $log);
        // Messages can quote arguments and secrets, so only the class and the place are logged.
        foreach (['private-argument', 'secret', 'vaultKeyModel', 'internal detail'] as $private) {
            self::assertStringNotContainsString($private, $log);
        }
    }

    private function gated(Closure $enabled): object
    {
        return new class($enabled) {
            public function __construct(private Closure $enabled)
            {
            }

            public function getMcpHandlers(): array
            {
                return ['run' => static fn (array $args): array => $args];
            }

            public function isMcpToolEnabled(string $tool): mixed
            {
                return ($this->enabled)($tool);
            }
        };
    }

    public function testPluginHidesSingleToolsFromThisCredential(): void
    {
        $answers = ['fixture_on' => true, 'fixture_off' => false, 'fixture_one' => 1, 'fixture_text' => 'true', 'fixture_null' => null];
        $this->provide(
            $this->manifest(...array_map(fn (string $name): array => $this->tool($name), array_keys($answers))),
            instance: $this->gated(static fn (string $tool): mixed => $answers[$tool]),
        );

        self::assertSame(['fixture_on'], array_values(preg_grep('/^fixture_/', array_keys($this->tools('/mcp', $this->memberHeader)))));
        self::assertSame('unknown tool', $this->call('fixture_off', ['item_id' => 1])['content'][0]['text']);
        self::assertSame(['item_id' => 1], $this->value('fixture_on', ['item_id' => 1]));
        self::assertSame([], $this->logger->messages);
    }

    /** The opt-out only narrows: true does not hand an ordinary tool to a read-only token. */
    public function testEnablingAToolDoesNotOpenItToReadTokens(): void
    {
        $this->provide($this->manifest(
            $this->tool('fixture_update'),
            $this->tool('fixture_reports', ['annotations' => ['readOnlyHint' => true], 'readTokens' => true]),
            $this->tool('fixture_hidden', ['annotations' => ['readOnlyHint' => true], 'readTokens' => true]),
        ), instance: $this->gated(static fn (string $tool): bool => $tool !== 'fixture_hidden'));

        $tools = $this->tools('/mcp', $this->mcpTokenAuthorization('route-member', 'read'));
        self::assertSame(['fixture_reports'], array_values(preg_grep('/^fixture_/', array_keys($tools))));
    }

    public function testAThrowingOptOutHidesTheWholePluginAndLogs(): void
    {
        $this->provide($this->manifest($this->tool('fixture_on'), $this->tool('fixture_bad')), instance: $this->gated(
            static fn (string $tool): bool => $tool === 'fixture_on' ?: throw new \RuntimeException('settings unavailable'),
        ));

        self::assertRefused($this->tools('/mcp', $this->memberHeader));
        self::assertStringContainsString('McpContractFixture', implode("\n", $this->logger->messages));
    }

    private static function assertRefused(array $tools): void
    {
        self::assertArrayHasKey('get_task', $tools);
        self::assertSame([], preg_grep('/^fixture_/', array_keys($tools)));
    }

    /** A one-action tool named $name whose action `run` requires `item_id`. */
    private function tool(string $name, array $overrides = []): array
    {
        return $overrides + [
            'name' => $name,
            'description' => 'Fixture tool. Second sentence.',
            'annotations' => (object) [],
            'argumentSchemas' => ['item_id' => ['type' => 'integer']],
            'actions' => [['name' => 'run', 'handler' => 'run', 'params' => ['required' => ['item_id'], 'optional' => []], 'errors' => []]],
        ];
    }

    private function manifest(array ...$tools): object
    {
        // Empty PHP arrays encode as lists, but annotations and errors are objects.
        $tools = array_map(static fn (array $tool): array => ['annotations' => (object) $tool['annotations']] + $tool, $tools);
        return json_decode(json_encode(
            ['plugin' => 'Fixture', 'version' => '1.0.0', 'errors' => (object) [], 'tools' => $tools], JSON_THROW_ON_ERROR,
        ), flags: JSON_THROW_ON_ERROR);
    }

    private function provide(object $manifest, ?array $handlers = null, string $plugin = 'McpContractFixture', ?object $instance = null): void
    {
        $directory = PLUGINS_DIR . '/' . $plugin;
        if (!is_dir($directory)) {
            mkdir($directory);
            $this->directories[] = $directory;
        }
        file_put_contents($directory . '/mcp-tools.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->plugins[$plugin] = $instance ?? new class($handlers ?? ['run' => static fn (array $args): array => $args]) {
            public function __construct(private array $handlers)
            {
            }

            public function getMcpHandlers(): array
            {
                return $this->handlers;
            }
        };
    }

    private function rpc(string $method, array $params, string $header, string $path = '/mcp'): array
    {
        [$status, , $body] = $this->request($path, $header, $method, $params);
        self::assertSame(200, $status);
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    private function tools(string $path, string $header): array
    {
        return array_column($this->rpc('tools/list', [], $header, $path)['result']['tools'], null, 'name');
    }

    private function call(string $name, array $arguments, ?string $header = null): array
    {
        $reply = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments + ['action' => 'run']], $header ?? $this->memberHeader);
        self::assertArrayHasKey('result', $reply, json_encode($reply['error'] ?? null));
        return $reply['result'];
    }

    /** The error code of a refused call, as a JSON-RPC error or a tool error; null when it succeeded. */
    private function errorCode(string $name, array $arguments): ?int
    {
        $reply = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments], $this->memberHeader);
        return $reply['error']['code'] ?? $reply['result']['structuredContent']['code'] ?? null;
    }

    private function value(string $name, array $arguments, ?string $header = null): mixed
    {
        $result = $this->call($name, $arguments, $header);
        self::assertFalse($result['isError'], $result['content'][0]['text']);
        return json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }
}
