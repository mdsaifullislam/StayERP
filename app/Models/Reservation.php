<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Reservation extends Model
{
    use HasFactory;

    protected $fillable = [
        'branch_id',
        'guest_id',
        'reservation_number',
        'check_in_date',
        'check_out_date',
        'status',
        'source',
        'adults',
        'children',
        'special_requests',
        'cancellation_reason',
        'checked_in_at',
        'checked_out_at',
        'cancelled_at',
        'created_by_user_id',
    ];

    protected $casts = [
        'check_in_date' => 'date',
        'check_out_date' => 'date',
        'checked_in_at' => 'datetime',
        'checked_out_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'adults' => 'integer',
        'children' => 'integer',
    ];

    /**
     * Statuses that hold the room. 'pending' blocks: a pending reservation
     * can check in, so letting a confirmed booking take its nights first
     * was a double-booking path (issue #7). Cancelled / no_show /
     * checked_out release the room.
     */
    public const BLOCKING_STATUSES = ['pending', 'confirmed', 'checked_in'];

    protected static function booted(): void
    {
        // Keep room_nights in step for model writers (controllers,
        // seeder, tinker), not only ReservationController::store.
        // LIMIT: query-builder mass updates/deletes
        // (Reservation::where(...)->update([...])) fire no observer and
        // would leave stale nights — do not use them for status/date
        // changes; load models and save, or call syncRoomNights().
        static::updated(function (Reservation $reservation) {
            if ($reservation->wasChanged(['status', 'check_in_date', 'check_out_date'])) {
                $reservation->syncRoomNights();
            }
        });
        static::deleted(fn (Reservation $reservation) => $reservation->releaseRoomNights());
    }

    public function roomNights(): HasMany
    {
        return $this->hasMany(RoomNight::class);
    }

    /**
     * Rebuild this reservation's room_nights rows. Throws QueryException
     * on unique(room_id, stay_date) violation if another blocking
     * reservation already holds a night; wrapped in a transaction so a
     * failed rebuild never leaves the reservation half-synced.
     */
    public function syncRoomNights(): void
    {
        if (!Schema::hasTable('room_nights')) {
            return; // code deployed before migration ran; availability query still guards
        }

        DB::transaction(function () {
            $this->releaseRoomNights();

            if (!in_array($this->status, self::BLOCKING_STATUSES, true)) {
                return;
            }

            $checkIn = Carbon::parse($this->check_in_date)->startOfDay();
            $checkOut = Carbon::parse($this->check_out_date)->startOfDay();
            // Bound the night set: an unbounded range materialises one
            // row per night (memory / packet size / lock duration DoS).
            if ($checkIn->diffInDays($checkOut) > 365) {
                throw new \InvalidArgumentException(
                    'Reservation stay exceeds the maximum of 365 nights.');
            }
            $now = now();
            $rows = [];
            foreach ($this->reservationRooms()->whereNotNull('room_id')->get() as $assignment) {
                // Nights are [check_in, check_out): same-day turnover stays legal.
                for ($date = $checkIn->copy(); $date->lt($checkOut); $date->addDay()) {
                    $rows[] = [
                        'room_id' => $assignment->room_id,
                        'reservation_id' => $this->id,
                        'reservation_room_id' => $assignment->id,
                        'stay_date' => $date->toDateString(),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('room_nights')->insert($chunk);
            }
        });
    }

    public function releaseRoomNights(): void
    {
        if (Schema::hasTable('room_nights')) {
            RoomNight::where('reservation_id', $this->id)->delete();
        }
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function reservationRooms(): HasMany
    {
        return $this->hasMany(ReservationRoom::class);
    }

    public function rateSnapshots(): HasMany
    {
        return $this->hasMany(ReservationRateSnapshot::class);
    }

    public function folioItems(): HasMany
    {
        return $this->hasMany(GuestFolioItem::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function latestInvoice(): HasOne
    {
        return $this->hasOne(Invoice::class)->latestOfMany();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    public function getNightsCountAttribute(): int
    {
        $checkIn = Carbon::parse($this->check_in_date);
        $checkOut = Carbon::parse($this->check_out_date);
        $nights = $checkIn->diffInDays($checkOut);
        return $nights > 0 ? (int) $nights : 1;
    }

    public function getTotalChargesAttribute(): float
    {
        $roomCharges = (float) $this->reservationRooms()->sum('total_amount');
        $folioCharges = (float) $this->folioItems()->sum('total_amount');
        return round($roomCharges + $folioCharges, 2);
    }

    public function getTotalPaidAttribute(): float
    {
        return round((float) $this->payments()->where('status', 'completed')->sum('amount'), 2);
    }

    public function getBalanceDueAttribute(): float
    {
        return round(max(0, $this->total_charges - $this->total_paid), 2);
    }

    public static function generateReservationNumber(int $branchId): string
    {
        $prefix = 'RES-' . date('Ymd') . '-' . str_pad((string) $branchId, 2, '0', STR_PAD_LEFT);
        $random = strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        return "{$prefix}-{$random}";
    }
}
