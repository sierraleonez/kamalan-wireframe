<?php

use App\Models\Vendor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ubah kolom halal dari boolean ke string: 'certified', 'no', 'unknown'.
 * true → certified, false/null → unknown
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'sqlite') {
            // SQLite: need to recreate the table
            DB::statement('ALTER TABLE vendors ADD COLUMN halal_new VARCHAR(20) DEFAULT "unknown"');
            DB::statement('UPDATE vendors SET halal_new = CASE WHEN halal = 1 THEN "certified" WHEN halal = "no" THEN "no" ELSE "unknown" END');
            DB::statement('ALTER TABLE vendors DROP COLUMN halal');
            DB::statement('ALTER TABLE vendors RENAME COLUMN halal_new TO halal');
        } else {
            Schema::table('vendors', function (Blueprint $t) {
                $t->string('halal', 20)->default('unknown')->change();
            });
        }

        foreach (Vendor::lazy() as $v) {
            $raw = $v->getRawOriginal('halal');
            if ($raw === '1' || $raw === 1 || $raw === true) {
                $v->halal = 'certified';
            } elseif ($raw === 'no') {
                continue;
            } else {
                $v->halal = 'unknown';
            }
            $v->saveQuietly();
        }
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $t) {
            $t->boolean('halal')->default(false)->change();
        });
    }
};
