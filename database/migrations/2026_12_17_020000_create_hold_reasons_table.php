<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hold reasons are managed on the panel. Requests and holds keep the
 * reason's code (as before), so past rows and the app's values stay as
 * they are. "Talep sahibinden bilgi bekleniyor" is the system reason: it
 * can be renamed, never switched off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hold_reasons', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 100);
            $table->string('note_hint', 255)->nullable();
            $table->boolean('waits_for_requester')->default(false);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        $now = now();

        DB::table('hold_reasons')->insert([
            ['code' => 'awaiting_requester', 'name' => 'Talep sahibinden bilgi bekleniyor', 'note_hint' => null, 'waits_for_requester' => true, 'is_system' => true, 'is_active' => true, 'sort' => 10, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'awaiting_parts', 'name' => 'Parça / tedarik bekleniyor', 'note_hint' => null, 'waits_for_requester' => false, 'is_system' => false, 'is_active' => true, 'sort' => 20, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'awaiting_vendor', 'name' => 'Dış firma bekleniyor', 'note_hint' => null, 'waits_for_requester' => false, 'is_system' => false, 'is_active' => true, 'sort' => 30, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'awaiting_approval', 'name' => 'Onay bekleniyor', 'note_hint' => 'Kimin onayının beklendiğini yazın.', 'waits_for_requester' => false, 'is_system' => false, 'is_active' => true, 'sort' => 40, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('hold_reasons');
    }
};
