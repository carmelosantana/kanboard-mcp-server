<?php

declare(strict_types=1);

namespace McpServerTests;

use Kanboard\Core\Controller\Runner;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;

/** Runs a browser page of this plugin through Kanboard's router, for tests with a $container. */
trait PageRequests
{
    private function page(string $controller, string $action, array $post = [], ?string $method = null, array $query = []): Response
    {
        $query = ['controller' => $controller, 'action' => $action, 'plugin' => 'McpServer'] + $query;
        $response = new class($this->container) extends Response {
            public int $statusCode = 200;
            public array $headers = [];
            public string $body = '';

            public function withStatusCode($statusCode)
            {
                $this->statusCode = $statusCode;
                return parent::withStatusCode($statusCode);
            }

            public function withHeader($header, $value)
            {
                $this->headers[$header] = $value;
                return parent::withHeader($header, $value);
            }

            public function withBody($body)
            {
                $this->body = $body;
                return parent::withBody($body);
            }

            public function send() {}
        };
        $this->container['response'] = $response;

        $previousPost = $_POST;
        $_POST = $post;
        try {
            $this->container['request'] = new Request($this->container, [
                'REQUEST_METHOD' => $method ?? ($post === [] ? 'GET' : 'POST'),
                'REQUEST_URI' => '/?' . http_build_query($query),
                'PHP_SELF' => '/index.php',
            ], $query, $post);
            $this->container['router']->dispatch();
            (new Runner($this->container))->execute();
        } finally {
            $_POST = $previousPost;
        }

        return $response;
    }
}
