<?php

declare(strict_types=1);

use Cboxdk\StatamicMcp\Mcp\Exceptions\ResourceReadRefused;
use Cboxdk\StatamicMcp\Mcp\Methods\ReadPermittedResource;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Transport\JsonRpcRequest;

/*
 * A refused resource read is -32602 (to this caller the URI names nothing
 * readable). A read that failed on the server is -32603, not a refusal.
 */

function rrecRead(?string $code): JsonRpcException
{
    $method = new ReflectionMethod(ReadPermittedResource::class, 'callHandler');
    try {
        $method->invoke(new ReadPermittedResource, function () use ($code): never {
            throw new ResourceReadRefused('Could not read.', $code === null ? [] : ['code' => $code]);
        }, new JsonRpcRequest(1, 'resources/read', ['uri' => 'statamic://entries/pages/default/1']));
    } catch (JsonRpcException $error) {
        return $error;
    }
    throw new LogicException('The read did not fail.');
}

it('answers a refusal with invalid params', function (string $code) {
    $error = rrecRead($code);

    expect($error->getCode())->toBe(-32602)
        ->and($error->data()['code'] ?? null)->toBe($code);
})->with(['INVALID_URI', 'NOT_FOUND', 'FORBIDDEN', 'PERMISSION_DENIED', 'SCOPE_MISSING', 'VALIDATION']);

it('answers a server failure with internal error', function (?string $code) {
    expect(rrecRead($code)->getCode())->toBe(-32603);
})->with(['INTERNAL', 'INTERNAL_ERROR', 'TOO_LARGE', null]);
