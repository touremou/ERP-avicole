<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Litres RÉELLEMENT crédités à la cuve par un plein. La cuve est plafonnée à sa
 * capacité : 500 L achetés dans une cuve de 300 L déjà à 100 n'en créditent que
 * 200. Corriger ou supprimer l'achat retirait 500 L : la cuve tombait à zéro au
 * lieu de revenir à 100. Vide sur les achats antérieurs (volume entier supposé).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('fuel_purchases', 'credited_liters')) {
            Schema::table('fuel_purchases', fn (Blueprint $t) => $t->decimal('credited_liters', 12, 2)->nullable()->after('fuel_level_after'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('fuel_purchases', 'credited_liters')) {
            Schema::table('fuel_purchases', fn (Blueprint $t) => $t->dropColumn('credited_liters'));
        }
    }
};
