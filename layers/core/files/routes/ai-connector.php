<?php

declare(strict_types=1);

use App\Infrastructure\Mcp\Servers\ConnectorServer;
use ESoul\LaravelAiConnector\AiConnector;

// The MCP endpoint (config ai-connector.path). The package puts the switch (404 while off) and the guard (401 JSON with the
// OAuth challenge for anybody without a valid connection) in front; the limiter allows a number of calls per minute per connection
// and per user (AiConnectorServiceProvider). The discovery and OAuth routes are the package's.
AiConnector::route(ConnectorServer::class)->middleware('throttle:ai-connector');
