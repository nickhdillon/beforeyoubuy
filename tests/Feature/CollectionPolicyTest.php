<?php

use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\Tag;
use App\Models\User;
use App\Policies\CollectionPolicy;
use App\Policies\WishlistPolicy;
use Illuminate\Http\Request;

test('public collections can be viewed by anyone while private collections are owner only', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $publicCollection = Collection::factory()->for($owner)->public()->create(['name' => 'Public collection']);
    $privateCollection = Collection::factory()->for($owner)->create(['name' => 'Private collection']);
    $policy = app(CollectionPolicy::class);

    expect($policy->view(null, $publicCollection)->allowed())->toBeTrue()
        ->and($policy->view($otherUser, $publicCollection)->allowed())->toBeTrue()
        ->and($policy->view($owner, $privateCollection)->allowed())->toBeTrue()
        ->and($policy->view($otherUser, $privateCollection)->status())->toBe(404)
        ->and($policy->view(null, $privateCollection)->status())->toBe(404);
});

test('only an owner may change their collection', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $collection = Collection::factory()->for($owner)->create();
    $policy = app(CollectionPolicy::class);

    expect($policy->update($owner, $collection)->allowed())->toBeTrue()
        ->and($policy->delete($owner, $collection)->allowed())->toBeTrue()
        ->and($policy->update($otherUser, $collection)->status())->toBe(404)
        ->and($policy->delete($otherUser, $collection)->status())->toBe(404);
});

test('wishlists stay private even when their collection is public', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $collection = Collection::factory()->for($owner)->public()->create();
    $wishlist = $collection->wishlist()->sole();
    $policy = app(WishlistPolicy::class);

    expect($policy->view($owner, $wishlist)->allowed())->toBeTrue()
        ->and($policy->view($otherUser, $wishlist)->status())->toBe(404)
        ->and($policy->view(null, $wishlist)->status())->toBe(404)
        ->and($policy->update($otherUser, $wishlist)->status())->toBe(404);
});

test('a public collection page is available to guests without exposing its wishlist', function () {
    $this->travelTo('2026-07-27 12:00:00');

    $owner = User::factory()->create(['name' => 'Taylor Reed']);
    $collection = Collection::factory()->for($owner)->public()->create([
        'name' => 'Shared Coffee Gear',
        'updated_at' => '2026-07-25 12:00:00',
    ]);

    $this->get(route('collections.public', ['user' => $owner, 'collection' => $collection]))
        ->assertOk()
        ->assertSee('Shared Coffee Gear')
        ->assertSee('Collection by')
        ->assertSee('Taylor Reed')
        ->assertSee('Updated 2 days ago')
        ->assertSee('datetime="2026-07-25T12:00:00', false)
        ->assertDontSee('Add wishlist item');
});

test('a public collection page includes its name and owner in link preview metadata', function () {
    $owner = User::factory()->create(['name' => 'Taylor & Reed']);
    $collection = Collection::factory()->for($owner)->public()->create([
        'name' => 'Coffee & Espresso',
        'description' => 'Our favorite brewing gear.',
    ]);

    $pageTitle = 'Coffee &amp; Espresso by Taylor &amp; Reed - Before You Buy';

    $this->get(route('collections.public', ['user' => $owner, 'collection' => $collection]))
        ->assertOk()
        ->assertSee('<title>'.$pageTitle.'</title>', false)
        ->assertSee('<meta property="og:title" content="'.$pageTitle.'">', false)
        ->assertSee('<meta property="og:description" content="Our favorite brewing gear.">', false)
        ->assertSee('<meta name="twitter:title" content="'.$pageTitle.'">', false);
});

test('collection routes are scoped to their owner', function () {
    $firstOwner = User::factory()->create(['name' => 'First Owner']);
    $secondOwner = User::factory()->create(['name' => 'Second Owner']);
    $firstCollection = Collection::factory()->for($firstOwner)->public()->create([
        'name' => 'Coffee Gear',
        'description' => 'First owner collection',
    ]);
    $secondCollection = Collection::factory()->for($secondOwner)->public()->create([
        'name' => 'Coffee Gear',
        'description' => 'Second owner collection',
    ]);
    $secondOnlyCollection = Collection::factory()->for($secondOwner)->public()->create([
        'name' => 'Tea Gear',
    ]);

    expect($firstCollection->slug)->toBe('coffee-gear')
        ->and($secondCollection->slug)->toBe('coffee-gear')
        ->and(route('collections.show', $firstCollection))->toEndWith('/collections/coffee-gear')
        ->and(route('collections.show', $firstCollection))->not->toContain('first-owner')
        ->and(route('collections.public', ['user' => $firstOwner, 'collection' => $firstCollection]))
        ->toEndWith('/first-owner/collections/coffee-gear');

    $this->get(route('collections.show', $firstCollection))
        ->assertRedirect(route('login'));

    $this->get(route('collections.public', ['user' => $firstOwner, 'collection' => $firstCollection]))
        ->assertOk()
        ->assertSee('First owner collection')
        ->assertDontSee('Second owner collection');

    $this->get(route('collections.public', ['user' => $secondOwner, 'collection' => $secondCollection]))
        ->assertOk()
        ->assertSee('Second owner collection')
        ->assertDontSee('First owner collection');

    $this->get(route('collections.public', ['user' => $firstOwner, 'collection' => $secondOnlyCollection]))
        ->assertNotFound();
});

test('each user opens their own collection when several users share a collection name', function () {
    $owners = User::factory()->count(3)->create();

    $collections = $owners->map(fn (User $owner, int $index): Collection => Collection::factory()
        ->for($owner)
        ->create([
            'name' => 'Coffee Gear',
            'description' => "Owner {$index} collection",
        ]));

    expect($collections->pluck('slug')->unique()->all())->toBe(['coffee-gear']);

    $owners->each(function (User $owner, int $index): void {
        $otherDescriptions = collect([0, 1, 2])
            ->reject(fn (int $otherIndex): bool => $otherIndex === $index)
            ->map(fn (int $otherIndex): string => "Owner {$otherIndex} collection")
            ->all();

        $this->actingAs($owner)
            ->get(route('collections.show', 'coffee-gear'))
            ->assertOk()
            ->assertSee("Owner {$index} collection")
            ->assertDontSee($otherDescriptions);
    });
});

test('public collection binding uses the route owner during Livewire updates', function () {
    $owner = User::factory()->create(['name' => 'Collection Owner']);
    $viewer = User::factory()->create(['name' => 'Signed In Viewer']);
    $collection = Collection::factory()->for($owner)->public()->create(['name' => 'Shared Gear']);
    $request = Request::create(
        route('collections.public', ['user' => $owner, 'collection' => $collection]),
    );
    $route = app('router')->getRoutes()->match($request);

    $this->actingAs($viewer);

    $route->bind($request);
    app('router')->substituteImplicitBindings($route);

    expect($route->parameter('user')->is($owner))->toBeTrue()
        ->and($route->parameter('collection')->is($collection))->toBeTrue();
});

test('an owner can copy the public collection link', function () {
    $owner = User::factory()->create();
    $publicCollection = Collection::factory()->for($owner)->public()->create(['name' => 'Public coffee gear']);
    $privateCollection = Collection::factory()->for($owner)->create(['name' => 'Private coffee gear']);

    $this->actingAs($owner)
        ->get(route('collections.show', $publicCollection))
        ->assertOk()
        ->assertSee('aria-label="Copy public link"', false)
        ->assertSee('Copied to clipboard')
        ->assertSee('navigator.clipboard.writeText', false)
        ->assertSee($owner->slug, false)
        ->assertSee($publicCollection->slug, false);

    $this->get(route('collections.show', $privateCollection))
        ->assertOk()
        ->assertDontSee('Collection by')
        ->assertDontSee('aria-label="Copy public link"', false)
        ->assertDontSee('Copied to clipboard')
        ->assertDontSee('navigator.clipboard.writeText', false);
});

test('public link controls are hidden from guests', function () {
    $collection = Collection::factory()->public()->create();

    $this->get(route('collections.public', ['user' => $collection->user, 'collection' => $collection]))
        ->assertOk()
        ->assertDontSee('aria-label="Copy public link"', false)
        ->assertDontSee('Copied to clipboard')
        ->assertDontSee('navigator.clipboard.writeText', false);
});

test('a private collection page is unavailable to guests and other users', function () {
    $collection = Collection::factory()->create();

    $url = route('collections.public', ['user' => $collection->user, 'collection' => $collection]);

    $this->get($url)->assertNotFound();

    $this->actingAs(User::factory()->create())
        ->get($url)
        ->assertNotFound();
});

test('only an owner sees collection item actions', function () {
    $owner = User::factory()->create();
    $collection = Collection::factory()->for($owner)->public()->create();
    CollectionItem::factory()->for($collection)->create(['name' => 'Coffee grinder']);

    $this->actingAs($owner)
        ->get(route('collections.show', $collection))
        ->assertOk()
        ->assertSee('aria-label="Edit Coffee grinder"', false)
        ->assertSee('aria-label="Actions for Coffee grinder"', false)
        ->assertDontSee('aria-label="View larger image of Coffee grinder"', false)
        ->assertSee('Move to wishlist');

    $this->get(route('collections.public', ['user' => $owner, 'collection' => $collection]))
        ->assertOk()
        ->assertSee('aria-label="View larger image of Coffee grinder"', false)
        ->assertDontSee('aria-label="Edit Coffee grinder"', false)
        ->assertDontSee('aria-label="Actions for Coffee grinder"', false);

    auth()->logout();

    $this->get(route('collections.public', ['user' => $owner, 'collection' => $collection]))
        ->assertOk()
        ->assertSee('aria-label="View larger image of Coffee grinder"', false)
        ->assertSee('class="max-h-[70vh] w-auto max-w-full object-contain"', false)
        ->assertDontSee('aria-label="Edit Coffee grinder"', false)
        ->assertDontSee('aria-label="Actions for Coffee grinder"', false)
        ->assertDontSee('Move to wishlist');
});

test('a public collection item modal shows all available item details', function () {
    $owner = User::factory()->create();
    $collection = Collection::factory()->for($owner)->public()->create();
    $tag = Tag::factory()->for($owner)->create(['name' => 'Coffee gear']);
    $item = CollectionItem::factory()->for($collection)->create([
        'name' => 'Hand grinder',
        'url' => 'https://example.com/hand-grinder',
        'quantity' => 2,
        'notes' => 'Compact enough for travel and easy to clean.',
        'rating' => 4.5,
    ]);
    $item->tags()->attach($tag);

    $this->get(route('collections.public', ['user' => $owner, 'collection' => $collection]))
        ->assertOk()
        ->assertSeeInOrder([
            'Collection item',
            'Hand grinder',
            'Quantity',
            '2',
            'Rating',
            '4.5 / 5',
            'Tags',
            'Coffee gear',
            'Notes',
            'Compact enough for travel and easy to clean.',
            'Link',
            'https://example.com/hand-grinder',
        ]);
});
