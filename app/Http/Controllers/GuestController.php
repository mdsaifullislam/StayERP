<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Guest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class GuestController extends Controller
{
    public function index(Request $request): View
    {
        $search = $request->input('search');
        $activeBranch = $request->attributes->get('active_branch') ?? Branch::first();

        $query = Guest::where('organization_id', $activeBranch->organization_id)
            ->withCount('reservations')
            ->latest();

        if ($search) {
            $query->where(function ($q) use ($search) {
                self::whereLikeAny($q, ['first_name', 'last_name', 'phone', 'email'], $search);
                // Exact ID match via the blind index; identity numbers are
                // encrypted at rest and are not substring-searchable.
                $q->orWhere('id_number_hash', Guest::hashIdNumber($search));
            });
        }

        $guests = $query->paginate(15)->withQueryString();

        return view('guests.index', compact('guests', 'search'));
    }

    public function search(Request $request): \Illuminate\Http\JsonResponse
    {
        $q = trim($request->input('q', ''));
        if (strlen($q) < 2) {
            return response()->json([]);
        }

        $activeBranch = $request->attributes->get('active_branch') ?? Branch::first();
        $guests = Guest::where('organization_id', $activeBranch->organization_id)
            ->where(function ($query) use ($q) {
                self::whereLikeAny($query, ['phone', 'email', 'first_name', 'last_name'], $q);
                $query->orWhere('id_number_hash', Guest::hashIdNumber($q));
            })
            ->limit(10)
            ->get([
                'id',
                'first_name',
                'last_name',
                'phone',
                'email',
                'id_type',
                'id_number',
                'address',
                'city',
                'vip_status',
            ]);

        return response()->json($guests);
    }

    public function show(Guest $guest): View
    {
        $guest->load(['reservations.branch', 'reservations.reservationRooms.room.roomType']);
        return view('guests.show', compact('guest'));
    }

    public function store(Request $request): RedirectResponse
    {
        $activeBranch = $request->attributes->get('active_branch') ?? Branch::first();

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:100'],
            'phone' => ['required', 'string', 'max:30'],
            'id_type' => ['required', 'in:nid,passport,driving_license,other'],
            'id_number' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'vip_status' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $guest = Guest::create(array_merge($validated, [
            'organization_id' => $activeBranch->organization_id,
            'vip_status' => $request->boolean('vip_status'),
        ]));

        AuditLog::log('guest.registered', $guest);

        return back()->with('success', "Guest {$guest->full_name} registered successfully.");
    }

    /**
     * Substring search with LIKE wildcards in the term escaped, so a search
     * for "%" or "_" cannot enumerate every guest. '!' is the escape
     * character because it behaves the same in MySQL and SQLite, unlike
     * the backslash.
     */
    private static function whereLikeAny($query, array $columns, string $term): void
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
        $like = "%{$escaped}%";

        foreach ($columns as $i => $column) {
            $method = $i === 0 ? 'whereRaw' : 'orWhereRaw';
            $query->{$method}("{$column} like ? escape '!'", [$like]);
        }
    }
}
