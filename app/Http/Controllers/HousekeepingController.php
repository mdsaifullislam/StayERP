<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\HousekeepingTask;
use App\Models\Room;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class HousekeepingController extends Controller
{
    public function index(Request $request): View
    {
        $activeBranchId = $request->attributes->get('active_branch_id');
        $status = $request->input('status');

        $query = HousekeepingTask::with(['room.roomType', 'assignedTo', 'inspectedBy', 'branch'])
            ->latest('updated_at');

        if ($activeBranchId) {
            $query->where('branch_id', $activeBranchId);
        }

        if ($status) {
            $query->where('status', $status);
        }

        $tasks = $query->paginate(15)->withQueryString();

        $rooms = Room::when($activeBranchId, fn($q) => $q->where('branch_id', $activeBranchId))
            ->where('is_active', true)
            ->get();

        $staff = User::whereHas('branchAssignments', function ($q) use ($activeBranchId) {
            $q->whereHas('role', fn($r) => $r->whereIn('slug', ['housekeeping', 'branch-manager']));
            if ($activeBranchId) {
                $q->where('branch_id', $activeBranchId);
            }
        })->get();

        return view('housekeeping.index', compact('tasks', 'rooms', 'staff', 'status'));
    }

    public function store(Request $request): RedirectResponse
    {
        $activeBranchId = $request->attributes->get('active_branch_id') ?? Branch::first()->id;

        $validated = $request->validate([
            'room_id' => ['required', 'exists:rooms,id'],
            'assigned_to_user_id' => ['nullable', 'exists:users,id'],
            'priority' => ['required', 'in:low,medium,high,urgent'],
            'cleaning_type' => ['required', 'in:stayover,checkout,deep_clean,touchup'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $task = DB::transaction(function () use ($validated, $activeBranchId) {
            $room = Room::where('id', $validated['room_id'])->lockForUpdate()->firstOrFail();
            $task = HousekeepingTask::create(array_merge($validated, [
                'branch_id' => $activeBranchId,
                'status' => 'dirty',
                'scheduled_for' => now()->toDateString(),
            ]));

            // Derive under the room lock: a dirty task makes the room
            // 'cleaning' unless a maintenance block / manual
            // out_of_order takes precedence.
            $room->refreshOperationalStatus();

            return $task;
        });

        AuditLog::log('housekeeping.task_created', $task);

        return back()->with('success', "Housekeeping task logged for Room {$task->room->room_number}.");
    }

    public function updateStatus(Request $request, HousekeepingTask $task): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:dirty,cleaning,awaiting_inspection,clean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $updateData = ['status' => $validated['status']];
        if (isset($validated['notes'])) {
            $updateData['notes'] = $validated['notes'];
        }

        if ($validated['status'] === 'cleaning' && !$task->started_at) {
            $updateData['started_at'] = now();
        }

        if ($validated['status'] === 'clean') {
            $updateData['completed_at'] = now();
            $updateData['inspected_by_user_id'] = $request->user()->id;
            $updateData['inspected_at'] = now();
        }

        DB::transaction(function () use ($task, $updateData, $request, $validated) {
            $room = Room::where('id', $task->room_id)->lockForUpdate()->first();
            $task->update($updateData);
            if ($room) {
                // Derive from remaining blockers/tasks instead of blindly
                // setting 'available' (issue #7): another dirty task keeps
                // it 'cleaning', a maintenance block keeps it blocked.
                $room->refreshOperationalStatus();
                if ($validated['status'] === 'clean' && $room->operational_status === 'available') {
                    $room->update([
                        'operational_notes' => 'Inspected and certified clean by ' . $request->user()->name . ' on ' . now()->toFormattedDateString(),
                    ]);
                }
            }
        });

        AuditLog::log('housekeeping.status_updated', $task, null, ['status' => $task->status]);

        return back()->with('success', "Room {$task->room->room_number} housekeeping status updated to " . ucfirst(str_replace('_', ' ', $task->status)) . ".");
    }
}
