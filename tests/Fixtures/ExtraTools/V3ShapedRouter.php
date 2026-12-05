<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Tests\Fixtures\ExtraTools;

use Cboxdk\StatamicMcp\Mcp\Tools\BaseRouter;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

/**
 * The router from the v3.7 extending guide, unchanged: it declares its
 * actions in a protected getActions() and has no actions(). Loading it must
 * not be a fatal error, and registering it must be refused with a reason.
 */
#[Name('site-health')]
#[Description('Report the health of this site. Actions: get.')]
class V3ShapedRouter extends BaseRouter
{
    protected function getDomain(): string
    {
        return 'system';
    }

    /** @return array<string, string> */
    protected function getActions(): array
    {
        return ['get' => 'Get the health report'];
    }

    /** @return array<string, string> */
    protected function getTypes(): array
    {
        return [];
    }

    /** @return array<int, string> */
    protected function getRequiredPermissions(string $action, array $arguments): array
    {
        return ['access utilities'];
    }

    /**
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    protected function executeAction(array $arguments): array
    {
        return ['healthy' => true];
    }
}
