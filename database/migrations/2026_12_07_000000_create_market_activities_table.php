<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_activities', function (Blueprint $table) {
            $table->id();
            $table->string('event_type', 40);
            $table->foreignId('market_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('place_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('data')->nullable();
            $table->timestamp('event_at')->index();
            $table->timestamps();
            $table->index(['market_id', 'event_at']);
        });

        DB::table('payment_receipts')
            ->select(['id', 'market_id', 'place_id', 'user_id', 'amount', 'period_year', 'period_month', 'history', 'created_at'])
            ->orderBy('id')
            ->chunkById(200, function ($receipts): void {
                $activities = [];
                foreach ($receipts as $receipt) {
                    $history = is_array($receipt->history)
                        ? $receipt->history
                        : json_decode((string) $receipt->history, true);
                    foreach ($history ?: [] as $event) {
                        $eventType = match ($event['action'] ?? null) {
                            'submitted' => 'rent.submitted',
                            'approved' => 'rent.approved',
                            'rejected' => 'rent.rejected',
                            default => null,
                        };
                        if (! $eventType) {
                            continue;
                        }

                        $activities[] = [
                            'event_type' => $eventType,
                            'market_id' => $receipt->market_id,
                            'place_id' => $receipt->place_id,
                            'subject_user_id' => $receipt->user_id,
                            'actor_id' => $event['by'] ?? null,
                            'data' => json_encode(array_filter([
                                'amount' => (float) $receipt->amount,
                                'period_year' => $receipt->period_year,
                                'period_month' => $receipt->period_month,
                                'reason' => $event['reason'] ?? null,
                            ], fn ($value) => $value !== null)),
                            'event_at' => Carbon::parse($event['at'] ?? $receipt->created_at)->utc()->toDateTimeString(),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];
                    }
                }

                if ($activities) {
                    DB::table('market_activities')->insert($activities);
                }
            });

        DB::table('place_requests')
            ->select(['id', 'market_id', 'place_id', 'user_id', 'reviewed_by', 'history'])
            ->orderBy('id')
            ->chunkById(200, function ($requests): void {
                $activities = [];
                foreach ($requests as $request) {
                    $history = is_array($request->history)
                        ? $request->history
                        : json_decode((string) $request->history, true);
                    foreach ($history ?: [] as $event) {
                        if (($event['action'] ?? null) !== 'approved') {
                            continue;
                        }

                        $activities[] = [
                            'event_type' => 'place.assigned',
                            'market_id' => $request->market_id,
                            'place_id' => $event['place_id'] ?? $request->place_id,
                            'subject_user_id' => $request->user_id,
                            'actor_id' => $event['by'] ?? $request->reviewed_by,
                            'data' => json_encode([]),
                            'event_at' => Carbon::parse($event['at'] ?? now())->utc()->toDateTimeString(),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];
                    }
                }

                if ($activities) {
                    DB::table('market_activities')->insert($activities);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_activities');
    }
};
