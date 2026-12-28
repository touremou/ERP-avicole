<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Annuler sans effacer : le document reste, avec son motif, son auteur et sa
 * date (App\Traits\Annulable). L'encaissement, lui, s'annule par une écriture
 * inverse reliée à l'original ; l'index UNIQUE interdit de l'annuler deux fois.
 */
return new class extends Migration
{
    private const TABLES = ['dispatches', 'slaughter_receptions', 'cutting_sessions', 'water_readings', 'chick_dispatches', 'mill_productions', 'incubations'];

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

        $ajouts = [
            // La marchandise est-elle sortie du magasin par CE bon ?
            'dispatches'       => ['destocke' => fn (Blueprint $t) => $t->boolean('destocke')->nullable()],
            // Carcasse réellement retirée du stock (la sortie est plafonnée) et son coût.
            'cutting_sessions' => [
                'carcasse_sortie_kg' => fn (Blueprint $t) => $t->decimal('carcasse_sortie_kg', 12, 2)->nullable(),
                'carcasse_cout_kg'   => fn (Blueprint $t) => $t->decimal('carcasse_cout_kg', 14, 2)->nullable(),
            ],
            'transformations'  => ['cutting_session_id' => fn (Blueprint $t) => $t->unsignedBigInteger('cutting_session_id')->nullable()->index()],
            // Matières réellement consommées : la formule peut changer ensuite.
            'mill_productions' => ['consommation' => fn (Blueprint $t) => $t->json('consommation')->nullable()],
            'payments'         => ['annule_payment_id' => fn (Blueprint $t) => $t->unsignedBigInteger('annule_payment_id')->nullable()->unique()],
        ];
        foreach ($ajouts as $table => $colonnes) {
            foreach ($colonnes as $colonne => $definir) {
                if (! Schema::hasColumn($table, $colonne)) {
                    Schema::table($table, fn (Blueprint $t) => $definir($t));
                }
            }
        }
    }

    public function down(): void
    {
        // Pas de retour : sans ces colonnes, un document annulé redeviendrait valable.
    }
};
