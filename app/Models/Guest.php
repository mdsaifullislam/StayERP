<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

class Guest extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'first_name',
        'last_name',
        'email',
        'phone',
        'id_type',
        'id_number',
        'address',
        'city',
        'country',
        'vip_status',
        'notes',
    ];

    /**
     * The blind-index hash is an internal lookup key, never API output.
     * id_number itself is encrypted at rest (see the accessor below) and
     * only decrypted for authenticated staff screens that display it.
     */
    protected $hidden = [
        'id_number_hash',
    ];

    protected $casts = [
        'vip_status' => 'boolean',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function getFullNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    /**
     * NID/passport numbers are encrypted at rest with the application key.
     * A keyed hash of the normalized number is stored alongside so staff can
     * still find a guest by exact ID number without a plaintext column or a
     * LIKE scan over identity documents. Partial-ID search is deliberately
     * no longer possible.
     *
     * The getter tolerates legacy plaintext rows (written before the
     * backfill migration ran) so a deploy that migrates after the code
     * lands does not break guest screens; the next save re-encrypts.
     *
     * APP_KEY is now load-bearing for this data: back it up, and treat key
     * rotation as a re-encryption job, not a config change.
     */
    protected function idNumber(): Attribute
    {
        return Attribute::make(
            get: function (?string $value): ?string {
                if ($value === null || $value === '') {
                    return $value;
                }

                try {
                    return Crypt::decryptString($value);
                } catch (DecryptException) {
                    return $value;
                }
            },
            set: function (?string $value): array {
                $value = $value !== null ? trim($value) : null;

                if ($value === null || $value === '') {
                    return self::idNumberAttributes(null, null);
                }

                return self::idNumberAttributes(
                    Crypt::encryptString($value),
                    self::hashIdNumber($value)
                );
            },
        );
    }

    private static function idNumberAttributes(?string $encrypted, ?string $hash): array
    {
        $attributes = ['id_number' => $encrypted];

        // Tolerate code landing before the migration: only write the hash
        // column once it exists.
        if (Schema::hasColumn('guests', 'id_number_hash')) {
            $attributes['id_number_hash'] = $hash;
        }

        return $attributes;
    }

    public static function hashIdNumber(?string $idNumber): ?string
    {
        if ($idNumber === null) {
            return null;
        }

        $normalized = strtoupper((string) preg_replace('/[\s\-]+/', '', trim($idNumber)));

        if ($normalized === '') {
            return null;
        }

        return hash_hmac('sha256', $normalized, (string) config('app.key'));
    }
}
