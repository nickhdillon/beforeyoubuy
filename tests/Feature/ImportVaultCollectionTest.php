<?php

use App\Models\Collection;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('s3');
});

function fakeTmdbPosters(int $status = 200): void
{
    Http::fake(['image.tmdb.org/*' => Http::response($status === 200 ? 'poster-bytes' : '', $status)]);
}

/**
 * @param  array<int, string>  $lines
 */
function vaultCsv(array $lines): string
{
    $path = tempnam(sys_get_temp_dir(), 'vault').'.csv';
    file_put_contents($path, implode("\n", ['vault_type,title,poster_path', ...$lines]));

    return $path;
}

test('it imports a csv into a tagged movies and tv shows collection', function () {
    fakeTmdbPosters();
    $user = User::factory()->create();
    $csv = vaultCsv([
        'movie,Moneyball,/myRHYxfLpgwwRd13kcrRqxG6jAj.jpg',
        '"movie","Ocean\'s Eleven",/hQQCdZrsHtZyR6NbKH2YyCqd2fR.jpg',
        'tv,Psych,/fDI15gTVbtW5Sbv5QenqecRxWKJ.jpg',
    ]);

    $this->artisan('collections:import-vault', ['user' => $user->id, 'file' => $csv])
        ->assertSuccessful();

    $collection = Collection::query()->where('user_id', $user->id)->sole();
    expect($collection->name)->toBe('Movies & TV Shows')
        ->and($collection->items)->toHaveCount(3);

    $psych = $collection->items()->where('name', 'Psych')->sole();
    expect($psych->tags->pluck('name')->all())->toBe(['TV Show']);
    Storage::disk('s3')->assertExists($psych->image_path);

    $moneyball = $collection->items()->where('name', 'Moneyball')->sole();
    expect($moneyball->tags->pluck('name')->all())->toBe(['Movie']);

    Http::assertSent(fn ($request) => $request->url() === 'https://image.tmdb.org/t/p/w500/fDI15gTVbtW5Sbv5QenqecRxWKJ.jpg');
});

test('it reuses existing tags and collection and skips items already imported', function () {
    fakeTmdbPosters();
    $user = User::factory()->create();
    $existingTag = Tag::factory()->for($user)->create(['name' => 'Movie']);
    $csv = vaultCsv([
        'movie,Moneyball,/a.jpg',
        'tv,Psych,/b.jpg',
    ]);

    $this->artisan('collections:import-vault', ['user' => $user->id, 'file' => $csv])->assertSuccessful();
    $this->artisan('collections:import-vault', ['user' => $user->id, 'file' => $csv])->assertSuccessful();

    expect(Tag::query()->where('user_id', $user->id)->pluck('name')->sort()->values()->all())->toBe(['Movie', 'TV Show'])
        ->and(Collection::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(Collection::query()->where('user_id', $user->id)->sole()->items()->count())->toBe(2)
        ->and($existingTag->collectionItems()->pluck('name')->all())->toBe(['Moneyball']);
});

test('each user gets their own collection and tags from their own csv', function () {
    fakeTmdbPosters();
    [$nick, $anna] = User::factory()->count(2)->create();

    $this->artisan('collections:import-vault', ['user' => $nick->id, 'file' => vaultCsv(['movie,Tenet,/a.jpg'])])->assertSuccessful();
    $this->artisan('collections:import-vault', ['user' => $anna->id, 'file' => vaultCsv(['tv,Psych,/b.jpg'])])->assertSuccessful();

    expect(Collection::query()->where('user_id', $nick->id)->sole()->items()->pluck('name')->all())->toBe(['Tenet'])
        ->and(Collection::query()->where('user_id', $anna->id)->sole()->items()->pluck('name')->all())->toBe(['Psych'])
        ->and(Tag::query()->where('user_id', $nick->id)->count())->toBe(2)
        ->and(Tag::query()->where('user_id', $anna->id)->count())->toBe(2)
        ->and(Collection::query()->pluck('slug')->all())->toBe(['movies-tv-shows', 'movies-tv-shows']);
});

test('dry run writes nothing', function () {
    fakeTmdbPosters();
    $user = User::factory()->create();

    $this->artisan('collections:import-vault', ['user' => $user->id, 'file' => vaultCsv(['movie,Tenet,/a.jpg']), '--dry-run' => true])
        ->assertSuccessful();

    expect(Collection::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(Tag::query()->where('user_id', $user->id)->exists())->toBeFalse();
    Http::assertNothingSent();
});

test('failed poster downloads are reported and do not create items', function () {
    fakeTmdbPosters(404);
    $user = User::factory()->create();

    $this->artisan('collections:import-vault', ['user' => $user->id, 'file' => vaultCsv(['movie,Tenet,/missing.jpg'])])
        ->assertFailed();

    expect(Collection::query()->where('user_id', $user->id)->sole()->items()->count())->toBe(0);
});

test('it fails for an unknown user or missing file', function () {
    fakeTmdbPosters();
    $user = User::factory()->create();

    $this->artisan('collections:import-vault', ['user' => 999999, 'file' => vaultCsv([])])->assertFailed();
    $this->artisan('collections:import-vault', ['user' => $user->id, 'file' => '/nope/missing.csv'])->assertFailed();
});

test('it can read the csv from a storage disk and delete it afterwards', function () {
    fakeTmdbPosters();
    $user = User::factory()->create();
    Storage::disk('s3')->put('imports/vault.csv', "vault_type,title,poster_path\ntv,Psych,/b.jpg");

    $this->artisan('collections:import-vault', [
        'user' => $user->id,
        'file' => 'imports/vault.csv',
        '--disk' => 's3',
        '--delete-file' => true,
    ])->assertSuccessful();

    expect(Collection::query()->where('user_id', $user->id)->sole()->items()->pluck('name')->all())->toBe(['Psych']);
    Storage::disk('s3')->assertMissing('imports/vault.csv');
});

test('it fails when the csv is missing from the disk', function () {
    $user = User::factory()->create();

    $this->artisan('collections:import-vault', ['user' => $user->id, 'file' => 'imports/missing.csv', '--disk' => 's3'])
        ->assertFailed();
});

test('rows marked on_wishlist go to the collection wishlist', function () {
    fakeTmdbPosters();
    $user = User::factory()->create();
    $path = tempnam(sys_get_temp_dir(), 'vault').'.csv';
    file_put_contents($path, implode("\n", [
        'vault_type,title,poster_path,on_wishlist',
        'movie,Tenet,/a.jpg,0',
        'movie,The Dark Knight Rises,/b.jpg,1',
        'tv,Psych,/c.jpg,1',
    ]));

    $this->artisan('collections:import-vault', ['user' => $user->id, 'file' => $path])->assertSuccessful();
    $this->artisan('collections:import-vault', ['user' => $user->id, 'file' => $path])->assertSuccessful();

    $collection = Collection::query()->where('user_id', $user->id)->sole();
    $psych = $collection->wishlist->items()->where('name', 'Psych')->sole();

    expect($collection->items()->pluck('name')->all())->toBe(['Tenet'])
        ->and($collection->wishlist->items()->orderBy('name')->pluck('name')->all())->toBe(['Psych', 'The Dark Knight Rises'])
        ->and($psych->tags->pluck('name')->all())->toBe(['TV Show'])
        ->and($psych->image_path)->toStartWith('wishlist-items/')
        ->and(Tag::query()->where('user_id', $user->id)->count())->toBe(2);
    Storage::disk('s3')->assertExists($psych->image_path);
});

test('a title already in the collection is not added to the wishlist', function () {
    fakeTmdbPosters();
    $user = User::factory()->create();

    $this->artisan('collections:import-vault', ['user' => $user->id, 'file' => vaultCsv(['movie,Tenet,/a.jpg'])])->assertSuccessful();

    $path = tempnam(sys_get_temp_dir(), 'vault').'.csv';
    file_put_contents($path, "vault_type,title,poster_path,on_wishlist\nmovie,Tenet,/a.jpg,1");

    $this->artisan('collections:import-vault', ['user' => $user->id, 'file' => $path])->assertSuccessful();

    $collection = Collection::query()->where('user_id', $user->id)->sole();

    expect($collection->items()->count())->toBe(1)
        ->and($collection->wishlist->items()->count())->toBe(0);
});
