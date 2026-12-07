<?php

namespace App\Services;

use App\Models\MarketActivity;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class MarketActivityService
{
    public function record(
        string $eventType,
        ?int $marketId,
        ?int $placeId,
        ?int $subjectUserId,
        ?int $actorId,
        array $data = [],
    ): MarketActivity {
        return MarketActivity::create([
            'event_type' => $eventType,
            'market_id' => $marketId,
            'place_id' => $placeId,
            'subject_user_id' => $subjectUserId,
            'actor_id' => $actorId,
            'data' => $data,
            'event_at' => now(),
        ]);
    }

    public function list(array $filters, User $actor, int $perPage = 100): LengthAwarePaginator
    {
        $query = MarketActivity::query()->with([
            'market:id,name',
            'place:id,number',
            'subject:id,name',
            'actor:id,name',
        ]);

        if (! $actor->can('manage_markets')) {
            if ($actor->managed_market_id) {
                $query->where('market_id', $actor->managed_market_id);
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (! empty($filters['market_id'])) {
            $query->where('market_id', $filters['market_id']);
        }

        $query->whereBetween('event_at', [$filters['from'], $filters['to']]);

        if (($filters['category'] ?? null) === 'payments') {
            $query->whereIn('event_type', ['rent.submitted', 'rent.approved', 'rent.rejected']);
        } elseif (($filters['category'] ?? null) === 'assignments') {
            $query->whereIn('event_type', [
                'place.assigned',
                'place.mutated',
                'place.unassigned',
                'place.maintenance',
            ]);
        }

        if (! empty($filters['event_type'])) {
            $query->where('event_type', $filters['event_type']);
        }

        return $query->latest('event_at')->paginate($perPage);
    }
}
