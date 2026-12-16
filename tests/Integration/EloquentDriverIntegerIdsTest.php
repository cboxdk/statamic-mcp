<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Tests\Integration;

use Cboxdk\StatamicMcp\Mcp\Tools\Routers\EntriesRouter;
use Cboxdk\StatamicMcp\Testing\InteractsWithMcp;
use Cboxdk\StatamicMcp\Tests\TestCase;
use Illuminate\Testing\Fluent\AssertableJson;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Statamic\Eloquent\Entries\EntryModel;
use Statamic\Eloquent\ServiceProvider;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;

/**
 * statamic/eloquent-driver ships two entries tables: string (UUID) ids and
 * auto-incrementing integer ids. EloquentDriverTest covers the first; this
 * covers the second, where $entry->id() is an int. Ids leave the server as
 * strings, as user ids do, so they match the advertised output schema and
 * the string ids clients send back.
 */
class EloquentDriverIntegerIdsTest extends TestCase
{
    use InteractsWithMcp;

    /** Kept on files: MCP neither reads nor writes these. */
    private const FILE_DRIVERS = ['sites', 'tokens', 'addon_settings'];

    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), ...(class_exists(ServiceProvider::class) ? [ServiceProvider::class] : [])];
    }

    protected function resolveApplicationConfiguration($app)
    {
        parent::resolveApplicationConfiguration($app);
        if (! class_exists(ServiceProvider::class)) {
            return;
        }
        $app['config']->set('statamic.eloquent-driver', require self::driverPath('config/eloquent-driver.php'));
        foreach ($app['config']->get('statamic.eloquent-driver') as $key => $config) {
            if (is_array($config) && isset($config['driver']) && ! in_array($key, self::FILE_DRIVERS, true)) {
                $app['config']->set("statamic.eloquent-driver.{$key}.driver", 'eloquent');
            }
        }
        $app['config']->set('statamic.eloquent-driver.entries.model', EntryModel::class);
    }

    protected function defineDatabaseMigrations()
    {
        if (class_exists(ServiceProvider::class)) {
            $this->loadMigrationsFrom(self::driverPath('database/migrations'));
            $this->loadMigrationsFrom(self::driverPath('database/migrations/entries/2024_03_07_100000_create_entries_table.php'));
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(ServiceProvider::class)) {
            $this->markTestSkipped('Install statamic/eloquent-driver to run the Eloquent integration suite.');
        }
        config(['statamic.revisions.enabled' => false, 'statamic.mcp.catalog.searchable' => false]);
        $this->fakeMcpTransport();
        Blueprint::make('page')->setNamespace('collections.pages')->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]])->save();
        Collection::make('pages')->routes('{parent_uri}/{slug}')->structureContents(['root' => false, 'max_depth' => 3])->save();
    }

    private static function driverPath(string $path): string
    {
        return dirname((string) (new \ReflectionClass(ServiceProvider::class))->getFileName(), 2) . '/' . $path;
    }

    /** @return array<string, mixed> */
    private function entries(array $arguments): array
    {
        return (new EntriesRouter)->execute(['collection' => 'pages', ...$arguments]);
    }

    private function createPage(string $slug, ?string $parent = null): string
    {
        $data = ['title' => ucfirst($slug), ...($parent !== null ? ['parent' => $parent] : [])];
        $result = $this->entries(['action' => 'create', 'slug' => $slug, 'data' => $data]);
        $this->assertTrue($result['success'], json_encode($result) ?: '');

        return $result['data']['entry']['id'];
    }

    /**
     * Call through the protocol and validate against the facet's outputSchema,
     * which is what a client such as Claude Code does with structuredContent.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    private function overTheWire(string $facet, array $arguments): array
    {
        $tool = (new EntriesRouter)->facet($facet);
        $schema = json_decode(json_encode($tool->toArray()['outputSchema'], JSON_THROW_ON_ERROR));
        $content = [];
        $this->mcpTool($tool, ['collection' => 'pages', ...$arguments])
            ->assertHasNoErrors()
            ->assertStructuredContent(function (AssertableJson $json) use (&$content): void {
                $content = $json->toArray();
                $json->etc();
            });
        $result = (new Validator)->validate(json_decode(json_encode($content, JSON_THROW_ON_ERROR)), $schema);
        $error = $result->error();
        $this->assertTrue($result->isValid(), $error === null ? '' : json_encode((new ErrorFormatter)->format($error)));

        return $content;
    }

    public function test_the_table_hands_out_integer_ids(): void
    {
        $id = $this->createPage('about');

        $this->assertIsInt(EntryModel::query()->value('id'));
        $this->assertSame((string) EntryModel::query()->value('id'), $id);
    }

    public function test_list_and_get_return_string_ids_that_match_the_output_schema(): void
    {
        $parent = $this->createPage('parent');
        $child = $this->createPage('child', $parent);

        $list = $this->overTheWire('read', ['action' => 'list']);
        $this->assertSame([$parent, $child], array_column($list['data']['items'], 'id'));

        $get = $this->overTheWire('read', ['action' => 'get', 'id' => $child]);
        $this->assertSame($child, $get['data']['entry']['id']);
        $this->assertSame($parent, $get['data']['entry']['parent']);
        $this->assertIsString($get['data']['entry']['version']);

        $projected = $this->overTheWire('read', ['action' => 'get', 'id' => $child, 'fields' => ['entry.id', 'entry.version']]);
        $this->assertSame([$child, $get['data']['entry']['version']], array_column($projected['data']['fields'], 'value'));
    }

    public function test_get_by_slug_and_uri_return_the_same_record(): void
    {
        $parent = $this->createPage('parent');
        $child = $this->createPage('child', $parent);

        $bySlug = $this->overTheWire('read', ['action' => 'get', 'slug' => 'child']);
        $byUri = $this->overTheWire('read', ['action' => 'get', 'uri' => '/parent/child']);

        $this->assertSame($child, $bySlug['data']['entry']['id']);
        $this->assertSame($bySlug['data']['entry'], $byUri['data']['entry']);
    }

    public function test_writes_return_the_version_the_next_write_accepts(): void
    {
        $created = $this->overTheWire('write', ['action' => 'create', 'slug' => 'versioned', 'data' => ['title' => 'One']]);
        $id = $created['data']['entry']['id'];
        $this->assertIsString($id);
        $this->assertIsString($created['data']['entry']['version']);

        $updated = $this->overTheWire('write', ['action' => 'update', 'id' => $id, 'expected_version' => $created['data']['entry']['version'], 'data' => ['title' => 'Two']]);
        $this->assertSame($id, $updated['data']['entry']['id']);

        $stale = $this->entries(['action' => 'update', 'id' => $id, 'expected_version' => $created['data']['entry']['version'], 'data' => ['title' => 'Lost']]);
        $this->assertSame('VERSION_CONFLICT', $stale['code'] ?? $stale['data']['code'] ?? null, json_encode($stale) ?: '');
    }

    public function test_an_entry_cannot_become_its_own_parent_or_move_below_its_descendant(): void
    {
        $parent = $this->createPage('parent');
        $child = $this->createPage('child', $parent);

        foreach ([$parent, $child] as $target) {
            $move = $this->entries(['action' => 'update', 'id' => $parent, 'data' => ['parent' => $target]]);
            $this->assertFalse($move['success'], json_encode($move) ?: '');
            $this->assertStringContainsString('own parent or be moved below its descendant', json_encode($move) ?: '');
        }
    }
}
