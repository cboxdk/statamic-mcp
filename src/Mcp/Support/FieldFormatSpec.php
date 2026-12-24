<?php

declare(strict_types=1);

namespace Cboxdk\StatamicMcp\Mcp\Support;

use Illuminate\Support\Collection;
use Statamic\Facades\Icon as Icons;
use Statamic\Fields\Field;
use Statamic\Fieldtypes\Bard;
use Statamic\Fieldtypes\Grid;
use Statamic\Fieldtypes\Group;
use Statamic\Fieldtypes\Replicator;
use Statamic\Fieldtypes\Terms;

/**
 * Derives an agent-friendly wire-format specification from a Statamic Field.
 *
 * Blueprints expose raw fieldtype config (sets, buttons, options, etc.) but not
 * the *wire format* — the exact shape an MCP client must produce when writing
 * an entry. This service projects field config into a structured spec that
 * names the shape, lists allowed types, recurses into nested set fields, and
 * includes a small canonical example. The goal is to remove guess-work for
 * agents working with bard, replicator, grid, group, and similar structured
 * fieldtypes.
 */
class FieldFormatSpec
{
    /**
     * Icon sets encountered while building specs, so their names can be listed
     * once per response instead of on every field that uses them.
     *
     * @var array<string, list<string>>
     */
    private array $iconSets = [];

    public function __construct(
        private int $maxDepth = 2,
    ) {}

    /**
     * Build a wire-format specification for a single field.
     *
     * Returns null for fieldtypes where no specific guidance is available.
     *
     * @return array<string, mixed>|null
     */
    public function for(Field $field, int $depth = 0): ?array
    {
        if ($depth > $this->maxDepth) {
            return [
                'wire_format' => 'truncated',
                'shape' => 'truncated',
                'rules' => ["Recursion truncated at depth {$this->maxDepth}. Re-fetch scoped to this field — statamic-blueprints-read get with the `field` path — rather than raising max_format_depth on the whole blueprint, which on a large one exceeds the response limit."],
            ];
        }

        // A site's registered format must not stop matching its sanitizer when
        // this package adds built-in support for the same fieldtype.
        if (($registered = FieldtypeExtensions::resolveSpec($field)) !== null) {
            return $registered;
        }

        return match ($field->type()) {
            'bard' => $this->bardSpec($field, $depth),
            'replicator' => $this->replicatorSpec($field, $depth),
            'grid' => $this->gridSpec($field, $depth),
            'group' => $this->groupSpec($field, $depth),
            'markdown' => $this->markdownSpec(),
            'text', 'textarea', 'slug', 'code', 'yaml', 'html', 'video', 'color' => $this->stringSpec(),
            'icon' => $this->iconSpec($field),
            'integer' => ['wire_format' => 'integer', 'shape' => 'integer'],
            'float' => ['wire_format' => 'number', 'shape' => 'number'],
            'toggle' => ['wire_format' => 'boolean', 'shape' => 'boolean'],
            'select', 'radio', 'button_group' => $this->selectSpec($field),
            'width' => $this->widthSpec($field),
            'range' => $this->rangeSpec($field),
            'dictionary' => $this->dictionarySpec($field),
            'list' => [
                'wire_format' => 'array', 'shape' => 'scalar_list',
                'rules' => ['A list of scalar values. Statamic removes empty strings and nulls, and converts numeric strings to numbers.'],
                'example' => ['First', 23, 'Last'],
            ],
            'array' => [
                'wire_format' => 'object', 'shape' => 'key_value', 'expanded' => (bool) $field->get('expand', false),
                'rules' => ['Send a key/value object. With expand enabled, storage returns [{key, value, hidden?}]; that form can also be sent back unchanged.'],
                'example' => ['first' => 'One', 'second' => 23],
            ],
            'checkboxes' => $this->checkboxesSpec($field),
            'entries', 'terms', 'users', 'taxonomy' => $this->relationshipSpec($field),
            'collections', 'navs', 'sites', 'form', 'user_roles', 'user_groups' => [
                'wire_format' => 'array', 'shape' => 'handles',
                'max_items' => $field->fieldtype()->config('max_items'),
                'rules' => ['Use existing resource handles, not titles or IDs. Send an array; a stored single handle is also accepted.',
                    'When max_items is explicitly 1, Statamic stores a single handle; otherwise it stores the array.'],
            ],
            'assets' => $this->assetsSpec($field),
            'date' => $field->get('mode') === 'range' ? [
                'wire_format' => 'object', 'shape' => 'date_range',
                'rules' => ['An object with start and end dates. Both accept the same date/datetime formats as a single date.',
                    'Dates without an offset are wall-clock values in the app timezone; ISO 8601 offsets describe instants. Storage follows the field format.'],
                'example' => ['start' => '2026-01-03', 'end' => '2026-02-15'],
            ] : [
                'wire_format' => 'string_or_object',
                'shape' => 'date',
                'rules' => [
                    'Accepts any of: ISO 8601 datetime ("2024-01-15T12:00:00.000Z"), date-only ("2024-01-15"), date-time ("2024-01-15 12:00"), or split object ({"date":"2024-01-15","time":"12:00"}).',
                    'The MCP server normalizes all of these to the Statamic-required ISO 8601 Zulu format with milliseconds before validation.',
                ],
                'examples' => [
                    '2024-01-15T12:00:00.000Z',
                    '2024-01-15',
                    '2024-01-15 12:00',
                    ['date' => '2024-01-15', 'time' => '12:00'],
                ],
            ],
            'time' => [
                'wire_format' => 'string',
                'shape' => 'time',
                'rules' => ['Time string in HH:MM or HH:MM:SS (24-hour).'],
            ],
            'table' => $this->tableSpec(),
            'link' => $this->linkSpec(),
            default => null,
        };
    }

    /**
     * Build specs for a collection of fields.
     *
     * @param  Collection<string, Field>  $fields
     *
     * @return list<array<string, mixed>>
     */
    public function fieldsSpec(Collection $fields, int $depth = 0): array
    {
        $out = [];
        foreach ($fields as $handle => $field) {
            $entry = [
                'handle' => (string) $handle,
                'type' => $field->type(),
            ];

            $spec = $this->for($field, $depth);
            if ($spec !== null) {
                $entry['_format_spec'] = $spec;
            }

            $out[] = $entry;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function bardSpec(Field $field, int $depth): array
    {
        $fieldtype = $field->fieldtype();

        $config = $field->config();
        $isInline = (bool) ($config['inline'] ?? false);
        $configuredButtons = $fieldtype->config('buttons');
        $rawButtons = is_array($configuredButtons) ? $configuredButtons : [];
        $buttons = array_values(array_filter($rawButtons, 'is_string'));

        $marks = $this->bardMarksFromButtons($buttons);
        $allowedHeadings = $this->bardHeadingsFromButtons($buttons);
        $vocabulary = $fieldtype instanceof Bard ? new BardNodes($fieldtype) : null;
        $htmlRules = ($config['save_html'] ?? false) && ! ($config['sets'] ?? false) ? [
            'Stored as HTML, so a read returns a string. That string can be sent back unchanged; a string you write yourself is read as HTML too.',
        ] : [];

        if ($isInline) {
            return [
                'wire_format' => 'array',
                'shape' => 'bard_inline',
                'rules' => [
                    'Inline Bard: array of inline ProseMirror nodes only.',
                    'Do NOT wrap content in {type:"paragraph",...} nodes — paragraph is forbidden in inline mode.',
                    'Allowed nodes: text, hardBreak.',
                    ...$htmlRules,
                ],
                'allowed_node_types' => ['text', 'hardBreak'],
                'allowed_marks' => $marks,
                'registered_marks' => $vocabulary->marks ?? [],
                'common_mistakes' => [
                    'Wrapping nodes in a paragraph — inline bard rejects block-level wrappers.',
                    ...($htmlRules === [] ? ['Sending a plain string instead of an array of inline nodes.'] : []),
                ],
                'example' => [
                    ['type' => 'text', 'text' => 'Hello world'],
                ],
            ];
        }

        $allowedSetTypes = [];
        $setDefinitions = [];

        if ($fieldtype instanceof Bard) {
            /** @var Collection<string, array<string, mixed>> $sets */
            $sets = $fieldtype->flattenedSetsConfig();
            $allowedSetTypes = array_keys($sets->all());

            if ($depth < $this->maxDepth) {
                foreach ($allowedSetTypes as $setHandle) {
                    /** @var Collection<string, Field> $setFields */
                    $setFields = $fieldtype->fields($setHandle)->all();
                    $setDefinitions[$setHandle] = [
                        'fields' => $this->fieldsSpec($setFields, $depth + 1),
                    ];
                }
            }
        }

        $spec = [
            'wire_format' => 'array',
            'shape' => 'bard_block',
            'rules' => [
                'Full Bard: array of ProseMirror block nodes.',
                'Custom blocks (sets) appear as { type: "set", attrs: { values: { type: <set_handle>, ...fields } } }.',
                'Set handle goes inside attrs.values.type, NOT on the outer node.',
                'Inside set fields, the same wire-format rules apply per fieldtype (markdown is a string, nested bard is nodes, etc.).',
                ...$htmlRules,
            ],
            'allowed_node_types' => $vocabulary->nodes ?? [],
            'allowed_marks' => $marks,
            'registered_marks' => $vocabulary->marks ?? [],
            'rules_for_toolbar' => 'Marks and heading levels describe the toolbar. Registered nodes and marks already in stored content remain writable even if their toolbar button is hidden.',
            'allowed_heading_levels' => $allowedHeadings,
            'allowed_set_types' => $allowedSetTypes,
            'set_node_shape' => [
                'type' => 'set',
                'attrs' => [
                    'values' => [
                        'type' => '<one of allowed_set_types>',
                        '...' => 'fields per set_definitions[type]',
                    ],
                ],
            ],
            'common_mistakes' => [
                'Sending a markdown string instead of a ProseMirror tree.',
                'Putting the set handle on the outer node — it must go in attrs.values.type.',
                'Sending ProseMirror to a markdown sub-field (e.g. callout.content). Markdown sub-fields take plain markdown strings.',
                'Missing the attrs.values wrapper around set field data.',
            ],
            'example' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Body paragraph']]],
            ],
        ];

        if ($setDefinitions !== []) {
            $spec['set_definitions'] = $setDefinitions;
        }

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private function replicatorSpec(Field $field, int $depth): array
    {
        $fieldtype = $field->fieldtype();

        $allowedSetTypes = [];
        $setDefinitions = [];

        if ($fieldtype instanceof Replicator) {
            /** @var Collection<string, array<string, mixed>> $sets */
            $sets = $fieldtype->flattenedSetsConfig();
            $allowedSetTypes = array_keys($sets->all());

            if ($depth < $this->maxDepth) {
                foreach ($allowedSetTypes as $setHandle) {
                    /** @var Collection<string, Field> $setFields */
                    $setFields = $fieldtype->fields($setHandle)->all();
                    $setDefinitions[$setHandle] = [
                        'fields' => $this->fieldsSpec($setFields, $depth + 1),
                    ];
                }
            }
        }

        $spec = [
            'wire_format' => 'array',
            'shape' => 'replicator_items',
            'rules' => [
                'Replicator: array of items.',
                'Each item: { id, type, enabled, ...fields per set_definitions[type] }.',
                'id: short alphanumeric string, unique within the array (e.g. "a1B2c3D4").',
                'type: must be one of allowed_set_types.',
                'enabled: boolean — true unless deliberately disabling the item.',
            ],
            'item_required_keys' => ['id', 'type', 'enabled'],
            'allowed_set_types' => $allowedSetTypes,
            'item_shape' => [
                'id' => '<unique_id>',
                'type' => '<one of allowed_set_types>',
                'enabled' => true,
                '...' => 'fields per set_definitions[type]',
            ],
            'common_mistakes' => [
                'Forgetting id, type, or enabled on items.',
                'Using a set handle not in allowed_set_types.',
                'Reusing the same id across items in the array.',
            ],
            'example' => [
                ['id' => 'a1B2c3D4', 'type' => '<set_handle>', 'enabled' => true],
            ],
        ];

        if ($setDefinitions !== []) {
            $spec['set_definitions'] = $setDefinitions;
        }

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    private function gridSpec(Field $field, int $depth): array
    {
        $fieldtype = $field->fieldtype();
        $rowFields = [];

        if ($fieldtype instanceof Grid && $depth < $this->maxDepth) {
            /** @var Collection<string, Field> $fields */
            $fields = $fieldtype->fields()->all();
            $rowFields = $this->fieldsSpec($fields, $depth + 1);
        }

        return [
            'wire_format' => 'array',
            'shape' => 'grid_rows',
            'rules' => [
                'Grid: array of row objects.',
                'Each row is an object containing the row fields directly (NO id/type/enabled wrapper).',
            ],
            'row_fields' => $rowFields,
            'common_mistakes' => [
                'Adding a "type" key on rows — that is for replicator, not grid.',
                'Wrapping rows in { values: ... } — grid rows are flat objects.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function groupSpec(Field $field, int $depth): array
    {
        $fieldtype = $field->fieldtype();
        $groupFields = [];

        if ($fieldtype instanceof Group && $depth < $this->maxDepth) {
            /** @var Collection<string, Field> $fields */
            $fields = $fieldtype->fields()->all();
            $groupFields = $this->fieldsSpec($fields, $depth + 1);
        }

        return [
            'wire_format' => 'object',
            'shape' => 'group',
            'rules' => [
                'Group: a single object containing the group fields directly.',
            ],
            'group_fields' => $groupFields,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function markdownSpec(): array
    {
        return [
            'wire_format' => 'string',
            'shape' => 'markdown',
            'rules' => [
                'Plain markdown string. Supports **bold**, *italic*, [links](url), lists, code, etc.',
                'Do NOT send a ProseMirror node tree — markdown fields take a string only.',
            ],
            'common_mistakes' => [
                'Sending an array of ProseMirror nodes (that is for bard fields, not markdown).',
            ],
            'example' => '**Heads up** — see [pricing](https://example.com).',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stringSpec(): array
    {
        return ['wire_format' => 'string', 'shape' => 'string'];
    }

    /**
     * Icon names live in the set's directory on disk, so they appear nowhere
     * in the blueprint and an invalid one renders nothing rather than
     * erroring. Resolution mirrors the fieldtype's own; Icon::get() throws
     * for an unregistered set, so that degrades to a named string spec.
     *
     * @return array<string, mixed>
     */
    private function iconSpec(Field $field): array
    {
        $configured = $field->get('set');
        $setName = is_string($configured) && $configured !== '' ? $configured : 'default';

        $spec = [
            'wire_format' => 'string',
            'shape' => 'icon_name',
            'icon_set' => $setName,
            'rules' => [
                "Bare icon name from the \"{$setName}\" set — no directory, no \".svg\" suffix, no inline SVG markup.",
                'Must match one of the names exactly. An unlisted name is stored without error and renders nothing.',
            ],
            'common_mistakes' => [
                'Sending a filename ("users.svg") or a path ("icons/users.svg") instead of the name ("users").',
                'Inventing a plausible name — icon sets vary per site, so guessing produces an empty icon rather than an error.',
            ],
        ];

        if (! array_key_exists($setName, $this->iconSets)) {
            try {
                /** @var list<string> $names */
                $names = array_values(array_filter(Icons::get($setName)->names()->all(), 'is_string'));
                $this->iconSets[$setName] = $names;
            } catch (\Throwable) {
                $spec['rules'][] = "The \"{$setName}\" set is not registered on this site, so its names cannot be listed.";

                return $spec;
            }
        }

        $spec['option_count'] = count($this->iconSets[$setName]);
        $spec['rules'][] = "Names are listed once per response under icon_sets[\"{$setName}\"].";

        return $spec;
    }

    /**
     * Icon sets referenced by the fields specced so far, keyed by set name.
     *
     * Listing them once keeps a blueprint response proportional to the number
     * of sets rather than the number of icon fields: a page builder can reach
     * dozens of icon fields that all point at the same set.
     *
     * @return array<string, list<string>>
     */
    public function collectedIconSets(): array
    {
        return $this->iconSets;
    }

    /**
     * ResolveRedirect, which backs the link fieldtype, understands
     * `entry::<id>`, `asset::<container>::<path>`, `@child` and plain URLs.
     * `statamic://` is Bard link-mark syntax and is stored verbatim here,
     * rendering a dead link.
     *
     * @return array<string, mixed>
     */
    private function linkSpec(): array
    {
        return [
            'wire_format' => 'string',
            'shape' => 'url_or_reference',
            'rules' => [
                'Plain URL — absolute ("https://example.com/page") or site-relative ("/contact") — stored and resolved as-is.',
                'Entry reference: "entry::<entry-id>" (the entry UUID, not its slug or URL).',
                'Asset reference: "asset::<container>::<path>" (the same id an assets field reports, prefixed with "asset::").',
                'First-child shorthand: "@child" — only resolves when the field\'s parent is an entry.',
                'Do NOT use the "statamic://" scheme here. That is Bard link-mark syntax; ResolveRedirect does not understand it and the value is stored verbatim as a broken link.',
            ],
            'examples' => [
                '/contact',
                'https://example.com/page',
                'entry::3f2b1a44-0c6e-4c3a-9f1e-8b5d6c7a2e10',
                'asset::images::brochures/2026.pdf',
                '@child',
            ],
            'common_mistakes' => [
                'Using "statamic://entry/<uuid>" or "statamic://entry::<uuid>" — neither resolves in a link field.',
                'Passing an entry slug or URL where an entry id is required.',
                'Wrapping the value in an array; the link fieldtype stores a plain string.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function selectSpec(Field $field): array
    {
        $config = $field->config();
        $multiple = (bool) ($config['multiple'] ?? false);

        return [
            'wire_format' => $multiple ? 'array' : 'string',
            'shape' => $multiple ? 'enum_array' : 'enum',
            'allowed_values' => $this->optionValues($config['options'] ?? []),
        ];
    }

    /**
     * The writable value of each option, across the three shapes Statamic
     * accepts (see Fieldtypes\HasSelectOptions::getOptions()): a key => label
     * map, a flat list of scalars, and a list of ['key' => ..., 'value' => ...]
     * maps. The last is what the Control Panel writes, so it is the common one
     * in practice.
     *
     * @return list<string>
     */
    private function optionValues(mixed $options): array
    {
        if ($options instanceof Collection) {
            $options = $options->all();
        }

        if (! is_array($options)) {
            return [];
        }

        $values = [];

        foreach ($options as $key => $option) {
            if (is_array($option)) {
                if (array_key_exists('key', $option) && is_scalar($option['key'])) {
                    $values[] = $option['key'];
                }

                continue;
            }

            // A string key means a key => label map; otherwise it is a flat list.
            $candidate = is_string($key) ? $key : $option;

            if (is_scalar($candidate)) {
                $values[] = $candidate;
            }
        }

        return array_map(static fn (mixed $v): string => (string) $v, $values);
    }

    /**
     * @return array<string, mixed>
     */
    private function checkboxesSpec(Field $field): array
    {
        $config = $field->config();
        $rawOptions = $config['options'] ?? [];
        $options = [];
        if (is_array($rawOptions)) {
            $isAssoc = array_keys($rawOptions) !== range(0, count($rawOptions) - 1);
            $options = $isAssoc ? array_keys($rawOptions) : array_values(array_filter($rawOptions, 'is_scalar'));
        }

        return [
            'wire_format' => 'array',
            'shape' => 'enum_array',
            'allowed_values' => array_map(static fn ($v): string => (string) $v, $options),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function relationshipSpec(Field $field): array
    {
        $config = $field->config();
        $singular = ($config['max_items'] ?? null) === 1;
        $wrap = $singular ? 'Single-relationship field. The wire format is still an array: wrap the one value in [].' : null;

        if (in_array($field->type(), ['terms', 'taxonomy'], true)) {
            $fieldtype = $field->fieldtype();
            $taxonomies = $fieldtype instanceof Terms
                ? array_values(array_filter($fieldtype->taxonomies(), 'is_string'))
                : [];
            $single = count($taxonomies) === 1;

            return array_filter([
                'wire_format' => 'array',
                'shape' => 'term_references',
                'taxonomies' => $taxonomies,
                'item_format' => $single ? 'term_slug' : 'taxonomy::slug',
                'rules' => array_values(array_filter([
                    $wrap,
                    $single
                        ? "Each value is the slug of an existing term in {$taxonomies[0]} (\"php\"), or {$taxonomies[0]}::slug."
                        : 'Each value is taxonomy::slug of an existing term ("tags::php").',
                    'The term must exist. Create a new term with the terms tool first; an unknown value is refused, not created.',
                ])),
                'examples' => [$single ? ['php', 'laravel'] : ['tags::php', 'topics::news']],
                'common_mistakes' => ['Sending a UUID: term ids are taxonomy::slug, not UUIDs.'],
            ], fn (mixed $v): bool => $v !== []);
        }

        if ($field->type() === 'users') {
            return [
                'wire_format' => 'array',
                'shape' => 'user_ids',
                'item_format' => 'user_id',
                'rules' => array_values(array_filter([$wrap, 'Each value is the id of an existing user (from the users tool).'])),
            ];
        }

        $collections = array_values(array_filter((array) ($config['collections'] ?? []), 'is_string'));

        return array_filter([
            'wire_format' => 'array',
            'shape' => 'entry_ids',
            'collections' => $collections,
            'item_format' => 'entry_id',
            'rules' => array_values(array_filter([
                $wrap,
                'Each value is the id of an existing entry' . ($collections === [] ? '.' : ' in ' . implode(', ', $collections) . '.'),
            ])),
            'common_mistakes' => ['Including a prefix like "entry::": pass the id directly.'],
        ], fn (mixed $v): bool => $v !== []);
    }

    /**
     * @return array<string, mixed>
     */
    private function assetsSpec(Field $field): array
    {
        $config = $field->config();
        $maxFiles = $config['max_files'] ?? null;
        $singular = $maxFiles === 1;

        return [
            'wire_format' => $singular ? 'string' : 'array',
            'shape' => $singular ? 'asset_path' : 'asset_paths',
            'container' => $field->fieldtype()->config('container'),
            'max_files' => $maxFiles,
            'rules' => [
                $singular
                    ? 'Single existing asset path relative to the configured container, e.g. "images/photo.jpg".'
                    : 'Array of existing asset paths relative to the configured container.',
                'Use container::path when no container is configured. Public URLs and /assets/ prefixes are not storage paths.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function rangeSpec(Field $field): array
    {
        $type = $field->fieldtype();
        $bounds = [];
        $decimal = false;
        foreach (['min', 'max', 'step'] as $key) {
            $value = $type->config($key);
            $bounds[$key] = is_numeric($value) ? $value + 0 : $value;
            $decimal = $decimal || (is_numeric($value) && floor((float) $value) != (float) $value);
        }

        return ['wire_format' => $decimal ? 'number' : 'integer', 'shape' => 'range', ...$bounds,
            'example' => $decimal ? (float) $bounds['min'] : (int) $bounds['min']];
    }

    /** @return array<string, mixed> */
    private function widthSpec(Field $field): array
    {
        $type = $field->fieldtype();
        $options = $type->config('options');
        $values = is_array($options) ? array_map(fn (array $option): mixed => $option['value'], $type->preload()['options']) : [];
        $multiple = (bool) $type->config('multiple');

        return ['wire_format' => $multiple ? 'array' : 'scalar', 'shape' => $multiple ? 'enum_array' : 'enum',
            'allowed_values' => $values, 'example' => $multiple ? array_slice($values, 0, 1) : ($values[0] ?? null)];
    }

    /** @return array<string, mixed> */
    private function dictionarySpec(Field $field): array
    {
        $single = $field->get('max_items') === 1;

        return ['wire_format' => $single ? 'scalar' : 'array', 'shape' => 'dictionary_keys',
            'dictionary' => $field->get('dictionary'), 'max_items' => $field->get('max_items'),
            'rules' => ['Use dictionary keys, not labels or objects. For countries, Denmark is DNK, not DK or Denmark.'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tableSpec(): array
    {
        return [
            'wire_format' => 'array',
            'shape' => 'table_rows',
            'rules' => [
                'Table: array of row objects.',
                'Each row: { cells: [<scalar|null>, <scalar|null>, ...] }.',
                'Cell values must be scalar (string|number|null) — NOT objects.',
            ],
            'common_mistakes' => [
                'Wrapping cells as { value: x } — pass the scalar directly.',
                'Sending an array of arrays without the cells wrapper.',
            ],
            'example' => [
                ['cells' => ['Header A', 'Header B']],
                ['cells' => ['Row 1 A', 'Row 1 B']],
            ],
        ];
    }

    /**
     * Map Bard buttons config to ProseMirror mark types.
     *
     * @param  list<string>  $buttons
     *
     * @return list<string>
     */
    private function bardMarksFromButtons(array $buttons): array
    {
        $map = [
            'bold' => 'bold',
            'italic' => 'italic',
            'underline' => 'underline',
            'strikethrough' => 'strike',
            'code' => 'code',
            'subscript' => 'subscript',
            'superscript' => 'superscript',
            'small' => 'small',
            'anchor' => 'link',
        ];

        $marks = [];
        foreach ($buttons as $btn) {
            if (isset($map[$btn])) {
                $marks[] = $map[$btn];
            }
        }

        return array_values(array_unique($marks));
    }

    /**
     * Map Bard buttons config to allowed heading levels.
     *
     * @param  list<string>  $buttons
     *
     * @return list<int>
     */
    private function bardHeadingsFromButtons(array $buttons): array
    {
        $levels = [];
        foreach ($buttons as $btn) {
            if (preg_match('/^h([1-6])$/', $btn, $m) === 1) {
                $levels[] = (int) $m[1];
            }
        }
        sort($levels);

        return array_values(array_unique($levels));
    }
}
