<?php

declare(strict_types=1);

use Cboxdk\StatamicMcp\Mcp\Tools\Routers\EntriesRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\GlobalsRouter;
use Cboxdk\StatamicMcp\Mcp\Tools\Routers\TermsRouter;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;

/** @param array<string, mixed> $config */
function bardHtmlEntry(array $config, mixed $stored): void
{
    Collection::make('examples')->title('Examples')->save();
    Blueprint::make('example')->setNamespace('collections.examples')->setContents([
        'fields' => [
            ['handle' => 'title', 'field' => ['type' => 'text']],
            ['handle' => 'value', 'field' => $config],
        ],
    ])->save();
    Entry::make()->id('example')->collection('examples')->slug('example')->data(['title' => 'Example', 'value' => $stored])->save();
}

/** @return array<string, mixed> */
function updateBardHtmlEntry(mixed $value, bool $mergeSets = false): array
{
    return (new EntriesRouter)->execute(['action' => 'update', 'collection' => 'examples', 'id' => 'example',
        'data' => ['value' => $value], 'merge_sets' => $mergeSets]);
}

it('keeps HTML stored by a Bard field when it is read and written back', function (bool $inline, string $html): void {
    bardHtmlEntry(['type' => 'bard', 'save_html' => true, 'inline' => $inline, 'inline_hard_breaks' => true], $html);

    foreach (range(1, 2) as $ignored) {
        $read = (new EntriesRouter)->execute(['action' => 'get', 'collection' => 'examples', 'id' => 'example']);
        $updated = updateBardHtmlEntry($read['data']['entry']['data']['value']);
        expect($updated['success'])->toBeTrue(json_encode($updated));
        expect(Entry::find('example')->get('value'))->toBe($html);
    }
})->with([
    'inline entity' => [true, 'Doors &amp; windows'],
    'inline marks and break' => [true, 'Our <em>finest</em> models<br>&lt;today&gt;'],
    'block' => [false, '<h2>Doors &amp; windows</h2><p>Our <strong>finest</strong> models</p>'],
]);

it('keeps HTML in nested Bard fields, including items merge_sets was not sent', function (bool $mergeSets): void {
    $heading = ['type' => 'group', 'fields' => [
        ['handle' => 'text', 'field' => ['type' => 'bard', 'inline' => true, 'save_html' => true]],
    ]];
    $items = [
        ['id' => 'one', 'type' => 'tile', 'enabled' => true, 'heading' => ['text' => 'Doors &amp; <em>windows</em>']],
        ['id' => 'two', 'type' => 'tile', 'enabled' => true, 'heading' => ['text' => 'Roofs']],
    ];
    bardHtmlEntry(['type' => 'replicator', 'sets' => ['main' => ['sets' => [
        'tile' => ['fields' => [['handle' => 'heading', 'field' => $heading]]],
    ]]]], $items);

    $updated = updateBardHtmlEntry($mergeSets ? [$items[1]] : $items, $mergeSets);

    expect($updated['success'])->toBeTrue(json_encode($updated));
    expect(Entry::find('example')->get('value')[0]['heading']['text'])->toBe('Doors &amp; <em>windows</em>');
})->with(['full value' => [false], 'merge_sets' => [true]]);

it('keeps HTML stored by a Bard field of a global set and a term', function (): void {
    $fields = ['fields' => [['handle' => 'heading', 'field' => ['type' => 'bard', 'inline' => true, 'save_html' => true]]]];

    Blueprint::make('company')->setNamespace('globals')->setContents($fields)->save();
    $global = GlobalSet::make('company')->title('Company');
    $global->save();
    $global->inDefaultSite()->data(['heading' => 'Doors &amp; windows'])->save();
    $updated = (new GlobalsRouter)->execute(['action' => 'update', 'handle' => 'company', 'data' => ['heading' => 'Doors &amp; windows']]);
    expect($updated['success'])->toBeTrue(json_encode($updated));
    expect(GlobalSet::findByHandle('company')->inDefaultSite()->get('heading'))->toBe('Doors &amp; windows');

    Taxonomy::make('topics')->title('Topics')->save();
    Blueprint::make('topic')->setNamespace('taxonomies.topics')->setContents($fields)->save();
    Term::make('doors')->taxonomy('topics')->data(['title' => 'Doors', 'heading' => 'Doors &amp; windows'])->save();
    $updated = (new TermsRouter)->execute(['action' => 'update', 'taxonomy' => 'topics', 'slug' => 'doors', 'id' => 'topics::doors', 'data' => ['heading' => 'Doors &amp; windows']]);
    expect($updated['success'])->toBeTrue(json_encode($updated));
    expect(Term::find('topics::doors')->get('heading'))->toBe('Doors &amp; windows');
});

it('does not lose plain text sent to a Bard field that stores HTML', function (string $text, string $stored): void {
    bardHtmlEntry(['type' => 'bard', 'inline' => true, 'save_html' => true], 'Before');

    $updated = updateBardHtmlEntry($text);

    expect($updated['success'])->toBeTrue(json_encode($updated));
    expect(Entry::find('example')->get('value'))->toBe($stored);
})->with([
    'ampersand' => ['Doors & windows', 'Doors &amp; windows'],
    'less than' => ['a < b', 'a &lt; b'],
    'less than next to HTML' => ['a < b &amp; <em>c</em>', 'a &lt; b &amp; <em>c</em>'],
    'less than a digit' => ['I <3 wood', 'I &lt;3 wood'],
    'unicode' => ['Café &amp; één', 'Café &amp; één'],
    'comment' => ['<!-- note -->', '&lt;!-- note --&gt;'],
    'one block' => ['<p>Doors &amp; windows</p>', 'Doors &amp; windows'],
    'tag without content' => ['<span></span>', ''],
    'comment next to HTML' => ['<!-- note --><em>Doors</em>', '<em>Doors</em>'],
    'empty' => ['', ''],
    'spaces' => ['  ', '  '],
]);

it('refuses several blocks in an inline Bard field instead of keeping only the first', function (): void {
    bardHtmlEntry(['type' => 'bard', 'inline' => true, 'save_html' => true], 'Before');

    $updated = updateBardHtmlEntry('<p>One</p><p>Two</p>');

    expect($updated['success'])->toBeFalse();
    expect($updated['errors'][0])->toContain('[value]');
    expect(Entry::find('example')->get('value'))->toBe('Before');
});

it('updates another field of an entry whose inline Bard holds several stored blocks', function (): void {
    bardHtmlEntry(['type' => 'bard', 'inline' => true, 'save_html' => true], '<p>One</p><p>Two</p>');

    $updated = (new EntriesRouter)->execute(['action' => 'update', 'collection' => 'examples', 'id' => 'example', 'data' => ['title' => 'Renamed']]);

    expect($updated['success'])->toBeTrue(json_encode($updated));
    expect(Entry::find('example')->get('value'))->toBe('<p>One</p><p>Two</p>');
});

it('keeps a string literal in a Bard field that stores nodes', function (): void {
    bardHtmlEntry(['type' => 'bard', 'inline' => true], [['type' => 'text', 'text' => 'Before']]);

    $updated = updateBardHtmlEntry('Doors &amp; <em>windows</em>');

    expect($updated['success'])->toBeTrue(json_encode($updated));
    expect(Entry::find('example')->get('value'))->toBe([['type' => 'text', 'text' => 'Doors &amp; <em>windows</em>']]);
});
