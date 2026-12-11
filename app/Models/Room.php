<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Room extends Model
{
    use HasFactory;

    protected $fillable = [
        'branch_id',
        'room_type_id',
        'room_number',
        'floor',
        'operational_status',
        'maintenance_reason',
        'operational_notes',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class);
    }

    public function reservationRooms(): HasMany
    {
        return $this->hasMany(ReservationRoom::class);
    }

    public function housekeepingTasks(): HasMany
    {
        return $this->hasMany(HousekeepingTask::class);
    }

    public function maintenanceRequests(): HasMany
    {
        return $this->hasMany(MaintenanceRequest::class);
    }

    public function isAvailableForDates(string $checkIn, string $checkOut, ?int $excludeReservationId = null): bool
    {
        if ($this->operational_status === 'out_of_order' || !$this->is_active) {
            return false;
        }
        // Manual 'maintenance' status with no blocking request behind it
        // blocks every date; when requests exist, their (possibly dated)
        // ranges below decide, so a block ending Friday does not also
        // block next month.
        if ($this->operational_status === 'maintenance'
            && !$this->maintenanceRequests()->where('blocks_room', true)
                ->whereIn('status', ['open', 'assigned', 'in_progress'])->exists()) {
            return false;
        }

        // Active blocking maintenance overlapping the requested dates.
        // Null block dates = indefinite (legacy rows); dated blocks only
        // block their range (blocked_until_date is the last blocked night).
        $hasBlockingMaintenance = $this->maintenanceRequests()
            ->where('blocks_room', true)
            ->whereIn('status', ['open', 'assigned', 'in_progress'])
            ->where(function ($q) use ($checkIn, $checkOut) {
                $q->whereNull('blocked_from_date')
                    ->orWhere('blocked_from_date', '<', $checkOut);
            })
            ->where(function ($q) use ($checkIn) {
                $q->whereNull('blocked_until_date')
                    ->orWhere('blocked_until_date', '>=', $checkIn);
            })
            ->exists();

        if ($hasBlockingMaintenance) {
            return false;
        }

        // Check overlapping reservations:
        // A reservation overlaps if (existing.check_in < new.check_out AND existing.check_out > new.check_in)
        // and status blocks the room (pending/confirmed/checked_in)
        $query = ReservationRoom::where('room_id', $this->id)
            ->whereHas('reservation', function ($q) use ($checkIn, $checkOut, $excludeReservationId) {
                $q->whereIn('status', Reservation::BLOCKING_STATUSES)
                  ->where('check_in_date', '<', $checkOut)
                  ->where('check_out_date', '>', $checkIn);

                if ($excludeReservationId) {
                    $q->where('id', '!=', $excludeReservationId);
                }
            });

        return !$query->exists();
    }

    /**
     * Blocking reservation that would collide with taking this room out
     * of service from today onward, if any (issue #7). Used before
     * maintenance blocks / manual status changes so an occupied or
     * upcoming stay is never silently overwritten.
     */
    public function conflictingStayFromToday(): ?Reservation
    {
        return $this->conflictingStaysFromToday()->first();
    }

    /**
     * ALL blocking stays colliding with taking this room out of service
     * from today onward. Callers checking a dated block must test every
     * stay, not just the earliest: a block can miss the earliest stay
     * and still overlap a later one. A checked_in guest conflicts
     * regardless of check_out_date — departing today (or overdue) still
     * means physically in the room until check-out is recorded.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Reservation>
     */
    public function conflictingStaysFromToday(): \Illuminate\Database\Eloquent\Collection
    {
        $today = now()->toDateString();

        return Reservation::whereIn('status', Reservation::BLOCKING_STATUSES)
            ->where(fn ($q) => $q->where('status', 'checked_in')
                ->orWhere('check_out_date', '>', $today))
            ->whereHas('reservationRooms', fn ($q) => $q->where('room_id', $this->id))
            ->orderBy('check_in_date')
            ->get();
    }

    /**
     * Derive operational_status from blockers/tasks instead of blindly
     * overwriting to 'available' on housekeeping/maintenance completion
     * (issue #7). A manual out_of_order is never auto-cleared.
     * Call AFTER the completing task/request has been updated.
     */
    public function refreshOperationalStatus(): void
    {
        // Re-read: a stale instance must not derive over a manual
        // out_of_order committed since this model was loaded. (Callers
        // that need full serialisation lock the room row first.)
        if ($this->exists) {
            $this->refresh();
        }
        // Manual out_of_order is never auto-cleared — check it FIRST.
        // Checking blocking maintenance first rewrote out_of_order to
        // 'maintenance', and resolving that request then derived
        // 'available', permanently losing the manual state.
        if ($this->operational_status === 'out_of_order') {
            return;
        }
        $today = now()->toDateString();
        $hasBlockingMaintenance = $this->maintenanceRequests()
            ->where('blocks_room', true)
            ->whereIn('status', ['open', 'assigned', 'in_progress'])
            ->where(fn ($q) => $q->whereNull('blocked_from_date')->orWhere('blocked_from_date', '<=', $today))
            ->where(fn ($q) => $q->whereNull('blocked_until_date')->orWhere('blocked_until_date', '>=', $today))
            ->exists();

        if ($hasBlockingMaintenance) {
            $this->update(['operational_status' => 'maintenance']);
            return;
        }
        $hasOpenHousekeeping = $this->housekeepingTasks()
            ->whereIn('status', ['dirty', 'cleaning', 'awaiting_inspection'])
            ->exists();
        $this->update([
            'operational_status' => $hasOpenHousekeeping ? 'cleaning' : 'available',
            'maintenance_reason' => null,
        ]);
    }
}
