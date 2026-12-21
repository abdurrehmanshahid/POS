<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The message the WhatsApp button on the Leads screen types out for a lead,
 * set on the Settings screen. Empty means the built-in wording
 * (Setting::DEFAULT_LEAD_WHATSAPP).
 *
 * Also the institute's WhatsApp number, shown on the button so an officer can
 * see they are logged in on the right account: the link itself cannot choose
 * the number it sends from. It starts as the admissions line, 0326 8880109.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->text('lead_whatsapp_message')->nullable();
            $table->string('lead_whatsapp_number', 20)->nullable();
        });

        DB::table('settings')->update(['lead_whatsapp_number' => '+92 326 8880109']);
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn(['lead_whatsapp_message', 'lead_whatsapp_number']);
        });
    }
};
