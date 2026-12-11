<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReservationRoom extends Model
{
    use HasFactory;

    protected $fillable = [
        'reservation_id',
        'room_id',
        'room_type_id',
        'nightly_rate',
        'nights_count',
        'total_amount',
    ];

    protected $casts = [
        'nightly_rate' => 'decimal:2',
        'nights_count' => 'integer',
        'total_amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::created(fn (ReservationRoom $assignment) => $assignment->reservation?->syncRoomNights());
        static::updated(function (ReservationRoom $assignment) {
            if ($assignment->wasChanged('reservation_id')) {
                // Moved between reservations: the old reservation's nights
                // must stop blocking this room and the new one's must
                // start. Sync old first so its rows are released before
                // the new reservation claims the same nights.
                $oldReservationId = $assignment->getOriginal('reservation_id');
                if ($oldReservationId) {
                    Reservation::find($oldReservationId)?->syncRoomNights();
                }
                $assignment->reservation?->syncRoomNights();
            } elseif ($assignment->wasChanged('room_id')) {
                $assignment->reservation?->syncRoomNights();
            }
        });
        static::deleted(fn (ReservationRoom $assignment) => $assignment->reservation?->syncRoomNights());
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class);
    }
}
