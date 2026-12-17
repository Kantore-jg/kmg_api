<?php

namespace App\Services;

use App\Enums\PlaceRequestStatus;
use App\Enums\PlaceStatus;
use App\Enums\UserRole;
use App\Models\Place;
use App\Models\PlaceRequest;
use App\Models\User;
use App\Notifications\PlaceRequestPendingNotification;
use App\Notifications\PlaceRequestReviewedNotification;
use App\Notifications\NewPlaceRequestNotification;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlaceRequestService
{
    public function __construct(
        private PlaceService $placeService,
        private EmailNotificationService $emailNotifications,
    ) {}

    public function list(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = PlaceRequest::query()->with(['user', 'market', 'place', 'reviewer']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['market_id'])) {
            $query->where('market_id', $filters['market_id']);
        }

        if (! empty($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }

        return $query->latest()->paginate($perPage);
    }

    public function create(User $user, array $data): PlaceRequest
    {
        $request = PlaceRequest::create([
            'market_id' => $data['market_id'],
            'place_id' => $data['place_id'] ?? null,
            'merchant_name' => $data['merchant_name'],
            'merchant_phone' => $data['merchant_phone'],
            'description' => $data['description'] ?? null,
            'category' => $data['category'] ?? null,
            'user_id' => $user->id,
            'status' => PlaceRequestStatus::Pending,
            'history' => [[
                'action' => 'created',
                'at' => now()->toIso8601String(),
                'by' => $user->id,
                'place_id' => $data['place_id'] ?? null,
            ]],
        ]);

        $request->load(['user', 'market', 'place']);
        $this->emailNotifications->send($user, new PlaceRequestPendingNotification($request));
        $this->emailNotifications->sendToMarketManagers($request->market_id, new NewPlaceRequestNotification($request));

        return $request;
    }

    public function approve(PlaceRequest $request, User $reviewer, ?int $placeId = null): PlaceRequest
    {
        $approvedRequest = DB::transaction(function () use ($request, $reviewer, $placeId) {
            if ($request->user->hasAssignedPlace()) {
                throw ValidationException::withMessages([
                    'user' => ['Ce demandeur a déjà une place assignée.'],
                ]);
            }

            $place = $this->resolvePlace($request, $placeId ?? $request->place_id);

            $history = $request->history ?? [];
            $history[] = [
                'action' => 'approved',
                'at' => now()->toIso8601String(),
                'by' => $reviewer->id,
                'place_id' => $place->id,
            ];

            $request->update([
                'status' => PlaceRequestStatus::Assigned,
                'place_id' => $place->id,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'history' => $history,
            ]);

            $this->placeService->assignChief($place, $request->user, $reviewer, false);
            $request->user->syncRoles([UserRole::Commercant->value]);

            return $request->fresh(['user', 'market', 'place', 'reviewer']);
        });

        $this->emailNotifications->send($approvedRequest->user, new PlaceRequestReviewedNotification($approvedRequest, 'approved'));

        return $approvedRequest;
    }

    public function reject(PlaceRequest $request, User $reviewer, string $reason): PlaceRequest
    {
        $history = $request->history ?? [];
        $history[] = [
            'action' => 'rejected',
            'at' => now()->toIso8601String(),
            'by' => $reviewer->id,
            'reason' => $reason,
        ];

        $request->update([
            'status' => PlaceRequestStatus::Rejected,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'rejection_reason' => $reason,
            'history' => $history,
        ]);

        $this->emailNotifications->send($request->user, new PlaceRequestReviewedNotification($request, 'rejected'));

        return $request->fresh(['user', 'market', 'reviewer']);
    }

    private function resolvePlace(PlaceRequest $request, ?int $placeId): Place
    {
        if ($placeId) {
            $place = Place::where('id', $placeId)
                ->where('market_id', $request->market_id)
                ->where('status', PlaceStatus::Available)
                ->first();

            if (! $place) {
                throw ValidationException::withMessages([
                    'place_id' => ['La place sélectionnée n\'est pas disponible.'],
                ]);
            }

            return $place;
        }

        $place = Place::where('market_id', $request->market_id)
            ->where('status', PlaceStatus::Available)
            ->first();

        if (! $place) {
            throw ValidationException::withMessages([
                'market_id' => ['Aucune place disponible dans ce marché.'],
            ]);
        }

        return $place;
    }
}
