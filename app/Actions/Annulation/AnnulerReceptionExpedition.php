<?php

namespace App\Actions\Annulation;

use App\Models\Dispatch;
use App\Models\Reception;
use Illuminate\Support\Facades\DB;

/**
 * Réception d'expédition mal comptée : elle et son rapport d'écart sont
 * annulés, l'expédition attend de nouveau d'être réceptionnée. Aucun stock ne
 * bouge : la réception n'en avait pas touché.
 */
class AnnulerReceptionExpedition
{
    public function execute(Reception $reception, string $motif): Reception
    {
        return DB::transaction(function () use ($reception, $motif) {
            $bon  = Dispatch::avecAnnules()->withTrashed()->lockForUpdate()->findOrFail($reception->dispatch_id);
            $recu = Reception::verrouillerPourAnnuler($reception->id);

            if ($refus = $recu->refusDAnnulation()) {
                throw new \DomainException($refus);
            }

            $recu->discrepancyReport?->marquerAnnule($motif);
            $recu->marquerAnnule($motif);
            $bon->update(['status' => 'expedie']);

            return $recu;
        });
    }
}
