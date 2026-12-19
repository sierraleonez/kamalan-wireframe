<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gaya layanan kini bisa dipilih lebih dari satu (checkbox): simpan sebagai array JSON.
 */
return new class extends Migration
{
    public function up(): void
    {
        $existing = DB::table('vendors')->whereNotNull('service_style')->pluck('service_style', 'id');

        Schema::table('vendors', function (Blueprint $t) {
            $t->dropColumn('service_style');
        });
        Schema::table('vendors', function (Blueprint $t) {
            $t->json('service_style')->nullable()->after('setting');
        });

        foreach ($existing as $id => $value) {
            $decoded = json_decode((string) $value, true);
            $list = is_array($decoded) ? $decoded : array_values(array_filter(array_map('trim', explode(',', (string) $value))));
            DB::table('vendors')->where('id', $id)->update(['service_style' => json_encode($list, JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $t) {
            $t->dropColumn('service_style');
        });
        Schema::table('vendors', function (Blueprint $t) {
            $t->string('service_style', 60)->nullable()->after('setting');
        });
    }
};
