<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Mcp;

final class Scrub
{
    private const CREDENTIAL_FIELDS = ['api_access_token', 'password', 'twofactor_secret'];

    /**
     * Recursively strips credential fields from Kanboard results. Project and
     * user tokens are exposed only when the caller opts in for that row shape.
     */
    public static function secrets(mixed $value, bool $keepProjectToken = false, bool $keepUserToken = false): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        foreach (self::CREDENTIAL_FIELDS as $field) {
            unset($value[$field]);
        }

        if ((! $keepUserToken && array_key_exists('username', $value))
            || (! $keepProjectToken && array_key_exists('is_public', $value))) {
            unset($value['token']);
        }

        foreach ($value as $key => $child) {
            $value[$key] = self::secrets($child, $keepProjectToken, $keepUserToken);
        }

        return $value;
    }
}
