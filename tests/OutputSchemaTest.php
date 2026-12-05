<?php

declare(strict_types=1);

use Cboxdk\StatamicMcp\Mcp\Tools\Routers\AssetsRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\BlueprintsRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\EntriesRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\FormsRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\GlobalsRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\StructuresRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\SystemRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\TermsRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\UsersRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\System\DiscoveryTool;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;

it('returns output schema with standard envelope from all tools', function (string $toolClass) {
    $tool = app($toolClass);
    $schema = new JsonSchemaTypeFactory;
    $output = $tool->outputSchema($schema);

    expect($output)->toBeArray()
        ->and($output)->toHaveKey('success')
        ->and($output)->toHaveKey('data')
        ->and($output)->toHaveKey('meta')
        ->and($output)->toHaveKey('error')
        ->and($output)->toHaveKey('warnings');
})->with([
    EntriesRouter::class,
    TermsRouter::class,
    GlobalsRouter::class,
    FormsRouter::class,
    BlueprintsRouter::class,
    StructuresRouter::class,
    AssetsRouter::class,
    UsersRouter::class,
    SystemRouter::class,
    DiscoveryTool::class,
]);

it('defines every property a nested required names, as strict Ajv requires', function (string $toolClass) {
    // Ajv's strictRequired refuses `required: ["error"]` in a subschema that
    // does not define `error`; the success branch's `not` did exactly that,
    // so every outputSchema failed to compile in a strict client.
    $schema = app($toolClass)->toArray()['outputSchema'];
    $not = $schema['then']['not'];

    expect(array_diff($not['required'], array_keys((array) ($not['properties'] ?? []))))->toBe([])
        ->and(json_encode($not))->toBe('{"properties":{"error":{}},"required":["error"]}');
})->with([
    EntriesRouter::class,
    FormsRouter::class,
    SystemRouter::class,
    DiscoveryTool::class,
]);
