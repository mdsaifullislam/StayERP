<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Reservation;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression tests for the second-pass review of PR #12: target-branch
 * authorization, invoice/reservation matching, void-invoice handling,
 * refund state checks and conditional transitions.
 */
class BillingBranchAndStateGuardsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_cashier_cannot_collect_on_other_branch_reservation(): void
    {
        $cashier = User::where('email', 'cashier.dhaka@stayinghotel.com')->first();
        $ctg = Branch::where('code', 'CTG')->first();
        $reservation = Reservation::where('status', 'checked_in')->first();
        $reservation->update(['branch_id' => $ctg->id]);

        $this->actingAs($cashier)->post('/billing/payments', [
            'reservation_id' => $reservation->id,
            'amount' => 100,
            'payment_method' => 'cash',
        ])->assertForbidden();
    }

    public function test_payment_rejects_invoice_of_another_reservation(): void
    {
        $cashier = User::where('email', 'cashier.dhaka@stayinghotel.com')->first();
        $reservation = Reservation::where('status', 'checked_in')->first();
        $otherInvoice = Invoice::where('reservation_id', '!=', $reservation->id)->first();
        $before = Payment::count();

        $this->actingAs($cashier)->post('/billing/payments', [
            'reservation_id' => $reservation->id,
            'invoice_id' => $otherInvoice->id,
            'amount' => 100,
            'payment_method' => 'cash',
        ])->assertSessionHas('error');

        $this->assertSame($before, Payment::count());
    }

    public function test_void_invoice_is_not_resurrected_and_not_collectable(): void
    {
        $cashier = User::where('email', 'cashier.dhaka@stayinghotel.com')->first();
        $reservation = Reservation::where('status', 'checked_in')->first();
        $invoice = $reservation->latestInvoice;
        $invoice->update(['status' => 'void']);

        $invoice->fresh()->recalculateTotals();
        $this->assertSame('void', $invoice->fresh()->status);

        $this->actingAs($cashier)->post('/billing/payments', [
            'reservation_id' => $reservation->id,
            'invoice_id' => $invoice->id,
            'amount' => 100,
            'payment_method' => 'cash',
        ])->assertSessionHas('error');

        $this->assertSame('void', $invoice->fresh()->status);
    }

    public function test_refund_requires_completed_payment(): void
    {
        $cashier = User::where('email', 'cashier.dhaka@stayinghotel.com')->first();
        $payment = Payment::where('status', 'completed')->first();
        $payment->update(['status' => 'failed']);

        $this->actingAs($cashier)->post('/billing/refunds/request', [
            'payment_id' => $payment->id,
            'amount' => 100,
            'reason' => 'should be rejected',
        ])->assertSessionHas('error');

        $this->assertSame(0, Refund::where('payment_id', $payment->id)->count());
    }

    public function test_cashier_cannot_request_refund_on_other_branch_payment(): void
    {
        $cashier = User::where('email', 'cashier.dhaka@stayinghotel.com')->first();
        $ctg = Branch::where('code', 'CTG')->first();
        $payment = Payment::where('status', 'completed')->first();
        $payment->update(['branch_id' => $ctg->id]);

        $this->actingAs($cashier)->post('/billing/refunds/request', [
            'payment_id' => $payment->id,
            'amount' => 100,
            'reason' => 'cross branch',
        ])->assertForbidden();
    }

    public function test_receptionist_cannot_checkout_other_branch_reservation(): void
    {
        $reception = User::where('email', 'reception.dhaka@stayinghotel.com')->first();
        $ctg = Branch::where('code', 'CTG')->first();
        $reservation = Reservation::where('status', 'checked_in')->first();
        $reservation->update(['branch_id' => $ctg->id]);

        $this->actingAs($reception)
            ->post("/reservations/{$reservation->id}/check-out", [
                'force_checkout' => 1,
                'checkout_override_reason' => 'cross branch attempt',
            ])->assertForbidden();

        $this->assertSame('checked_in', $reservation->fresh()->status);
    }

    public function test_checked_in_reservation_cannot_be_cancelled(): void
    {
        $reception = User::where('email', 'reception.dhaka@stayinghotel.com')->first();
        $reservation = Reservation::where('status', 'checked_in')->first();

        $this->actingAs($reception)
            ->post("/reservations/{$reservation->id}/cancel", [
                'cancellation_reason' => 'race attempt',
            ])->assertSessionHas('error');

        $this->assertSame('checked_in', $reservation->fresh()->status);
    }
}
