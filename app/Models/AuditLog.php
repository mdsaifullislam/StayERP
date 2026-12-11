<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    use HasFactory;

    public $timestamps = false;

    /**
     * Only the descriptive fields are mass-assignable. Actor, branch,
     * organization, IP, user agent and timestamp are server-controlled and
     * are set exclusively by log() via forceFill, so a future
     * request()->all() update cannot forge an audit entry.
     */
    protected $fillable = [
        'action',
        'target_type',
        'target_id',
        'old_values',
        'new_values',
    ];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
        'created_at' => 'datetime',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function log(string $action, $target = null, ?array $oldValues = null, ?array $newValues = null, ?int $branchId = null): self
    {
        $user = auth()->user();
        $targetType = $target ? (is_object($target) ? get_class($target) : null) : null;
        $targetId = $target ? (is_object($target) && isset($target->id) ? $target->id : null) : null;

        $entry = new static();
        $entry->forceFill([
            'organization_id' => $user?->organization_id ?? Organization::first()?->id,
            'branch_id' => self::normalizeBranchId($branchId, $user),
            'user_id' => $user?->id,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => substr((string) request()->userAgent(), 0, 500),
            'created_at' => now(),
        ]);
        $entry->save();

        return $entry;
    }

    /**
     * Resolve the branch an entry belongs to. The session holds the string
     * 'all' in consolidated (super admin) context; that must become null
     * (a consolidated entry), never the literal string in the foreign-key
     * column and never silently the user's primary branch, which would
     * misattribute a cross-branch action to one branch. Only when no
     * branch context exists at all do we fall back to the primary branch.
     */
    private static function normalizeBranchId(?int $branchId, $user): ?int
    {
        if ($branchId !== null) {
            return $branchId > 0 ? $branchId : null;
        }

        $sessionBranchId = session('active_branch_id');

        if ($sessionBranchId === 'all') {
            return null;
        }

        if (is_numeric($sessionBranchId) && (int) $sessionBranchId > 0) {
            return (int) $sessionBranchId;
        }

        return $user?->getPrimaryBranch()?->id;
    }
}
