<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\MaintenanceRequest;
use App\Models\Room;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class MaintenanceController extends Controller
{
    public function index(Request $request): View
    {
        $activeBranchId = $request->attributes->get('active_branch_id');
        $status = $request->input('status');

        $query = MaintenanceRequest::with(['room.roomType', 'reportedBy', 'assignedTo', 'branch'])
            ->latest('updated_at');

        if ($activeBranchId) {
            $query->where('branch_id', $activeBranchId);
        }

        if ($status) {
            $query->where('status', $status);
        }

        $requests = $query->paginate(15)->withQueryString();

        $rooms = Room::when($activeBranchId, fn($q) => $q->where('branch_id', $activeBranchId))
            ->where('is_active', true)
            ->get();

        $staff = User::whereHas('branchAssignments', function ($q) use ($activeBranchId) {
            $q->whereHas('role', fn($r) => $r->whereIn('slug', ['maintenance', 'branch-manager']));
            if ($activeBranchId) {
                $q->where('branch_id', $activeBranchId);
            }
        })->get();

        return view('maintenance.index', compact('requests', 'rooms', 'staff', 'status'));
    }

    public function store(Request $request): RedirectResponse
    {
        $activeBranchId = $request->attributes->get('active_branch_id') ?? Branch::first()->id;

        $validated = $request->validate([
            'room_id' => ['nullable', 'exists:rooms,id'],
            'assigned_to_user_id' => ['nullable', 'exists:users,id'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:1000'],
            'priority' => ['required', 'in:low,medium,high,critical'],
            'blocks_room' => ['nullable', 'boolean'],
            'blocked_from_date' => ['nullable', 'date'],
            'blocked_until_date' => ['nullable', 'date', 'after_or_equal:blocked_from_date'],
            'estimated_cost' => ['nullable', 'numeric', 'min:0'],
        ]);

        $blocksRoom = $request->boolean('blocks_room');

        // Lock the room and refuse a block that collides with a current /
        // upcoming stay (issue #7) instead of silently overwriting it.
        $result = DB::transaction(function () use ($validated, $blocksRoom, $activeBranchId, $request) {
            $room = !empty($validated['room_id'])
                ? Room::where('id', $validated['room_id'])->lockForUpdate()->first()
                : null;

            if ($blocksRoom && $room && ($conflict = $room->conflictingStayFromToday())) {
                // Dated block entirely after the stay ends is fine.
                $blockFrom = $validated['blocked_from_date'] ?? null;
                $blockUntil = $validated['blocked_until_date'] ?? null;
                $overlapsStay = (!$blockFrom || $blockFrom < $conflict->check_out_date->toDateString())
                    && (!$blockUntil || $blockUntil >= $conflict->check_in_date->toDateString());
                if ($overlapsStay) {
                    return back()->withInput()->with('error',
                        "Room {$room->room_number} has reservation {$conflict->reservation_number} until {$conflict->check_out_date->toDateString()}; move/cancel it or date the block after checkout.");
                }
            }

            $mReq = MaintenanceRequest::create(array_merge($validated, [
                'branch_id' => $activeBranchId,
                'reported_by_user_id' => $request->user()->id,
                'status' => 'open',
                'blocks_room' => $blocksRoom,
                'estimated_cost' => $validated['estimated_cost'] ?? 0.00,
            ]));

            if ($blocksRoom && $room) {
                // Only flip today's status if the block covers today;
                // a future dated block is enforced by isAvailableForDates.
                $today = now()->toDateString();
                $coversToday = (!$mReq->blocked_from_date || $mReq->blocked_from_date->toDateString() <= $today)
                    && (!$mReq->blocked_until_date || $mReq->blocked_until_date->toDateString() >= $today);
                if ($coversToday) {
                    $room->update([
                        'operational_status' => 'maintenance',
                        'maintenance_reason' => $mReq->title,
                    ]);
                }
            }

            return $mReq;
        });

        if ($result instanceof RedirectResponse) {
            return $result;
        }
        $mReq = $result;

        AuditLog::log('maintenance.created', $mReq);

        return back()->with('success', "Maintenance request #{$mReq->id} created.");
    }

    public function updateStatus(Request $request, MaintenanceRequest $maintenance): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:open,assigned,in_progress,resolved,closed'],
            'resolution_notes' => ['nullable', 'string', 'max:1000'],
            'actual_cost' => ['nullable', 'numeric', 'min:0'],
        ]);

        $updateData = ['status' => $validated['status']];
        if (isset($validated['resolution_notes'])) {
            $updateData['resolution_notes'] = $validated['resolution_notes'];
        }
        if (isset($validated['actual_cost'])) {
            $updateData['actual_cost'] = $validated['actual_cost'];
        }

        $result = DB::transaction(function () use ($validated, $updateData, $maintenance) {
            $room = $maintenance->room_id
                ? Room::where('id', $maintenance->room_id)->lockForUpdate()->first()
                : null;

            $reopeningBlock = $maintenance->blocks_room && $room
                && !in_array($validated['status'], ['resolved', 'closed']);
            $conflict = $reopeningBlock ? $room->conflictingStayFromToday() : null;
            $blockOverlapsStay = $conflict
                && (!$maintenance->blocked_from_date || $maintenance->blocked_from_date->toDateString() < $conflict->check_out_date->toDateString())
                && (!$maintenance->blocked_until_date || $maintenance->blocked_until_date->toDateString() >= $conflict->check_in_date->toDateString());
            if ($blockOverlapsStay) {
                return back()->with('error',
                    "Room {$room->room_number} has reservation {$conflict->reservation_number} until {$conflict->check_out_date->toDateString()}; cannot block it for maintenance.");
            }

            if (in_array($validated['status'], ['resolved', 'closed'])) {
                $updateData['resolved_at'] = now();
            }

            $maintenance->update($updateData);

            if ($room) {
                // Derive from remaining blockers/tasks; never blindly
                // overwrite to 'available' (issue #7).
                $room->refreshOperationalStatus();
                if ($reopeningBlock && $room->operational_status !== 'out_of_order') {
                    $room->update(['maintenance_reason' => $maintenance->title]);
                }
            }

            return null;
        });

        if ($result instanceof RedirectResponse) {
            return $result;
        }

        AuditLog::log('maintenance.status_updated', $maintenance, null, ['status' => $maintenance->status]);

        return back()->with('success', "Maintenance request #{$maintenance->id} status updated to " . ucfirst(str_replace('_', ' ', $maintenance->status)) . ".");
    }
}
