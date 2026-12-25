<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Tools;

/** A rule broken in a provider's manifest. The message holds only our words and names from the manifest, so callers may see it. */
final class ManifestError extends \InvalidArgumentException
{
}
