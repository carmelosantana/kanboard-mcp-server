<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Auth;

/** Why a genuine machine key was not accepted. Its holder proved the secret, so this never counts as a failed sign-in. */
final readonly class MachineRefusal
{
    public function __construct(public int $keyId, public int $status, public string $message)
    {
    }
}
