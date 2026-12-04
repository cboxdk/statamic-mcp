<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Mcp\Exceptions;

/**
 * A resource read that cannot be answered: the URI is malformed, names nothing,
 * or names something the caller may not read.
 *
 * Thrown by a resource and turned into a JSON-RPC error by ReadPermittedResource,
 * so a refusal is never a successful resources/read (which a client would cache
 * and treat as the resource's contents). The message is safe to show the caller.
 */
final class ResourceReadRefused extends \RuntimeException
{
    /**
     * @param  array<string, mixed>  $details  Machine-readable reason, at least `code`.
     */
    public function __construct(string $message, public readonly array $details)
    {
        parent::__construct($message);
    }
}
