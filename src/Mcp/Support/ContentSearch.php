<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Mcp\Support;

use Cboxdk\StatamicMcp\Auth\ResourcePolicy;
use Cboxdk\StatamicMcp\Authorization\McpAuthorizer;
use Cboxdk\StatamicMcp\Mcp\DataTransferObjects\ErrorCode;
use Cboxdk\StatamicMcp\Mcp\Exceptions\ToolFailure;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\AssetsRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\EntriesRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\TermsRouter;
use Cboxdk\StatamicMcp\Support\McpContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Statamic\Contracts\Assets\Asset;
use Statamic\Contracts\Entries\Entry;
use Statamic\Contracts\Search\Searchable;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Facades\Search;
use Statamic\Facades\Site;
use Statamic\Search\Index;
use Statamic\Search\Searchables\Providers;

/** Search hits are candidates, never authorization or a source of stored values. */
final class ContentSearch
{
    /** @return list<Index> */
    public function indexes(string $handle, ?string $site): array
    {
        $indexes = Search::indexes()->whereInstanceOf(Index::class)
            ->filter(fn (Index $index): bool => $index->handle() === $handle && ($site === null || $index->locale() === null || $index->locale() === $site))
            ->values()->all();
        if ($indexes === [] || ($site !== null && ! Site::get($site) instanceof \Statamic\Sites\Site)) {
            throw new ToolFailure(ErrorCode::NotFound, 'Search index or site not found.', 'handle');
        }

        return array_values($indexes);
    }

    /**
     * The readable hits, in reference order, stopping once `$stopAfter` are found.
     *
     * Comb scores every indexed record in memory either way; what this bounds
     * is the expensive part after it: loading each hit's record and running
     * the full read authorization on it. A page needs offset + limit readable
     * hits plus one to know another page exists, so the caller passes that and
     * nothing past it is loaded or authorized. Fewer than `$stopAfter` items
     * means the list is complete.
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $handle, ?string $site, string $query, ?int $stopAfter = null): array
    {
        $references = [];
        foreach ($this->indexes($handle, $site) as $index) {
            // Hosted drivers may return only one provider page without a total
            // or continuation. Never present that subset as the complete search.
            if (! $index instanceof \Statamic\Search\Comb\Index) {
                throw new ToolFailure(ErrorCode::Validation, 'MCP search currently supports the native local index only. Hosted index pagination is not available.', 'handle');
            }
            // A read must never trigger ensureExists() and rebuild an index.
            if (! $index->exists()) {
                throw new ToolFailure(ErrorCode::NotFound, 'Search index is not built. A system administrator can run reindex.', 'handle');
            }
            // The raw hits only (what search()->get() hydrates from), so no
            // record is loaded before it is known to be needed.
            foreach ($index->lookup($query) as $hit) {
                if (is_array($hit) && is_string($hit['reference'] ?? null)) {
                    $references[$hit['reference']] = true;
                }
            }
        }
        // Stable paging, without exposing global scores, snippets or raw index data.
        ksort($references);

        $items = [];
        $routers = [];
        foreach (array_chunk(array_keys($references), 100) as $chunk) {
            foreach ($this->records($chunk) as $record) {
                if ($record instanceof Entry) {
                    $router = $routers['entry'] ??= new EntriesRouter;
                    $args = ['collection' => $record->collectionHandle(), 'id' => (string) $record->id(), 'site' => $record->locale()];
                    $type = 'entry';
                } elseif ($record instanceof Term) {
                    $router = $routers['term'] ??= new TermsRouter;
                    $args = ['taxonomy' => $record->taxonomyHandle(), 'id' => $record->id(), 'site' => $record->locale()];
                    $type = 'term';
                } elseif ($record instanceof Asset) {
                    $router = $routers['asset'] ??= new AssetsRouter;
                    $args = ['resource_type' => 'asset', 'container' => $record->containerHandle(), 'path' => $record->path()];
                    $type = 'asset';
                } else {
                    // Custom providers and CP users/addons have no content read contract.
                    continue;
                }
                $domain = $router->domain();
                if (! config("statamic.mcp.tools.{$domain}.enabled", true)
                    || app(ResourcePolicy::class)->getDeniedFields($domain) !== []
                    || app(McpAuthorizer::class)->denial($router->describeCall('get', $args)) !== null) {
                    // Even a hit's presence can reveal a protected field's value.
                    // Shared indexes cannot remove those fields per caller.
                    continue;
                }
                if ($site !== null && isset($args['site']) && $args['site'] !== $site) {
                    continue;
                }
                if (! McpContext::isCli() && (Gate::denies('view', $record)
                    || (isset($args['site']) && Gate::denies('view', Site::get($args['site']))))) {
                    continue;
                }
                $items[] = ['resource_type' => $type, ...$args, 'title' => $record->toSearchResult()->getCpTitle()];
                if ($stopAfter !== null && count($items) >= $stopAfter) {
                    return $items;
                }
            }
        }

        return $items;
    }

    /**
     * Load the records behind a run of search references, in the same order.
     *
     * @param  list<string>  $references
     *
     * @return list<Searchable>
     */
    private function records(array $references): array
    {
        $found = [];
        foreach (collect($references)->groupBy(fn (string $reference): string => Str::before($reference, '::')) as $prefix => $group) {
            try {
                $provider = app(Providers::class)->getByPrefix((string) $prefix);
                $records = $provider->find($group->map(fn (string $reference): string => Str::after($reference, $prefix . '::'))->values()->all());
            } catch (\Throwable) {
                // A provider no longer registered: its hits have no readable record.
                continue;
            }
            foreach ($records as $record) {
                if ($record instanceof Searchable) {
                    $found[$record->getSearchReference()] = $record;
                }
            }
        }

        return array_values(array_filter(array_map(fn (string $reference): ?Searchable => $found[$reference] ?? null, $references)));
    }
}
