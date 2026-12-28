<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Suite de 2026_12_29_000001 : l'abattage exécuté et la réception d'expédition. */
return new class extends Migration
{
    private const TABLES = ['slaughter_results', 'slaughter_byproducts', 'receptions', 'discrepancy_reports'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, 'annule_le')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->timestamp('annule_le')->nullable()->index();
                    $t->unsignedBigInteger('annule_par')->nullable();
                    $t->string('motif_annulation', 500)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        // Pas de retour : sans ces colonnes, un document annulé redeviendrait valable.
    }
};
