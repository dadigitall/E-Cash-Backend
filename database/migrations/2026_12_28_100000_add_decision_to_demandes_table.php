<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Qui a refusé une demande (ou l'a clôturée sans justificatif), et quand :
 * ces deux décisions n'apparaissaient nulle part dans l'historique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('demandes', function (Blueprint $table) {
            $table->unsignedBigInteger('decide_par')->nullable();
            $table->timestamp('decide_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('demandes', function (Blueprint $table) {
            $table->dropColumn(['decide_par', 'decide_at']);
        });
    }
};
