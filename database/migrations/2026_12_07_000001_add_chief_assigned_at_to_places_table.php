<?php

use App\Enums\PlaceStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('places', function (Blueprint $table) {
            $table->timestamp('chief_assigned_at')->nullable()->after('chief_user_id');
        });

        DB::table('places')
            ->where('status', PlaceStatus::Occupied->value)
            ->whereNotNull('chief_user_id')
            ->orderBy('id')
            ->chunkById(200, function ($places): void {
                foreach ($places as $place) {
                    $assignedAt = DB::table('market_activities')
                        ->where('event_type', 'place.assigned')
                        ->where('place_id', $place->id)
                        ->where('subject_user_id', $place->chief_user_id)
                        ->latest('event_at')
                        ->value('event_at');

                    $assignedAt ??= DB::table('place_members')
                        ->where('place_id', $place->id)
                        ->where('user_id', $place->chief_user_id)
                        ->where('role', 'chief')
                        ->value('created_at');

                    // For legacy assignments with no membership or audit record, use
                    // place creation as a conservative lower bound for rent accrual.
                    $assignedAt ??= $place->created_at;

                    DB::table('places')
                        ->where('id', $place->id)
                        ->update(['chief_assigned_at' => $assignedAt
                            ? Carbon::parse($assignedAt)->utc()->toDateTimeString()
                            : null]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('places', function (Blueprint $table) {
            $table->dropColumn('chief_assigned_at');
        });
    }
};
