<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema integrity hardening (issue #8).
 *
 * What this does, in order:
 *  1. Pre-checks existing data (cross-branch rows, invalid dates/money,
 *     duplicate transaction references / open shifts / global settings /
 *     global assignments). If anything violates the new rules the migration
 *     throws with per-check counts and changes nothing, so the rows can be
 *     fixed deliberately instead of the DDL failing halfway. Example
 *     queries to find the offending rows are in the PR description.
 *  2. Composite branch foreign keys (MySQL): e.g. an invoice's
 *     (reservation_id, branch_id) must match a reservation in that branch.
 *     Expense category/vendor are excluded: both may be global
 *     (branch_id NULL), which a composite FK cannot express; those pairs
 *     are pre-checked here and still need a trigger or app-level guard.
 *     reservation_rooms has no branch_id column, so its room/room-type
 *     branch consistency is pre-checked only.
 *  3. Cascade deletes on financial/audit parents become RESTRICT (audit
 *     org/branch become SET NULL so history survives). No app code deletes
 *     these rows today; this stops a future delete from erasing history.
 *     Soft deletes are intentionally not added here.
 *  4. CHECK constraints (MySQL): checkout after check-in, non-negative
 *     money, positive payment/refund amounts, tax percent within 0-100,
 *     due/closed dates not before issued/opened. Invoice total equality
 *     (grand = subtotal + tax - discount, paid <= grand) is NOT checked:
 *     recalculateTotals() clamps at zero and pre-existing overpayments
 *     would make such checks reject legitimate updates.
 *  5. Generated-column uniqueness (MySQL + SQLite) for the nullable-unique
 *     holes: one global hotel setting per key, one global role assignment
 *     per user/role, one open cashier shift per user. Plus a unique
 *     (branch_id, payment_method, transaction_reference) on payments
 *     (NULL references still repeat freely; blank references are
 *     normalized to NULL first).
 *
 * SQLite (the test database) cannot add FKs/CHECKs via ALTER TABLE, so
 * steps 2-4 are MySQL-only; pre-checks and step 5 run everywhere.
 * MySQL DDL implicitly commits, so every step is guarded by an existence
 * check and the migration can be re-run after a partial failure.
 * Requires MySQL 8.0.16+ (enforced CHECK constraints) or MariaDB 10.2+.
 */
return new class extends Migration
{
    /** Parent unique keys the composite FKs reference: [table, index, columns] */
    private array $parentUniques = [
        ['branches', 'uq_branches_id_org', ['id', 'organization_id']],
        ['room_types', 'uq_room_types_id_branch', ['id', 'branch_id']],
        ['rooms', 'uq_rooms_id_branch', ['id', 'branch_id']],
        ['reservations', 'uq_reservations_id_branch', ['id', 'branch_id']],
        ['invoices', 'uq_invoices_id_branch', ['id', 'branch_id']],
        ['payments', 'uq_payments_id_branch', ['id', 'branch_id']],
        ['cashier_shifts', 'uq_cashier_shifts_id_branch', ['id', 'branch_id']],
    ];

    /** Composite FKs: [table, name, columns, referenced table, referenced columns] */
    private array $compositeForeignKeys = [
        ['rooms', 'fk_rooms_type_branch', ['room_type_id', 'branch_id'], 'room_types', ['id', 'branch_id']],
        ['guest_folio_items', 'fk_folio_reservation_branch', ['reservation_id', 'branch_id'], 'reservations', ['id', 'branch_id']],
        ['invoices', 'fk_invoices_reservation_branch', ['reservation_id', 'branch_id'], 'reservations', ['id', 'branch_id']],
        ['payments', 'fk_payments_reservation_branch', ['reservation_id', 'branch_id'], 'reservations', ['id', 'branch_id']],
        ['payments', 'fk_payments_invoice_branch', ['invoice_id', 'branch_id'], 'invoices', ['id', 'branch_id']],
        ['payments', 'fk_payments_shift_branch', ['cashier_shift_id', 'branch_id'], 'cashier_shifts', ['id', 'branch_id']],
        ['refunds', 'fk_refunds_payment_branch', ['payment_id', 'branch_id'], 'payments', ['id', 'branch_id']],
        ['refunds', 'fk_refunds_reservation_branch', ['reservation_id', 'branch_id'], 'reservations', ['id', 'branch_id']],
        ['payment_reversals', 'fk_reversals_payment_branch', ['payment_id', 'branch_id'], 'payments', ['id', 'branch_id']],
        ['cashier_transactions', 'fk_cashier_tx_shift_branch', ['cashier_shift_id', 'branch_id'], 'cashier_shifts', ['id', 'branch_id']],
        ['cashier_transactions', 'fk_cashier_tx_payment_branch', ['payment_id', 'branch_id'], 'payments', ['id', 'branch_id']],
        ['expenses', 'fk_expenses_shift_branch', ['cashier_shift_id', 'branch_id'], 'cashier_shifts', ['id', 'branch_id']],
        ['housekeeping_tasks', 'fk_housekeeping_room_branch', ['room_id', 'branch_id'], 'rooms', ['id', 'branch_id']],
        ['maintenance_requests', 'fk_maintenance_room_branch', ['room_id', 'branch_id'], 'rooms', ['id', 'branch_id']],
        ['hotel_settings', 'fk_hotel_settings_branch_org', ['branch_id', 'organization_id'], 'branches', ['id', 'organization_id']],
        ['audit_logs', 'fk_audit_logs_branch_org', ['branch_id', 'organization_id'], 'branches', ['id', 'organization_id']],
    ];

    /** Single FK delete-action changes: [table, column, referenced table, new action] */
    private array $foreignKeyActions = [
        ['branches', 'organization_id', 'organizations', 'restrict'],
        ['hotel_settings', 'organization_id', 'organizations', 'restrict'],
        ['hotel_settings', 'branch_id', 'branches', 'restrict'],
        ['room_types', 'branch_id', 'branches', 'restrict'],
        ['rooms', 'branch_id', 'branches', 'restrict'],
        ['rooms', 'room_type_id', 'room_types', 'restrict'],
        ['guests', 'organization_id', 'organizations', 'restrict'],
        ['reservations', 'branch_id', 'branches', 'restrict'],
        ['reservations', 'guest_id', 'guests', 'restrict'],
        ['reservation_rooms', 'reservation_id', 'reservations', 'restrict'],
        ['reservation_rooms', 'room_type_id', 'room_types', 'restrict'],
        ['reservation_rate_snapshots', 'reservation_id', 'reservations', 'restrict'],
        ['guest_folio_items', 'reservation_id', 'reservations', 'restrict'],
        ['guest_folio_items', 'branch_id', 'branches', 'restrict'],
        ['cashier_shifts', 'branch_id', 'branches', 'restrict'],
        ['cashier_shifts', 'user_id', 'users', 'restrict'],
        ['invoices', 'branch_id', 'branches', 'restrict'],
        ['invoices', 'reservation_id', 'reservations', 'restrict'],
        ['invoice_items', 'invoice_id', 'invoices', 'restrict'],
        ['payments', 'branch_id', 'branches', 'restrict'],
        ['payments', 'reservation_id', 'reservations', 'restrict'],
        ['cashier_transactions', 'cashier_shift_id', 'cashier_shifts', 'restrict'],
        ['cashier_transactions', 'branch_id', 'branches', 'restrict'],
        ['refunds', 'branch_id', 'branches', 'restrict'],
        ['refunds', 'payment_id', 'payments', 'restrict'],
        ['refunds', 'reservation_id', 'reservations', 'restrict'],
        ['payment_reversals', 'branch_id', 'branches', 'restrict'],
        ['payment_reversals', 'payment_id', 'payments', 'restrict'],
        ['payment_reversals', 'reversed_by_user_id', 'users', 'restrict'],
        ['expense_categories', 'branch_id', 'branches', 'restrict'],
        ['vendors', 'branch_id', 'branches', 'restrict'],
        ['expenses', 'branch_id', 'branches', 'restrict'],
        ['expenses', 'expense_category_id', 'expense_categories', 'restrict'],
        ['expenses', 'requested_by_user_id', 'users', 'restrict'],
        ['expense_approvals', 'expense_id', 'expenses', 'restrict'],
        ['expense_approvals', 'approver_user_id', 'users', 'restrict'],
        ['housekeeping_tasks', 'branch_id', 'branches', 'restrict'],
        ['housekeeping_tasks', 'room_id', 'rooms', 'restrict'],
        ['maintenance_requests', 'branch_id', 'branches', 'restrict'],
        ['maintenance_requests', 'reported_by_user_id', 'users', 'restrict'],
        // Audit history must survive org/branch removal.
        ['audit_logs', 'organization_id', 'organizations', 'set null'],
        ['audit_logs', 'branch_id', 'branches', 'set null'],
    ];

    /** CHECK constraints: [table, name, expression] */
    private array $checks = [
        ['branches', 'chk_branches_tax_rate', 'tax_rate_percent BETWEEN 0 AND 100'],
        ['room_types', 'chk_room_types_price', 'base_price_per_night >= 0'],
        ['reservations', 'chk_reservations_dates', 'check_out_date > check_in_date'],
        ['reservation_rooms', 'chk_reservation_rooms_money', 'nightly_rate >= 0 AND total_amount >= 0 AND nights_count >= 1'],
        ['reservation_rate_snapshots', 'chk_rate_snapshots_money', 'nightly_rate >= 0 AND tax_amount >= 0 AND discount_amount >= 0'],
        ['guest_folio_items', 'chk_folio_items_money', 'quantity >= 1 AND unit_price >= 0 AND total_amount >= 0'],
        ['cashier_shifts', 'chk_cashier_shifts_money', 'opening_cash >= 0 AND (closing_cash_counted IS NULL OR closing_cash_counted >= 0) AND (expected_closing_cash IS NULL OR expected_closing_cash >= 0)'],
        ['cashier_shifts', 'chk_cashier_shifts_dates', 'closed_at IS NULL OR closed_at >= opened_at'],
        ['invoices', 'chk_invoices_money', 'subtotal >= 0 AND tax_amount >= 0 AND discount_amount >= 0 AND grand_total >= 0 AND paid_amount >= 0 AND balance_due >= 0'],
        ['invoices', 'chk_invoices_dates', 'due_date IS NULL OR due_date >= issued_date'],
        ['invoice_items', 'chk_invoice_items_money', 'quantity >= 1 AND unit_price >= 0 AND total_amount >= 0'],
        ['payments', 'chk_payments_amount', 'amount > 0'],
        ['cashier_transactions', 'chk_cashier_tx_amount', 'amount <> 0'],
        ['refunds', 'chk_refunds_amount', 'amount > 0'],
        ['expenses', 'chk_expenses_amount', 'amount >= 0'],
        ['maintenance_requests', 'chk_maintenance_costs', 'estimated_cost >= 0 AND actual_cost >= 0'],
    ];

    public function up(): void
    {
        $this->assertExistingDataIsClean();

        $isMysql = DB::connection()->getDriverName() === 'mysql';

        // Blank transaction references mean "none"; normalize so the unique
        // index below does not treat repeated blanks as duplicates.
        DB::table('payments')
            ->whereNotNull('transaction_reference')
            ->whereRaw("TRIM(transaction_reference) = ''")
            ->update(['transaction_reference' => null]);

        if ($isMysql) {
            foreach ($this->parentUniques as [$table, $index, $columns]) {
                if (!$this->indexExists($table, $index)) {
                    Schema::table($table, fn (Blueprint $t) => $t->unique($columns, $index));
                }
            }

            foreach ($this->compositeForeignKeys as [$table, $name, $columns, $refTable, $refColumns]) {
                if (!$this->foreignKeyExists($table, $name)) {
                    $cols = implode(', ', $columns);
                    $refCols = implode(', ', $refColumns);
                    DB::statement(
                        "ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY ({$cols}) " .
                        "REFERENCES {$refTable} ({$refCols}) ON DELETE RESTRICT ON UPDATE RESTRICT"
                    );
                }
            }

            foreach ($this->foreignKeyActions as [$table, $column, $refTable, $action]) {
                $this->replaceForeignKey($table, $column, $refTable, $action);
            }

            foreach ($this->checks as [$table, $name, $expression]) {
                if (!$this->checkExists($table, $name)) {
                    DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
                }
            }
        }

        $this->addGeneratedUniques();
    }

    public function down(): void
    {
        $isMysql = DB::connection()->getDriverName() === 'mysql';

        $this->dropGeneratedUniques();

        if (!$isMysql) {
            return;
        }

        foreach ($this->checks as [$table, $name]) {
            if ($this->checkExists($table, $name)) {
                DB::statement("ALTER TABLE {$table} DROP CHECK {$name}");
            }
        }

        foreach ($this->foreignKeyActions as [$table, $column, $refTable]) {
            $this->replaceForeignKey($table, $column, $refTable, 'cascade');
        }

        foreach ($this->compositeForeignKeys as [$table, $name]) {
            if ($this->foreignKeyExists($table, $name)) {
                DB::statement("ALTER TABLE {$table} DROP FOREIGN KEY {$name}");
            }
        }

        foreach ($this->parentUniques as [$table, $index]) {
            if ($this->indexExists($table, $index)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropUnique($index));
            }
        }
    }

    private function addGeneratedUniques(): void
    {
        $isMysql = DB::connection()->getDriverName() === 'mysql';
        $type = $isMysql ? 'BIGINT UNSIGNED' : 'INTEGER';

        $generated = [
            ['hotel_settings', 'organization_key', "COALESCE(organization_id, 0)"],
            ['hotel_settings', 'branch_key', "COALESCE(branch_id, 0)"],
            ['user_branch_assignments', 'branch_key', "COALESCE(branch_id, 0)"],
            ['cashier_shifts', 'open_user_id', "CASE WHEN status = 'open' THEN user_id ELSE NULL END"],
        ];

        foreach ($generated as [$table, $column, $expression]) {
            if (!Schema::hasColumn($table, $column)) {
                DB::statement(
                    "ALTER TABLE {$table} ADD COLUMN {$column} {$type} GENERATED ALWAYS AS ({$expression}) STORED"
                );
            }
        }

        $uniques = [
            ['hotel_settings', 'uq_hotel_settings_scope_key', ['organization_key', 'branch_key', 'setting_key']],
            ['user_branch_assignments', 'uq_user_branch_role_scope', ['user_id', 'branch_key', 'role_id']],
            ['cashier_shifts', 'uq_cashier_shifts_one_open', ['open_user_id']],
            ['payments', 'uq_payments_branch_method_txnref', ['branch_id', 'payment_method', 'transaction_reference']],
        ];

        foreach ($uniques as [$table, $index, $columns]) {
            if (!$this->indexExists($table, $index)) {
                Schema::table($table, fn (Blueprint $t) => $t->unique($columns, $index));
            }
        }
    }

    private function dropGeneratedUniques(): void
    {
        $uniques = [
            ['hotel_settings', 'uq_hotel_settings_scope_key'],
            ['user_branch_assignments', 'uq_user_branch_role_scope'],
            ['cashier_shifts', 'uq_cashier_shifts_one_open'],
            ['payments', 'uq_payments_branch_method_txnref'],
        ];

        foreach ($uniques as [$table, $index]) {
            if ($this->indexExists($table, $index)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropUnique($index));
            }
        }

        foreach ([
            ['hotel_settings', 'organization_key'],
            ['hotel_settings', 'branch_key'],
            ['user_branch_assignments', 'branch_key'],
            ['cashier_shifts', 'open_user_id'],
        ] as [$table, $column]) {
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }

    private function replaceForeignKey(string $table, string $column, string $refTable, string $action): void
    {
        $name = "{$table}_{$column}_foreign";

        if ($this->foreignKeyExists($table, $name)) {
            DB::statement("ALTER TABLE {$table} DROP FOREIGN KEY {$name}");
        }

        DB::statement(
            "ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY ({$column}) " .
            "REFERENCES {$refTable} (id) ON DELETE {$action} ON UPDATE RESTRICT"
        );
    }

    private function indexExists(string $table, string $index): bool
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            return DB::table('information_schema.statistics')
                ->where('table_schema', DB::connection()->getDatabaseName())
                ->where('table_name', $table)
                ->where('index_name', $index)
                ->exists();
        }

        foreach (DB::select("PRAGMA index_list({$table})") as $row) {
            if ($row->name === $index) {
                return true;
            }
        }

        return false;
    }

    private function foreignKeyExists(string $table, string $name): bool
    {
        return DB::table('information_schema.table_constraints')
            ->where('constraint_schema', DB::connection()->getDatabaseName())
            ->where('table_name', $table)
            ->where('constraint_name', $name)
            ->where('constraint_type', 'FOREIGN KEY')
            ->exists();
    }

    private function checkExists(string $table, string $name): bool
    {
        return DB::table('information_schema.table_constraints')
            ->where('constraint_schema', DB::connection()->getDatabaseName())
            ->where('table_name', $table)
            ->where('constraint_name', $name)
            ->where('constraint_type', 'CHECK')
            ->exists();
    }

    /**
     * Fail before any DDL if existing rows would violate the new rules.
     * Counts only; no row data (and no PII) is included in the message.
     */
    private function assertExistingDataIsClean(): void
    {
        $crossBranch = [
            'rooms vs room_types' => ['rooms', 'room_types', 'rooms.room_type_id', 'rooms.branch_id', 'room_types.branch_id'],
            'guest_folio_items vs reservations' => ['guest_folio_items', 'reservations', 'guest_folio_items.reservation_id', 'guest_folio_items.branch_id', 'reservations.branch_id'],
            'invoices vs reservations' => ['invoices', 'reservations', 'invoices.reservation_id', 'invoices.branch_id', 'reservations.branch_id'],
            'payments vs reservations' => ['payments', 'reservations', 'payments.reservation_id', 'payments.branch_id', 'reservations.branch_id'],
            'payments vs invoices' => ['payments', 'invoices', 'payments.invoice_id', 'payments.branch_id', 'invoices.branch_id'],
            'payments vs cashier_shifts' => ['payments', 'cashier_shifts', 'payments.cashier_shift_id', 'payments.branch_id', 'cashier_shifts.branch_id'],
            'refunds vs payments' => ['refunds', 'payments', 'refunds.payment_id', 'refunds.branch_id', 'payments.branch_id'],
            'refunds vs reservations' => ['refunds', 'reservations', 'refunds.reservation_id', 'refunds.branch_id', 'reservations.branch_id'],
            'payment_reversals vs payments' => ['payment_reversals', 'payments', 'payment_reversals.payment_id', 'payment_reversals.branch_id', 'payments.branch_id'],
            'cashier_transactions vs cashier_shifts' => ['cashier_transactions', 'cashier_shifts', 'cashier_transactions.cashier_shift_id', 'cashier_transactions.branch_id', 'cashier_shifts.branch_id'],
            'cashier_transactions vs payments' => ['cashier_transactions', 'payments', 'cashier_transactions.payment_id', 'cashier_transactions.branch_id', 'payments.branch_id'],
            'expenses vs cashier_shifts' => ['expenses', 'cashier_shifts', 'expenses.cashier_shift_id', 'expenses.branch_id', 'cashier_shifts.branch_id'],
            'housekeeping_tasks vs rooms' => ['housekeeping_tasks', 'rooms', 'housekeeping_tasks.room_id', 'housekeeping_tasks.branch_id', 'rooms.branch_id'],
            'maintenance_requests vs rooms' => ['maintenance_requests', 'rooms', 'maintenance_requests.room_id', 'maintenance_requests.branch_id', 'rooms.branch_id'],
        ];

        $violations = [];

        foreach ($crossBranch as $label => [$table, $refTable, $fk, $branch, $refBranch]) {
            $count = DB::table($table)
                ->join($refTable, "{$refTable}.id", '=', $fk)
                ->whereColumn($branch, '<>', $refBranch)
                ->count();
            if ($count > 0) {
                $violations["cross-branch {$label}"] = $count;
            }
        }

        // Pairs a composite FK cannot express (nullable/global parent branch,
        // or no branch column on the child): pre-check only.
        $extra = [
            'expenses vs expense_categories' => DB::table('expenses')
                ->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
                ->whereNotNull('expense_categories.branch_id')
                ->whereColumn('expenses.branch_id', '<>', 'expense_categories.branch_id')->count(),
            'expenses vs vendors' => DB::table('expenses')
                ->join('vendors', 'vendors.id', '=', 'expenses.vendor_id')
                ->whereNotNull('vendors.branch_id')
                ->whereColumn('expenses.branch_id', '<>', 'vendors.branch_id')->count(),
            'reservation_rooms room vs reservation' => DB::table('reservation_rooms')
                ->join('reservations', 'reservations.id', '=', 'reservation_rooms.reservation_id')
                ->join('rooms', 'rooms.id', '=', 'reservation_rooms.room_id')
                ->whereColumn('rooms.branch_id', '<>', 'reservations.branch_id')->count(),
            'reservation_rooms room_type vs reservation' => DB::table('reservation_rooms')
                ->join('reservations', 'reservations.id', '=', 'reservation_rooms.reservation_id')
                ->join('room_types', 'room_types.id', '=', 'reservation_rooms.room_type_id')
                ->whereColumn('room_types.branch_id', '<>', 'reservations.branch_id')->count(),
            'hotel_settings vs branches org' => DB::table('hotel_settings')
                ->join('branches', 'branches.id', '=', 'hotel_settings.branch_id')
                ->whereNotNull('hotel_settings.organization_id')
                ->whereColumn('hotel_settings.organization_id', '<>', 'branches.organization_id')->count(),
            'audit_logs vs branches org' => DB::table('audit_logs')
                ->join('branches', 'branches.id', '=', 'audit_logs.branch_id')
                ->whereNotNull('audit_logs.organization_id')
                ->whereColumn('audit_logs.organization_id', '<>', 'branches.organization_id')->count(),
            'reservations guest org vs branch org' => DB::table('reservations')
                ->join('guests', 'guests.id', '=', 'reservations.guest_id')
                ->join('branches', 'branches.id', '=', 'reservations.branch_id')
                ->whereColumn('guests.organization_id', '<>', 'branches.organization_id')->count(),
            'reservations checkout <= checkin' => DB::table('reservations')
                ->whereColumn('check_out_date', '<=', 'check_in_date')->count(),
            'branches tax_rate_percent outside 0-100' => DB::table('branches')
                ->where(fn ($q) => $q->where('tax_rate_percent', '<', 0)->orWhere('tax_rate_percent', '>', 100))->count(),
            'payments amount <= 0' => DB::table('payments')->where('amount', '<=', 0)->count(),
            'refunds amount <= 0' => DB::table('refunds')->where('amount', '<=', 0)->count(),
            'invoices negative money' => DB::table('invoices')->where(fn ($q) => $q
                ->where('subtotal', '<', 0)->orWhere('tax_amount', '<', 0)
                ->orWhere('discount_amount', '<', 0)->orWhere('grand_total', '<', 0)
                ->orWhere('paid_amount', '<', 0)->orWhere('balance_due', '<', 0))->count(),
            'expenses negative amount' => DB::table('expenses')->where('amount', '<', 0)->count(),
            'room_types negative price' => DB::table('room_types')->where('base_price_per_night', '<', 0)->count(),
            'reservation_rooms invalid money/nights' => DB::table('reservation_rooms')->where(fn ($q) => $q
                ->where('nightly_rate', '<', 0)->orWhere('total_amount', '<', 0)->orWhere('nights_count', '<', 1))->count(),
            'reservation_rate_snapshots negative money' => DB::table('reservation_rate_snapshots')->where(fn ($q) => $q
                ->where('nightly_rate', '<', 0)->orWhere('tax_amount', '<', 0)->orWhere('discount_amount', '<', 0))->count(),
            'guest_folio_items invalid money/quantity' => DB::table('guest_folio_items')->where(fn ($q) => $q
                ->where('quantity', '<', 1)->orWhere('unit_price', '<', 0)->orWhere('total_amount', '<', 0))->count(),
            'invoice_items invalid money/quantity' => DB::table('invoice_items')->where(fn ($q) => $q
                ->where('quantity', '<', 1)->orWhere('unit_price', '<', 0)->orWhere('total_amount', '<', 0))->count(),
            'cashier_shifts invalid money/dates' => DB::table('cashier_shifts')->where(fn ($q) => $q
                ->where('opening_cash', '<', 0)->orWhere('closing_cash_counted', '<', 0)
                ->orWhere('expected_closing_cash', '<', 0)
                ->orWhereColumn('closed_at', '<', 'opened_at'))->count(),
            'invoices due_date before issued_date' => DB::table('invoices')
                ->whereColumn('due_date', '<', 'issued_date')->count(),
            'cashier_transactions zero amount' => DB::table('cashier_transactions')->where('amount', 0)->count(),
            'maintenance_requests negative costs' => DB::table('maintenance_requests')->where(fn ($q) => $q
                ->where('estimated_cost', '<', 0)->orWhere('actual_cost', '<', 0))->count(),
            'duplicate payment transaction references' => DB::table('payments')
                ->whereNotNull('transaction_reference')
                ->whereRaw("TRIM(transaction_reference) <> ''")
                ->groupBy('branch_id', 'payment_method', 'transaction_reference')
                ->havingRaw('COUNT(*) > 1')->get()->count(),
            'users with multiple open cashier shifts' => DB::table('cashier_shifts')
                ->where('status', 'open')
                ->groupBy('user_id')->havingRaw('COUNT(*) > 1')->get()->count(),
            'duplicate scoped hotel settings' => DB::table('hotel_settings')
                ->groupByRaw('COALESCE(organization_id, 0), COALESCE(branch_id, 0), setting_key')
                ->havingRaw('COUNT(*) > 1')->get()->count(),
            'duplicate scoped user assignments' => DB::table('user_branch_assignments')
                ->groupByRaw('user_id, COALESCE(branch_id, 0), role_id')
                ->havingRaw('COUNT(*) > 1')->get()->count(),
        ];

        foreach ($extra as $label => $count) {
            if ($count > 0) {
                $violations[$label] = $count;
            }
        }

        if ($violations !== []) {
            $summary = collect($violations)
                ->map(fn ($count, $label) => "{$label}: {$count}")
                ->implode('; ');

            throw new RuntimeException(
                'Schema integrity migration aborted, existing data violates the new constraints ' .
                "({$summary}). Fix these rows first (see PR for finder queries), then re-run. No DDL was applied."
            );
        }
    }
};
