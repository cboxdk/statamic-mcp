<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * The `mcp` rate limit, counted in tool calls rather than requests.
 *
 * With the searchable catalog on, one execute_tools request runs up to 25
 * calls, so a per-request limit let a client make 25 times the configured
 * rate. Laravel's limiter has no notion of a request's weight (and renames
 * duplicate keys, so repeating a Limit does not add one), so this charges the
 * batch's extra calls to the same key ThrottleRequests then hits once. A batch
 * that would overrun the window is refused whole; one larger than the whole
 * budget costs the whole budget rather than being refused forever.
 */
final class ThrottleMcpCalls extends ThrottleRequests
{
    /**
     * @param  Request  $request
     * @param  array<int, object{key: string, maxAttempts: int, decaySeconds: int, afterCallback: ?Closure, responseCallback: ?callable}>  $limits
     */
    protected function handleRequest($request, Closure $next, array $limits): Response
    {
        $calls = self::toolCalls($request);
        if ($calls > 1) {
            foreach ($limits as $limit) {
                // Cache stores may hand the counter back as a numeric string.
                $attempts = $this->limiter->attempts($limit->key);
                $used = is_numeric($attempts) ? (int) $attempts : 0;
                if ($used + min($calls, $limit->maxAttempts) > $limit->maxAttempts) {
                    throw $this->buildException($request, $limit->key, $limit->maxAttempts, $limit->responseCallback);
                }
            }
            foreach ($limits as $limit) {
                if (($cost = min($calls, $limit->maxAttempts)) > 1) {
                    $this->limiter->increment($limit->key, $limit->decaySeconds, $cost - 1);
                }
            }
        }

        return parent::handleRequest($request, $next, $limits);
    }

    /**
     * How many tool calls a request makes: the size of an execute_tools batch, else one.
     *
     * The body is decoded only when the searchable catalog is on. It is not
     * pre-filtered on the raw bytes: JSON escapes such as `\u0065xecute_tools`
     * would slip past a substring check and run the batch at the cost of one.
     */
    private static function toolCalls(Request $request): int
    {
        if (! config('statamic.mcp.catalog.searchable', false)) {
            return 1;
        }
        $envelope = json_decode($request->getContent(), true);
        if (! is_array($envelope) || ($envelope['method'] ?? null) !== 'tools/call'
            || ! is_array($envelope['params'] ?? null) || ($envelope['params']['name'] ?? null) !== 'execute_tools') {
            return 1;
        }
        $arguments = $envelope['params']['arguments'] ?? null;
        $calls = is_array($arguments) ? ($arguments['calls'] ?? null) : null;

        return is_array($calls) ? max(1, count($calls)) : 1;
    }
}
