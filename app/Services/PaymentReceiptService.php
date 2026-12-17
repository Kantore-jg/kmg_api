<?php

namespace App\Services;

use App\Enums\PlaceStatus;
use App\Enums\ReceiptStatus;
use App\Models\PaymentMethod;
use App\Models\PaymentReceipt;
use App\Models\Place;
use App\Models\User;
use App\Notifications\ReceiptSubmittedNotification;
use App\Notifications\ReceiptReviewedNotification;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentReceiptService
{
    public function __construct(
        private FileStorageService $fileStorage,
        private MarketActivityService $activityService,
        private EmailNotificationService $emailNotifications,
    ) {}

    public function list(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = PaymentReceipt::query()->with([
            'user', 'market', 'place', 'reviewer', 'paymentMethod',
        ]);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }

        if (! empty($filters['market_id'])) {
            $query->where('market_id', $filters['market_id']);
        }

        if (! empty($filters['period_year'])) {
            $query->where('period_year', $filters['period_year']);
        }

        if (! empty($filters['period_month'])) {
            $query->where('period_month', $filters['period_month']);
        }

        if (! empty($filters['payment_method_id'])) {
            $query->where('payment_method_id', $filters['payment_method_id']);
        }

        return $query->latest()->paginate($perPage);
    }

    public function create(User $user, array $data, UploadedFile $file): PaymentReceipt
    {
        $receipt = DB::transaction(function () use ($user, $data, $file): PaymentReceipt {
            // Serialize submissions for a place so simultaneous requests cannot both
            // pass the duplicate check before either receipt is inserted.
            $place = Place::query()
                ->with('block')
                ->lockForUpdate()
                ->findOrFail($data['place_id']);

            if ($place->status !== PlaceStatus::Occupied) {
                throw ValidationException::withMessages([
                    'place_id' => ['Le loyer ne peut être déclaré que pour une place occupée.'],
                ]);
            }

            if ((int) $place->chief_user_id !== (int) $user->id) {
                throw ValidationException::withMessages([
                    'place_id' => ['Cette place ne vous est pas assignée.'],
                ]);
            }

            $year = (int) $data['period_year'];
            $month = (int) $data['period_month'];
            $assignmentDate = $place->chief_assigned_at ?? $place->created_at;
            $rentPeriod = Carbon::create($year, $month, 1)->startOfMonth();
            if ($assignmentDate && Carbon::parse($assignmentDate)->startOfMonth()->gt($rentPeriod)) {
                throw ValidationException::withMessages([
                    'period_month' => ['Aucun loyer n’est dû pour cette place avant la date d’affectation.'],
                ]);
            }

            $expectedAmount = (int) ($place->block?->rent_amount ?? 0);

            if ($expectedAmount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => ['Le loyer du bloc n\'est pas configuré.'],
                ]);
            }

            $method = PaymentMethod::query()->findOrFail($data['payment_method_id']);
            if (! $method->is_active || (int) $method->market_id !== (int) $place->market_id) {
                throw ValidationException::withMessages([
                    'payment_method_id' => ['Moyen de paiement invalide pour ce marché.'],
                ]);
            }

            $duplicate = PaymentReceipt::query()
                ->where('place_id', $place->id)
                ->where('period_year', $year)
                ->where('period_month', $month)
                ->whereIn('status', [ReceiptStatus::Pending->value, ReceiptStatus::Approved->value])
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'period_month' => ['Un paiement est déjà enregistré pour cette place et cette période.'],
                ]);
            }

            $receipt = PaymentReceipt::create([
                'user_id' => $user->id,
                'market_id' => $place->market_id,
                'place_id' => $place->id,
                'period_year' => $year,
                'period_month' => $month,
                'payment_method_id' => $method->id,
                'amount' => $expectedAmount,
                'reference' => sprintf('%04d-%02d', $year, $month),
                'file_path' => $this->fileStorage->store($file, 'receipts'),
                'status' => ReceiptStatus::Pending,
                'history' => [[
                    'action' => 'submitted',
                    'at' => now()->toIso8601String(),
                    'by' => $user->id,
                ]],
            ]);

            $this->activityService->record('rent.submitted', $place->market_id, $place->id, $user->id, $user->id, [
                'amount' => $expectedAmount,
                'period_year' => $year,
                'period_month' => $month,
                'place_number' => $place->number,
            ]);

            return $receipt->load(['user', 'market', 'place', 'paymentMethod']);
        });

        $this->emailNotifications->send($user, new ReceiptSubmittedNotification($receipt));
        $this->emailNotifications->sendToMarketManagers(
            (int) $receipt->market_id,
            new ReceiptSubmittedNotification($receipt, true),
        );

        return $receipt;
    }

    public function approve(PaymentReceipt $receipt, User $reviewer): PaymentReceipt
    {
        $history = $receipt->history ?? [];
        $history[] = ['action' => 'approved', 'at' => now()->toIso8601String(), 'by' => $reviewer->id];

        $receipt->update([
            'status' => ReceiptStatus::Approved,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'history' => $history,
        ]);

        $this->activityService->record('rent.approved', $receipt->market_id, $receipt->place_id, $receipt->user_id, $reviewer->id, [
            'amount' => (float) $receipt->amount,
            'period_year' => $receipt->period_year,
            'period_month' => $receipt->period_month,
            'place_number' => $receipt->place?->number,
        ]);

        $this->emailNotifications->send($receipt->user, new ReceiptReviewedNotification($receipt, 'approved'));

        return $receipt->fresh(['user', 'market', 'place', 'reviewer', 'paymentMethod']);
    }

    public function reject(PaymentReceipt $receipt, User $reviewer, string $reason): PaymentReceipt
    {
        $history = $receipt->history ?? [];
        $history[] = ['action' => 'rejected', 'at' => now()->toIso8601String(), 'by' => $reviewer->id, 'reason' => $reason];

        $receipt->update([
            'status' => ReceiptStatus::Rejected,
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'rejection_reason' => $reason,
            'history' => $history,
        ]);

        $this->activityService->record('rent.rejected', $receipt->market_id, $receipt->place_id, $receipt->user_id, $reviewer->id, [
            'amount' => (float) $receipt->amount,
            'period_year' => $receipt->period_year,
            'period_month' => $receipt->period_month,
            'reason' => $reason,
            'place_number' => $receipt->place?->number,
        ]);

        $this->emailNotifications->send($receipt->user, new ReceiptReviewedNotification($receipt, 'rejected'));

        return $receipt->fresh(['user', 'market', 'place', 'reviewer', 'paymentMethod']);
    }
}
