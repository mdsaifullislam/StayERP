<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per (room, occupied night) for blocking reservations.
 * unique(room_id, stay_date) is the database-level double-booking
 * guard (issue #7): even a writer that forgets the room-row lock
 * cannot create two blocking reservations for the same room-night.
 * Rows are maintained by Reservation::syncRoomNights().
 */
class RoomNight extends Model
{
    protected $fillable = [
        'room_id',
        'reservation_id',
        'reservation_room_id',
        'stay_date',
    ];

    protected $casts = [
        'stay_date' => 'date',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function reservationRoom(): BelongsTo
    {
        return $this->belongsTo(ReservationRoom::class);
    }
}
