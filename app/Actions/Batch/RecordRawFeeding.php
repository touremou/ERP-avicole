<?php

namespace App\Actions\Batch;

use App\Models\Batch;
use App\Models\RawFeeding;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ENREGISTRER UNE ALIMENTATION BRUTE — et imputer son temps au lot.
 *
 * Seule porte d'écriture — terrain (SyncService `raw_feeding.create`) et
 * bureau (BatchNaturalFeedingController) : la même règle des deux côtés.
 *
 *   coût de l'action = (minutes ÷ 60) × coût horaire de l'employé
 *
 * Le coût horaire est FIGÉ sur l'enregistrement : une augmentation de salaire
 * ne réécrit pas le coût des semaines passées. L'imputation analytique
 * (BatchCostAllocation) porte un libellé automatique et entre dans le coût
 * d'exploitation du lot (Batch::operating_cost), distincte de l'aliment acheté.
 *
 * Idempotent par uuid : un rejeu de la synchro ne double ni l'action ni le coût.
 */
final class RecordRawFeeding
{
    /**
     * @param  array{uuid?: string, batch_id: int, fed_at: string, resource: string, quantity?: ?float,
     *               quantity_unit?: ?string, minutes_spent: int, employee_id?: ?int, plot_id?: ?int, notes?: ?string}  $data
     */
    public function execute(array $data, User $auteur): RawFeeding
    {
        if (! empty($data['uuid']) && $deja = RawFeeding::where('uuid', $data['uuid'])->first()) {
            return $deja;
        }

        $lot = Batch::findOrFail($data['batch_id']);
        // Vie du lot : ouvert aux coûts, date ni future ni d'avant l'arrivée —
        // la règle commune (Batch::refusDeSaisie), qui manquait ici.
        if ($refus = $lot->refusDeSaisie($data['fed_at'], 'fed_at', lotOuvert: false)) {
            throw ValidationException::withMessages($refus);
        }
        if (! $lot->accepteAlimentationBrute()) {
            throw ValidationException::withMessages([
                'batch_id' => __('L’alimentation brute est réservée aux herbivores (ruminants, lapins) et aux porcs.'),
            ]);
        }

        $employe = ImputerMainDOeuvre::ouvrier($auteur, $data['employee_id'] ?? null);
        $taux = $employe?->coutHoraire() ?? 0.0;
        $minutes = (int) $data['minutes_spent'];
        $cout = round($minutes / 60 * $taux, 2);

        return DB::transaction(function () use ($data, $auteur, $employe, $lot, $taux, $minutes, $cout) {
            $distribution = RawFeeding::create([
                'uuid'            => $data['uuid'] ?? null,
                'farm_id'         => $lot->farm_id,
                'batch_id'        => $lot->id,
                'user_id'         => $auteur->id,
                'employee_id'     => $employe?->id,
                'plot_id'         => $data['plot_id'] ?? null,
                'fed_at'          => $data['fed_at'],
                'resource'        => trim($data['resource']),
                'quantity'        => $data['quantity'] ?? null,
                'quantity_unit'   => $data['quantity_unit'] ?? null,
                'minutes_spent'   => $minutes,
                'hourly_cost_gnf' => $taux,
                'labor_cost_gnf'  => $cout,
                'notes'           => $data['notes'] ?? null,
            ]);

            ImputerMainDOeuvre::imputer($lot, $distribution, "Coupe/Distribution {$distribution->resource}",
                $distribution->fed_at, $employe, $auteur);

            return $distribution;
        });
    }
}
