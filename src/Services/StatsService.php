<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Services;

use Cboxdk\StatamicMcp\Mcp\Servers\StatamicMcpServer;
use Cboxdk\StatamicMcp\Support\McpConfig;
use Laravel\Mcp\Server\Tool;
use Statamic\Statamic;

/**
 * Statistics service for the MCP dashboard.
 *
 * Provides aggregated stats about tokens, system state,
 * and recent activity for display in the Control Panel.
 */
class StatsService
{
    /**
     * Get system-wide statistics.
     *
     * @return array<string, mixed>
     */
    public function getSystemStats(): array
    {
        return [
            'tool_count' => $this->getToolCount(),
            'statamic_version' => $this->getStatamicVersion(),
            'laravel_version' => app()->version(),
            'web_enabled' => $this->isWebEnabled(),
            'dashboard_enabled' => $this->isDashboardEnabled(),
            'audit_logging' => $this->isAuditLoggingEnabled(),
            'rate_limit_max' => $this->getRateLimitMax(),
        ];
    }

    /**
     * The number of tools a client is offered, counted the way clients see
     * them: each router as its read and its write (or admin) tool, plus the
     * tools other packages registered. A domain disabled in config is left
     * out, as it is from the catalog. A token sees fewer when its scopes do
     * not reach a tool; with the searchable catalog on, some are reached
     * through search_tools rather than listed.
     */
    private function getToolCount(): int
    {
        $tools = array_filter(StatamicMcpServer::presentedTools(), fn (Tool $tool): bool => $tool->eligibleForRegistration());

        return count($tools) + count(StatamicMcpServer::registeredReadTools());
    }

    /**
     * Check if web MCP endpoint is enabled.
     */
    private function isWebEnabled(): bool
    {
        /** @var bool $enabled */
        $enabled = config('statamic.mcp.web.enabled', false);

        return $enabled;
    }

    /**
     * Check if the dashboard is enabled.
     */
    private function isDashboardEnabled(): bool
    {
        /** @var bool $enabled */
        $enabled = config('statamic.mcp.dashboard.enabled', true);

        return $enabled;
    }

    /**
     * Check if audit logging is enabled.
     */
    private function isAuditLoggingEnabled(): bool
    {
        /** @var bool $enabled */
        $enabled = config('statamic.mcp.security.audit_logging', true);

        return $enabled;
    }

    /**
     * Get the configured rate limit max attempts.
     */
    private function getRateLimitMax(): int
    {
        return McpConfig::int('rate_limit.max_attempts', 60);
    }

    /**
     * Get the current Statamic version string.
     */
    private function getStatamicVersion(): string
    {
        return Statamic::version() ?? 'unknown';
    }
}
