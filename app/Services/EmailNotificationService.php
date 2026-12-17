<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

class EmailNotificationService
{
    public function send(User $recipient, Notification $notification): void
    {
        try {
            $recipient->notify($notification);
        } catch (Throwable $exception) {
            Log::error('Notification email could not be sent.', [
                'notification' => $notification::class,
                'recipient_id' => $recipient->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    public function sendToMarketManagers(int $marketId, Notification $notification): void
    {
        User::query()
            ->where('is_active', true)
            ->where(function ($query) use ($marketId) {
                $query->where('managed_market_id', $marketId)
                    ->orWhereHas('roles', fn ($roles) => $roles->where('name', UserRole::SuperAdmin->value));
            })
            ->get()
            ->each(fn (User $manager) => $this->send($manager, $notification));
    }
}
