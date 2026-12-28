<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quand la source d'eau a été désactivée. Un relevé fait au terrain AVANT la
 * désactivation, mais synchronisé après, était refusé définitivement : il faut
 * comparer la date du relevé, pas l'état du moment. Vide pour les sources déjà
 * inactives (date inconnue) : elles restent fermées à tout relevé.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('water_sources', 'deactivated_at')) {
            Schema::table('water_sources', fn (Blueprint $t) => $t->dateTime('deactivated_at')->nullable()->after('is_active'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('water_sources', 'deactivated_at')) {
            Schema::table('water_sources', fn (Blueprint $t) => $t->dropColumn('deactivated_at'));
        }
    }
};
