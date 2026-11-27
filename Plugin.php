<?php

namespace Kanboard\Plugin\McpServer;

use Kanboard\Core\Plugin\Base;

class Plugin extends Base
{
    public function initialize()
    {
        require_once __DIR__ . '/vendor-mcp-server/autoload.php';
    }

    public function getPluginName()
    {
        return 'McpServer';
    }

    public function getPluginDescription()
    {
        return 'Model Context Protocol server for Kanboard.';
    }

    public function getPluginVersion()
    {
        return '0.1.0';
    }

    public function getPluginAuthor()
    {
        return 'Carmelo Santana';
    }

    public function getPluginLicense()
    {
        return 'MIT';
    }

    public function getPluginHomepage()
    {
        return 'https://github.com/carmelosantana/kanboard-plugins';
    }

    public function getCompatibleVersion()
    {
        return '>=1.2.49';
    }
}
