<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Tests\Feature;

use Cboxdk\StatamicMcp\Mcp\Resources\BlueprintIndexResource;
use Cboxdk\StatamicMcp\Mcp\Resources\BlueprintResource;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\BlueprintsRouter;
use Cboxdk\StatamicMcp\Testing\InteractsWithMcp;
use Cboxdk\StatamicMcp\Tests\TestCase;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\User;

/**
 * Resources are a read surface alongside tools. The route middleware only
 * authenticates — scope checks are deferred to the primitive — so these tests
 * cover both the content and the authorization gates.
 */
class McpResourcesTest extends TestCase
{
    use InteractsWithMcp;

    private const COLLECTION = 'resource_pages';

    protected function setUp(): void
    {
        parent::setUp();

        Collection::make(self::COLLECTION)->title('Resource Pages')->save();

        Blueprint::make('article')
            ->setNamespace('collections.' . self::COLLECTION)
            ->setContents([
                'title' => 'Article',
                'tabs' => ['main' => ['sections' => [['fields' => [
                    ['handle' => 'title', 'field' => ['type' => 'text', 'required' => true]],
                    ['handle' => 'body', 'field' => ['type' => 'markdown']],
                ]]]]],
            ])
            ->save();
    }

    public function test_index_lists_blueprint_uris(): void
    {
        $this->mcpResource(BlueprintIndexResource::class)
            ->assertOk()
            ->assertSee('statamic://blueprints/collections.' . self::COLLECTION . '/article');
    }

    public function test_a_blueprint_can_be_read_by_uri(): void
    {
        $this->mcpResource(
            BlueprintResource::class,
            ['namespace' => 'collections.' . self::COLLECTION, 'handle' => 'article']
        )
            ->assertOk()
            ->assertSee(['"handle":"article"', '"type":"markdown"']);
    }

    public function test_reading_an_unknown_blueprint_is_a_json_rpc_error_not_contents(): void
    {
        // -32602, as the 2026-07-28 spec requires for a missing resource: never
        // a successful read carrying {"success":false} (cached and shown to the
        // model as the blueprint), and never -32603, which is HTTP 500 and a
        // bare 502 behind a proxy (#55).
        $this->mcpResource(
            BlueprintResource::class,
            ['namespace' => 'collections.' . self::COLLECTION, 'handle' => 'nope']
        )
            ->assertErrorCode(-32602, [
                'uri' => 'statamic://blueprints/collections.' . self::COLLECTION . '/nope',
                'code' => 'NOT_FOUND',
            ])
            ->assertHasErrors(['Blueprint not found']);
    }

    public function test_a_collections_default_blueprint_is_readable_but_not_deletable(): void
    {
        // No saved blueprint file: Statamic uses its default blueprint, named
        // after the singular handle, for every entry in the collection.
        Collection::make('default_pages')->save();

        $this->mcpResource(BlueprintIndexResource::class)
            ->assertSee('statamic://blueprints/collections.default_pages/default_page');
        $this->mcpResource(BlueprintResource::class, ['namespace' => 'collections.default_pages', 'handle' => 'default_page'])
            ->assertOk()->assertSee('"handle":"default_page"');
        $this->mcpTool(BlueprintsRouter::class, ['action' => 'get', 'namespace' => 'collections', 'collection' => 'default_pages', 'handle' => 'default_page'])
            ->assertOk()->assertStructuredContentPath('success', true)->assertStructuredContentPath('data.blueprint.handle', 'default_page');

        // There is no stored record to delete, so delete must not claim it did.
        $deleted = (new BlueprintsRouter)->execute(['action' => 'delete', 'namespace' => 'collections', 'collection' => 'default_pages', 'handle' => 'default_page']);
        $this->assertFalse($deleted['success']);
        $this->assertSame('NOT_FOUND', $deleted['error']['code']);
    }

    public function test_resource_policy_hides_blueprints_from_the_index(): void
    {
        config(['statamic.mcp.tools.blueprints.resources.read' => ['something-else']]);

        $this->mcpResource(BlueprintIndexResource::class)
            ->assertDontSee('/article');
    }

    public function test_blueprint_resources_strip_denied_fields_and_configuration_keys(): void
    {
        config(['statamic.mcp.tools.blueprints.denied_fields' => ['body', 'validate']]);
        $this->mcpResource(BlueprintResource::class, ['namespace' => 'collections.' . self::COLLECTION, 'handle' => 'article'])
            ->assertOk()->assertSee('"handle":"title"')->assertDontSee(['"handle":"body"', '"validate"']);
    }

    public function test_resource_policy_blocks_reading_a_hidden_blueprint(): void
    {
        config(['statamic.mcp.tools.blueprints.resources.read' => ['something-else']]);

        $this->mcpResource(
            BlueprintResource::class,
            ['namespace' => 'collections.' . self::COLLECTION, 'handle' => 'article']
        )
            ->assertErrorCode(-32602)
            ->assertHasErrors(['resource policy'])
            ->assertDontSee('"handle":"title"');
    }

    public function test_blueprints_stay_readable_when_the_writable_tool_is_off(): void
    {
        // A site keeping its content model in Git turns the blueprints tool off
        // because it can create and delete blueprints. That must not take the
        // read-only resource with it — the server's own instructions tell
        // agents to read the blueprint before every write (#54).
        $this->actingInWebContext();
        config(['statamic.mcp.tools.blueprints.enabled' => false]);

        $this->mcpResource(
            BlueprintResource::class,
            ['namespace' => 'collections.' . self::COLLECTION, 'handle' => 'article']
        )
            ->assertOk()
            ->assertSee('"handle":"article"');
    }

    public function test_resources_can_still_be_switched_off_on_their_own(): void
    {
        $this->actingInWebContext();
        config(['statamic.mcp.resources.enabled' => false]);

        $this->mcpResource(BlueprintIndexResource::class)
            ->assertErrorCode(-32602)
            ->assertHasErrors(['MCP resources are disabled']);
    }

    public function test_an_editor_without_configure_permissions_can_be_allowed_to_read(): void
    {
        // Reading schema to shape a write is not the same as editing the content
        // model, and 'configure fields' is an admin permission editors rarely
        // hold. Sites can let the token scope they minted decide instead (#54).
        $this->actingInWebContext(super: false);

        $this->mcpResource(BlueprintIndexResource::class)
            ->assertErrorCode(-32602)
            ->assertHasErrors(['Permission denied: Cannot get blueprints']);

        config(['statamic.mcp.resources.require_statamic_permission' => false]);

        $this->mcpResource(BlueprintIndexResource::class)
            ->assertOk()
            ->assertSee('/article');
    }

    /**
     * Put the resource gates into the mode a real client hits.
     *
     * Without this the tests run as CLI, where denyReason() skips the tool
     * toggle, the token scope and the Statamic permission entirely — so a test
     * of any of those would pass no matter what the code did.
     */
    private function actingInWebContext(bool $super = true): void
    {
        config(['statamic.mcp.security.force_web_mode' => true]);

        $user = User::make()->email(($super ? 'super' : 'editor') . '@example.com');

        if ($super) {
            $user->makeSuper();
        }

        $user->save();

        $this->actingAs($user);
    }
}
