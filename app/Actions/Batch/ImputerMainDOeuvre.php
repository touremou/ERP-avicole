<?php

namespace App\Actions\Batch;

use App\Models\Batch;
use App\Models\BatchCostAllocation;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * LE TEMPS D'UN OUVRIER, IMPUTÉ AU LOT — partagé par l'alimentation brute et le
 * pâturage.
 *
 * Qui a TRAVAILLÉ n'est pas toujours qui SAISIT : au bureau, le chef d'élevage
 * recopie le soir le cahier du berger. Les heures étaient alors valorisées au
 * taux du chef, à son nom — ou à zéro s'il n'a pas de fiche. L'ouvrier désigné
 * prime ; à défaut (terrain : chacun saisit son propre travail), l'auteur.
 */
final class ImputerMainDOeuvre
{
    public static function ouvrier(User $auteur, ?int $employeeId): ?Employee
    {
        if (! $employeeId) {
            return $auteur->employee;
        }

        return Employee::visibleInCurrentFarm()->find($employeeId)
            ?? throw ValidationException::withMessages(['employee_id' => __('Cet employé ne travaille pas sur ce site.')]);
    }

    /** @param  Model  $source  La distribution ou la sortie, qui porte labor_cost_gnf. */
    public static function imputer(Batch $lot, Model $source, string $travail, \DateTimeInterface $jour, ?Employee $ouvrier, User $auteur): void
    {
        if ((float) $source->labor_cost_gnf <= 0) {
            return;
        }

        $nom = $ouvrier ? trim($ouvrier->first_name . ' ' . $ouvrier->last_name) : $auteur->name;

        BatchCostAllocation::create([
            'farm_id'      => $lot->farm_id,
            'batch_id'     => $lot->id,
            'category'     => BatchCostAllocation::MAIN_OEUVRE_ALIMENTATION,
            'label'        => "Main-d'œuvre : {$travail} - {$nom}",
            'amount'       => $source->labor_cost_gnf,
            'allocated_on' => $jour->format('Y-m-d'),
            'source_type'  => $source->getMorphClass(),
            'source_id'    => $source->id,
        ]);
    }
}
