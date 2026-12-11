<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\HotelSetting;
use App\Models\Organization;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Models\UserBranchAssignment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers the parts of the schema-integrity migration that run on SQLite
 * (pre-checks + generated-column uniqueness). Composite FKs, RESTRICT
 * delete actions and CHECK constraints are MySQL-only and must be verified
 * by running the migration against a MySQL copy of production data.
 */
class SchemaIntegrityConstraintsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_duplicate_global_hotel_setting_is_rejected(): void
    {
        HotelSetting::create([
            'organization_id' => Organization::first()->id,
            'branch_id' => null,
            'setting_key' => 'test_global_key',
            'setting_value' => 'one',
        ]);

        $this->expectException(QueryException::class);
        HotelSetting::create([
            'organization_id' => Organization::first()->id,
            'branch_id' => null,
            'setting_key' => 'test_global_key',
            'setting_value' => 'two',
        ]);
    }

    public function test_duplicate_global_role_assignment_is_rejected(): void
    {
        $user = User::where('email', 'auditor@stayinghotel.com')->first();
        $role = Role::where('slug', 'auditor')->first();

        UserBranchAssignment::create([
            'user_id' => $user->id,
            'branch_id' => null,
            'role_id' => $role->id,
        ]);

        $this->expectException(QueryException::class);
        UserBranchAssignment::create([
            'user_id' => $user->id,
            'branch_id' => null,
            'role_id' => $role->id,
        ]);
    }

    public function test_second_open_cashier_shift_for_same_user_is_rejected(): void
    {
        $cashier = User::where('email', 'cashier.dhaka@stayinghotel.com')->first();
        $branch = Branch::where('code', 'DHK')->first();

        // Close any seeded open shift for this user first.
        CashierShift::where('user_id', $cashier->id)->where('status', 'open')
            ->update(['status' => 'closed', 'closed_at' => now()]);

        CashierShift::create([
            'branch_id' => $branch->id,
            'user_id' => $cashier->id,
            'shift_number' => 'TEST-SHIFT-1',
            'opening_cash' => 0,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        CashierShift::create([
            'branch_id' => $branch->id,
            'user_id' => $cashier->id,
            'shift_number' => 'TEST-SHIFT-2',
            'opening_cash' => 0,
            'status' => 'open',
            'opened_at' => now(),
        ]);
    }

    public function test_migration_precheck_rejects_cross_branch_rows(): void
    {
        $dhaka = Branch::where('code', 'DHK')->first();
        $otherType = RoomType::where('branch_id', '!=', $dhaka->id)->first();

        // Bypass is possible on SQLite (no composite FK); the migration
        // pre-check is what must catch this on a re-run / on MySQL.
        Room::create([
            'branch_id' => $dhaka->id,
            'room_type_id' => $otherType->id,
            'room_number' => 'XBR-1',
        ]);

        $migration = require database_path('migrations/2026_01_01_000011_schema_integrity_constraints.php');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/cross-branch rooms vs room_types: 1/');
        $migration->up();
    }
}
