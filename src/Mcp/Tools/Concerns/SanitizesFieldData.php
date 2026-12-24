<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Mcp\Tools\Concerns;

use Carbon\Exceptions\InvalidFormatException;
use Cboxdk\StatamicMcp\Mcp\Exceptions\FieldFormatException;
use Cboxdk\StatamicMcp\Mcp\Support\BardNodes;
use Cboxdk\StatamicMcp\Mcp\Support\FieldtypeExtensions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Statamic\Facades\Entry;
use Statamic\Facades\Term;
use Statamic\Facades\User;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fieldtypes\Bard;
use Statamic\Fieldtypes\Bard\Augmentor;
use Statamic\Fieldtypes\Date;
use Statamic\Fieldtypes\Grid;
use Statamic\Fieldtypes\Group;
use Statamic\Fieldtypes\Relationship;
use Statamic\Fieldtypes\Replicator;
use Statamic\Fieldtypes\Terms;

trait SanitizesFieldData
{
    use ResolvesAssetIds;

    /**
     * Keys that are entry-level properties, not blueprint data fields.
     *
     * @var array<int, string>
     */
    private static array $entryMetaKeys = ['blueprint', 'fieldset', 'id'];

    /** Structural keys on a replicator item (see FieldFormatSpec: id, type, enabled). */
    private const REPLICATOR_ITEM_KEYS = ['id', '_id', 'type', 'enabled'];

    /** Structural keys on a grid row. */
    private const GRID_ROW_KEYS = ['id', '_id'];

    /** `type` inside a bard set's values names the set, it is not a field handle. */
    private const BARD_SET_VALUE_KEYS = ['type'];

    /**
     * Fieldtypes that store a plain string. Anything else written to one is
     * saved verbatim and breaks the record when it is rendered (#77). `code`
     * is left out: a mode-selectable code field stores {code, mode}.
     */
    private const STRING_FIELDTYPES = ['text', 'textarea', 'slug', 'markdown', 'color', 'link', 'video'];

    /** Cap on handles listed back in an unknown-field error, so the message stays readable. */
    private const MAX_LISTED_HANDLES = 60;

    /**
     * Sanitize client-provided field data before passing it to validation.
     *
     * This strips reserved entry metadata keys only when they are not real
     * field handles, recursively normalizes Bard strings, and rejects invalid
     * scalar payloads for structured fieldtypes before they can clear content.
     *
     * @param  array<string, mixed>  $data
     *
     * @return array<string, mixed>
     */
    protected function sanitizeIncomingFieldData(Blueprint $blueprint, array $data): array
    {
        /** @var Collection<string, Field> $fields */
        $fields = $blueprint->fields()->all();

        return $this->sanitizeFieldCollection($fields, $data, false, true);
    }

    /**
     * Sanitize persisted field data only for validation (backward compat).
     *
     * Content saved by this addon prior to v2.1 was stored without the
     * fieldtype process() step, so structured fields may contain raw
     * strings that crash Statamic's preProcessValidatable() pipeline.
     * This normalizes them in-memory so validation can proceed.
     *
     * Safe to remove once all MCP-created content has been re-saved
     * through a version that includes the process() pipeline fix.
     *
     * @param  array<string, mixed>  $data
     *
     * @return array<string, mixed>
     *
     * @deprecated Will be removed in a future major version.
     */
    protected function sanitizeStoredFieldDataForValidation(Blueprint $blueprint, array $data): array
    {
        /** @var Collection<string, Field> $fields */
        $fields = $blueprint->fields()->all();

        return $this->sanitizeFieldCollection($fields, $data, true, true);
    }

    /**
     * Assemble the payload an update validates: the record's stored values
     * with the incoming fields layered on top.
     *
     * Stored nulls are left out. Statamic only runs a field's rules when its
     * key is present in the payload, and the Control Panel never submits a
     * field its conditions hide, so a blueprint can rely on that: Advanced
     * SEO's `seo_canonical_entry` and `seo_canonical_custom` carry
     * `required_if:seo_canonical_type,…`, which stops Statamic from adding
     * `nullable`, plus `array` and `active_url` — rules a null fails. Records
     * routinely carry such nulls: a Control Panel save merges every blueprint
     * field into the entry, hidden ones as null, and Statamic caches that
     * object in the Stache as-is (only the file on disk has them stripped), so
     * an entry published from the CP hands back nulls until the next Stache
     * refresh; localizations keep them on disk; and `create` used to write one
     * for every field it was not given. Merging them in as values made an
     * update of an unrelated field fail with "The Entry field must be an
     * array" and "The URL field must be a valid URL", and the only way past
     * was to send a value for each.
     *
     * A null is an absence, so it is treated as one here. The incoming payload
     * is merged verbatim: a null the caller sends on purpose is still validated.
     *
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $incoming
     *
     * @return array<string, mixed>
     */
    protected function mergeStoredDataForValidation(array $stored, array $incoming): array
    {
        return array_merge(
            array_filter($stored, static fn (mixed $value): bool => $value !== null),
            $incoming
        );
    }

    /**
     * @param  Collection<string, Field>  $fields
     * @param  array<string, mixed>  $data
     * @param  array<int, string>|null  $structuralKeys  Keys that are structural rather than
     *                                                   field handles at this level; null at the
     *                                                   top level of a record, where the
     *                                                   unknown-handle check does not apply.
     *
     * @return array<string, mixed>
     */
    private function sanitizeFieldCollection(
        Collection $fields,
        array $data,
        bool $allowLegacyCoercion,
        bool $stripEntryMeta,
        string $path = '',
        ?array $structuralKeys = null
    ): array {
        if ($stripEntryMeta) {
            foreach (self::$entryMetaKeys as $key) {
                if (! $fields->has($key)) {
                    unset($data[$key]);
                }
            }
        }

        // Stored data being re-validated may carry handles from an older
        // blueprint; only incoming payloads are held to the current one.
        if (! $allowLegacyCoercion && $structuralKeys !== null) {
            $this->assertKnownHandles($fields, $data, $path, $structuralKeys);
        }

        if (! $allowLegacyCoercion && $structuralKeys === null) {
            $unknown = array_diff(array_keys($data), $fields->keys()->all());
            if ($unknown !== []) {
                $this->callWarnings[] = 'Fields outside the blueprint: ' . implode(', ', array_slice($unknown, 0, self::MAX_LISTED_HANDLES))
                    . '. Only supported metadata is retained; check the returned record for saved values.';
            }
        }

        foreach ($fields as $handle => $field) {
            if (! array_key_exists($handle, $data)) {
                continue;
            }

            $data[$handle] = $this->sanitizeFieldValue(
                $field,
                $data[$handle],
                $allowLegacyCoercion,
                $path === '' ? $handle : "{$path}.{$handle}"
            );
        }

        return $data;
    }

    /**
     * Reject keys that are not field handles inside a set, grid row or group.
     *
     * Replicator::processRow() and Grid::processRow() merge the raw row back
     * over the processed one, so a key that is not a field is written to the
     * content file as inert data that no template reads — and the write still
     * reports success.
     *
     * Deliberately not applied at the top level of a record. An entry legitimately
     * carries keys that are not blueprint fields and that Statamic itself reads
     * back — `template` and `layout` via Entry::get(), `parent` for structures —
     * so checking there rejects valid writes. ValidatesContentRecords scopes its
     * equivalent check the same way, for the same reason.
     *
     * @param  Collection<string, Field>  $fields
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $structuralKeys
     *
     * @throws FieldFormatException
     */
    private function assertKnownHandles(Collection $fields, array $data, string $path, array $structuralKeys): void
    {
        if (! config('statamic.mcp.security.reject_unknown_fields', true)) {
            return;
        }

        /** @var array<int, string> $known */
        $known = $fields->keys()->all();

        $unknown = array_values(array_diff(array_keys($data), $known, $structuralKeys));

        if ($unknown === []) {
            return;
        }

        sort($known);
        $listed = array_slice($known, 0, self::MAX_LISTED_HANDLES);
        $suffix = count($known) > self::MAX_LISTED_HANDLES
            ? ' (+' . (count($known) - self::MAX_LISTED_HANDLES) . ' more)'
            : '';

        throw new FieldFormatException(sprintf(
            '%s %s not %s in %s. Statamic does not error on unrecognised keys inside a set, grid row or group — it stores them in the content file as inert data no template reads — so this write would have reported success while silently not producing the requested content. Valid handles here: %s%s.',
            count($unknown) === 1 ? 'Field' : 'Fields',
            implode(', ', array_map(static fn (string $key): string => "[{$key}]", $unknown)),
            count($unknown) === 1 ? 'a field' : 'fields',
            "[{$path}]",
            $listed === [] ? '(none)' : implode(', ', $listed),
            $suffix
        ));
    }

    /**
     * Coerce one stored value into the shape its fieldtype expects.
     *
     * Both the input and the result are genuinely `mixed`: the value comes from
     * stored YAML or a client payload, and a fieldtype may hand back any shape
     * it considers valid. It is narrowed by the caller at the storage boundary.
     */
    private function sanitizeFieldValue(Field $field, mixed $value, bool $allowLegacyCoercion, string $path): mixed
    {
        if (FieldtypeExtensions::hasSanitizer($field)) {
            return FieldtypeExtensions::applySanitizer($field, $value, $path);
        }

        if ($value === null) {
            return null;
        }

        if (! $allowLegacyCoercion && in_array($field->type(), ['collections', 'navs', 'sites', 'form', 'user_roles', 'user_groups'], true)
            && (! is_string($value) && (! is_array($value) || array_filter($value, fn (mixed $handle): bool => ! is_string($handle)) !== []))) {
            throw new FieldFormatException("Field [{$path}] expects a handle or a list of handles.");
        }

        return match ($field->type()) {
            'bard' => $this->sanitizeBardValue($field, $value, $allowLegacyCoercion, $path),
            'group' => $this->sanitizeGroupValue($field, $value, $allowLegacyCoercion, $path),
            'grid' => $this->sanitizeGridValue($field, $value, $allowLegacyCoercion, $path),
            'replicator' => $this->sanitizeReplicatorValue($field, $value, $allowLegacyCoercion, $path),
            'table' => $this->sanitizeTableValue($value, $allowLegacyCoercion, $path),
            'array' => $this->sanitizeKeyValueArray($value, $allowLegacyCoercion, $path),
            'date' => $this->sanitizeDateValue($field, $value),
            'assets' => $this->normalizeAssetFieldValue($field, $value),
            'terms', 'taxonomy', 'entries', 'users' => $allowLegacyCoercion
                ? $this->sanitizeRelationshipValue($value)
                : $this->resolveReferences($field, $this->sanitizeRelationshipValue($value), $path),
            'checkboxes' => $this->sanitizeRelationshipValue($value),
            default => match (true) {
                // Every Relationship validates as a list, including addon subclasses.
                // Statamic unwraps max_items: 1 again when processing the save (#102).
                $field->fieldtype() instanceof Relationship => $this->sanitizeRelationshipValue($value),
                in_array($field->type(), self::STRING_FIELDTYPES, true) => $this->sanitizeStringValue($field, $value, $allowLegacyCoercion, $path),
                default => $value,
            },
        };
    }

    /**
     * Accept a string, cast a number to one, and refuse anything else.
     *
     * Statamic's own rules let a list through (`required` passes for a
     * non-empty array), so without this a text field saved ["a", "b"] and the
     * entry then failed to render. Stored values are left alone so an update of
     * another field does not fail on an old bad value; sending a string fixes it.
     */
    private function sanitizeStringValue(Field $field, mixed $value, bool $allowLegacyCoercion, string $path): mixed
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($allowLegacyCoercion) {
            return $value;
        }

        throw new FieldFormatException(
            "Field [{$path}] is a {$field->type()} field and expects a string, received " . get_debug_type($value) . '.'
        );
    }

    /**
     * Bring a date value into the shape Statamic's DateFieldtype rule accepts.
     *
     * The rule checks the format the Control Panel submits — ISO 8601 Zulu
     * with milliseconds, or `Y-m-d` for a date-only field — while the stored
     * value uses the field's save format (`Y-m-d H:i` by default), and a
     * client may send `Y-m-d`, a `{date, time}` object or any ISO 8601 string.
     * This runs at every level of a record: the top level as well as a date
     * inside a grid row, replicator set, group or Bard set, where every update
     * of an entry with, say, stored price seasons otherwise failed "Not a valid
     * date" (#64). The stored value is parsed the way Date::preProcess() does
     * (save format in the app timezone, then a lenient parse) and converted to
     * UTC before it is formatted; formatting the wall clock with a literal `Z`
     * instead, as a former top-level pass did, shifted every time on a non-UTC
     * site by its offset. A `format: U` field stores an int, which is parsed as
     * the string it is. Anything unparseable is returned untouched so
     * validation reports it.
     */
    private function sanitizeDateValue(Field $field, mixed $value): mixed
    {
        $fieldtype = $field->fieldtype();

        if (! $fieldtype instanceof Date || $value === '' || $value === 'now') {
            return $value;
        }

        if ($fieldtype->config('mode', 'single') === 'range') {
            if (! is_array($value) || ! array_key_exists('start', $value)) {
                return $value;
            }

            return [
                'start' => $this->validatableDate($fieldtype, $value['start']),
                'end' => $this->validatableDate($fieldtype, $value['end'] ?? null),
            ];
        }

        return $this->validatableDate($fieldtype, $value);
    }

    private function validatableDate(Date $fieldtype, mixed $value): mixed
    {
        if (is_array($value) && array_key_exists('date', $value)) {
            $time = is_string($value['time'] ?? null) ? $value['time'] : '00:00';
            $value = trim((is_string($value['date']) ? $value['date'] : '') . ' ' . $time);
        }

        if (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || $value === '') {
            return $value;
        }

        $saveFormat = $fieldtype->config('format') ?: ($fieldtype->config('time_seconds_enabled')
            ? Date::DEFAULT_DATETIME_WITH_SECONDS_FORMAT
            : Date::DEFAULT_DATETIME_FORMAT);

        $timezone = config('app.timezone');
        $timezone = is_string($timezone) ? $timezone : null;

        try {
            $date = Carbon::createFromFormat($saveFormat, $value, $timezone);
        } catch (InvalidFormatException|\InvalidArgumentException) {
            try {
                $date = Carbon::parse($value, $timezone);
            } catch (\Throwable) {
                return $value;
            }
        }

        if (! $date instanceof Carbon) {
            return $value;
        }

        return $fieldtype->formatHasTime()
            ? $date->utc()->toIso8601ZuluString('millisecond')
            : $date->format(Date::DEFAULT_DATE_FORMAT);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeBardValue(Field $field, mixed $value, bool $allowLegacyCoercion, string $path): array
    {
        $inline = (bool) $field->get('inline', false);
        $fieldtype = $field->fieldtype();
        if (is_string($value)) {
            $nodes = $fieldtype instanceof Bard ? $this->bardNodesFromHtml($fieldtype, $value, $inline, $allowLegacyCoercion, $path) : null;
            if ($nodes === null) {
                $nodes = [['type' => 'text', 'text' => $value]];
                if (! $inline) {
                    $nodes = [['type' => 'paragraph', 'content' => $nodes]];
                }
            }
            $value = $nodes;
        }

        $nodes = $this->sanitizeArrayValue('bard', $value, $allowLegacyCoercion, $path);

        if (! $fieldtype instanceof Bard) {
            return [];
        }

        if (! $allowLegacyCoercion) {
            (new BardNodes($fieldtype))->validate($nodes, $path, $inline);
        }

        /** @var array<int, array<string, mixed>> $sanitized */
        $sanitized = [];

        foreach ($nodes as $index => $node) {
            if (! is_array($node)) {
                if ($allowLegacyCoercion) {
                    continue;
                }

                throw $this->invalidStructuredValue($path . '.' . $index, 'bard node', $node);
            }

            if (($node['type'] ?? null) !== 'set') {
                $sanitized[] = $node;
                continue;
            }

            $attrs = $node['attrs'] ?? null;
            $values = is_array($attrs) ? ($attrs['values'] ?? null) : null;
            if (! is_array($values)) {
                if ($allowLegacyCoercion) {
                    continue;
                }

                throw $this->invalidStructuredValue($path . '.' . $index . '.attrs.values', 'bard set values', $values);
            }

            $setType = $values['type'] ?? null;
            if (! is_string($setType) || ! $fieldtype->flattenedSetsConfig()->has($setType)) {
                if ($allowLegacyCoercion) {
                    continue;
                }

                throw new FieldFormatException("Field [{$path}.{$index}] references unknown Bard set [" . (is_scalar($setType) ? (string) $setType : 'invalid') . ']');
            }

            /** @var array<string, mixed> $bardSetValues */
            $bardSetValues = $values;

            /** @var array<string, mixed> $bardSetAttrs */
            $bardSetAttrs = $node['attrs'];
            $bardSetAttrs['values'] = $this->sanitizeFieldCollection(
                $fieldtype->fields($setType, (int) $index)->all(),
                $bardSetValues,
                $allowLegacyCoercion,
                false,
                $path . '.' . $index . '.attrs.values',
                self::BARD_SET_VALUE_KEYS
            );
            $node['attrs'] = $bardSetAttrs;

            $sanitized[] = $node;
        }

        // Statamic's process() unwraps one paragraph in inline mode. Our public
        // wire format is the stored inline nodes, so add the CP wrapper once.
        return $inline && $sanitized !== []
            ? [['type' => 'paragraph', 'content' => $sanitized]]
            : $sanitized;
    }

    /**
     * Parse a string for a Bard field that stores HTML; null when it is plain text.
     *
     * With save_html a read returns the stored HTML. Taken as text, writing it
     * back encoded it once more on every update: `&amp;` became `&amp;amp;` and
     * `<em>` became visible text, also in nested fields nobody meant to change.
     *
     * Plain text stays out of the parser, which drops what follows a bare `<`
     * and fails on a string without content.
     *
     * @return array<array-key, mixed>|null
     */
    private function bardNodesFromHtml(Bard $fieldtype, string $value, bool $inline, bool $allowLegacyCoercion, string $path): ?array
    {
        // Same condition as Bard::shouldSaveHtml(), which is protected.
        if (! $fieldtype->config('save_html') || $fieldtype->config('sets')) {
            return null;
        }

        if (preg_match('/<[a-z][^>]*>|&(?:[a-z][a-z0-9]*|#\d+|#x[0-9a-f]+);/i', $value) !== 1) {
            return null;
        }

        $html = (string) preg_replace('/<(?![a-z\/!])/i', '&lt;', $value);
        // As in Bard::preProcess(): image nodes hold the reference without its scheme.
        $html = str_replace('src="statamic://', 'src="', $html);

        $document = (new Augmentor($fieldtype))->renderHtmlToProsemirror($html);
        $nodes = is_array($document) && is_array($document['content'] ?? null) ? array_values($document['content']) : [];

        if (! $inline) {
            return $nodes;
        }

        $blocks = array_filter($nodes, fn (mixed $node): bool => ! is_array($node) || ! in_array($node['type'] ?? null, ['text', 'hardBreak'], true));
        if ($blocks === []) {
            return $nodes;
        }

        if (count($nodes) === 1) {
            $content = is_array($nodes[0]) ? ($nodes[0]['content'] ?? []) : [];

            return is_array($content) ? $content : [];
        }

        // Bard keeps only the first block of an inline field.
        if (! $allowLegacyCoercion) {
            throw new FieldFormatException("Field [{$path}] is an inline Bard field and takes one line of HTML, not several blocks. Use <br> for a line break if the field allows it.");
        }

        return null;
    }

    /** @return array<array-key, mixed> */
    private function sanitizeKeyValueArray(mixed $value, bool $legacy, string $path): array
    {
        $data = $this->sanitizeArrayValue('array', $value, $legacy, $path);
        if (! array_is_list($data) || $data === [] || ! is_array($data[0]) || ! array_key_exists('key', $data[0])) {
            return $data;
        }
        // Expanded storage is a list of {key, value}, not a numerically keyed
        // input map. Passing it straight to process() silently replaces the keys.
        $values = [];
        foreach ($data as $item) {
            if (! is_array($item) || ! array_key_exists('key', $item) || ! array_key_exists('value', $item)
                || (! is_string($item['key']) && ! is_int($item['key']))) {
                throw new FieldFormatException("Field [{$path}] expects a key/value object or expanded {key, value} rows.");
            }
            if (array_key_exists($item['key'], $values)) {
                throw new FieldFormatException("Field [{$path}] contains duplicate array keys.");
            }
            // Native preProcess() drops hidden flags in keyed mode. Preserve
            // them here, including numeric keys that form another PHP list.
            $values[$item['key']] = ($item['hidden'] ?? false) === true
                ? ['value' => $item['value'], 'hidden' => true]
                : $item['value'];
        }

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function sanitizeGroupValue(Field $field, mixed $value, bool $allowLegacyCoercion, string $path): array
    {
        $group = $this->sanitizeArrayValue('group', $value, $allowLegacyCoercion, $path);
        $fieldtype = $field->fieldtype();

        if (! $fieldtype instanceof Group) {
            return [];
        }

        return $this->sanitizeFieldCollection($fieldtype->fields()->all(), $group, $allowLegacyCoercion, false, $path, []);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeGridValue(Field $field, mixed $value, bool $allowLegacyCoercion, string $path): array
    {
        $rows = $this->sanitizeArrayValue('grid', $value, $allowLegacyCoercion, $path);
        $fieldtype = $field->fieldtype();

        if (! $fieldtype instanceof Grid) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $sanitized */
        $sanitized = [];

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                if ($allowLegacyCoercion) {
                    continue;
                }

                throw $this->invalidStructuredValue($path . '.' . $index, 'grid row', $row);
            }

            /** @var array<string, mixed> $gridRow */
            $gridRow = $row;

            $sanitized[] = $this->sanitizeFieldCollection(
                $fieldtype->fields((int) $index)->all(),
                $gridRow,
                $allowLegacyCoercion,
                false,
                $path . '.' . $index,
                self::GRID_ROW_KEYS
            );
        }

        return $sanitized;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeReplicatorValue(Field $field, mixed $value, bool $allowLegacyCoercion, string $path): array
    {
        $rows = $this->sanitizeArrayValue('replicator', $value, $allowLegacyCoercion, $path);
        $fieldtype = $field->fieldtype();

        if (! $fieldtype instanceof Replicator) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $sanitized */
        $sanitized = [];

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                if ($allowLegacyCoercion) {
                    continue;
                }

                throw $this->invalidStructuredValue($path . '.' . $index, 'replicator set', $row);
            }

            $setType = $row['type'] ?? null;
            if (! is_string($setType) || ! $fieldtype->flattenedSetsConfig()->has($setType)) {
                if ($allowLegacyCoercion) {
                    continue;
                }

                throw new FieldFormatException("Field [{$path}.{$index}] references unknown replicator set [" . (is_scalar($setType) ? (string) $setType : 'invalid') . ']');
            }

            $sanitized[] = $this->sanitizeFieldCollection(
                $fieldtype->fields($setType, (int) $index)->all(),
                $row,
                $allowLegacyCoercion,
                false,
                $path . '.' . $index,
                self::REPLICATOR_ITEM_KEYS
            );
        }

        return $sanitized;
    }

    /**
     * Normalize Statamic table field storage: each row is ['cells' => [scalar|null, ...]].
     *
     * LLMs (and augmented template output) commonly wrap cells as ['value' => scalar].
     * That form renders fine on the frontend but breaks the CP editor, which reads raw
     * storage and stringifies objects to "[object Object]". Unwrap the common augmented
     * form; reject anything else so the write fails loudly instead of corrupting content.
     *
     * @return array<int, array<string, mixed>>
     */
    private function sanitizeTableValue(mixed $value, bool $allowLegacyCoercion, string $path): array
    {
        $rows = $this->sanitizeArrayValue('table', $value, $allowLegacyCoercion, $path);

        /** @var array<int, array<string, mixed>> $sanitized */
        $sanitized = [];

        foreach ($rows as $rowIndex => $row) {
            if (! is_array($row)) {
                if ($allowLegacyCoercion) {
                    continue;
                }

                throw $this->invalidStructuredValue($path . '.' . $rowIndex, 'table row', $row);
            }

            $cells = $row['cells'] ?? null;
            if (! is_array($cells)) {
                if ($allowLegacyCoercion) {
                    continue;
                }

                throw $this->invalidStructuredValue($path . '.' . $rowIndex . '.cells', 'table cells', $cells);
            }

            /** @var array<int, string|null> $normalizedCells */
            $normalizedCells = [];
            foreach (array_values($cells) as $cellIndex => $cell) {
                $normalizedCells[] = $this->normalizeTableCell(
                    $cell,
                    $allowLegacyCoercion,
                    $path . '.' . $rowIndex . '.cells.' . $cellIndex
                );
            }

            $row['cells'] = $normalizedCells;

            /** @var array<string, mixed> $sanitizedRow */
            $sanitizedRow = $row;
            $sanitized[] = $sanitizedRow;
        }

        return $sanitized;
    }

    /**
     * Coerce a single table cell to string|null, unwrapping the augmented ['value' => x] form.
     */
    private function normalizeTableCell(mixed $cell, bool $allowLegacyCoercion, string $path): ?string
    {
        if ($cell === null) {
            return null;
        }

        if (is_string($cell)) {
            return $cell;
        }

        if (is_int($cell) || is_float($cell) || is_bool($cell)) {
            return (string) $cell;
        }

        if (is_array($cell) && array_key_exists('value', $cell)) {
            $inner = $cell['value'];

            if ($inner === null) {
                return null;
            }

            if (is_string($inner)) {
                return $inner;
            }

            if (is_int($inner) || is_float($inner) || is_bool($inner)) {
                return (string) $inner;
            }

            // Nested array — do not recurse further to prevent stack overflow
            if ($allowLegacyCoercion) {
                return null;
            }

            throw new FieldFormatException(
                "Field [{$path}] table cell['value'] must be a scalar or null, received " . get_debug_type($inner) . '.'
            );
        }

        if ($allowLegacyCoercion) {
            return null;
        }

        throw new FieldFormatException(
            "Field [{$path}] table cell must be a string or null, received " . get_debug_type($cell) . '.'
        );
    }

    /**
     * @return array<mixed>
     */
    private function sanitizeArrayValue(string $fieldType, mixed $value, bool $allowLegacyCoercion, string $path): array
    {
        if (is_array($value)) {
            return $value;
        }

        if ($allowLegacyCoercion) {
            return [];
        }

        throw $this->invalidStructuredValue($path, $fieldType, $value);
    }

    /**
     * Normalize relationship field values (terms, entries, users, assets).
     *
     * These fieldtypes expect arrays but LLMs may send a bare string.
     *
     * @return array<int, mixed>
     */
    private function sanitizeRelationshipValue(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }

        if (is_string($value) && $value !== '') {
            return [$value];
        }

        return [];
    }

    /**
     * Check every reference a client sends against what exists.
     *
     * Statamic's Terms fieldtype turns a value without `taxonomy::` into a new
     * term (createTermFromString), outside this server's scope and policy
     * checks, so an agent that sent an id the field did not know created junk
     * terms and was told it succeeded. Entries and users would store a dangling
     * id the same way. A reference must name a record that exists; a term is
     * created with the terms tool first.
     *
     * Stored values are not checked here: an unrelated update must not fail on
     * a reference that was deleted since.
     *
     * @param  array<int, mixed>  $values
     *
     * @return array<int, string>
     */
    private function resolveReferences(Field $field, array $values, string $path): array
    {
        $resolved = [];
        foreach ($values as $value) {
            if (! is_string($value) && ! is_int($value)) {
                throw new FieldFormatException("Field [{$path}] expects an array of ids, received an item of type " . get_debug_type($value) . '.');
            }
            $value = (string) $value;
            $resolved[] = match ($field->type()) {
                'terms', 'taxonomy' => $this->resolveTermReference($field, $value, $path),
                'entries' => $this->resolveEntryReference($field, $value, $path),
                default => User::find($value) !== null
                    ? $value
                    : throw new FieldFormatException("Field [{$path}] references user '{$value}', which does not exist. Send a user id."),
            };
        }

        return array_values(array_unique($resolved));
    }

    private function resolveEntryReference(Field $field, string $id, string $path): string
    {
        $entry = Entry::find($id);
        if ($entry === null) {
            throw new FieldFormatException("Field [{$path}] references entry '{$id}', which does not exist. Send the id of an existing entry.");
        }

        $allowed = array_values(array_filter((array) $field->get('collections', []), 'is_string'));
        if ($allowed !== [] && ! in_array($entry->collectionHandle(), $allowed, true)) {
            throw new FieldFormatException("Field [{$path}] accepts entries from " . implode(', ', $allowed) . "; entry '{$id}' is in " . $entry->collectionHandle() . '.');
        }

        return $id;
    }

    /**
     * A term reference is `taxonomy::slug`, or the slug alone when the field
     * has one taxonomy. A title such as "Modern PHP" is matched by its slug, so
     * the stored value is what the Control Panel would store.
     */
    private function resolveTermReference(Field $field, string $reference, string $path): string
    {
        $fieldtype = $field->fieldtype();
        /** @var list<string> $taxonomies */
        $taxonomies = $fieldtype instanceof Terms
            ? array_values(array_filter($fieldtype->taxonomies(), 'is_string'))
            : [];
        $single = count($taxonomies) === 1 ? $taxonomies[0] : null;

        if (str_contains($reference, '::')) {
            [$taxonomy, $slug] = explode('::', $reference, 2);
        } elseif ($single !== null) {
            [$taxonomy, $slug] = [$single, $reference];
        } else {
            throw new FieldFormatException("Field [{$path}] takes terms from " . ($taxonomies === [] ? 'several taxonomies' : implode(', ', $taxonomies))
                . ", so each value must be taxonomy::slug; received '{$reference}'.");
        }

        if ($taxonomies !== [] && ! in_array($taxonomy, $taxonomies, true)) {
            throw new FieldFormatException("Field [{$path}] accepts terms from " . implode(', ', $taxonomies) . "; '{$reference}' is in {$taxonomy}.");
        }

        $term = Term::find("{$taxonomy}::{$slug}") ?? Term::find("{$taxonomy}::" . Str::slug($slug));
        if ($term === null) {
            $known = Term::query()->where('taxonomy', $taxonomy)->limit(20)->get()
                ->map(fn ($t): string => (string) $t->slug())->all();

            throw new FieldFormatException("Field [{$path}] references term '{$slug}', which does not exist in taxonomy {$taxonomy}. "
                . 'Create it with the terms tool first, then send its slug.'
                . ($known === [] ? '' : ' Existing slugs include: ' . implode(', ', $known) . '.'));
        }

        // Statamic stores the bare slug for a single-taxonomy field and the
        // full id otherwise; send it the shape it would store itself.
        return $single !== null ? (string) $term->slug() : (string) $term->id();
    }

    private function invalidStructuredValue(string $path, string $fieldType, mixed $value): FieldFormatException
    {
        $received = get_debug_type($value);

        return new FieldFormatException("Field [{$path}] expects {$fieldType} data as an array, received {$received}.");
    }
}
