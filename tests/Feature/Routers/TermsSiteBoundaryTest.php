<?php

declare(strict_types=1);

use Cboxdk\StatamicMcp\Mcp\Tools\Routers\TermsRouter;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Role;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
use Statamic\Facades\User;

/*
 * Statamic's TermPolicy checks the site only on create, and the Control Panel
 * relies on its site selector for the rest. MCP has no selector, so a user
 * limited to one site must not reach another site's terms through it.
 */

beforeEach(function () {
    config(['statamic.editions.pro' => true, 'statamic.system.multisite' => true, 'statamic.mcp.security.force_web_mode' => true]);
    Site::setSites([
        'en' => ['name' => 'English', 'locale' => 'en_US', 'url' => '/'],
        'de' => ['name' => 'Deutsch', 'locale' => 'de_DE', 'url' => '/de/'],
    ]);

    Taxonomy::make('site_tags')->sites(['en', 'de'])->save();
    Blueprint::make('site_tags')->setNamespace('taxonomies.site_tags')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
    ]])->save();
    $term = Term::make()->taxonomy('site_tags')->slug('one');
    $term->in('en')->data(['title' => 'English']);
    $term->in('de')->data(['title' => 'Deutsch']);
    $term->save();

    Role::make()->handle('site_tags_editor')->permissions([
        'access cp', 'access en site', 'view site_tags terms', 'edit site_tags terms', 'create site_tags terms',
    ])->save();
    $user = User::make()->id('site-tags-editor')->email('site-tags@example.test')->assignRole('site_tags_editor');
    $user->save();
    $this->actingAs($user);
});

function termsIn(string $action, string $site): array
{
    return (new TermsRouter)->execute(['action' => $action, 'taxonomy' => 'site_tags', 'site' => $site]
        + match ($action) {
            'create' => ['slug' => 'new-' . $site, 'data' => ['title' => 'New']],
            'update' => ['slug' => 'one', 'data' => ['title' => 'Edited']],
            'get' => ['slug' => 'one'],
            default => [],
        });
}

it('allows term actions in the users site and refuses them in another', function (string $action) {
    expect(termsIn($action, 'en')['success'])->toBeTrue();

    $denied = termsIn($action, 'de');
    expect($denied['success'])->toBeFalse()
        ->and($denied['error']['message'])->toContain('Permission denied: Cannot access this site');
})->with(['list', 'get', 'update', 'create']);

it('leaves the other sites terms untouched', function () {
    termsIn('update', 'de');
    termsIn('create', 'de');

    expect(Term::find('site_tags::one')->in('de')->get('title'))->toBe('Deutsch')
        ->and(Term::query()->where('taxonomy', 'site_tags')->where('slug', 'new-de')->count())->toBe(0);
});

it('still lets the local operator reach every site', function () {
    config(['statamic.mcp.security.force_web_mode' => false]);

    expect(termsIn('get', 'de')['success'])->toBeTrue();
});

it('creates the term in the requested site and seeds the default site like the Control Panel', function () {
    Role::make()->handle('site_tags_de_editor')->permissions([
        'access cp', 'access de site', 'view site_tags terms', 'create site_tags terms',
    ])->save();
    $user = User::make()->id('site-tags-de-editor')->email('site-tags-de@example.test')->assignRole('site_tags_de_editor');
    $user->save();
    $this->actingAs($user);

    $result = termsIn('create', 'de');

    expect($result['success'])->toBeTrue()
        ->and($result['data']['term']['site'])->toBe('de');
    $stored = Term::find('site_tags::new-de')->term();
    expect($stored->dataForLocale('de')->get('title'))->toBe('New')
        ->and($stored->dataForLocale('en')->get('title'))->toBe('New');
});

it('refuses to create a term in a site the taxonomy is not in', function () {
    config(['statamic.mcp.security.force_web_mode' => false]);
    Taxonomy::find('site_tags')->sites(['en'])->save();

    $result = termsIn('create', 'de');

    expect($result['success'])->toBeFalse()
        ->and(Term::query()->where('taxonomy', 'site_tags')->where('slug', 'new-de')->count())->toBe(0);
});

it('renames a term from data.slug instead of storing slug as data', function () {
    $result = (new TermsRouter)->execute(['action' => 'update', 'taxonomy' => 'site_tags', 'site' => 'en', 'slug' => 'one', 'data' => ['slug' => 'renamed']]);

    expect($result['success'])->toBeTrue(json_encode($result))
        ->and($result['data']['term']['slug'])->toBe('renamed')
        ->and(Term::find('site_tags::one'))->toBeNull();
    $stored = Term::find('site_tags::renamed')->term();
    expect($stored->dataForLocale('en')->has('slug'))->toBeFalse()
        ->and($stored->dataForLocale('en')->get('title'))->toBe('English')
        ->and($stored->dataForLocale('de')->get('title'))->toBe('Deutsch');
});

it('validates data.slug like the Control Panel', function (string $slug) {
    $other = Term::make()->taxonomy('site_tags')->slug('two');
    $other->in('en')->data(['title' => 'Two']);
    $other->save();

    $result = (new TermsRouter)->execute(['action' => 'update', 'taxonomy' => 'site_tags', 'site' => 'en', 'slug' => 'one', 'data' => ['slug' => $slug]]);

    expect($result['success'])->toBeFalse()
        ->and(Term::find('site_tags::one'))->not->toBeNull()
        ->and(Term::find('site_tags::one')->in('en')->get('slug'))->toBeNull();
})->with(['taken' => 'two', 'not a slug' => 'Not a slug!', 'empty' => '']);

it('sets a localized slug only when the slug field is localizable', function () {
    config(['statamic.mcp.security.force_web_mode' => false]);
    $update = fn () => (new TermsRouter)->execute(['action' => 'update', 'taxonomy' => 'site_tags', 'site' => 'de', 'slug' => 'one', 'data' => ['slug' => 'eins']]);

    expect($update()['success'])->toBeFalse()
        ->and(Term::find('site_tags::one')->in('de')->slug())->toBe('one');

    Blueprint::make('site_tags')->setNamespace('taxonomies.site_tags')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'slug', 'field' => ['type' => 'slug', 'localizable' => true]],
    ]])->save();

    $result = $update();
    expect($result['success'])->toBeTrue(json_encode($result))
        ->and(Term::find('site_tags::one')->in('de')->slug())->toBe('eins')
        ->and(Term::find('site_tags::one')->in('en')->slug())->toBe('one');
});

it('slugs a title in the language of the site the term is created in', function () {
    config(['statamic.mcp.security.force_web_mode' => false]);

    $result = (new TermsRouter)->execute(['action' => 'create', 'taxonomy' => 'site_tags', 'site' => 'de', 'data' => ['title' => 'Über Größe']]);

    expect($result['success'])->toBeTrue(json_encode($result))
        ->and($result['data']['term']['slug'])->toBe('ueber-groesse');
});
