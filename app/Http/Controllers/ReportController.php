<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class ReportController extends Controller
{
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'type' => ['nullable', 'in:revenue,expenses,reservations'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $reportType = $validated['type'] ?? 'revenue';
        $startDate = $validated['start_date'] ?? Carbon::today()->subDays(30)->toDateString();
        $endDate = $validated['end_date'] ?? Carbon::today()->toDateString();
        $this->assertDateRangeWithinLimit($startDate, $endDate);

        $branchFilter = $this->resolveBranchFilter($request, $validated['branch_id'] ?? null);

        // Revenue metrics
        $paymentsQuery = Payment::where('status', 'completed')
            ->whereBetween('paid_at', ["{$startDate} 00:00:00", "{$endDate} 23:59:59"]);

        if ($branchFilter) {
            $paymentsQuery->where('branch_id', $branchFilter);
        }

        $totalRevenue = (float) (clone $paymentsQuery)->sum('amount');

        // Breakdown by method
        $methods = ['cash', 'card', 'bank_transfer', 'bkash', 'nagad', 'rocket'];
        $byMethod = [];
        foreach ($methods as $m) {
            $byMethod[$m] = (float) (clone $paymentsQuery)->where('payment_method', $m)->sum('amount');
        }

        // Expenses
        $expensesQuery = Expense::whereIn('status', ['approved', 'paid'])
            ->whereBetween('expense_date', [$startDate, $endDate]);

        if ($branchFilter) {
            $expensesQuery->where('branch_id', $branchFilter);
        }

        $totalExpenses = (float) (clone $expensesQuery)->sum('amount');

        // Reservations
        $reservationsQuery = Reservation::whereBetween('created_at', ["{$startDate} 00:00:00", "{$endDate} 23:59:59"]);
        if ($branchFilter) {
            $reservationsQuery->where('branch_id', $branchFilter);
        }
        $totalReservations = (clone $reservationsQuery)->count();
        $checkedInCount = (clone $reservationsQuery)->where('status', 'checked_in')->count();
        $checkedOutCount = (clone $reservationsQuery)->where('status', 'checked_out')->count();
        $cancelledCount = (clone $reservationsQuery)->where('status', 'cancelled')->count();

        // Branch comparison is scoped like the rest of the report: a
        // single-branch context only ever sees its own branch, consolidated
        // context sees the branches the user is authorized for (all of them
        // for a super admin).
        $branchesQuery = Branch::where('is_active', true);
        if ($branchFilter !== null) {
            $branchesQuery->where('id', $branchFilter);
        } elseif (!$request->user()?->isSuperAdmin()) {
            $authorizedIds = collect($request->attributes->get('authorized_branches', []))->pluck('id');
            $branchesQuery->whereIn('id', $authorizedIds);
        }
        $branches = $branchesQuery->get();
        $branchPerformance = [];
        foreach ($branches as $b) {
            $bRev = (float) Payment::where('branch_id', $b->id)
                ->where('status', 'completed')
                ->whereBetween('paid_at', ["{$startDate} 00:00:00", "{$endDate} 23:59:59"])
                ->sum('amount');

            $bExp = (float) Expense::where('branch_id', $b->id)
                ->whereIn('status', ['approved', 'paid'])
                ->whereBetween('expense_date', [$startDate, $endDate])
                ->sum('amount');

            $bRooms = Room::where('branch_id', $b->id)->where('is_active', true)->count();

            $branchPerformance[] = [
                'branch' => $b,
                'rooms' => $bRooms,
                'revenue' => $bRev,
                'expenses' => $bExp,
                'net_income' => $bRev - $bExp,
            ];
        }

        // Shifts summary
        $shifts = CashierShift::when($branchFilter, fn($q) => $q->where('branch_id', $branchFilter))
            ->whereBetween('opened_at', ["{$startDate} 00:00:00", "{$endDate} 23:59:59"])
            ->with(['user', 'branch'])
            ->latest('opened_at')
            ->limit(10)
            ->get();

        return view('reports.index', compact(
            'reportType',
            'startDate',
            'endDate',
            'branchFilter',
            'branches',
            'totalRevenue',
            'totalExpenses',
            'byMethod',
            'totalReservations',
            'checkedInCount',
            'checkedOutCount',
            'cancelledCount',
            'branchPerformance',
            'shifts'
        ));
    }

    public function exportCsv(Request $request): Response
    {
        $validated = $request->validate([
            'type' => ['nullable', 'in:revenue,expenses,reservations'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $type = $validated['type'] ?? 'revenue';
        $startDate = $validated['start_date'] ?? null;
        $endDate = $validated['end_date'] ?? null;
        if ($startDate !== null || $endDate !== null) {
            // A one-sided range is completed so the export is always bounded
            // by the same window the report page would show.
            $endDate ??= Carbon::today()->toDateString();
            $startDate ??= Carbon::parse($endDate)->subDays(30)->toDateString();
            $this->assertDateRangeWithinLimit($startDate, $endDate);
        }

        $branchFilter = $this->resolveBranchFilter($request, $validated['branch_id'] ?? null);

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"stayinghotel_{$type}_report.csv\"",
        ];

        $callback = function () use ($type, $branchFilter, $startDate, $endDate) {
            $file = fopen('php://output', 'w');

            if ($type === 'revenue') {
                self::writeCsvRow($file, ['Payment Number', 'Branch', 'Reservation', 'Amount (BDT)', 'Method', 'Reference', 'Date']);
                Payment::when($branchFilter, fn ($q) => $q->where('branch_id', $branchFilter))
                    ->when($startDate, fn ($q) => $q->whereBetween('paid_at', ["{$startDate} 00:00:00", "{$endDate} 23:59:59"]))
                    ->with(['branch', 'reservation'])
                    ->where('status', 'completed')
                    ->orderByDesc('paid_at')->orderByDesc('id')
                    ->chunk(500, function ($payments) use ($file) {
                        foreach ($payments as $p) {
                            self::writeCsvRow($file, [
                                $p->payment_number,
                                $p->branch?->name,
                                $p->reservation?->reservation_number,
                                $p->amount,
                                strtoupper((string) $p->payment_method),
                                $p->transaction_reference,
                                $p->paid_at?->toDateTimeString(),
                            ]);
                        }
                    });
            } elseif ($type === 'expenses') {
                self::writeCsvRow($file, ['Expense Number', 'Branch', 'Title', 'Category', 'Amount (BDT)', 'Status', 'Date']);
                Expense::when($branchFilter, fn ($q) => $q->where('branch_id', $branchFilter))
                    ->when($startDate, fn ($q) => $q->whereBetween('expense_date', [$startDate, $endDate]))
                    ->with(['branch', 'category'])
                    ->orderByDesc('expense_date')->orderByDesc('id')
                    ->chunk(500, function ($expenses) use ($file) {
                        foreach ($expenses as $e) {
                            self::writeCsvRow($file, [
                                $e->expense_number,
                                $e->branch?->name,
                                $e->title,
                                $e->category?->name,
                                $e->amount,
                                strtoupper((string) $e->status),
                                $e->expense_date?->toDateString(),
                            ]);
                        }
                    });
            } else {
                self::writeCsvRow($file, ['Reservation Number', 'Branch', 'Guest', 'Check In', 'Check Out', 'Status', 'Total (BDT)']);
                Reservation::when($branchFilter, fn ($q) => $q->where('branch_id', $branchFilter))
                    ->when($startDate, fn ($q) => $q->whereBetween('created_at', ["{$startDate} 00:00:00", "{$endDate} 23:59:59"]))
                    ->with(['branch', 'guest'])
                    ->orderByDesc('created_at')->orderByDesc('id')
                    ->chunk(500, function ($reservations) use ($file) {
                        foreach ($reservations as $r) {
                            self::writeCsvRow($file, [
                                $r->reservation_number,
                                $r->branch?->name,
                                $r->guest?->full_name,
                                $r->check_in_date?->toDateString(),
                                $r->check_out_date?->toDateString(),
                                strtoupper((string) $r->status),
                                $r->total_charges,
                            ]);
                        }
                    });
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * The active branch (set by EnforceBranchContext) always wins. A
     * caller-supplied branch_id is only honoured in consolidated ("all")
     * context, and for non-super-admins only for a branch they can access;
     * anything else is a 403 rather than a silent cross-branch export.
     */
    private function resolveBranchFilter(Request $request, mixed $requestedBranchId): ?int
    {
        $activeBranchId = $request->attributes->get('active_branch_id');
        $requestedBranchId = $requestedBranchId !== null ? (int) $requestedBranchId : null;

        if ($activeBranchId !== null) {
            if ($requestedBranchId !== null && $requestedBranchId !== (int) $activeBranchId) {
                abort(403, 'You cannot export another branch\'s report.');
            }

            return (int) $activeBranchId;
        }

        if ($requestedBranchId === null) {
            return null;
        }

        $user = $request->user();
        if ($user !== null && !$user->isSuperAdmin() && !$user->canAccessBranch($requestedBranchId)) {
            abort(403, 'You cannot export another branch\'s report.');
        }

        return $requestedBranchId;
    }

    private function assertDateRangeWithinLimit(string $startDate, string $endDate): void
    {
        if ($endDate < $startDate) {
            abort(422, 'Report end date must be on or after the start date.');
        }

        if (Carbon::parse($startDate)->diffInDays(Carbon::parse($endDate)) > 366) {
            abort(422, 'Report date range may not exceed 366 days.');
        }
    }

    private static function writeCsvRow($file, array $row): void
    {
        fputcsv($file, array_map(fn ($cell) => self::neutralizeCsvCell($cell), $row));
    }

    /**
     * Neutralize spreadsheet formula injection: a string cell whose first
     * non-whitespace character is one of = + - @ (or a leading tab/CR, which
     * some spreadsheet apps strip before evaluating) is prefixed with a
     * single quote so it is imported as text. Numeric cells are untouched,
     * so negative amounts stay numeric.
     */
    private static function neutralizeCsvCell(mixed $cell): mixed
    {
        if (!is_string($cell) || $cell === '') {
            return $cell;
        }

        if (preg_match('/^[\t\r]/', $cell) === 1 || preg_match('/^\s*[=+\-@]/', $cell) === 1) {
            return "'" . $cell;
        }

        return $cell;
    }
}
