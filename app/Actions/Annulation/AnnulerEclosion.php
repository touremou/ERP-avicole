<?php

namespace App\Actions\Annulation;

use App\Models\Incubation;
use App\Models\Incubator;
use Illuminate\Support\Facades\DB;

/**
 * Éclosion mal saisie : le cycle revient au mirage, prêt à être éclos de
 * nouveau. Tant que des poussins de cette éclosion sont partis, on refuse —
 * leur origine disparaîtrait.
 */
class AnnulerEclosion
{
    public function execute(Incubation $incubation, string $motif): Incubation
    {
        return DB::transaction(function () use ($incubation, $motif) {
            $cycle = Incubation::lockForUpdate()->findOrFail($incubation->id);

            if ($cycle->status !== 'clos') {
                throw new \DomainException(__('Ce cycle n’a pas d’éclosion enregistrée.'));
            }
            if (($partis = $cycle->poussinsPartis()) > 0) {
                throw new \DomainException(__(':n poussins sont déjà partis : annulez d’abord leurs départs.', ['n' => $partis]));
            }

            // Les œufs « rentrent » en machine : elle a pu être rechargée depuis.
            $machine = $cycle->incubator_id ? Incubator::lockForUpdate()->find($cycle->incubator_id) : null;
            if ($machine && (int) $machine->capacity > 0 && $machine->remainingCapacity() < (int) $cycle->eggs_count) {
                throw new \DomainException(__('La couveuse « :nom » a été rechargée depuis : il ne reste que :n places.', [
                    'nom' => $machine->name, 'n' => $machine->remainingCapacity(),
                ]));
            }

            $avant = (int) $cycle->hatched_chicks;
            $cycle->update([
                'status'         => $cycle->fertile_eggs !== null ? 'mirage_fait' : 'incubation',
                'hatched_chicks' => null,
                'finished_at'    => null,
            ]);
            // Le CYCLE reste vivant : seule sa saisie d'éclosion est annulée.
            $cycle->forceFill(['annule_le' => now(), 'annule_par' => auth()->id(), 'motif_annulation' => $motif])->save();
            $cycle->recompterLesPoussins();

            // « Maintenance » venait de l'éclosion elle-même ; une panne, non.
            if ($machine && in_array($machine->status, ['Maintenance', 'Disponible'], true)) {
                $machine->update(['status' => 'Occupé']);
            }

            activity('audit')->performedOn($cycle)->withProperties(['motif' => $motif, 'poussins' => $avant])->log('annulation');

            return $cycle;
        });
    }
}
