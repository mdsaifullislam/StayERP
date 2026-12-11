<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_nights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained('rooms')->cascadeOnDelete();
            $table->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $table->foreignId('reservation_room_id')->nullable()->constrained('reservation_rooms')->cascadeOnDelete();
            $table->date('stay_date');
            $table->timestamps();

            // The double-booking guard: one blocking reservation per room-night.
            $table->unique(['room_id', 'stay_date']);
            $table->index(['reservation_id']);
        });

        // Dated maintenance blocks (issue #7): null/null = indefinite (legacy rows).
        Schema::table('maintenance_requests', function (Blueprint $table) {
            $table->date('blocked_from_date')->nullable()->after('blocks_room');
            $table->date('blocked_until_date')->nullable()->after('blocked_from_date');
        });

        $this->backfillRoomNights();
    }

    /**
     * Backfill nights for existing blocking reservations
     * (pending/confirmed/checked_in; cancelled/no_show/checked_out free the room).
     *
     * Deliberately NOT insertOrIgnore: if production already contains
     * overlapping blocking reservations for a room, this migration fails
     * loudly instead of silently leaving a night unprotected. Resolve the
     * duplicates first, then re-run.
     */
    private function backfillRoomNights(): void
    {
        $rows = [];
        $now = now();

        $assignments = DB::table('reservation_rooms')
            ->join('reservations', 'reservations.id', '=', 'reservation_rooms.reservation_id')
            ->whereNotNull('reservation_rooms.room_id')
            ->whereIn('reservations.status', ['pending', 'confirmed', 'checked_in'])
            ->select(
                'reservation_rooms.id as reservation_room_id',
                'reservation_rooms.room_id',
                'reservations.id as reservation_id',
                'reservations.check_in_date',
                'reservations.check_out_date'
            )
            ->get();

        foreach ($assignments as $assignment) {
            // Nights are [check_in, check_out): checkout day is free for turnover.
            $date = \Carbon\Carbon::parse($assignment->check_in_date)->startOfDay();
            $checkOut = \Carbon\Carbon::parse($assignment->check_out_date)->startOfDay();
            while ($date->lt($checkOut)) {
                $rows[] = [
                    'room_id' => $assignment->room_id,
                    'reservation_id' => $assignment->reservation_id,
                    'reservation_room_id' => $assignment->reservation_room_id,
                    'stay_date' => $date->toDateString(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $date->addDay();
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('room_nights')->insert($chunk);
        }
    }

    public function down(): void
    {
        Schema::table('maintenance_requests', function (Blueprint $table) {
            $table->dropColumn(['blocked_from_date', 'blocked_until_date']);
        });
        Schema::dropIfExists('room_nights');
    }
};
