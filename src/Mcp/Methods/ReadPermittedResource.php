<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Mcp\Methods;

use Cboxdk\StatamicMcp\Mcp\Exceptions\ResourceReadRefused;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server\Methods\ReadResource;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Throwable;

/**
 * resources/read that answers a refused or missing resource with a JSON-RPC error.
 *
 * Returning the refusal as contents made it a successful read: a client cached
 * it (the blueprint resources hint 60 s) and handed `{"success":false}` to the
 * model as if it were the resource. Response::error() is no answer either:
 * laravel/mcp's ReadResource is not Errable, so it becomes -32603 and HTTP 500,
 * which a proxy shows as a bare 502 with the reason gone (#55).
 *
 * So the refusal is -32602 (Invalid Params), the code the 2026-07-28 spec
 * requires for a resource that does not exist (SEP-2164), with the reason in
 * the message and `data.code`. A resource the caller may not read is refused
 * the same way: to that caller the URI names nothing readable, and the HTTP
 * answer is 400 with the message intact. An error result is never cached.
 */
final class ReadPermittedResource extends ReadResource
{
    /**
     * The refusals that mean "this URI names nothing you can read". Any other
     * failure (INTERNAL, an unknown or missing code) is the server's, -32603.
     */
    private const REFUSALS = ['INVALID_URI', 'NOT_FOUND', 'FORBIDDEN', 'PERMISSION_DENIED', 'SCOPE_MISSING', 'VALIDATION'];

    protected function callHandler(callable $handler, JsonRpcRequest $request): mixed
    {
        try {
            return $handler();
        } catch (ResourceReadRefused $refused) {
            $uri = $request->get('uri');

            throw new JsonRpcException(
                $refused->getMessage(),
                in_array($refused->details['code'] ?? null, self::REFUSALS, true)
                    ? ErrorCode::INVALID_PARAMS->value : ErrorCode::INTERNAL_ERROR->value,
                $request->id,
                [...(is_string($uri) ? ['uri' => $uri] : []), ...$refused->details],
            );
        } catch (Throwable $throwable) {
            throw $this->toJsonRpcException($throwable, $request->id);
        }
    }
}
