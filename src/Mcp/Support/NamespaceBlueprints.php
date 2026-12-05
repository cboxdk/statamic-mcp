<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Mcp\Support;

use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Taxonomy;
use Statamic\Fields\Blueprint as BlueprintInstance;

/**
 * The blueprints of one namespace as Statamic itself resolves them.
 *
 * A collection or taxonomy with no saved blueprint (a fresh site's `pages`) is
 * not without one: Statamic gives it its default blueprint, named after the
 * singular handle, and the Control Panel and entry writes use it. Reading the
 * namespace with Blueprint::in() alone found nothing, so the blueprint reads,
 * resources, prompts and completions all answered "not found" for the very
 * blueprint every entry in that collection uses.
 */
final class NamespaceBlueprints
{
    /**
     * @param  bool  $withDefault  Include Statamic's default blueprint for a collection
     *                             or taxonomy with none saved. Off for paths that need
     *                             a stored blueprint, such as delete.
     *
     * @return list<BlueprintInstance>
     */
    public static function in(string $namespace, bool $withDefault = true): array
    {
        try {
            $found = Blueprint::in($namespace)->all();
        } catch (\Throwable) {
            // A namespace whose backing collection/taxonomy was removed mid-read.
            return [];
        }

        $blueprints = array_values(array_filter($found, fn (mixed $blueprint): bool => $blueprint instanceof BlueprintInstance));
        if ($blueprints !== [] || ! $withDefault) {
            return $blueprints;
        }

        $default = self::sectionDefault($namespace);

        return $default === null ? [] : [$default];
    }

    /** Statamic's fallback blueprint for `collections.{handle}` / `taxonomies.{handle}`. */
    private static function sectionDefault(string $namespace): ?BlueprintInstance
    {
        try {
            if (str_starts_with($namespace, 'collections.')) {
                $default = Collection::find(substr($namespace, 12))?->fallbackEntryBlueprint();
            } elseif (str_starts_with($namespace, 'taxonomies.')) {
                $default = Taxonomy::find(substr($namespace, 11))?->fallbackTermBlueprint();
            } else {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return $default instanceof BlueprintInstance ? $default : null;
    }
}
