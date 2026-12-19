<?php

declare(strict_types=1);

namespace McpServerTests;

require_once __DIR__ . '/ProviderTestCase.php';

final class TimezoneTest extends ProviderTestCase
{
    /** Kanboard sets the timezone while it boots, before the MCP caller is known. */
    public function testToolsCutDaysInTheCallersTimezone(): void
    {
        $before = date_default_timezone_get();
        $entry = gmmktime(23, 30, 0, 12, 18, 2026);
        $this->provide($this->manifest($this->tool('fixture_days')), ['run' => static fn (): string => date('Y-m-d', $entry)]);
        $users = $this->container['db']->table('users');
        $member = (int) $this->container['userModel']->getByUsername('route-member')['id'];
        try {
            $users->eq('id', $member)->update(['timezone' => 'Asia/Tokyo']);
            self::assertSame('2026-12-19', $this->value('fixture_days', ['item_id' => 1]));
            self::assertSame('2026-12-18', $this->value('fixture_days', ['item_id' => 1], $this->adminHeader), 'the next caller has no timezone of their own');

            $this->container['configModel']->save(['application_timezone' => 'Pacific/Auckland']);
            $this->container['memoryCache']->flush();
            self::assertSame('2026-12-19', $this->value('fixture_days', ['item_id' => 1], $this->adminHeader));
        } finally {
            date_default_timezone_set($before);
        }
    }
}
