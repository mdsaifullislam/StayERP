<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Guest;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\HousekeepingTask;
use App\Models\MaintenanceRequest;
use App\Models\RoomNight;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Issues #4 (session revocation / dashboard dispatch) and
 * #7 (booking overlap constraint / pending + maintenance races).
 * Written but NOT executed in the PR that added them (no installs in
 * that environment) — run `php artisan test` before merging.
 */
class SessionRevocationAndBookingIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function availableDhakaRoom(): Room
    {
        $branch = Branch::where('code', 'DHK')->first();

        return Room::where('branch_id', $branch->id)
            ->where('operational_status', 'available')
            ->whereDoesntHave('reservationRooms.reservation', fn ($q) => $q
                ->whereIn('status', Reservation::BLOCKING_STATUSES))
            ->firstOrFail();
    }

    private function makeReservation(Room $room, string $status, string $checkIn, string $checkOut): Reservation
    {
        $guest = Guest::create([
            'organization_id' => $room->branch->organization_id,
            'first_name' => 'Test',
            'phone' => '+880 1700 ' . random_int(100000, 999999),
        ]);
        $reservation = Reservation::create([
            'branch_id' => $room->branch_id,
            'guest_id' => $guest->id,
            'reservation_number' => Reservation::generateReservationNumber($room->branch_id),
            'check_in_date' => $checkIn,
            'check_out_date' => $checkOut,
            'status' => $status,
            'source' => 'direct',
            'adults' => 1,
        ]);
        ReservationRoom::create([
            'reservation_id' => $reservation->id,
            'room_id' => $room->id,
            'room_type_id' => $room->room_type_id,
            'nightly_rate' => 1000,
            'nights_count' => Carbon::parse($checkIn)->diffInDays($checkOut),
            'total_amount' => 1000,
        ]);

        return $reservation;
    }

    // ---- Issue #4 ----

    public function test_deactivated_user_is_logged_out_on_next_request(): void
    {
        $reception = User::where('email', 'reception.dhaka@stayinghotel.com')->first();
        $reception->update(['is_active' => false]);

        $this->actingAs($reception)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_deactivation_revokes_sessions_and_remember_token(): void
    {
        $admin = User::where('email', 'admin@stayinghotel.com')->first();
        $reception = User::where('email', 'reception.dhaka@stayinghotel.com')->first();
        $oldToken = Str::random(60);
        $reception->forceFill(['remember_token' => $oldToken])->save();
        DB::table('sessions')->insert([
            'id' => Str::random(40),
            'user_id' => $reception->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => '',
            'last_activity' => now()->timestamp,
        ]);

        $this->actingAs($admin)->post("/staff/{$reception->id}/toggle")
            ->assertSessionHas('success');

        $this->assertFalse($reception->fresh()->is_active);
        $this->assertNotSame($oldToken, $reception->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['user_id' => $reception->id]);
    }

    public function test_user_without_role_in_active_branch_is_default_denied(): void
    {
        $branch = Branch::where('code', 'DHK')->first();
        $orphan = User::create([
            'organization_id' => $branch->organization_id,
            'name' => 'No Role',
            'email' => 'norole@example.com',
            'phone' => '+880 1700 000000',
            'designation' => 'None',
            'password' => 'password123',
            'is_active' => true,
        ]);

        $this->actingAs($orphan)
            ->withSession(['active_branch_id' => $branch->id])
            ->get('/dashboard')
            ->assertForbidden();
    }

    // ---- Issue #7 ----

    public function test_booking_creates_room_nights_excluding_checkout_day(): void
    {
        $room = $this->availableDhakaRoom();
        $checkIn = Carbon::today()->addDays(20)->toDateString();
        $checkOut = Carbon::today()->addDays(23)->toDateString();

        $reservation = $this->makeReservation($room, 'confirmed', $checkIn, $checkOut);

        $this->assertSame(3, RoomNight::where('reservation_id', $reservation->id)->count());
        $this->assertDatabaseMissing('room_nights', [
            'room_id' => $room->id,
            'stay_date' => $checkOut,
        ]);
        // Same-day turnover: next guest may check in on checkout day.
        $this->assertTrue($room->isAvailableForDates(
            $checkOut,
            Carbon::today()->addDays(25)->toDateString()
        ));
    }

    public function test_room_nights_unique_constraint_rejects_overlap_bypassing_lock(): void
    {
        $room = $this->availableDhakaRoom();
        $checkIn = Carbon::today()->addDays(20)->toDateString();
        $checkOut = Carbon::today()->addDays(23)->toDateString();
        $this->makeReservation($room, 'confirmed', $checkIn, $checkOut);

        $this->expectException(QueryException::class);
        // Direct model write, no room-row lock: DB constraint must stop it.
        $this->makeReservation(
            $room,
            'confirmed',
            Carbon::today()->addDays(22)->toDateString(),
            Carbon::today()->addDays(25)->toDateString()
        );
    }

    public function test_pending_reservation_blocks_overlap(): void
    {
        $room = $this->availableDhakaRoom();
        $this->makeReservation(
            $room,
            'pending',
            Carbon::today()->addDays(20)->toDateString(),
            Carbon::today()->addDays(23)->toDateString()
        );

        $this->assertFalse($room->isAvailableForDates(
            Carbon::today()->addDays(21)->toDateString(),
            Carbon::today()->addDays(24)->toDateString()
        ));
    }

    public function test_cancellation_releases_room_nights_for_rebooking(): void
    {
        $room = $this->availableDhakaRoom();
        $checkIn = Carbon::today()->addDays(20)->toDateString();
        $checkOut = Carbon::today()->addDays(23)->toDateString();
        $reservation = $this->makeReservation($room, 'confirmed', $checkIn, $checkOut);

        $reservation->update(['status' => 'cancelled']);

        $this->assertSame(0, RoomNight::where('reservation_id', $reservation->id)->count());
        $this->assertTrue($room->isAvailableForDates($checkIn, $checkOut));
    }

    public function test_blocking_maintenance_cannot_be_created_over_upcoming_stay(): void
    {
        $manager = User::where('email', 'manager.dhaka@stayinghotel.com')->first();
        $room = $this->availableDhakaRoom();
        $this->makeReservation(
            $room,
            'confirmed',
            Carbon::today()->addDays(2)->toDateString(),
            Carbon::today()->addDays(5)->toDateString()
        );

        $this->actingAs($manager)
            ->withSession(['active_branch_id' => $room->branch_id])
            ->post('/maintenance', [
                'room_id' => $room->id,
                'title' => 'AC repair',
                'description' => 'Compressor fault',
                'priority' => 'high',
                'blocks_room' => 1,
            ])
            ->assertSessionHas('error');

        $this->assertDatabaseMissing('maintenance_requests', ['title' => 'AC repair']);
    }

    // ---- Fix wave 3 (second-pass review) ----

    public function test_manual_out_of_order_survives_covering_maintenance_resolution(): void
    {
        $room = $this->availableDhakaRoom();
        $room->update(['operational_status' => 'out_of_order']);
        $block = MaintenanceRequest::create([
            'branch_id' => $room->branch_id, 'room_id' => $room->id,
            'title' => 'AC repair', 'description' => 'Fault', 'priority' => 'high',
            'status' => 'open', 'blocks_room' => true,
        ]);

        // Refresh while the covering block exists must not rewrite
        // out_of_order to maintenance...
        $room->refreshOperationalStatus();
        $this->assertSame('out_of_order', $room->fresh()->operational_status);

        // ...and resolving the block must not derive available.
        $block->update(['status' => 'resolved']);
        $room->fresh()->refreshOperationalStatus();
        $this->assertSame('out_of_order', $room->fresh()->operational_status);
    }

    public function test_double_checkout_and_cancel_after_checkout_are_rejected(): void
    {
        $manager = User::where('email', 'manager.dhaka@stayinghotel.com')->first();
        $room = $this->availableDhakaRoom();
        $reservation = $this->makeReservation($room, 'checked_in',
            Carbon::today()->toDateString(), Carbon::today()->addDays(2)->toDateString());

        $this->actingAs($manager)->withSession(['active_branch_id' => $room->branch_id])
            ->post("/reservations/{$reservation->id}/check-out")->assertSessionHas('success');
        $tasks = HousekeepingTask::where('room_id', $room->id)->count();

        // Second check-out (stale status) errors, no duplicate task.
        $this->actingAs($manager)->withSession(['active_branch_id' => $room->branch_id])
            ->post("/reservations/{$reservation->id}/check-out")->assertSessionHas('error');
        $this->assertSame($tasks, HousekeepingTask::where('room_id', $room->id)->count());

        // Cancel after check-out loses instead of overwriting.
        $this->actingAs($manager)->withSession(['active_branch_id' => $room->branch_id])
            ->post("/reservations/{$reservation->id}/cancel", ['cancellation_reason' => 'late'])
            ->assertSessionHas('error');
        $this->assertSame('checked_out', $reservation->fresh()->status);
    }

    public function test_checked_in_guest_departing_today_conflicts_with_out_of_service(): void
    {
        $room = $this->availableDhakaRoom();
        $this->makeReservation($room, 'checked_in',
            Carbon::today()->subDay()->toDateString(), Carbon::today()->toDateString());
        $this->assertNotNull($room->conflictingStayFromToday());
    }

    public function test_reassigning_reservation_room_moves_room_nights(): void
    {
        $room = $this->availableDhakaRoom();
        $checkIn = Carbon::today()->addDays(20)->toDateString();
        $checkOut = Carbon::today()->addDays(22)->toDateString();
        $first = $this->makeReservation($room, 'confirmed', $checkIn, $checkOut);
        // Second reservation with no room yet, then move the assignment.
        $guest = Guest::create(['organization_id' => $room->branch->organization_id,
            'first_name' => 'Move', 'phone' => '+880 1700 ' . random_int(100000, 999999)]);
        $second = Reservation::create([
            'branch_id' => $room->branch_id, 'guest_id' => $guest->id,
            'reservation_number' => Reservation::generateReservationNumber($room->branch_id),
            'check_in_date' => $checkIn, 'check_out_date' => $checkOut,
            'status' => 'confirmed', 'source' => 'direct', 'adults' => 1,
        ]);
        $first->reservationRooms()->first()->update(['reservation_id' => $second->id]);

        $this->assertSame(0, RoomNight::where('reservation_id', $first->id)->count());
        $this->assertSame(2, RoomNight::where('reservation_id', $second->id)->count());
    }
}
