<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Expense;
use App\Models\Guest;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Models\UserBranchAssignment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportExportAuditGuestIdHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_export_requires_reports_export_permission_not_just_finance_reports(): void
    {
        // Inventory Manager is seeded with finance.reports but not reports.export.
        $branch = Branch::where('code', 'DHK')->first() ?? Branch::first();
        $user = User::create([
            'organization_id' => Organization::first()->id,
            'name' => 'Inventory Only',
            'email' => 'inventory-only@example.test',
            'password' => 'password',
            'is_active' => true,
        ]);
        UserBranchAssignment::create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'role_id' => Role::where('slug', 'inventory-manager')->first()->id,
            'is_primary' => true,
        ]);

        $this->actingAs($user)
            ->withSession(['active_branch_id' => $branch->id])
            ->get('/reports/export?type=revenue')
            ->assertForbidden();
    }

    public function test_export_rejects_unknown_type_and_bad_dates(): void
    {
        $finance = User::where('email', 'finance@stayinghotel.com')->first();

        $this->actingAs($finance)->getJson('/reports/export?type=payroll')->assertStatus(422);
        $this->actingAs($finance)
            ->getJson('/reports/export?type=revenue&start_date=2026-02-01&end_date=2026-01-01')
            ->assertStatus(422);
        $this->actingAs($finance)
            ->getJson('/reports/export?type=revenue&branch_id=999999')
            ->assertStatus(422);
    }

    public function test_export_cannot_cross_the_active_branch(): void
    {
        $manager = User::where('email', 'manager.dhaka@stayinghotel.com')->first();
        $dhaka = Branch::where('code', 'DHK')->first() ?? $manager->getPrimaryBranch();
        $other = Branch::where('id', '!=', $dhaka->id)->first();

        $this->actingAs($manager)
            ->withSession(['active_branch_id' => $dhaka->id])
            ->get("/reports/export?type=revenue&branch_id={$other->id}")
            ->assertForbidden();
    }

    public function test_export_neutralizes_formula_cells_and_honours_date_range(): void
    {
        $finance = User::where('email', 'finance@stayinghotel.com')->first();
        $expense = Expense::first();
        $expense->update(['title' => '=2+5+cmd|calc']);
        $branchId = $expense->branch_id;

        $csv = $this->actingAs($finance)
            ->withSession(['active_branch_id' => $branchId])
            ->get('/reports/export?type=expenses')
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString("'=2+5+cmd|calc", $csv);
        $this->assertStringNotContainsString("\n=2+5", $csv);

        $empty = $this->actingAs($finance)
            ->withSession(['active_branch_id' => $branchId])
            ->get('/reports/export?type=expenses&start_date=2000-01-01&end_date=2000-01-31')
            ->assertOk()
            ->streamedContent();

        $this->assertStringNotContainsString($expense->expense_number, $empty);
    }

    public function test_audit_log_normalizes_all_branch_context_to_null(): void
    {
        $admin = User::where('email', 'admin@stayinghotel.com')->first();
        $this->actingAs($admin);
        session(['active_branch_id' => 'all']);

        $entry = AuditLog::log('test.consolidated');

        $this->assertNull($entry->branch_id);
        $this->assertSame($admin->id, $entry->user_id);
    }

    public function test_failed_login_and_permission_denial_are_audited(): void
    {
        $this->post('/login', [
            'email' => 'finance@stayinghotel.com',
            'password' => 'definitely-wrong',
        ]);

        $failed = AuditLog::where('action', 'user.login_failed')->latest('id')->first();
        $this->assertNotNull($failed);
        $this->assertArrayNotHasKey('email', $failed->new_values ?? []);

        $cashier = User::where('email', 'cashier.dhaka@stayinghotel.com')->first();
        $this->actingAs($cashier)->get('/reports/export?type=revenue')->assertForbidden();
        $this->assertTrue(AuditLog::where('action', 'authorization.denied')->exists());
    }

    public function test_guest_id_number_is_encrypted_and_exact_searchable_only(): void
    {
        $guest = Guest::create([
            'organization_id' => Organization::first()->id,
            'first_name' => 'Encrypted',
            'phone' => '01000000000',
            'id_type' => 'nid',
            'id_number' => 'TEST-ID-12345',
        ]);

        $raw = DB::table('guests')->where('id', $guest->id)->value('id_number');
        $this->assertNotSame('TEST-ID-12345', $raw);
        $this->assertSame('TEST-ID-12345', $guest->fresh()->id_number);
        $this->assertSame(
            Guest::hashIdNumber('testid12345'),
            DB::table('guests')->where('id', $guest->id)->value('id_number_hash')
        );

        $reception = User::where('email', 'reception.dhaka@stayinghotel.com')->first();

        $this->actingAs($reception)
            ->getJson('/guests/search?q=' . urlencode('TEST-ID-12345'))
            ->assertOk()
            ->assertJsonFragment(['id' => $guest->id]);

        // Partial ID and wildcard searches must not enumerate guests.
        $partial = $this->actingAs($reception)
            ->getJson('/guests/search?q=' . urlencode('TEST-ID'))
            ->assertOk()
            ->json();
        $this->assertNotContains($guest->id, array_column($partial, 'id'));

        $wildcard = $this->actingAs($reception)
            ->getJson('/guests/search?q=' . urlencode('%%'))
            ->assertOk()
            ->json();
        $this->assertSame([], $wildcard);
    }
}
