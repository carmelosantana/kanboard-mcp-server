<?php

declare(strict_types=1);

namespace Kanboard\Plugin\McpServer\Ops;

/** Request bodies and replies of the endpoints that clients call without a browser session. */
trait ApiReply
{
    /** The body, read up to $max bytes before any authentication; null when larger. */
    private function boundedBody(int $max): ?string
    {
        if (BodyLimit::declaredTooLarge((string) $this->request->getServerVariable('CONTENT_LENGTH'), $max)) {
            return null;
        }
        $stream = ($this->container['mcpServerInput'])();
        try {
            return BodyLimit::read($stream, $max);
        } finally {
            fclose($stream);
        }
    }

    private function respond(int $status, array $headers, string $body): void
    {
        $this->removeSessionCookie();
        $this->response->withStatusCode($status);
        foreach (['Cache-Control' => 'no-store'] + $headers as $name => $value) {
            $this->response->withHeader($name, $value);
        }
        $this->response->withBody($body)->send();
    }

    private function removeSessionCookie(): void
    {
        if (!headers_sent()) {
            header_remove('Set-Cookie');
        }
    }
}
