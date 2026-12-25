<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Plugin\McpServer\Tools\Providers;

require_once __DIR__ . '/ProviderTestCase.php';

/** The provider contract added in 0.8.0: object arguments, minItems, refusals of one tool, and where they are reported. */
final class ProviderObjectTest extends ProviderTestCase
{
    private const MAP = [
        'type' => 'object', 'maxProperties' => 2, 'propertyNames' => ['enum' => ['country', 'device', '404']],
        'additionalProperties' => ['type' => 'string', 'maxLength' => 6], 'description' => 'Only visits matching every pair.',
    ];
    private const RECORD = [
        'type' => 'object', 'additionalProperties' => false, 'required' => ['total'],
        'properties' => ['total' => ['type' => 'integer', 'minimum' => 0], 'node_id' => ['type' => 'integer'], 'mode' => ['type' => 'string', 'enum' => ['a', 'b']]],
    ];

    private function report(array $schemas, ?\Closure $handler = null): void
    {
        $this->provide($this->manifest($this->tool('fixture_report', [
            'argumentSchemas' => $schemas,
            'actions' => [['name' => 'run', 'handler' => 'run', 'params' => ['required' => [], 'optional' => array_keys($schemas)], 'errors' => []]],
        ])), ['run' => $handler ?? static fn (array $args): array => $args]);
    }

    /** Footfall 1.2.0 and Lookout 1.0.0 shipped with fields that 0.7.1 refused, which hid every tool they have. */
    public function testReleasedManifestsThat071RefusedNowListEveryTool(): void
    {
        $names = [];
        foreach (['Footfall', 'Lookout'] as $plugin) {
            $manifest = json_decode(file_get_contents(__DIR__ . "/fixtures/manifests/$plugin.json"), flags: JSON_THROW_ON_ERROR);
            $handlers = [];
            foreach ($manifest->tools as $tool) {
                $names[] = $tool->name;
                foreach ($tool->actions as $action) {
                    $handlers[$action->handler] = static fn (array $args): array => $args;
                }
            }
            self::assertSame([], Providers::check($manifest, $handlers, $this->container));
            $this->provide($manifest, $handlers, 'Mcp' . $plugin . 'Fixture');
        }

        self::assertEqualsCanonicalizing($names, array_values(array_intersect(array_keys($this->tools('/mcp/admin', $this->adminHeader)), $names)));
        self::assertSame([], $this->logger->messages);
        $filters = ['country' => 'DE', 'device' => 'mobile'];
        self::assertSame(
            ['site_id' => 3, 'filters' => $filters],
            $this->value('footfall_stats', ['action' => 'summary', 'site_id' => 3, 'filters' => $filters]),
        );
        self::assertSame(-32602, $this->errorCode('footfall_stats', ['action' => 'summary', 'site_id' => 3, 'filters' => ['contry' => 'DE']]));
    }

    public function testObjectSchemasArePublishedAsDeclared(): void
    {
        $open = self::RECORD;
        unset($open['additionalProperties']);
        $this->report(['filters' => self::MAP, 'limits' => self::RECORD, 'open' => $open, 'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1]]);

        $listed = $this->tools('/mcp', $this->memberHeader)['fixture_report']['inputSchema']['properties'];
        self::assertSame('Only visits matching every pair. Used by run (optional).', $listed['filters']['description']);
        self::assertEquals(self::MAP, ['description' => self::MAP['description']] + $listed['filters']);
        self::assertEquals(self::RECORD, array_diff_key($listed['limits'], ['description' => 1]));
        self::assertFalse($listed['open']['additionalProperties'], 'A list of properties is closed even when the manifest does not say so');
        self::assertSame(1, $listed['ids']['minItems']);
    }

    public function testObjectArgumentsAreCheckedBeforeTheHandler(): void
    {
        $calls = 0;
        $this->report(
            ['filters' => self::MAP, 'limits' => self::RECORD, 'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'maxItems' => 2]],
            static function (array $args) use (&$calls): array {
                ++$calls;
                return $args;
            },
        );
        $refused = [
            ['filters' => ['nope' => 'x']], ['filters' => ['Country' => 'DE']], ['filters' => ['' => 'x']], ['filters' => ['country' => 7]],
            ['filters' => ['country' => null]], ['filters' => ['country' => ['DE']]], ['filters' => ['country' => ['a' => 'DE']]],
            ['filters' => ['country' => 'toolong']], ['filters' => ['country' => 'DE', 'device' => 'x', '404' => 'y']],
            ['filters' => ['country']], ['filters' => []], ['filters' => 'country'], ['filters' => null],
            ['limits' => ['total' => -1]], ['limits' => ['total' => '1']], ['limits' => ['mode' => 'a']], ['limits' => ['total' => 1, 'mode' => 'c']],
            ['limits' => ['total' => 1, 'extra' => 1]], ['limits' => ['total' => 1, 'mode' => ['a']]], ['limits' => (object) []],
            ['ids' => []], ['ids' => [1, 2, 3]],
        ];
        foreach ($refused as $arguments) {
            self::assertSame(-32602, $this->errorCode('fixture_report', $arguments + ['action' => 'run']), json_encode($arguments));
        }
        self::assertTrue($this->call('fixture_report', ['limits' => ['total' => 1, 'node_id' => PHP_INT_MAX]])['isError'], 'ids inside an object are bounded too');
        self::assertSame(0, $calls);

        $this->report(['map' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']]]);
        self::assertSame('Access denied', $this->call('fixture_report', ['map' => ['node_id' => 2147483648]])['content'][0]['text']);
        self::assertSame(['map' => ['node_id' => 7, 'size' => 2147483648]], $this->value('fixture_report', ['map' => ['node_id' => 7, 'size' => 2147483648]]));
    }

    public function testObjectArgumentsReachTheHandlerAsArrays(): void
    {
        $this->report(['filters' => self::MAP, 'limits' => self::RECORD, 'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'maxItems' => 2]]);
        $accepted = ['filters' => ['country' => 'DE', 'device' => 'éééééé'], 'limits' => ['total' => 0, 'mode' => 'b'], 'ids' => [1]];
        self::assertSame($accepted, $this->value('fixture_report', $accepted));
        self::assertSame(['filters' => [404 => 'x']], $this->value('fixture_report', ['filters' => ['404' => 'x']]));
        self::assertSame(['filters' => []], $this->value('fixture_report', ['filters' => (object) []]));
    }

    /** The caller can correct the call from the message alone. */
    public function testRefusalsNameTheKeyAndWhatIsAllowed(): void
    {
        $this->report(['filters' => self::MAP, 'limits' => self::RECORD, 'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1]]);
        $message = fn (array $arguments): string => $this->call('fixture_report', $arguments)['content'][0]['text'];

        self::assertSame('filters.contry is not allowed. Use one of: country, device, 404', $message(['filters' => ['contry' => 'DE']]));
        self::assertSame('filters.country has an invalid length', $message(['filters' => ['country' => 'toolong']]));
        self::assertSame('filters takes at most 2 properties', $message(['filters' => ['country' => 'a', 'device' => 'b', '404' => 'c']]));
        self::assertSame('limits.size is not allowed. Use one of: total, node_id, mode', $message(['limits' => ['total' => 1, 'size' => 2]]));
        self::assertSame('ids takes at least 1 item', $message(['ids' => []]));
        self::assertLessThan(200, strlen($message(['filters' => [str_repeat('é', 5000) => 'x']])));
    }

    public static function invalidObjects(): array
    {
        $map = static fn (array $overrides): array => [$overrides + self::MAP];
        $record = static fn (array $overrides): array => [$overrides + self::RECORD];
        return [
            'no shape' => [['type' => 'object']],
            'open object' => [['type' => 'object', 'additionalProperties' => true]],
            'closed and empty' => [['type' => 'object', 'additionalProperties' => false]],
            'values of any type' => $map(['additionalProperties' => (object) []]),
            'nested object values' => $map(['additionalProperties' => self::RECORD]),
            'list values' => $map(['additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]]),
            'names without an enum' => $map(['propertyNames' => (object) []]),
            'names by pattern' => $map(['propertyNames' => ['pattern' => '^a']]),
            'names not text' => $map(['propertyNames' => ['enum' => [1]]]),
            'names empty' => $map(['propertyNames' => ['enum' => []]]),
            'maxProperties zero' => $map(['maxProperties' => 0]),
            'maxProperties text' => $map(['maxProperties' => '5']),
            'maxProperties null' => $map(['maxProperties' => null]),
            'required on a map' => $map(['required' => ['country']]),
            'properties empty' => $record(['properties' => (object) []]),
            'properties as a list' => $record(['properties' => [['type' => 'string']]]),
            'properties null' => $record(['properties' => null]),
            'open record' => $record(['additionalProperties' => true]),
            'record that is also a map' => $record(['additionalProperties' => ['type' => 'string']]),
            'record with names' => $record(['propertyNames' => ['enum' => ['total']]]),
            'nested record' => $record(['properties' => ['total' => self::RECORD]]),
            'required unknown' => $record(['required' => ['other']]),
            'required not a list' => $record(['required' => 'total']),
            'unknown keyword' => $record(['patternProperties' => (object) []]),
            'minItems zero' => [['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 0]],
            'minItems over maxItems' => [['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 3, 'maxItems' => 2]],
            'minItems on text' => [['type' => 'string', 'minItems' => 1]],
        ];
    }

    /** @dataProvider invalidObjects */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidObjects')]
    public function testUnsupportedSchemaHidesOnlyItsToolAndSaysWhy(array $schema): void
    {
        $this->provide($this->manifest($this->tool('fixture_safe'), $this->tool('fixture_bad', ['argumentSchemas' => ['item_id' => $schema]])));

        $tools = $this->tools('/mcp', $this->memberHeader);
        self::assertArrayHasKey('fixture_safe', $tools);
        self::assertArrayNotHasKey('fixture_bad', $tools);
        self::assertCount(1, $this->logger->messages);
        self::assertStringStartsWith('McpServer refused McpContractFixture tool fixture_bad: argument item_id: ', $this->logger->messages[0]);
        self::assertSame('unknown tool', $this->call('fixture_bad', ['item_id' => 1])['content'][0]['text']);
    }

    /** A schema mistake must not become a way past the rules that refuse a whole manifest. */
    public function testASchemaMistakeDoesNotHideAnUnsafeDeclaration(): void
    {
        $bad = ['argumentSchemas' => ['item_id' => ['type' => 'object']]];
        foreach ([['confirm' => 'item_id'], ['annotations' => ['destructiveHint' => true]], ['readTokens' => true], ['title' => '']] as $unsafe) {
            $this->provide($this->manifest($this->tool('fixture_safe'), $this->tool('fixture_bad', $unsafe + $bad)));
            self::assertRefused($this->tools('/mcp', $this->memberHeader));
        }
    }

    /** Its name stays taken, so a second tool cannot stand in for the refused one. */
    public function testARefusedToolKeepsItsNameWithinTheManifest(): void
    {
        $this->provide($this->manifest($this->tool('fixture_same', ['argumentSchemas' => ['item_id' => ['type' => 'object']]]), $this->tool('fixture_same')));

        self::assertRefused($this->tools('/mcp', $this->memberHeader));
        self::assertStringContainsString('already registered', implode("\n", $this->logger->messages));
    }

    public function testConfirmCannotNameAnObject(): void
    {
        $this->provide($this->manifest($this->tool('fixture_removal', [
            'annotations' => ['destructiveHint' => true], 'confirm' => 'item_id', 'argumentSchemas' => ['item_id' => self::MAP],
        ])));

        self::assertRefused($this->tools('/mcp', $this->memberHeader));
        self::assertStringContainsString('confirm must name', implode("\n", $this->logger->messages));
    }

    public function testWhoamiReportsWhatWasRefused(): void
    {
        self::assertArrayNotHasKey('refused_tools', $this->value('whoami', []));

        $broken = $this->tool('fixture_bad', ['argumentSchemas' => ['item_id' => ['type' => 'object']]]);
        $this->provide($this->manifest($this->tool('fixture_safe'), $broken));
        $this->provide($this->manifest($this->tool('fixture_title', ['title' => ''])), plugin: 'McpTitleFixture');
        $this->provide($this->manifest($broken), plugin: 'McpHiddenFixture', instance: $this->gated(static fn (): bool => false));
        $this->provide($this->manifest($this->tool('fixture_gate')), plugin: 'McpThrowingFixture', instance: $this->gated(
            static fn () => throw new \InvalidArgumentException('secret /var/www/app/data'),
        ));

        $refused = array_column($this->value('whoami', [])['refused_tools'], null, 'plugin');
        self::assertSame(['McpContractFixture', 'McpTitleFixture', 'McpThrowingFixture'], array_keys($refused), 'a tool hidden from this credential stays hidden');
        self::assertSame('fixture_bad', $refused['McpContractFixture']['tool']);
        self::assertStringStartsWith('argument item_id: ', $refused['McpContractFixture']['reason']);
        // A reason for the whole manifest can name tools this caller may not see, so only administrators read it.
        $pointer = 'an administrator can read why under Settings > MCP Server';
        self::assertSame(['plugin' => 'McpTitleFixture', 'tool' => null, 'reason' => $pointer], $refused['McpTitleFixture']);
        self::assertSame($pointer, $refused['McpThrowingFixture']['reason']);
        $reasons = array_column($this->container['mcpServerRefusals'], 'reason', 'plugin');
        self::assertStringContainsString('title', $reasons['McpTitleFixture']);
        self::assertSame("could not be loaded, see Kanboard's log", $reasons['McpThrowingFixture'], 'only our own words reach the page');
    }

    /** A refused tool is named only where the working tool would have been listed. */
    public function testWhoamiNamesOnlyRefusedToolsTheCredentialWouldSee(): void
    {
        $bad = ['argumentSchemas' => ['item_id' => ['type' => 'object']]];
        $this->provide($this->manifest(
            $this->tool('fixture_write', $bad),
            $this->tool('fixture_admin', ['profiles' => ['admin']] + $bad),
            $this->tool('fixture_reports', ['annotations' => ['readOnlyHint' => true], 'readTokens' => true] + $bad),
        ));
        $this->provide($this->manifest($this->tool('fixture_title', ['title' => ''])), plugin: 'McpTitleFixture');
        $seen = function (string $header, string $path = '/mcp'): array {
            $reply = $this->rpc('tools/call', ['name' => 'whoami', 'arguments' => (object) []], $header, $path);
            return array_column(json_decode($reply['result']['content'][0]['text'], true)['refused_tools'] ?? [], 'tool');
        };

        self::assertSame(['fixture_write', 'fixture_reports', null], $seen($this->memberHeader));
        self::assertSame(['fixture_reports'], $seen($this->mcpTokenAuthorization('route-member', 'read')));
        self::assertSame(['fixture_admin', null], $seen($this->adminHeader, '/mcp/admin'));
    }

    public function testAuthorsCanCheckAManifestInTheirOwnTests(): void
    {
        $handlers = ['run' => static fn (array $args): array => $args];
        $check = fn (object $manifest): array => Providers::check($manifest, $handlers, $this->container);

        self::assertSame([], $check($this->manifest($this->tool('fixture_safe'))));
        self::assertSame(
            [['tool' => 'fixture_bad', 'reason' => 'argument item_id: pattern is not supported on string']],
            $check($this->manifest($this->tool('fixture_safe'), $this->tool('fixture_bad', ['argumentSchemas' => ['item_id' => ['type' => 'string', 'pattern' => '^a']]]))),
        );
        self::assertSame([['tool' => null, 'reason' => 'invalid local handler']], Providers::check($this->manifest($this->tool('fixture_safe')), [], $this->container));
        self::assertSame([], $this->logger->messages);
    }
}
