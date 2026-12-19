<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Plugin\McpServer\Ops\Audit;

require_once __DIR__ . '/ProviderTestCase.php';

final class AfterResponseTest extends ProviderTestCase
{
    private const QUEUE = 'mcpServerAfterResponse';

    public function testQueuedWorkRunsAfterTheReplyAndTheAuditRowAsTheCaller(): void
    {
        $container = $this->container;
        $seen = [];
        $observe = static function (string $name) use ($container, &$seen): void {
            $seen[] = [
                'work' => $name,
                'reply' => str_contains($container['response']->body, 'run_id'),
                'audit' => $container['db']->table(Audit::TABLE)->findOneColumn('tool'),
                'user' => $container['userSession']->getUsername(),
                'scope' => $container['mcpServerTokenScope'],
                'open' => isset($container[self::QUEUE]),
            ];
        };
        $this->provide($this->manifest($this->tool('fixture_backup')), ['run' => static function () use ($container, $observe, &$seen): array {
            $container[self::QUEUE](static function () use ($observe): void {
                $observe('first');
                echo 'output after the reply';
                ob_start(); // left open by the failure below
                throw new \RuntimeException('disk secret');
            });
            $container[self::QUEUE](static fn () => $observe('second'));
            self::assertSame([], $seen);
            return ['run_id' => 9];
        }]);
        $this->expectOutputString('');

        $buffers = ob_get_level();
        self::assertSame(['run_id' => 9], $this->value('fixture_backup', ['item_id' => 1]));
        self::assertSame($buffers, ob_get_level());
        $expected = ['reply' => true, 'audit' => 'fixture_backup', 'user' => 'route-member', 'scope' => 'write', 'open' => false];
        // Both ran before the controller returned, so no shutdown function was involved.
        self::assertSame([['work' => 'first'] + $expected, ['work' => 'second'] + $expected], $seen);
        $log = implode("\n", $this->logger->messages);
        self::assertStringContainsString('after-response work failed with RuntimeException', $log);
        self::assertStringNotContainsString('disk secret', $log);
    }

    public function testNothingRunsWhenTheCallFails(): void
    {
        $container = $this->container;
        $ran = 0;
        $fail = null;
        $queue = static function () use ($container, &$ran): void {
            $container[self::QUEUE](static function () use (&$ran): void {
                ++$ran;
            });
        };
        $this->provide($this->manifest($this->tool('fixture_backup')), ['run' => static function () use ($queue, &$fail): mixed {
            $queue();
            return $fail();
        }]);
        $failures = [
            'invalid argument' => static fn () => throw new \InvalidArgumentException('no such profile'),
            'crash' => static fn () => throw new \Error('crash'),
            'a result that is not JSON' => static fn (): string => "\xB1",
        ];
        foreach ($failures as $case => $fail) {
            self::assertTrue($this->call('fixture_backup', ['item_id' => 1])['isError'], $case);
            self::assertSame(0, $ran, $case);
        }
        $fail = static fn (): bool => true;
        self::assertTrue($this->value('fixture_backup', ['item_id' => 1]));
        self::assertSame(1, $ran, 'and nothing left over from the failed calls');
    }

    /** Work queued while tools are registered must not outlive a refused call. */
    public function testNothingRunsWhenTheCallIsRefused(): void
    {
        $container = $this->container;
        $ran = 0;
        $this->provide($this->manifest($this->tool('fixture_backup')), instance: $this->gated(static function () use ($container, &$ran): bool {
            $container[self::QUEUE](static function () use (&$ran): void {
                ++$ran;
            });
            return true;
        }));

        self::assertSame(-32602, $this->errorCode('fixture_backup', ['action' => 'run']));
        self::assertSame(-32602, $this->errorCode('fixture_backup', ['action' => 'other', 'item_id' => 1]));
        self::assertSame('unknown tool', $this->call('fixture_missing', [])['content'][0]['text']);
        $this->tools('/mcp', $this->memberHeader);
        self::assertSame(403, $this->request('/mcp/admin', $this->memberHeader)[0]);
        self::assertSame(0, $ran);
        $this->value('fixture_backup', ['item_id' => 1]);
        self::assertSame(1, $ran);
    }

    public function testTheQueueExistsOnlyWhileARequestIsHandled(): void
    {
        $container = $this->container;
        $queue = null;
        $this->provide($this->manifest($this->tool('fixture_backup')), ['run' => static function () use ($container, &$queue): bool {
            $queue = $container[self::QUEUE];
            return true;
        }]);

        self::assertFalse(isset($container[self::QUEUE]));
        $this->value('fixture_backup', ['item_id' => 1]);
        self::assertFalse(isset($container[self::QUEUE]));
        $this->expectException(\LogicException::class);
        $queue(static fn () => null);
    }
}
