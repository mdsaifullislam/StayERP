<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Encrypt guest NID/passport numbers at rest (issue #10).
 *
 * - guests.id_number is widened to TEXT (ciphertext is longer than the
 *   original varchar(100)) and every existing plaintext value is encrypted
 *   with the application key.
 * - guests.id_number_hash stores a keyed HMAC of the normalized number so
 *   exact-ID lookup keeps working without a plaintext column.
 *
 * Run this BEFORE deploying the matching Guest model accessor if possible;
 * the accessor tolerates plaintext rows, but guest search queries the hash
 * column. APP_KEY must be set and backed up: losing or rotating it without
 * re-encrypting makes stored ID numbers unrecoverable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('guests', 'id_number_hash')) {
            Schema::table('guests', function (Blueprint $table) {
                $table->char('id_number_hash', 64)->nullable()->after('id_number');
                $table->index('id_number_hash', 'guests_id_number_hash_index');
            });
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE guests MODIFY id_number TEXT NULL');
        }

        DB::table('guests')
            ->whereNotNull('id_number')
            ->where('id_number', '<>', '')
            ->orderBy('id')
            ->chunkById(200, function ($guests) {
                foreach ($guests as $guest) {
                    try {
                        $plain = Crypt::decryptString($guest->id_number);
                        $encrypted = $guest->id_number;
                    } catch (DecryptException) {
                        $plain = $guest->id_number;
                        $encrypted = Crypt::encryptString($plain);
                    }

                    DB::table('guests')->where('id', $guest->id)->update([
                        'id_number' => $encrypted,
                        'id_number_hash' => self::hashIdNumber($plain),
                    ]);
                }
            });
    }

    public function down(): void
    {
        DB::table('guests')
            ->whereNotNull('id_number')
            ->where('id_number', '<>', '')
            ->orderBy('id')
            ->chunkById(200, function ($guests) {
                foreach ($guests as $guest) {
                    try {
                        $plain = Crypt::decryptString($guest->id_number);
                    } catch (DecryptException) {
                        continue;
                    }

                    if (strlen($plain) > 100) {
                        throw new RuntimeException(
                            "Guest {$guest->id} ID number exceeds 100 characters; cannot restore varchar(100)."
                        );
                    }

                    DB::table('guests')->where('id', $guest->id)->update(['id_number' => $plain]);
                }
            });

        if (Schema::hasColumn('guests', 'id_number_hash')) {
            Schema::table('guests', function (Blueprint $table) {
                $table->dropIndex('guests_id_number_hash_index');
                $table->dropColumn('id_number_hash');
            });
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE guests MODIFY id_number VARCHAR(100) NULL');
        }
    }

    private static function hashIdNumber(string $idNumber): ?string
    {
        $normalized = strtoupper((string) preg_replace('/[\s\-]+/', '', trim($idNumber)));

        if ($normalized === '') {
            return null;
        }

        return hash_hmac('sha256', $normalized, (string) config('app.key'));
    }
};
