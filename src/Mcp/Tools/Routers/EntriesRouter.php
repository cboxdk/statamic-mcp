<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Mcp\Tools\Routers;

use Cboxdk\StatamicMcp\Auth\ResourcePolicy;
use Cboxdk\StatamicMcp\Auth\TokenScope;
use Cboxdk\StatamicMcp\Auth\TokenService;
use Cboxdk\StatamicMcp\Authorization\InstallationProfile;
use Cboxdk\StatamicMcp\Contracts\CollectionTreeEditor;
use Cboxdk\StatamicMcp\Mcp\DataTransferObjects\ErrorCode;
use Cboxdk\StatamicMcp\Mcp\Exceptions\FieldFormatException;
use Cboxdk\StatamicMcp\Mcp\Exceptions\ToolFailure;
use Cboxdk\StatamicMcp\Mcp\Support\ConditionalFieldsValidator;
use Cboxdk\StatamicMcp\Mcp\Support\SeoProFieldData;
use Cboxdk\StatamicMcp\Mcp\Tools\BaseRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Concerns\ChecksResourceVersions;
use Cboxdk\StatamicMcp\Mcp\Tools\Concerns\HandlesRevisions;
use Cboxdk\StatamicMcp\Mcp\Tools\Concerns\ParsesDateValues;
use Cboxdk\StatamicMcp\Mcp\Tools\Concerns\SanitizesFieldData;
use Cboxdk\StatamicMcp\Mcp\Tools\RouterAction;
use Cboxdk\StatamicMcp\Storage\Tokens\McpTokenData;
use Cboxdk\StatamicMcp\Support\McpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema as JsonSchemaContract;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Rules\UniqueEntryValue;
use Statamic\Structures\Page;
use Statamic\Support\Str;

#[Name('statamic-entries')]
#[Title('Statamic Entries')]
#[Description('Statamic collection entries: pages, posts and other content, with drafts, publishing, localizations and revisions. Field values follow the collection blueprint\'s _format_spec.')]
class EntriesRouter extends BaseRouter
{
    use ChecksResourceVersions;
    use HandlesRevisions;

    /** The values of Entry::status(). */
    private const ENTRY_STATUSES = ['published', 'scheduled', 'expired', 'draft'];

    /**
     * Entry properties a list may filter by besides the blueprint's fields.
     * Collection and site are arguments of their own.
     */
    private const FILTER_PROPERTIES = ['id', 'slug', 'title', 'published', 'status', 'date', 'uri', 'parent', 'origin'];

    use ParsesDateValues;
    use SanitizesFieldData;

    protected function additionalTokenScopes(string $action, array $arguments): array
    {
        $data = is_array($arguments['data'] ?? null) ? $arguments['data'] : [];
        $scopes = in_array($action, ['create', 'update'], true) && array_key_exists('parent', $data) ? [TokenScope::StructuresAdmin] : [];
        if (in_array($action, ['create', 'localize'], true) && ! empty($data['published'])) {
            $scopes[] = TokenScope::EntriesPublish;
        }
        // Scope discovery also runs before authentication. Never inspect a
        // protected record to decide which grants a request needs.
        if ($action === 'update' && array_key_exists('published', $data)) {
            $scopes[] = TokenScope::EntriesPublish;
        }

        return $scopes;
    }

    protected function filterOutputFields(array $result): array
    {
        // Kept only in the encrypted operation receipt for delete authorization.
        unset($result['_deleted_authors']);
        $result = parent::filterOutputFields($result);

        if (is_array($record = $result['entry'] ?? null) && is_string($record['collection'] ?? null)) {
            // A stored operation result may outlive access to another site.
            foreach (['origin', 'localizations'] as $key) {
                $relations = $key === 'origin' ? [$record[$key] ?? null] : ($record[$key] ?? []);
                $readable = [];
                foreach (is_array($relations) ? $relations : [] as $relation) {
                    $related = is_array($relation) && is_string($relation['id'] ?? null) ? Entry::find($relation['id']) : null;
                    if ($related !== null && $this->canReadRelatedEntry($related, $record['collection'])) {
                        $readable[] = $relation;
                    }
                }
                if (array_key_exists($key, $record)) {
                    $result['entry'][$key] = $key === 'origin' ? ($readable[0] ?? null) : $readable;
                }
            }
        }

        foreach (['blueprint', 'origin', 'localizations', 'merged_data'] as $field) {
            if (in_array($field, app(ResourcePolicy::class)->getDeniedFields('entries'), true)
                && isset($result['entry']) && is_array($result['entry'])) {
                unset($result['entry'][$field]);
            }
        }

        // Parent is metadata beside entry.data, which the base filter handles.
        foreach (['entries', 'structures'] as $domain) {
            if (in_array('parent', app(ResourcePolicy::class)->getDeniedFields($domain), true)
                && isset($result['entry']) && is_array($result['entry'])) {
                unset($result['entry']['parent']);
            }
        }

        return $result;
    }

    protected function filterInputFields(array $arguments): array
    {
        $data = is_array($arguments['data'] ?? null) ? $arguments['data'] : [];
        if (array_key_exists('parent', $data)) {
            if (! in_array($arguments['action'] ?? '', ['create', 'update'], true)) {
                throw ValidationException::withMessages(['parent' => 'Parent is supported only on create and update.']);
            }
            foreach (['entries', 'structures'] as $domain) {
                if (in_array('parent', app(ResourcePolicy::class)->getDeniedFields($domain), true)) {
                    throw new ToolFailure(ErrorCode::Forbidden, 'Parent changes are denied by resource policy.', 'parent');
                }
            }
        }
        if (array_key_exists('parent', $arguments)) {
            throw ValidationException::withMessages(['parent' => 'Send the parent inside data.parent.']);
        }

        return parent::filterInputFields($arguments);
    }

    protected function getDomain(): string
    {
        return 'entries';
    }

    protected function defineSchema(JsonSchemaContract $schema): array
    {
        return array_merge(parent::defineSchema($schema), [

            'collection' => JsonSchema::string()
                ->description('Collection handle, e.g. blog or products.')
                ->required(),

            'blueprint' => JsonSchema::string()
                ->description('For create: exact handle of a blueprint belonging to this collection. Omit to use the collection default.'),

            'id' => JsonSchema::string()
                ->description('Entry UUID; see action for requirements and get alternatives.'),

            'site' => JsonSchema::string()
                ->description(
                    'Site handle, e.g. en; defaults to the default site, or by id to the entry\'s own. For localize: the target site.'
                ),

            'data' => JsonSchema::object()
                ->description(
                    'Field values matching the collection blueprint, including nested bard/replicator/grid. First read statamic-blueprints-read get for required fields and _format_spec. '
                    . 'data.parent sets the collection/site tree parent on create/update: entry id or null for root. Requires reorder permission, entries:write and structures:admin. With revisions on a published entry, parent must be the only change.'
                ),

            'slug' => JsonSchema::string()
                ->description('For create: entry slug (defaults to the title). For get: exact slug in the collection and site, instead of id or uri. For update, pass "slug" inside data.'),

            'uri' => JsonSchema::string()
                ->description('For get: exact site-relative URI, such as /blog/hello, instead of id or slug. The entry must belong to the named collection.'),

            'filters' => JsonSchema::object()
                ->description('List exact-match key/scalar pairs. Keys: blueprint fields or id, slug, title, published, date, uri, parent, origin, status. Unknown keys are refused. Example: {"status":"scheduled"}; statuses: published, scheduled, expired, draft.'),

            'include_unpublished' => JsonSchema::boolean()
                ->description('Include draft/unpublished entries in list results. Default: false, which still lists scheduled and expired entries because they are published; read each entry\'s status, or filter by it'),

            'sort' => JsonSchema::string()
                ->description('Readable blueprint field or record property, optionally :asc or :desc (default id:asc). Example title:asc or date:desc. Ties use id:asc. Computed status cannot be sorted.'),

            'limit' => JsonSchema::integer()
                ->description('Maximum results to return (default: 50, max: 1000)'),

            'cursor' => JsonSchema::string()
                ->description('next_cursor from the previous page. Keep the other arguments unchanged. Omit to start again.'),

            'expected_version' => JsonSchema::string()
                ->description('Version from the last get/create/update. Any intervening change causes VERSION_CONFLICT without saving; reread and redo. Omit for an unconditional write. See action for supported writes.'),

            'revision_state' => JsonSchema::string()
                ->description('Which state of the entry get returns: "published" (default) the live data, "working_copy" the unpublished working copy, "latest" the working copy when there is one, else the published data')
                ->enum(['published', 'working_copy', 'latest']),

            'merge_sets' => JsonSchema::boolean()
                ->description(
                    'Update only, top-level replicator fields; refused when data holds a bard or grid field. True merges by required item id: replace matching items in place, append new ids, retain unsent items. To remove or reorder, send the full array with merge_sets off.'
                ),

            'revision_message' => JsonSchema::string()
                ->description('Optional message to attach to a revision (for update, publish, unpublish, publish_working_copy actions)'),

            'revision_id' => JsonSchema::string()
                ->description('Timestamp-based revision ID (required for get_revision and restore_revision actions). Use list_revisions to discover available IDs'),
        ]);
    }

    /**
     * Route actions to appropriate handlers with security checks.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    protected function executeAction(array $arguments): array
    {
        $action = is_string($arguments['action'] ?? null) ? $arguments['action'] : '';

        // Collection is required for all entry operations
        if (empty($arguments['collection'])) {
            return $this->createErrorResponse('Collection handle is required for entry operations')->toArray();
        }

        $collectionHandle = is_string($arguments['collection']) ? $arguments['collection'] : '';
        if (! Collection::find($collectionHandle)) {
            return $this->missingResource('Collection', $collectionHandle, 'collection',
                Collection::all()->filter(fn ($collection): bool => $this->isCliContext() || User::current()?->can('view', $collection) === true)->map->handle()->all(),
                $arguments,
            )->toArray();
        }

        $siteError = $this->validateSiteHandle($arguments);
        if ($siteError) {
            return $siteError;
        }

        if (in_array($action, self::VERSIONED_ACTIONS, true) && isset($arguments['expected_version'])) {
            return $this->withExpectedVersion($arguments, fn (): array => $this->dispatchEntryAction($action, $arguments));
        }

        return $this->withVersion($action, $this->dispatchEntryAction($action, $arguments));
    }

    /** Write actions that act on one existing entry and can check its version first. */
    private const VERSIONED_ACTIONS = ['update', 'delete', 'publish', 'unpublish', 'restore_revision', 'publish_working_copy'];

    /**
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    private function dispatchEntryAction(string $action, array $arguments): array
    {
        return match ($action) {
            'list' => $this->listEntries($arguments),
            'get' => $this->getEntry($arguments),
            'create' => $this->createEntry($arguments),
            'localize' => $this->localizeEntry($arguments),
            'update' => $this->updateEntry($arguments),
            'delete' => $this->deleteEntry($arguments),
            'publish' => $this->publishEntry($arguments),
            'unpublish' => $this->unpublishEntry($arguments),
            'list_revisions' => $this->listRevisionsAction($arguments),
            'get_revision' => $this->getRevisionAction($arguments),
            'restore_revision' => $this->restoreRevisionAction($arguments),
            'publish_working_copy' => $this->publishWorkingCopyAction($arguments),
            default => $this->createErrorResponse("Action {$action} not supported for entries")->toArray(),
        };
    }

    /**
     * The entry's stored state as an opaque token: its file data, slug and
     * date, plus its working copy when revisions are on. Any write to the
     * entry, from MCP or not, changes it. Tree position is not part of it.
     */
    private function entryVersion(EntryContract $entry): string
    {
        $workingCopy = null;
        if ($this->entryRevisionsEnabled($entry) && $entry->hasWorkingCopy()) {
            $workingCopy = $entry->workingCopy()?->attributes();
        }

        return self::resourceVersion([
            'data' => $entry->fileData(),
            'slug' => $entry->slug(),
            'date' => $entry->hasDate() ? $entry->date()?->toIso8601String() : null,
            'working_copy' => $workingCopy,
        ]);
    }

    protected function currentResourceVersion(array $arguments): ?string
    {
        $entry = $this->resolveTargetEntry($arguments);

        return $entry === null ? null : $this->entryVersion($entry);
    }

    protected function authorizeReplay(string $action, array $result): void
    {
        if (! $this->isWebContext() || ! is_array($record = $result['entry'] ?? null)) {
            return;
        }
        $id = is_string($record['id'] ?? null) ? $record['id'] : '';
        $collection = is_string($record['collection'] ?? null) ? $record['collection'] : '';
        $site = is_string($record['site'] ?? null) ? $record['site'] : '';
        $entry = Entry::find($id);
        // A delete receipt still carries content. Check its original authors
        // and site under today's policies, without resurrecting the record.
        if ($entry === null && $action === 'delete' && Collection::find($collection) !== null && is_array($record['data'] ?? null)) {
            $entry = Entry::make()->id($id)->collection($collection)->locale($site)->data($record['data']);
            if (is_array($result['_deleted_authors'] ?? null)) {
                $entry->set('author', $result['_deleted_authors']);
            }
            if (is_string($record['blueprint'] ?? null)) {
                $entry->blueprint($record['blueprint']);
            }
        }
        if ($entry === null || $entry->collectionHandle() !== $collection
            || $this->authorizeEntrySite($site) !== null) {
            throw new ToolFailure(ErrorCode::Forbidden, 'Permission denied: Cannot access this stored entry result.');
        }
        if (in_array($action, ['create', 'localize'], true)) {
            $origin = $action === 'localize' ? $entry->origin() : null;
            if (User::current()?->can('create', [EntryContract::class, $entry->collection(), $entry->site()]) !== true
                || ($action === 'localize' && ! $origin instanceof EntryContract)
                || ($origin instanceof EntryContract && $this->authorizeResolvedEntry('updateEntry', $origin) !== null)) {
                throw new ToolFailure(ErrorCode::Forbidden, 'Permission denied: Cannot access this stored entry result.');
            }
        } elseif ($this->authorizeResolvedEntry(match ($action) {
            'delete' => 'deleteEntry',
            'publish', 'unpublish', 'publish_working_copy' => 'publishEntry',
            default => 'updateEntry',
        }, $entry) !== null) {
            throw new ToolFailure(ErrorCode::Forbidden, 'Permission denied: Cannot access this stored entry result.');
        }
    }

    /**
     * Report the entry's version after a successful single-entry action, so a
     * caller can pass it back as expected_version on its next write.
     *
     * @param  array<string, mixed>  $result
     *
     * @return array<string, mixed>
     */
    private function withVersion(string $action, array $result): array
    {
        if ($action === 'delete' || ($result['success'] ?? true) === false
            || ! is_array($result['entry'] ?? null) || ! is_string($result['entry']['id'] ?? null)) {
            return $result;
        }

        // Read what was stored, not the instance just saved: a database
        // repository keeps that in Blink without the columns it filled on save,
        // so its version never matched the next call's read.
        Blink::flush();
        $entry = Entry::find($result['entry']['id']);
        if ($entry !== null) {
            if ($this->isWriteAction($action)) {
                $effective = $entry;
                if (($result['working_copy'] ?? false) || ($result['restored_as_working_copy'] ?? false)) {
                    $workingCopy = $entry->workingCopy();
                    if ($workingCopy !== null) {
                        $effective = $entry->makeFromRevision($workingCopy);
                    }
                }
                $result['entry'] = array_replace($result['entry'], $this->entryRecord($effective));
            }
            $result['entry']['version'] = $this->entryVersion($entry);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function entryRecord(EntryContract $entry, bool $includeMerged = false): array
    {
        $origin = $entry->origin();
        $origin = $origin instanceof EntryContract && $this->canReadRelatedEntry($origin, $entry->collectionHandle()) ? $origin : null;
        $localizations = [];
        foreach ($entry->collection()->sites() as $site) {
            $localized = $entry->in($site);
            if ($localized instanceof EntryContract && $localized->id() !== $entry->id() && $this->canReadRelatedEntry($localized, $entry->collectionHandle())) {
                $localizations[] = ['id' => (string) $localized->id(), 'site' => $localized->site()->handle()];
            }
        }

        return [
            'id' => (string) $entry->id(),
            'collection' => $entry->collectionHandle(),
            'parent' => app(CollectionTreeEditor::class)->parent($entry),
            'blueprint' => $entry->blueprint()?->handle(),
            'origin' => $origin ? ['id' => (string) $origin->id(), 'site' => $origin->site()->handle()] : null,
            'localizations' => $localizations,
            'site' => $entry->site()->handle(),
            'slug' => $entry->slug(),
            'published' => $entry->published(),
            'status' => $entry->status(),
            'date' => $entry->date()?->toISOString(),
            'last_modified' => $entry->lastModified()?->toISOString(),
            'url' => $entry->url(),
            'data' => $entry->data()->all(),
            // Keep overrides distinct: replaying a read must not turn inherited
            // values into permanent local overrides.
            // Only reads include inherited values. Operation snapshots must not
            // retain content from another entry whose access can change later.
            ...($includeMerged && $entry->hasOrigin() ? ['merged_data' => app(ResourcePolicy::class)->filterFields('entries', $this->readableEntryValues($entry))] : []),
        ];
    }

    private function canReadRelatedEntry(EntryContract $related, string $collection): bool
    {
        $token = request()->attributes->get('mcp_token');
        if (! McpContext::isCli() && $token instanceof McpTokenData
            && ! app(TokenService::class)->hasScope($token, TokenScope::EntriesRead)) {
            return false;
        }

        return $related->collectionHandle() === $collection
            && app(ResourcePolicy::class)->canAccess('entries', $related->collectionHandle(), 'read')
            && $this->authorizeResolvedEntry('getEntry', $related) === null;
    }

    /** @return array<string, mixed> */
    private function readableEntryValues(EntryContract $entry): array
    {
        foreach ($entry->ancestors() as $origin) {
            if (! $this->canReadRelatedEntry($origin, $entry->collectionHandle())) {
                return $entry->data()->all();
            }
        }

        return $entry->values()->all();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  callable(): array<string, mixed>  $write
     *
     * @return array<string, mixed>
     */
    private function withExpectedVersion(array $arguments, callable $write): array
    {
        $id = is_string($arguments['id'] ?? null) ? $arguments['id'] : '';
        $action = is_string($arguments['action'] ?? null) ? $arguments['action'] : '';

        return $this->writeIfVersionMatches(
            $arguments['expected_version'],
            'entry',
            $id,
            function () use ($arguments, $action): string|array {
                $entry = $this->resolveTargetEntry($arguments);
                if ($entry === null) {
                    return $this->missingTargetEntry($arguments);
                }

                // A conflict reports the current version, so refuse a caller
                // the handler would refuse before telling them anything.
                return $this->authorizeResolvedEntry(match ($action) {
                    'delete' => 'deleteEntry',
                    'publish', 'unpublish', 'publish_working_copy' => 'publishEntry',
                    default => 'updateEntry',
                }, $entry) ?? $this->entryVersion($entry);
            },
            fn (): array => $this->withVersion($action, $write()),
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string>
     */
    protected function getRequiredPermissions(string $action, array $arguments): array
    {
        $collection = is_string($arguments['collection'] ?? '') ? ($arguments['collection'] ?? '') : '';

        return match ($action) {
            'list', 'get', 'list_revisions', 'get_revision' => ["view {$collection} entries"],
            'create' => ["create {$collection} entries"],
            'update', 'restore_revision' => ["edit {$collection} entries"],
            'delete' => ["delete {$collection} entries"],
            'localize' => ["create {$collection} entries"],
            'publish', 'unpublish', 'publish_working_copy' => ["publish {$collection} entries"],
            default => [],
        };
    }

    /**
     * List entries with filtering and pagination.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    private function listEntries(array $arguments): array
    {
        $collection = is_string($arguments['collection']) ? $arguments['collection'] : '';
        $site = $this->resolveSiteHandle($arguments);
        $includeUnpublished = $this->getBooleanArgument($arguments, 'include_unpublished', false);
        $pagination = $this->getPaginationArgs($arguments, 50, 1000);
        $limit = $pagination['limit'];
        $offset = $pagination['offset'];
        if ($policyError = $this->authorizeEntrySite($site)) {
            return $policyError;
        }
        $query = Entry::query()
            ->where('collection', $collection)
            ->where('site', $site);
        $filters = is_array($arguments['filters'] ?? null) ? $arguments['filters'] : [];
        if ($filterError = $this->validateListFilters(
            $filters,
            Collection::find($collection)?->entryBlueprints() ?? [],
            self::FILTER_PROPERTIES,
        )) {
            return $filterError;
        }
        // An entry's status is computed from published, its date and the collection's
        // date behavior, so it has to go through whereStatus(); where('status') throws.
        // Asking for a status is explicit, so include_unpublished doesn't narrow it.
        $status = $filters['status'] ?? null;
        unset($filters['status']);
        if ($status !== null) {
            if (! is_string($status) || ! in_array($status, self::ENTRY_STATUSES, true)) {
                return $this->createErrorResponse(
                    'Invalid status filter. Use one of: ' . implode(', ', self::ENTRY_STATUSES)
                )->toArray();
            }

            $query->whereStatus($status);
        } elseif (! $includeUnpublished) {
            $query->where('published', true);
        }
        foreach ($filters as $field => $value) {
            $query->where((string) $field, $value);
        }
        [$sort, $direction] = $this->listSort($arguments['sort'] ?? null, Collection::find($collection)?->entryBlueprints() ?? [], array_values(array_diff(self::FILTER_PROPERTIES, ['status'])));
        $total = $query->count();
        $query->orderBy($sort, $direction);
        if ($sort !== 'id') {
            $query->orderBy('id');
        }
        $entries = $query->offset($offset)->limit($limit)->get();
        $data = $entries->map(function ($entry) {
            return [
                'id' => (string) $entry->id(),
                'slug' => $entry->slug(),
                'title' => $entry->get('title', $entry->slug()),
                'published' => $entry->published(),
                'status' => $entry->status(),
                'date' => $entry->date()?->toISOString(),
                'last_modified' => $entry->lastModified()?->toISOString(),
                'url' => $entry->url(),
            ];
        })->all();

        return [
            ...$this->buildPage($data, $total, $offset, $arguments),
            'collection' => $collection,
            'site' => $site,
        ];
    }

    /**
     * Get a specific entry.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    private function getEntry(array $arguments): array
    {
        $identifiers = array_intersect_key($arguments, array_flip(['id', 'slug', 'uri']));
        if (count($identifiers) !== 1) {
            return $this->createErrorResponse('Get requires exactly one of id, slug or uri.', field: 'id')->toArray();
        }
        $key = (string) array_key_first($identifiers);
        $identifier = $identifiers[$key];
        if (! is_string($identifier) || $identifier === '') {
            return $this->createErrorResponse("{$key} must be a non-empty string.", field: $key)->toArray();
        }
        $id = is_string($arguments['id'] ?? null) ? $arguments['id'] : '';
        $site = $this->resolveSiteHandle($arguments);
        $version = is_string($arguments['revision_state'] ?? null) ? $arguments['revision_state'] : 'published';
        $entry = $id !== '' ? $this->resolveEntryInCollection($id, $arguments) : null;
        if (isset($arguments['slug'])) {
            $matches = Entry::query()->where('collection', $arguments['collection'])->where('site', $site)->where('slug', $arguments['slug'])->limit(2)->get();
            if ($matches->count() > 1) {
                return $this->createErrorResponse('This slug matches more than one entry. Use id or uri.', field: 'slug')->toArray();
            }
            $entry = $matches->first();
        } elseif (isset($arguments['uri'])) {
            $found = Entry::findByUri($identifier, $site);
            // A structured collection answers the tree's Page, not the entry.
            if ($found instanceof Page) {
                $found = $found->entry();
            }
            $entry = $found?->collectionHandle() === $arguments['collection'] ? $found : null;
        }
        if ($entry === null) {
            return $this->missingResource('Entry', $identifier, $key)->toArray();
        }
        // By id without a site, return exactly the entry the id names, as the
        // writes do (resolveTargetEntry), so its version fits the next write.
        $siteNamed = is_string($arguments['site'] ?? null) && $arguments['site'] !== '';
        if ($entry->site()->handle() !== $site && ($id === '' || $siteNamed)) {
            $localizedEntry = $entry->in($site);
            if (! $localizedEntry) {
                return $this->createErrorResponse("Entry not available in site: {$site}", code: ErrorCode::NotFound, field: 'site')->toArray();
            }
            $entry = $localizedEntry;
        }
        if ($policyError = $this->authorizeResolvedEntry(__FUNCTION__, $entry)) {
            return $policyError;
        }
        $entryVersion = $entry;
        if ($version === 'working_copy' || $version === 'latest') {
            if ($this->entryRevisionsEnabled($entry) && $entry->hasWorkingCopy()) {
                $workingCopy = $entry->workingCopy();
                if ($workingCopy !== null) {
                    /** @var \Statamic\Entries\Entry $entryVersion */
                    $entryVersion = $entry->makeFromRevision($workingCopy);
                }
            } elseif ($version === 'working_copy') {
                return $this->createErrorResponse('No working copy exists for this entry')->toArray();
            }
        }
        $response = [
            'entry' => $this->entryRecord($entryVersion, includeMerged: true),
        ];
        // Include revision status metadata when revisions are enabled
        if ($this->entryRevisionsEnabled($entry)) {
            $response['revision_status'] = $this->getRevisionStatusMeta($entry);
        }

        return $response;
    }

    /**
     * Create a new entry.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    private function createEntry(array $arguments): array
    {
        $collectionHandle = is_string($arguments['collection']) ? $arguments['collection'] : '';
        /** @var \Statamic\Contracts\Entries\Collection $collection */
        $collection = Collection::find($collectionHandle);
        $site = $this->resolveSiteHandle($arguments);
        /** @var array<string, mixed> $data */
        $data = is_array($arguments['data'] ?? []) ? ($arguments['data'] ?? []) : [];
        $parentRequested = array_key_exists('parent', $data);
        $requestedParent = $data['parent'] ?? null;
        unset($data['parent']);
        if ($policyError = $this->authorizeEntrySite($site)) {
            return $policyError;
        }
        // Without data.published, the collection decides, as in the CP's create form.
        $entry = Entry::make()
            ->collection($collection)
            ->locale($site)
            ->published((bool) $collection->defaultPublishState());
        // Set slug from arguments (or data, for callers that send it as a
        // field value) or generate from title. Slug is an entry property,
        // not a data key, so it never stays in $data.
        $requestedSlug = $arguments['slug'] ?? $data['slug'] ?? null;
        unset($data['slug']);
        if (! empty($requestedSlug)) {
            $requestedSlug = is_string($requestedSlug) ? $requestedSlug : '';

            // Use Statamic's built-in validation for unique slugs
            $slugValidator = Validator::make(['slug' => $requestedSlug], [
                'slug' => [
                    'required',
                    'string',
                    new UniqueEntryValue($collection->handle(), null, $site),
                ],
            ]);

            if ($slugValidator->fails()) {
                $errors = $slugValidator->errors()->get('slug');
                /** @var array<string> $flatErrors */
                $flatErrors = array_map(fn ($error) => is_string($error) ? $error : implode(', ', (array) $error), $errors);

                return $this->createErrorResponse('Slug validation failed: ' . implode(', ', $flatErrors))->toArray();
            }

            $entry->slug($requestedSlug);
        } elseif (! $entry->slug() && isset($data['title'])) {
            $titleValue = $data['title'];
            $entry->slug(Str::slug(is_string($titleValue) ? $titleValue : '', '-', $entry->site()->lang()));
        }
        // Extract published — it's a first-class entry property, not a data field
        if (array_key_exists('published', $data)) {
            $entry->published((bool) $data['published']);
            unset($data['published']);
        }
        // For dated collections, parse the date and set it on the entry.
        // Keep a normalized copy in data so the FieldsValidator sees the required field.
        if (array_key_exists('date', $data) && $collection->dated()) {
            try {
                $parsedDate = $this->parseDateValue($data['date']);
                $entry->date($parsedDate);
                $data['date'] = $parsedDate->format('Y-m-d\TH:i:s.v\Z');
            } catch (\Throwable $e) {
                return $this->createErrorResponse("Invalid date value: {$e->getMessage()}")->toArray();
            }
        }
        // Pin the blueprint to this collection before resolving it.
        //
        // Entry::blueprint() memoizes into Blink under
        // "entry-{$this->id()}-blueprint", and an unsaved entry has no id,
        // so every new entry shares the key "entry--blueprint". A web
        // request creates at most one entry and never notices; this server
        // is long-lived, so the second create in a different collection was
        // handed the first collection's blueprint, and every field the two
        // did not share was dropped from a write that reported success (#52).
        //
        // Assigning the handle goes through Statamic's fluent setter, which
        // forgets that key. The getter below then runs the normal resolution
        // path, so EntryBlueprintFound listeners still fire and addons that
        // inject fields keep working.
        $requestedBlueprint = $arguments['blueprint'] ?? null;
        if ($requestedBlueprint !== null && (! is_string($requestedBlueprint)
            || ! $collection->entryBlueprints()->contains(fn (Blueprint $candidate): bool => $candidate->handle() === $requestedBlueprint))) {
            return $this->createErrorResponse('blueprint must name a blueprint belonging to this collection.', field: 'blueprint',
                validValues: $collection->entryBlueprints()->map->handle()->values()->all())->toArray();
        }
        $collectionBlueprint = $collection->entryBlueprint($requestedBlueprint);
        if ($collectionBlueprint !== null) {
            $entry->blueprint($collectionBlueprint->handle());
        }
        // Get blueprint and validate field data
        $blueprint = $entry->blueprint();
        if (! $blueprint) {
            return $this->createErrorResponse('Cannot create entry: Blueprint not found for this collection. A blueprint is required for data validation.', code: ErrorCode::NotFound)->toArray();
        }
        // Without the right to edit other authors' entries, the caller is the
        // author, as in EntriesController::store. The stdio operator is trusted.
        if (($user = $this->authorLockedUser($collection, $blueprint)) !== null) {
            $data['author'] = [$user->id()];
        }
        // Strip entry-level metadata and coerce values to expected types
        $data = $this->sanitizeIncomingFieldData($blueprint, $data);

        // Add slug to data for validation if it's set
        $dataWithSlug = $data;
        if ($entry->slug()) {
            $dataWithSlug['slug'] = $entry->slug();
        }

        // Use Statamic's Fields Validator for blueprint-based validation,
        // then process through fieldtypes for storage format (matches CP pipeline).
        try {
            $fields = $blueprint->fields()->addValues($dataWithSlug);

            // Resolve blueprint-level rule placeholders — Statamic's
            // default slug field carries
            // `new UniqueEntryValue({collection}, {id}, {site})`,
            // which needs {collection} and {site} filled in ({id}
            // resolves to null: nothing to exclude on create).
            (new ConditionalFieldsValidator)
                ->fields($fields)
                ->withConditionValues($dataWithSlug)
                ->withContext([
                    'entry' => $entry,
                    'collection' => $collection,
                    'site' => $site,
                ])
                ->withReplacements([
                    'collection' => $collection->handle(),
                    'site' => $site,
                ])
                ->validate();

            // Process through fieldtypes (Terms strips prefixes,
            // Bard normalizes nodes, Relationship wraps values, etc.)
            // and store only what the caller sent. addValues()
            // populates every field in the blueprint, so taking all
            // of values() wrote an explicit null for each field left
            // alone — a value, not an absence, which later updates
            // merged into their validation payload and failed on.
            /** @var array<string, mixed> $processed */
            $processed = $fields->process()->values()->except(['slug', 'date'])->all();
            $processed = SeoProFieldData::restoreEmptyValues($blueprint, $processed, $data);

            $entry->data($this->withPassthroughKeys(array_intersect_key($processed, $data), $data, $blueprint));
        } catch (ValidationException $e) {
            return $this->formatValidationError($e);
        } catch (\Throwable $e) {
            throw $e;
        }
        if ($parentRequested) {
            app(CollectionTreeEditor::class)->validate($entry, $requestedParent);
        }
        if (! $this->entryRevisionsEnabled($entry) && $entry->published()
            && ($policyError = $this->authorizeResolvedEntry('publishEntry', $entry))) {
            if (is_array($arguments['data'] ?? null) && ! empty($arguments['data']['published'])) {
                return $policyError;
            }
            $entry->published(false);
        }
        // Revision-aware create: use store() which saves as unpublished
        // and creates an initial revision (matches CP behavior)
        if ($this->entryRevisionsEnabled($entry)) {
            $this->storeInitialRevision($entry, $arguments);
        } else {
            $this->persistStatamic(fn () => $this->touchedBy($entry)->save());
        }
        if ($parentRequested) {
            try {
                $this->persistStatamic(fn () => app(CollectionTreeEditor::class)->move($entry, $requestedParent));
            } catch (\Throwable $e) {
                // This call created the entry; do not leave a partial creation behind.
                $this->persistStatamic(fn () => $entry->delete());
                throw $e;
            }
        }
        // Clear relevant caches
        $this->clearCachesAfterWrite(['stache', 'static']);
        $response = [
            'entry' => [
                'id' => (string) $entry->id(),
                'slug' => $entry->slug(),
                'collection' => $entry->collectionHandle(),
                'parent' => app(CollectionTreeEditor::class)->parent($entry),
                'site' => $entry->site()->handle(),
                'published' => $entry->published(),
                'status' => $entry->status(),
                'url' => $entry->url(),
                'title' => $entry->get('title'),
                'data' => $entry->data()->all(),
            ],
            'created' => true,
        ];
        if ($this->entryRevisionsEnabled($entry)) {
            $response['revision_status'] = $this->getRevisionStatusMeta($entry);
        }

        return $response;
    }

    /**
     * Entry data keys Statamic reads back itself, outside the blueprint.
     *
     * `Entry::template()` and `Entry::layout()` both fall back to
     * `$this->get(...)`, so a per-entry template is stored as ordinary entry
     * data — but a blueprint need not declare a field for it, and most do not.
     * The write pipeline runs values through
     * `Fields::addValues()->process()->values()`, which only knows blueprint
     * handles, so without this these keys are dropped and the write reports
     * success having changed nothing.
     *
     * Deliberately a closed list: merging back every unrecognised key would
     * reintroduce exactly the silent junk writes `reject_unknown_fields`
     * exists to stop. `parent` is not in it — `Entry::parent()` derives from
     * the structure tree rather than entry data, so storing it would be inert.
     *
     * @var array<int, string>
     */
    private const PASSTHROUGH_DATA_KEYS = ['template', 'layout'];

    /**
     * Carry the passthrough keys from the incoming payload into processed data.
     *
     * A blueprint that declares the field has already handled it through the
     * normal pipeline, so it is left alone.
     *
     * @param  array<string, mixed>  $processed
     * @param  array<string, mixed>  $incoming
     *
     * @return array<string, mixed>
     *
     * @throws FieldFormatException
     */
    private function withPassthroughKeys(array $processed, array $incoming, Blueprint $blueprint): array
    {
        foreach (self::PASSTHROUGH_DATA_KEYS as $key) {
            if (! array_key_exists($key, $incoming) || $blueprint->hasField($key)) {
                continue;
            }

            $value = $incoming[$key];

            if ($value !== null && ! is_string($value)) {
                throw new FieldFormatException(
                    "Field [{$key}] must be a string or null, received " . get_debug_type($value) . '.'
                );
            }

            $processed[$key] = $value;
        }

        return $processed;
    }

    /**
     * Merge replicator items into the entry's stored array, addressed by the
     * `id` every item already carries: an existing id is replaced in place, a
     * new one appended, and unsent items left alone.
     *
     * Top-level replicators only, and replace-or-append only. Removing and
     * reordering stay with a full-array write, where the intent is
     * unambiguous. Bard is excluded because most of its nodes carry no id.
     *
     * @param  array<string, mixed>  $data
     *
     * @return array<string, mixed>
     *
     * @throws FieldFormatException
     */
    private function mergeReplicatorSets(Blueprint $blueprint, EntryContract $entry, array $data): array
    {
        /** @var SupportCollection<string, Field> $fields */
        $fields = $blueprint->fields()->all();

        foreach ($data as $handle => $incoming) {
            $field = $fields->get($handle);

            // Bard and Grid also hold lists, but merge_sets cannot merge them:
            // sending part of one would silently replace the rest.
            if ($field instanceof Field && in_array($field->type(), ['bard', 'grid'], true)) {
                throw new FieldFormatException(
                    "Field [{$handle}] is a {$field->type()} field, and merge_sets only merges replicator fields. "
                    . 'Send the complete value with merge_sets off; nothing was saved.'
                );
            }

            if (! $field instanceof Field || $field->type() !== 'replicator') {
                continue;
            }

            if (! is_array($incoming)) {
                throw new FieldFormatException("Field [{$handle}] must be an array of replicator items to merge.");
            }

            $stored = $entry->get($handle);
            $stored = is_array($stored) ? array_values($stored) : [];

            $positions = [];
            foreach ($stored as $index => $item) {
                if (is_array($item) && is_string($item['id'] ?? null)) {
                    $positions[$item['id']] = $index;
                }
            }

            $merged = $stored;
            $seen = [];

            foreach (array_values($incoming) as $index => $item) {
                if (! is_array($item)) {
                    throw new FieldFormatException("Field [{$handle}.{$index}] must be a replicator item object when merge_sets is on.");
                }

                $id = $item['id'] ?? null;

                if (! is_string($id) || $id === '') {
                    throw new FieldFormatException(
                        "Field [{$handle}.{$index}] needs an \"id\" when merge_sets is on — that is how the item to replace is found. "
                        . 'Read the entry to get the ids, or turn merge_sets off to replace the whole array.'
                    );
                }

                if (isset($seen[$id])) {
                    throw new FieldFormatException("Field [{$handle}] sends id \"{$id}\" more than once; ids must be unique within the array.");
                }

                $seen[$id] = true;

                if (isset($positions[$id])) {
                    $merged[$positions[$id]] = $item;

                    continue;
                }

                $merged[] = $item;
            }

            $data[$handle] = array_values($merged);
        }

        return $data;
    }

    /**
     * Create an entry's localization in another site.
     *
     * Uses Statamic's makeLocalization() rather than an assembled entry, so
     * the origin is set — untranslated fields keep falling back — and a
     * structured collection places it in the target site's tree.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    private function localizeEntry(array $arguments): array
    {
        $id = is_string($arguments['id'] ?? null) ? $arguments['id'] : '';
        $site = $this->resolveSiteHandle($arguments);
        /** @var array<string, mixed> $data */
        $data = is_array($arguments['data'] ?? null) ? $arguments['data'] : [];
        $entry = $this->resolveEntryInCollection($id, $arguments);
        if ($entry === null) {
            return $this->missingResource('Entry', $id, 'id')->toArray();
        }
        if ($policyError = $this->authorizeResolvedEntry(__FUNCTION__, $entry)) {
            return $policyError;
        }
        $collection = $entry->collection();
        if (! in_array($site, $collection->sites()->all(), true)) {
            return $this->createErrorResponse(
                "Collection [{$collection->handle()}] is not available in site [{$site}]. Available: "
                . $collection->sites()->join(', ') . '.'
            )->toArray();
        }
        if ($entry->site()->handle() === $site) {
            return $this->createErrorResponse(
                "Entry [{$id}] already originates in site [{$site}]. Use the update action instead."
            )->toArray();
        }
        if ($entry->in($site) !== null) {
            return $this->createErrorResponse(
                "Entry [{$id}] already has a localization in site [{$site}]. Use the update action with site [{$site}] to edit it."
            )->toArray();
        }
        if ($policyError = $this->authorizeEntrySite($site)) {
            return $policyError;
        }
        // makeLocalization() copies the origin's state; the CP's localize
        // stores a draft, so only data.published publishes it.
        $localization = $entry->makeLocalization($site)->published(false);
        if (array_key_exists('published', $data)) {
            if (! is_bool($data['published'])) {
                return $this->createErrorResponse('data.published must be a boolean.', field: 'data.published')->toArray();
            }
            $localization->published($data['published']);
            unset($data['published']);
        }
        $blueprint = $localization->blueprint();
        if (! $blueprint) {
            return $this->createErrorResponse('Cannot localize entry: Blueprint not found. A blueprint is required for data validation.', code: ErrorCode::NotFound)->toArray();
        }
        // The localization inherits the origin's author, as with the CP's localize action.
        if ($this->authorLockedUser($localization->collection(), $blueprint) !== null) {
            unset($data['author']);
        }
        // An empty localization inherits everything from the origin, which
        // is the normal starting point for a translator.
        if ($data !== []) {
            if (array_key_exists('slug', $data)) {
                $requestedSlug = is_string($data['slug']) ? $data['slug'] : '';
                unset($data['slug']);

                if ($requestedSlug !== '') {
                    $localization->slug($requestedSlug);
                }
            }

            try {
                $data = $this->sanitizeIncomingFieldData($blueprint, $data);

                // Slug is an entry property, not a data key, so it is absent
                // from the payload. Statamic's default blueprint marks it
                // required, so validation has to see the localization's own
                // value or every localize fails (cf. #39). The id replacement
                // excludes this entry from UniqueEntryValue, which the origin
                // would otherwise trip.
                $dataWithSlug = $data;
                $localizationSlug = $localization->slug();
                if (is_string($localizationSlug) && $localizationSlug !== '') {
                    $dataWithSlug['slug'] = $localizationSlug;
                }

                $fields = $blueprint->fields()->addValues($dataWithSlug);

                // Validate the full values, inherited ones included, as
                // EntriesController::update does; a required field set on
                // the origin is satisfied. Only the sent keys are stored.
                $values = $this->sanitizeStoredFieldDataForValidation($blueprint,
                    $this->mergeStoredDataForValidation($localization->values()->all(), $dataWithSlug));

                (new ConditionalFieldsValidator)
                    ->fields($blueprint->fields()->addValues($values))
                    ->withConditionValues($values)
                    ->withContext([
                        'entry' => $localization,
                        'collection' => $collection,
                        'site' => $site,
                    ])
                    ->withReplacements([
                        'collection' => $collection->handle(),
                        'id' => (string) $localization->id(),
                        'site' => $site,
                    ])
                    ->validate();

                // Store only what the caller actually sent. addValues()
                // populates every field in the blueprint, so taking all of
                // values() would write an explicit null for each field the
                // translator left alone — which both defeats the fallback
                // to the origin and poisons later updates, since update
                // validates the stored data merged with the incoming and
                // those nulls fail rules the field would otherwise skip.
                $processed = $fields->process()->values()->except(['slug', 'date'])->all();
                $processed = SeoProFieldData::restoreEmptyValues($blueprint, $processed, $data);

                $localization->data(
                    $this->withPassthroughKeys(array_intersect_key($processed, $data), $data, $blueprint)
                );
            } catch (ValidationException $e) {
                return $this->formatValidationError($e);
            } catch (\Throwable $e) {
                throw $e;
            }
        }
        if (! $this->entryRevisionsEnabled($localization) && $localization->published()
            && ($policyError = $this->authorizeResolvedEntry('publishEntry', $localization))) {
            if (is_array($arguments['data'] ?? null) && ! empty($arguments['data']['published'])) {
                return $policyError;
            }
            $localization->published(false);
        }
        if ($this->entryRevisionsEnabled($localization)) {
            $this->storeInitialRevision($localization, $arguments);
        } else {
            $this->persistStatamic(fn () => $this->touchedBy($localization)->save());
        }
        $this->clearCachesAfterWrite(['stache', 'static']);
        $response = [
            'entry' => [
                'id' => (string) $localization->id(),
                'slug' => $localization->slug(),
                'collection' => $localization->collectionHandle(),
                'site' => $localization->site()->handle(),
                'origin_site' => $entry->site()->handle(),
                'published' => $localization->published(),
                'status' => $localization->status(),
                'url' => $localization->url(),
                'title' => $localization->get('title'),
                'data' => $localization->data()->all(),
            ],
            'localized' => true,
        ];
        if ($this->entryRevisionsEnabled($localization)) {
            $response['revision_status'] = $this->getRevisionStatusMeta($localization);
        }

        return $response;
    }

    /**
     * Update an existing entry.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    private function updateEntry(array $arguments): array
    {
        $data = is_array($arguments['data'] ?? null) ? $arguments['data'] : [];
        // Ignoring it reported success for a rename that never happened.
        if (array_key_exists('slug', $arguments)) {
            return $this->createErrorResponse('To change the slug on update, pass it inside data: {"data": {"slug": "new-slug"}}. Nothing was saved.')->toArray();
        }
        $parentRequested = array_key_exists('parent', $data);
        $requestedParent = $data['parent'] ?? null;
        unset($data['parent']);
        $entry = $this->resolveTargetEntry($arguments);
        if ($entry === null) {
            return $this->missingTargetEntry($arguments);
        }
        $site = $entry->site()->handle();
        if ($policyError = $this->authorizeResolvedEntry(__FUNCTION__, $entry)) {
            return $policyError;
        }
        // Resource-dependent profile checks follow authentication and the
        // concrete site/author policy, so denials cannot reveal draft state.
        if (app(InstallationProfile::class)->name() === 'editor' && $entry->published()) {
            return $this->createErrorResponse('Editor updates require an unpublished entry.', code: ErrorCode::Forbidden)->toArray();
        }
        $entry = clone $entry;
        if ($parentRequested && $this->entryRevisionsEnabled($entry) && $entry->published()) {
            if ($data !== []) {
                return $this->createErrorResponse('Move a published entry separately from content edits when revisions are enabled.')->toArray();
            }
            $parent = $this->persistStatamic(fn () => app(CollectionTreeEditor::class)->move($entry, $requestedParent));

            return ['entry' => ['id' => (string) $entry->id(), 'parent' => $parent], 'updated' => true];
        }
        // Extract published — it's a first-class entry property
        if (array_key_exists('published', $data)) {
            if ($this->entryRevisionsEnabled($entry)) {
                return $this->createErrorResponse(
                    'The published flag cannot be changed via update when revisions are enabled. Use the publish or unpublish action instead.'
                )->toArray();
            }

            if ((bool) $data['published'] !== $entry->published()
                && ($policyError = $this->authorizeResolvedEntry('publishEntry', $entry))) {
                return $policyError;
            }
            $entry->published((bool) $data['published']);
            unset($data['published']);
        }
        // A published entry's edits go to its working copy, so build on it,
        // as EntriesController::update does; otherwise the next edit drops
        // the previous one. Validation and merge_sets see the draft too. The
        // live state decides where the save goes: a working copy restored
        // from a draft revision must not turn this into a direct unpublish.
        if ($this->entryRevisionsEnabled($entry) && $entry->published()) {
            /** @var \Statamic\Entries\Entry $entry */
            $entry = $entry->fromWorkingCopy()->published(true);
        }
        // Handle slug separately *before* blueprint validation. Slug is
        // an entry property, not a data key, so a requested change is
        // applied to the entry object and removed from $data. This
        // dedicated check passes the entry's id as the $except argument,
        // so it gives a precise error without rejecting the entry's own
        // slug as "already taken" (issue #27). The blueprint validation
        // below re-validates the applied slug with resolved rule
        // placeholders.
        if (array_key_exists('slug', $data)) {
            $newSlug = is_string($data['slug']) ? $data['slug'] : '';
            $slugValidator = Validator::make(['slug' => $newSlug], [
                'slug' => [
                    'required',
                    'string',
                    new UniqueEntryValue($entry->collectionHandle(), $entry->id(), $site),
                ],
            ]);

            if ($slugValidator->fails()) {
                $errors = $slugValidator->errors()->get('slug');
                /** @var array<string> $flatErrors */
                $flatErrors = array_map(fn ($error) => is_string($error) ? $error : implode(', ', (array) $error), $errors);

                return $this->createErrorResponse('Slug validation failed: ' . implode(', ', $flatErrors))->toArray();
            }

            $entry->slug($newSlug);
            unset($data['slug']);
        }
        // For dated collections, parse the date and set it on the entry.
        // Keep a normalized copy in data so the FieldsValidator sees the required field.
        if (array_key_exists('date', $data) && $entry->collection()->dated()) {
            try {
                $parsedDate = $this->parseDateValue($data['date']);
                $entry->date($parsedDate);
                $data['date'] = $parsedDate->format('Y-m-d\TH:i:s.v\Z');
            } catch (\Throwable $e) {
                return $this->createErrorResponse("Invalid date value: {$e->getMessage()}")->toArray();
            }
        }
        // Validate data against blueprint before saving
        $blueprint = $entry->blueprint();
        if (! $blueprint) {
            return $this->createErrorResponse('Cannot update entry: Blueprint not found. A blueprint is required for data validation.', code: ErrorCode::NotFound)->toArray();
        }
        // The stored author stays, as in EntriesController::update.
        if ($this->authorLockedUser($entry->collection(), $blueprint) !== null) {
            unset($data['author']);
        }
        if (! empty($data)) {
            if (($arguments['merge_sets'] ?? false) === true) {
                try {
                    $data = $this->mergeReplicatorSets($blueprint, $entry, $data);
                } catch (FieldFormatException $e) {
                    return $this->createErrorResponse($e->getMessage())->toArray();
                }
            }

            // Strip entry-level metadata and coerce values to expected types
            $incomingSeoData = $data;
            $data = SeoProFieldData::merge($blueprint, $data, $entry->data()->all());
            $data = $this->sanitizeIncomingFieldData($blueprint, $data);

            // Validate incoming data against blueprint.
            // We merge with existing data so required-field rules pass for
            // unchanged fields — minus stored nulls, which would otherwise
            // fail rules on fields the caller never sent (see
            // mergeStoredDataForValidation). If the full-merge validation
            // throws a TypeError (common with third-party fieldtypes like
            // SEO Pro whose preProcessValidatable can't handle stored data
            // formats), we fall back to validating only the incoming fields.
            // A localization's values include what it inherits from its
            // origin, as in EntriesController::update; merge() below still
            // stores only the sent keys.
            $mergedData = $this->mergeStoredDataForValidation($entry->values()->all(), $data);
            $mergedData = $this->sanitizeStoredFieldDataForValidation($blueprint, $mergedData);

            // Slug and date are entry properties, not data keys, so the
            // merged payload never contains them on its own. Statamic's
            // default blueprint declares slug as `required`, so validation
            // must see the entry's effective values or every update fails
            // with "The Slug field is required" (issue #39). Safe to
            // re-validate the slug: withReplacements() below resolves
            // `UniqueEntryValue({collection}, {id}, {site})` with this
            // entry's id, excluding it from the uniqueness check — the
            // exact false positive #27 was about.
            $entryPropertyValues = [];
            $entrySlug = $entry->slug();
            if (is_string($entrySlug) && $entrySlug !== '') {
                $entryPropertyValues['slug'] = $entrySlug;
            }
            $entryDate = $entry->date();
            if (! array_key_exists('date', $data) && $entry->collection()->dated() && $entryDate !== null) {
                $entryPropertyValues['date'] = $entryDate->format('Y-m-d\TH:i:s.v\Z');
            }
            $mergedData = array_merge($mergedData, $entryPropertyValues);

            $validationContext = [
                'entry' => $entry,
                'collection' => $entry->collection(),
                'site' => $site,
            ];

            $ruleReplacements = [
                'id' => (string) $entry->id(),
                'collection' => $entry->collectionHandle(),
                'parent' => app(CollectionTreeEditor::class)->parent($entry),
                'site' => $site,
            ];

            try {
                (new ConditionalFieldsValidator)
                    ->fields($blueprint->fields()->addValues($mergedData))
                    ->withConditionValues($mergedData)
                    ->withContext($validationContext)
                    ->withReplacements($ruleReplacements)
                    ->validate();
            } catch (ValidationException $e) {
                return $this->formatValidationError($e);
            } catch (\TypeError $e) {
                // A TypeError in the validation pipeline typically means a
                // third-party fieldtype's preProcessValidatable or extraRules
                // cannot handle the stored data format.  Fall back to
                // validating only the incoming fields — the existing data was
                // already valid when it was saved.
                try {
                    (new ConditionalFieldsValidator)
                        ->fields($blueprint->fields()->addValues(array_merge($data, $entryPropertyValues)))
                        ->withConditionValues($mergedData)
                        ->withContext($validationContext)
                        ->withReplacements($ruleReplacements)
                        ->validate();
                } catch (ValidationException $inner) {
                    return $this->formatValidationError($inner);
                } catch (\Throwable $inner) {
                    throw $inner;
                }
            } catch (\Throwable $e) {
                throw $e;
            }

            // Remove date — it's already set on the entry object
            unset($data['date']);

            // Process incoming data through fieldtypes for storage format
            $incomingKeys = array_keys($data);
            /** @var array<string, mixed> $processedData */
            $processedData = $blueprint->fields()->addValues($data)
                ->process()->values()
                ->only($incomingKeys)
                ->all();

            $processedData = SeoProFieldData::restoreEmptyValues($blueprint, $processedData, $data);
            $processedData = SeoProFieldData::preserveOmitted($blueprint, $processedData, $incomingSeoData, $entry->data()->all());
            $data = $this->withPassthroughKeys($processedData, $data, $blueprint);
        }
        if ($parentRequested) {
            // Routes can depend on fields such as title, not only slug.
            // Validate the final values without changing the stored entry.
            $proposedEntry = clone $entry;
            $proposedEntry->merge($data);
            app(CollectionTreeEditor::class)->validate($proposedEntry, $requestedParent);
        }
        // Revision-aware save: if revisions enabled and entry is published,
        // save to working copy instead of directly modifying the published entry
        if ($this->entryRevisionsEnabled($entry) && $entry->published()) {
            return $this->saveAsWorkingCopy($entry, $data, is_string($arguments['revision_message'] ?? null) ? $arguments['revision_message'] : null);
        }
        $this->persistStatamic(fn () => $this->touchedBy($entry->merge($data))->save());
        if ($parentRequested) {
            $this->persistStatamic(fn () => app(CollectionTreeEditor::class)->move($entry, $requestedParent));
        }
        // Clear relevant caches
        $this->clearCachesAfterWrite(['stache', 'static']);
        $response = [
            'entry' => [
                'id' => (string) $entry->id(),
                'slug' => $entry->slug(),
                'collection' => $entry->collectionHandle(),
                'parent' => app(CollectionTreeEditor::class)->parent($entry),
                'site' => $entry->site()->handle(),
                'published' => $entry->published(),
                'status' => $entry->status(),
                'last_modified' => $entry->lastModified()?->toISOString(),
                'url' => $entry->url(),
            ],
            'updated' => true,
        ];
        if ($this->entryRevisionsEnabled($entry)) {
            $response['revision_status'] = $this->getRevisionStatusMeta($entry);
        }

        return $response;
    }

    /**
     * Delete an entry.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    private function deleteEntry(array $arguments): array
    {
        $entry = $this->resolveTargetEntry($arguments);
        if ($entry === null) {
            return $this->missingTargetEntry($arguments);
        }
        if ($policyError = $this->authorizeResolvedEntry(__FUNCTION__, $entry)) {
            return $policyError;
        }
        $entryData = [...$this->entryRecord($entry), 'version' => $this->entryVersion($entry)];
        $authors = $entry->authors()->all();
        $this->persistStatamic(fn () => $entry->delete());
        // Clear relevant caches
        $this->clearCachesAfterWrite(['stache', 'static']);

        return [
            'entry' => $entryData,
            'deleted' => true,
            '_deleted_authors' => $authors,
        ];
    }

    /**
     * Publish an entry.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    private function publishEntry(array $arguments): array
    {
        $entry = $this->resolveTargetEntry($arguments);
        if ($entry === null) {
            return $this->missingTargetEntry($arguments);
        }
        if ($policyError = $this->authorizeResolvedEntry(__FUNCTION__, $entry)) {
            return $policyError;
        }
        /** @var \Statamic\Entries\Entry $entry */
        // Use Statamic's built-in publish() which delegates to publishWorkingCopy()
        // when revisions are enabled, or sets published(true)->save() otherwise
        $entry = clone $entry;
        $publishedEntry = $this->persistStatamic(fn () => $entry->publish($this->revisionOptions($arguments)));
        if ($publishedEntry instanceof \Statamic\Entries\Entry) {
            $entry = $publishedEntry;
        }
        // Clear relevant caches
        $this->clearCachesAfterWrite(['stache', 'static']);
        $response = [
            'entry' => [
                'id' => (string) $entry->id(),
                'slug' => $entry->slug(),
                'published' => $entry->published(),
                'status' => $entry->status(),
                'date' => $entry->date()?->toISOString(),
                'url' => $entry->url(),
            ],
            'published' => true,
        ];
        if ($this->entryRevisionsEnabled($entry)) {
            $response['revision_status'] = $this->getRevisionStatusMeta($entry);
        }

        return $response;
    }

    /**
     * Unpublish an entry.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    private function unpublishEntry(array $arguments): array
    {
        $entry = $this->resolveTargetEntry($arguments);
        if ($entry === null) {
            return $this->missingTargetEntry($arguments);
        }
        if ($policyError = $this->authorizeResolvedEntry(__FUNCTION__, $entry)) {
            return $policyError;
        }
        /** @var \Statamic\Entries\Entry $entry */
        // Use Statamic's built-in unpublish() which delegates to unpublishWorkingCopy()
        // when revisions are enabled, or sets published(false)->save() otherwise
        $entry = clone $entry;
        if ($this->entryRevisionsEnabled($entry)) {
            $unpublishedEntry = $this->persistStatamic(fn () => $entry->unpublish($this->revisionOptions($arguments)));
        } else {
            // Native unpublish() discards save()'s false return value.
            $this->persistStatamic(fn () => $entry->published(false)->save());
            $unpublishedEntry = $entry;
        }
        if ($unpublishedEntry instanceof \Statamic\Entries\Entry) {
            $entry = $unpublishedEntry;
        }
        // Clear relevant caches
        $this->clearCachesAfterWrite(['stache', 'static']);
        $response = [
            'entry' => [
                'id' => (string) $entry->id(),
                'slug' => $entry->slug(),
                'published' => $entry->published(),
                'status' => $entry->status(),
            ],
            'unpublished' => true,
        ];
        if ($this->entryRevisionsEnabled($entry)) {
            $response['revision_status'] = $this->getRevisionStatusMeta($entry);
        }

        return $response;
    }

    protected function actions(): array
    {
        return [
            RouterAction::read('list', 'List a collection\'s entries', needs: ['collection'], optional: ['site', 'filters', 'sort', 'include_unpublished', 'limit', 'cursor']),
            RouterAction::read('get', 'Get one entry by id, slug or uri, with local overrides, inherited values and version', needs: ['collection', 'id|slug|uri'], optional: ['site', 'revision_state', 'fields']),
            RouterAction::edit('create', 'Create an entry; data holds field values in the shapes the collection\'s blueprint gives them', needs: ['collection', 'data'], optional: ['site', 'slug', 'blueprint', 'revision_message']),
            RouterAction::edit('update', 'Update an entry; a published entry with revisions enabled gets a working copy', needs: ['collection', 'id', 'data'], optional: ['site', 'expected_version', 'merge_sets', 'revision_message']),
            RouterAction::edit('localize', 'Create an entry\'s localization in another site; untranslated fields keep falling back to the origin', needs: ['collection', 'id', 'site'], optional: ['data', 'revision_message']),
            RouterAction::delete('delete', 'Delete an entry', needs: ['collection', 'id'], optional: ['site', 'expected_version']),
            RouterAction::publish('publish', 'Publish an entry, promoting its working copy. In a collection whose future dates are private, a future-dated entry becomes status "scheduled" and stays offline until its date; read status, not published, to know what visitors see', needs: ['collection', 'id'], optional: ['site', 'expected_version', 'revision_message']),
            RouterAction::publish('unpublish', 'Unpublish an entry', needs: ['collection', 'id'], optional: ['site', 'expected_version', 'revision_message']),
            RouterAction::read('list_revisions', 'List an entry\'s revisions, newest first (revisions must be enabled)', needs: ['collection', 'id'], optional: ['site', 'limit', 'cursor']),
            RouterAction::read('get_revision', 'Get one revision\'s data snapshot', needs: ['collection', 'id', 'revision_id'], optional: ['site']),
            RouterAction::edit('restore_revision', 'Restore an entry from a revision; a published entry gets it as a working copy', needs: ['collection', 'id', 'revision_id'], optional: ['site', 'expected_version']),
            RouterAction::publish('publish_working_copy', 'Publish the entry\'s current working copy', needs: ['collection', 'id'], optional: ['site', 'expected_version', 'revision_message']),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function getTypes(): array
    {
        return [];
    }

    /** @return array<string, mixed>|null */
    private function authorizeEntrySite(string $handle): ?array
    {
        if (! McpContext::isWebRequest()) {
            return null;
        }
        $site = Site::get($handle);
        $user = User::current();
        if ($site === null || $user === null || ! $user->can('view', $site)) {
            return $this->createErrorResponse('Permission denied: Cannot access this site', code: ErrorCode::Forbidden)->toArray();
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function authorizeResolvedEntry(string $fn, EntryContract $entry): ?array
    {
        if (! McpContext::isWebRequest()) {
            return null;
        }

        $ability = match ($fn) {
            'getEntry', 'listRevisionsAction', 'getRevisionAction' => 'view',
            'deleteEntry' => 'delete',
            'publishEntry', 'unpublishEntry', 'publishWorkingCopyAction' => 'publish',
            default => 'edit',
        };

        /** @var \Statamic\Contracts\Auth\User|null $user */
        $user = User::current();

        if ($user === null || ! $user->can('view', $entry->site()) || ! $user->can($ability, $entry)) {
            return $this->createErrorResponse("Permission denied: your account may not {$ability} this entry (author or site restriction)", code: ErrorCode::Forbidden)->toArray();
        }

        // Publishing through the `published` flag on create or update is
        // still publishing: an edit-only token may not do it.
        $token = request()->attributes->get('mcp_token');
        if ($ability === 'publish' && $token instanceof McpTokenData
            && ! app(TokenService::class)->hasScope($token, TokenScope::EntriesPublish)) {
            return $this->createErrorResponse('Token missing required scope: ' . TokenScope::EntriesPublish->value, code: ErrorCode::ScopeMissing)->toArray();
        }

        return null;
    }

    /**
     * The HTTP caller who may not set another author on this blueprint's
     * entries (Statamic's `edit-other-authors-entries`), or null.
     */
    private function authorLockedUser(\Statamic\Contracts\Entries\Collection $collection, Blueprint $blueprint): ?\Statamic\Contracts\Auth\User
    {
        if (! McpContext::isWebRequest()) {
            return null;
        }
        $user = User::current();

        return $user !== null && $user->cant('edit-other-authors-entries', [EntryContract::class, $collection, $blueprint]) ? $user : null;
    }

    /**
     * An entry addressed by id is approved for the site of the entry the call
     * writes, not the default site a missing `site` would otherwise name.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function approvalSite(array $arguments): string
    {
        $entry = is_string($arguments['id'] ?? null) ? $this->resolveTargetEntry($arguments) : null;

        return $entry?->site()->handle() ?? $this->resolveSiteHandle($arguments);
    }

    /**
     * The entry an id-addressed action acts on: its localization in `site`
     * when the caller names a site (null when it has none there), otherwise
     * exactly the entry the id names, never another site's copy. The version
     * check, the approval's expected version and every write resolve their
     * target here, so the record whose version was checked is the record
     * written.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function resolveTargetEntry(array $arguments): ?EntryContract
    {
        $id = is_string($arguments['id'] ?? null) ? $arguments['id'] : '';
        $entry = $this->resolveEntryInCollection($id, $arguments);
        $site = $arguments['site'] ?? null;
        if ($entry === null || ! is_string($site) || $site === '' || $entry->site()->handle() === $site) {
            return $entry;
        }
        $localized = $entry->in($site);

        return $localized instanceof EntryContract ? $localized : null;
    }

    /**
     * Why resolveTargetEntry() found nothing: no such entry, or none in the site.
     *
     * @param  array<string, mixed>  $arguments
     *
     * @return array<string, mixed>
     */
    private function missingTargetEntry(array $arguments): array
    {
        $id = is_string($arguments['id'] ?? null) ? $arguments['id'] : '';
        if ($this->resolveEntryInCollection($id, $arguments) === null) {
            return $this->missingResource('Entry', $id, 'id')->toArray();
        }
        $site = is_string($arguments['site'] ?? null) ? $arguments['site'] : '';

        return $this->createErrorResponse("Entry not available in site: {$site}", code: ErrorCode::NotFound, field: 'site')->toArray();
    }

    /**
     * Resolve an entry by id, but only within the collection the caller named.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function resolveEntryInCollection(string $id, array $arguments): ?EntryContract
    {
        $entry = Entry::find($id);

        if ($entry === null) {
            return null;
        }

        $collection = is_string($arguments['collection'] ?? null) ? $arguments['collection'] : '';

        return $entry->collectionHandle() === $collection ? $entry : null;
    }
}
