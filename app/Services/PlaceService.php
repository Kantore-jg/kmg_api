<?php

namespace App\Services;

use App\Enums\PlaceMemberRole;
use App\Enums\PlaceStatus;
use App\Models\Market;
use App\Models\MarketBlock;
use App\Models\Place;
use App\Models\PlaceMember;
use App\Models\User;
use App\Notifications\PlaceAssignedNotification;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class PlaceService
{
    public function __construct(
        private MarketBlockService $blockService,
        private MarketActivityService $activityService,
        private EmailNotificationService $emailNotifications,
    ) {}

    public function list(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Place::query()->with(['market', 'block', 'chief']);

        if (! empty($filters['market_id'])) {
            $query->where('market_id', $filters['market_id']);
        }

        if (! empty($filters['market_block_id'])) {
            $query->where('market_block_id', $filters['market_block_id']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['search'])) {
            $query->where('number', 'like', '%'.$filters['search'].'%');
        }

        return $query->orderBy('number')->paginate($perPage);
    }

    public function create(array $data): Place
    {
        if (empty($data['qr_code'])) {
            $data['qr_code'] = 'AKG-'.Str::upper(Str::random(10));
        }

        $place = Place::create($data);
        $this->syncMarketCounts($place->market_id);
        $this->syncBlockCounts($place->market_block_id);

        return $place->load(['market', 'block', 'chief', 'members.user']);
    }

    public function update(Place $place, array $data, ?User $actor = null): Place
    {
        $previousBlockId = $place->market_block_id;
        $previousStatus = $place->status instanceof PlaceStatus ? $place->status->value : $place->status;
        $previousChiefId = $place->chief_user_id;
        $previousChiefName = $previousChiefId ? User::find($previousChiefId)?->name : null;

        // A place marked available must not retain its previous merchant.
        $status = $data['status'] ?? null;
        if ($status instanceof PlaceStatus ? $status === PlaceStatus::Available : $status === PlaceStatus::Available->value) {
            $data['chief_user_id'] = null;
            $data['chief_assigned_at'] = null;
            $place->members()
                ->where('role', PlaceMemberRole::Chief)
                ->delete();
        }

        $place->update($data);
        $updatedStatus = $place->status instanceof PlaceStatus ? $place->status->value : $place->status;
        if ($updatedStatus === PlaceStatus::Maintenance->value && $previousStatus !== PlaceStatus::Maintenance->value) {
            $this->activityService->record(
                'place.maintenance',
                $place->market_id,
                $place->id,
                $place->chief_user_id,
                $actor?->id,
                [
                    'previous_merchant_name' => $previousChiefName,
                    'previous_status' => $previousStatus,
                    'place_number' => $place->number,
                ],
            );
        }

        if ($previousChiefId && ! $place->chief_user_id) {
            $this->activityService->record(
                'place.unassigned',
                $place->market_id,
                $place->id,
                $previousChiefId,
                $actor?->id,
                [
                    'previous_merchant_name' => $previousChiefName,
                    'place_number' => $place->number,
                ],
            );
        }
        $this->syncMarketCounts($place->market_id);
        $this->syncBlockCounts($place->market_block_id);
        if ($previousBlockId && $previousBlockId !== $place->market_block_id) {
            $this->syncBlockCounts($previousBlockId);
        }

        return $place->fresh(['market', 'block', 'chief', 'members.user']);
    }

    public function delete(Place $place): void
    {
        $marketId = $place->market_id;
        $blockId = $place->market_block_id;

        $place->delete();

        $this->syncMarketCounts($marketId);
        $this->syncBlockCounts($blockId);
    }

    public function assignChief(Place $place, User $user, ?User $actor = null, bool $notifyUser = true): Place
    {
        $previousChief = $place->chief_user_id ? User::find($place->chief_user_id) : null;
        $assignmentChanged = (int) $place->chief_user_id !== (int) $user->id;
        PlaceMember::query()
            ->where('place_id', $place->id)
            ->where('role', PlaceMemberRole::Chief)
            ->delete();

        PlaceMember::updateOrCreate(
            ['place_id' => $place->id, 'user_id' => $user->id],
            ['role' => PlaceMemberRole::Chief]
        );

        $place->update([
            'chief_user_id' => $user->id,
            'chief_assigned_at' => $assignmentChanged || ! $place->chief_assigned_at
                ? now()
                : $place->chief_assigned_at,
            'status' => PlaceStatus::Occupied,
        ]);

        if ($assignmentChanged) {
            $this->activityService->record(
                $previousChief ? 'place.mutated' : 'place.assigned',
                $place->market_id,
                $place->id,
                $user->id,
                $actor?->id,
                [
                    'previous_merchant_name' => $previousChief?->name,
                    'place_number' => $place->number,
                ],
            );
        }

        $this->syncMarketCounts($place->market_id);

        $assignedPlace = $place->fresh(['market', 'block', 'chief', 'members.user']);
        if ($assignmentChanged && $notifyUser) {
            $this->emailNotifications->send($user, new PlaceAssignedNotification($assignedPlace));
        }

        return $assignedPlace;
    }

    public function addMember(Place $place, User $user): PlaceMember
    {
        $member = PlaceMember::firstOrCreate(
            ['place_id' => $place->id, 'user_id' => $user->id],
            ['role' => PlaceMemberRole::Member]
        );

        return $member->load('user');
    }

    private function syncMarketCounts(int $marketId): void
    {
        $total = Place::where('market_id', $marketId)->count();
        $occupied = Place::where('market_id', $marketId)
            ->whereIn('status', [PlaceStatus::Occupied, PlaceStatus::Reserved])
            ->count();

        Market::where('id', $marketId)->update([
            'total_places' => $total,
            'occupied_places' => $occupied,
        ]);
    }

    private function syncBlockCounts(?int $blockId): void
    {
        if (! $blockId) {
            return;
        }

        $block = MarketBlock::find($blockId);
        if ($block) {
            $this->blockService->syncPlacesCount($block);
        }
    }
}
