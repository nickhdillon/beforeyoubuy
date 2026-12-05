<?php

declare(strict_types=1);

namespace App\Livewire\Collections;

use App\Models\Collection;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;

/** @property-read Carbon $lastUpdatedAt */
#[Layout('layouts.public')]
class Show extends Component
{
    public ?User $user = null;

    public Collection $collection;

    public function mount(): void
    {
        if ($this->user === null) {
            $this->collection = auth()->user()->collections()
                ->where('slug', $this->collection->slug)
                ->firstOrFail();
        }

        Gate::authorize('view', $this->collection);
        $this->collection->load('user.tags');

        if (Gate::allows('update', $this->collection)) {
            $this->collection->load('wishlist');
        }
    }

    public function render(): View
    {
        $ownerName = $this->collection->user->name;

        return view('livewire.collections.show')
            ->layoutData([
                'title' => "{$this->collection->name} by {$ownerName}",
                'description' => filled($this->collection->description)
                    ? $this->collection->description
                    : "View {$this->collection->name}, a collection by {$ownerName}.",
            ]);
    }

    #[Computed]
    #[On('collection-item-created')]
    #[On('collection-item-updated')]
    #[On('collection-item-deleted')]
    public function lastUpdatedAt(): Carbon
    {
        return $this->collection->last_updated_at;
    }

    #[On('collection-updated')]
    public function refreshCollection(): void
    {
        $this->collection->refresh()->load('user.tags');

        if (Gate::allows('update', $this->collection)) {
            $this->collection->load('wishlist');
        }
        unset($this->lastUpdatedAt);
    }
}
