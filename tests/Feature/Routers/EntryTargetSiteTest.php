<?php

declare(strict_types=1);

use Cboxdk\StatamicMcp\Mcp\Tools\Routers\EntriesRouter;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/*
 * An id-addressed write acts on one record: the localization in `site` when
 * the caller names a site, otherwise exactly the entry the id names. The
 * version check, the approval's expected version and the write all resolve it
 * the same way, so a version read from one localization never authorizes a
 * write to another.
 */

beforeEach(function () {
    config(['statamic.system.multisite' => true]);
    Site::setSites([
        'nl' => ['name' => 'Nederlands', 'locale' => 'nl_NL', 'url' => '/'],
        'en' => ['name' => 'English', 'locale' => 'en_US', 'url' => '/en/'],
    ]);

    Collection::make('ts_pages')->sites(['nl', 'en'])->save();
    Blueprint::make('ts_pages')->setNamespace('collections.ts_pages')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
    ]])->save();

    $origin = Entry::make()->id('ts-nl')->collection('ts_pages')->locale('nl')->slug('thuis')
        ->data(['title' => 'Thuis'])->published(false);
    $origin->save();
    $origin->makeLocalization('en')->id('ts-en')->slug('home')->data(['title' => 'Home'])->published(false)->save();
});

function ts(array $arguments): array
{
    return (new EntriesRouter)->execute(['collection' => 'ts_pages'] + $arguments);
}

it('updates the localization the id names when no site is given', function () {
    $result = ts(['action' => 'update', 'id' => 'ts-en', 'data' => ['title' => 'Home edited']]);

    expect($result['success'])->toBeTrue(json_encode($result))
        ->and($result['data']['entry']['id'])->toBe('ts-en')
        ->and(Entry::find('ts-en')->get('title'))->toBe('Home edited')
        ->and(Entry::find('ts-nl')->get('title'))->toBe('Thuis');
});

it('publishes, unpublishes and deletes only the localization in the named site', function () {
    $published = ts(['action' => 'publish', 'id' => 'ts-nl', 'site' => 'en']);

    expect($published['success'])->toBeTrue(json_encode($published))
        ->and($published['data']['entry']['id'])->toBe('ts-en')
        ->and(Entry::find('ts-en')->published())->toBeTrue()
        ->and(Entry::find('ts-nl')->published())->toBeFalse();

    Entry::find('ts-nl')->published(true)->save();
    $unpublished = ts(['action' => 'unpublish', 'id' => 'ts-nl', 'site' => 'en']);
    expect($unpublished['success'])->toBeTrue(json_encode($unpublished))
        ->and(Entry::find('ts-en')->published())->toBeFalse()
        ->and(Entry::find('ts-nl')->published())->toBeTrue();

    $deleted = ts(['action' => 'delete', 'id' => 'ts-nl', 'site' => 'en']);
    expect($deleted['success'])->toBeTrue(json_encode($deleted))
        ->and($deleted['data']['entry']['id'])->toBe('ts-en')
        ->and(Entry::find('ts-en'))->toBeNull()
        ->and(Entry::find('ts-nl'))->not->toBeNull();
});

it('gets exactly the localization the id names when no site is given, so its version fits the write', function () {
    $got = ts(['action' => 'get', 'id' => 'ts-en']);

    expect($got['success'])->toBeTrue(json_encode($got))
        ->and($got['data']['entry']['id'])->toBe('ts-en')
        ->and($got['data']['entry']['site'])->toBe('en');

    $updated = ts(['action' => 'update', 'id' => 'ts-en', 'expected_version' => $got['data']['entry']['version'], 'data' => ['title' => 'Home edited']]);
    expect($updated['success'])->toBeTrue(json_encode($updated))
        ->and(Entry::find('ts-en')->get('title'))->toBe('Home edited');

    // Slug lookups still read the default site.
    expect(ts(['action' => 'get', 'slug' => 'thuis'])['data']['entry']['id'])->toBe('ts-nl');
});

it('refuses a site the entry has no localization in', function () {
    Entry::find('ts-en')->delete();

    foreach (['publish', 'unpublish', 'delete'] as $action) {
        $result = ts(['action' => $action, 'id' => 'ts-nl', 'site' => 'en']);
        expect($result['success'])->toBeFalse()
            ->and($result['error']['code'] ?? null)->toBe('NOT_FOUND');
    }
    expect(Entry::find('ts-nl'))->not->toBeNull()
        ->and(Entry::find('ts-nl')->published())->toBeFalse();
});

it('never lets one localization\'s version authorize a write to another', function () {
    $enVersion = ts(['action' => 'get', 'id' => 'ts-nl', 'site' => 'en'])['data']['entry']['version'];

    // The version checked is the version of the record written.
    $published = ts(['action' => 'publish', 'id' => 'ts-nl', 'site' => 'en', 'expected_version' => $enVersion]);
    expect($published['success'])->toBeTrue(json_encode($published))
        ->and(Entry::find('ts-nl')->published())->toBeFalse()
        ->and(Entry::find('ts-en')->published())->toBeTrue();

    $enVersion = ts(['action' => 'get', 'id' => 'ts-nl', 'site' => 'en'])['data']['entry']['version'];
    $updated = ts(['action' => 'update', 'id' => 'ts-en', 'expected_version' => $enVersion, 'data' => ['title' => 'Home edited']]);
    expect($updated['success'])->toBeTrue(json_encode($updated))
        ->and(Entry::find('ts-en')->get('title'))->toBe('Home edited')
        ->and(Entry::find('ts-nl')->get('title'))->toBe('Thuis');

    $nlVersion = ts(['action' => 'get', 'id' => 'ts-nl'])['data']['entry']['version'];
    $refused = ts(['action' => 'update', 'id' => 'ts-en', 'expected_version' => $nlVersion, 'data' => ['title' => 'Stale']]);
    expect($refused['success'])->toBeFalse()
        ->and(Entry::find('ts-en')->get('title'))->toBe('Home edited')
        ->and(Entry::find('ts-nl')->get('title'))->toBe('Thuis');
});

it('generates a create slug from the title in the site\'s language', function () {
    Site::setSites([
        'nl' => ['name' => 'Nederlands', 'locale' => 'nl_NL', 'url' => '/'],
        'en' => ['name' => 'English', 'locale' => 'en_US', 'url' => '/en/'],
        'de' => ['name' => 'Deutsch', 'locale' => 'de_DE', 'url' => '/de/'],
    ]);
    Collection::find('ts_pages')->sites(['nl', 'en', 'de'])->save();

    $created = ts(['action' => 'create', 'site' => 'de', 'data' => ['title' => 'Über uns']]);

    expect($created['success'])->toBeTrue(json_encode($created))
        ->and($created['data']['entry']['slug'])->toBe('ueber-uns');
});
