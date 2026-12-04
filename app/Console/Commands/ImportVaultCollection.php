<?php

namespace App\Console\Commands;

use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\Tag;
use App\Models\User;
use App\Models\Wishlist;
use App\Models\WishlistItem;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use SplFileObject;
use SplTempFileObject;
use Throwable;

class ImportVaultCollection extends Command
{
    protected $signature = 'collections:import-vault
        {user : ID of the user who will own the collection}
        {file : Path to the CSV file (columns: vault_type, title, poster_path, optional on_wishlist)}
        {--disk= : Read the file from this storage disk (e.g. s3) instead of the local filesystem}
        {--delete-file : Delete the CSV from the disk after a successful import}
        {--collection=Movies & TV Shows : Name of the collection to import into}
        {--poster-size=w500 : TMDB poster size to download}
        {--dry-run : Report what would happen without writing anything}';

    protected $description = 'Import a movie/TV vault CSV into a collection and its wishlist for a user, tagging each item as Movie or TV Show';

    /** @var array<string, string> */
    private const TAG_NAMES = [
        'movie' => 'Movie',
        'tv' => 'TV Show',
    ];

    /** @var array<int, string> */
    private const REQUIRED_COLUMNS = ['vault_type', 'title', 'poster_path'];

    private const TMDB_IMAGE_BASE_URL = 'https://image.tmdb.org/t/p/';

    public function handle(): int
    {
        $user = User::find($this->argument('user'));

        if (! $user) {
            $this->error("No user found with ID {$this->argument('user')}.");

            return self::FAILURE;
        }

        $path = (string) $this->argument('file');
        $disk = $this->option('disk');

        $contents = $this->readFile($path, $disk);

        if ($contents === null) {
            $this->error($disk ? "Cannot read file \"{$path}\" on the \"{$disk}\" disk." : "Cannot read file: {$path}");

            return self::FAILURE;
        }

        try {
            $rows = $this->parseRows($contents);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $collectionName = (string) $this->option('collection');

        $collection = $dryRun
            ? Collection::query()->where('user_id', $user->id)->where('name', $collectionName)->first()
            : Collection::firstOrCreate(['user_id' => $user->id, 'name' => $collectionName]);

        $wishlist = $collection && ! $dryRun
            ? $collection->wishlist()->firstOrCreate()
            : $collection?->wishlist;

        $existingTitles = $this->existingTitles($collection, $wishlist);
        $tags = $dryRun ? [] : $this->resolveTags($user);

        $stats = ['collection' => 0, 'wishlist' => 0, 'already_exists' => 0, 'skipped' => 0, 'failed' => 0];
        $problems = [];

        $bar = $this->output->createProgressBar(count($rows));
        $bar->start();

        foreach ($rows as $lineNumber => $row) {
            $bar->advance();

            $title = trim($row['title']);
            $type = Str::lower(trim($row['vault_type']));
            $posterPath = trim($row['poster_path']);
            $destination = $row['on_wishlist'] ? 'wishlist' : 'collection';

            if ($title === '' || ! isset(self::TAG_NAMES[$type]) || $posterPath === '') {
                $stats['skipped']++;
                $problems[] = "Line {$lineNumber}: skipped (missing title or poster, or unknown vault_type \"{$type}\")";

                continue;
            }

            if (isset($existingTitles[Str::lower($title)])) {
                $stats['already_exists']++;

                continue;
            }

            if ($dryRun) {
                $stats[$destination]++;
                $existingTitles[Str::lower($title)] = true;

                continue;
            }

            assert($collection instanceof Collection && $wishlist instanceof Wishlist);

            try {
                $this->importItem(
                    $destination === 'wishlist' ? $wishlist->items() : $collection->items(),
                    $tags[self::TAG_NAMES[$type]],
                    $title,
                    $posterPath,
                    $destination === 'wishlist' ? 'wishlist-items' : 'collection-items',
                );

                $stats[$destination]++;
                $existingTitles[Str::lower($title)] = true;
            } catch (Throwable $e) {
                $stats['failed']++;
                $problems[] = "Line {$lineNumber} ({$title}): {$e->getMessage()}";
            }
        }

        $bar->finish();
        $this->newLine(2);

        $this->table(
            ['Result', 'Count'],
            collect($stats)->map(fn (int $count, string $label): array => [$label, $count])->values()->all(),
        );

        foreach ($problems as $problem) {
            $this->warn($problem);
        }

        if ($dryRun) {
            $this->info('Dry run: nothing was written.');
        } else {
            $this->info("Imported into \"{$collectionName}\" for user {$user->id}.");
        }

        if ($disk && $this->option('delete-file') && ! $dryRun && $stats['failed'] === 0) {
            Storage::disk($disk)->delete($path);
            $this->info("Deleted {$path} from the {$disk} disk.");
        }

        return $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function readFile(string $path, ?string $disk): ?string
    {
        if ($disk) {
            $storage = Storage::disk($disk);

            return $storage->exists($path) ? $storage->get($path) : null;
        }

        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        return $contents === false ? null : $contents;
    }

    /**
     * @return array<int, array{vault_type: string, title: string, poster_path: string, on_wishlist: bool}>
     */
    private function parseRows(string $contents): array
    {
        $file = new SplTempFileObject;
        $file->fwrite($contents);
        $file->rewind();
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE);

        $header = null;
        $rows = [];

        foreach ($file as $index => $columns) {
            if (! is_array($columns) || $columns === [null]) {
                continue;
            }

            if ($header === null) {
                $header = array_map(
                    fn (?string $column): string => Str::lower(trim(Str::replaceStart("\u{FEFF}", '', (string) $column))),
                    $columns,
                );

                $missing = array_diff(self::REQUIRED_COLUMNS, $header);

                if ($missing !== []) {
                    throw new RuntimeException('CSV is missing required columns: '.implode(', ', $missing));
                }

                continue;
            }

            $values = array_combine($header, array_pad(array_slice($columns, 0, count($header)), count($header), ''));

            $rows[$index + 1] = [
                'vault_type' => (string) $values['vault_type'],
                'title' => (string) $values['title'],
                'poster_path' => (string) $values['poster_path'],
                'on_wishlist' => filter_var(trim((string) ($values['on_wishlist'] ?? '')), FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return $rows;
    }

    /**
     * Lower-cased titles already in the collection or its wishlist, so an item is never added to both.
     *
     * @return array<string, true>
     */
    private function existingTitles(?Collection $collection, ?Wishlist $wishlist): array
    {
        return collect()
            ->merge($collection?->items()->whereNotNull('name')->pluck('name') ?? [])
            ->merge($wishlist?->items()->whereNotNull('name')->pluck('name') ?? [])
            ->mapWithKeys(fn (string $name): array => [Str::lower($name) => true])
            ->all();
    }

    /**
     * @return array<string, Tag>
     */
    private function resolveTags(User $user): array
    {
        return collect(self::TAG_NAMES)
            ->mapWithKeys(fn (string $name): array => [
                $name => Tag::firstOrCreate(['user_id' => $user->id, 'name' => $name]),
            ])
            ->all();
    }

    /**
     * @param  HasMany<CollectionItem, Collection>|HasMany<WishlistItem, Wishlist>  $items
     */
    private function importItem(HasMany $items, Tag $tag, string $title, string $posterPath, string $imageDirectory): void
    {
        $imagePath = $this->storePoster($posterPath, $imageDirectory);

        try {
            DB::transaction(function () use ($items, $tag, $title, $imagePath): void {
                $item = $items->create([
                    'image_path' => $imagePath,
                    'name' => $title,
                ]);

                $item->tags()->attach($tag);
            });
        } catch (Throwable $e) {
            Storage::disk('s3')->delete($imagePath);

            throw $e;
        }
    }

    private function storePoster(string $posterPath, string $imageDirectory): string
    {
        $url = self::TMDB_IMAGE_BASE_URL.$this->option('poster-size').'/'.ltrim($posterPath, '/');

        $response = Http::timeout(15)->retry(2, 500, throw: false)->get($url);

        if (! $response->successful()) {
            throw new RuntimeException("Poster download failed ({$response->status()}).");
        }

        $extension = pathinfo($posterPath, PATHINFO_EXTENSION) ?: 'jpg';
        $imagePath = $imageDirectory.'/'.Str::random(40).'.'.$extension;

        if (! Storage::disk('s3')->put($imagePath, $response->body(), 'public')) {
            throw new RuntimeException('Could not store poster on S3.');
        }

        return $imagePath;
    }
}
