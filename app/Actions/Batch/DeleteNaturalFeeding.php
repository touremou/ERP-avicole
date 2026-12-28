<?php

namespace App\Actions\Batch;

use App\Models\GrazingSession;
use App\Models\RawFeeding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * SUPPRIMER une alimentation brute ou une sortie saisie par erreur — et retirer
 * le coût qu'elle avait imputé au lot.
 *
 * Aucune porte ne le permettait : 720 minutes tapées pour 72 restaient dans le
 * coût de revient, sans recours. On supprime puis on ressaisit : le coût se
 * recalcule par la même règle qu'à la création. Le lot doit encore recevoir des
 * coûts (Batch::motifRefusImputation) : après la clôture, son bilan est arrêté.
 */
final class DeleteNaturalFeeding
{
    public function execute(RawFeeding|GrazingSession $saisie): void
    {
        if ($saisie->batch && $motif = $saisie->batch->motifRefusImputation()) {
            throw ValidationException::withMessages(['batch_id' => $motif]);
        }

        DB::transaction(function () use ($saisie) {
            $saisie->allocation()->delete();
            $saisie->delete();
        });

        Log::info('Alimentation naturelle supprimée.', [
            'type' => class_basename($saisie), 'id' => $saisie->id, 'lot' => $saisie->batch_id,
            'cout_retire' => $saisie->labor_cost_gnf, 'par' => auth()->id(),
        ]);
    }
}
