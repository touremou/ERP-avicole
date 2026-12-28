<?php

namespace App\Actions\Annulation;

use App\Actions\Batch\UpdateBatch;
use App\Models\Batch;
use App\Models\ChickDispatch;
use App\Services\StockIntegrationService;
use Illuminate\Support\Facades\DB;

/** Départ de poussins saisi à tort : ils reviennent au couvoir. */
class AnnulerDepartPoussins
{
    public function execute(ChickDispatch $depart, string $motif): ChickDispatch
    {
        return DB::transaction(function () use ($depart, $motif) {
            $ligne = ChickDispatch::verrouillerPourAnnuler($depart->id);

            if ($ligne->sale_id && $ligne->sale?->status !== 'annule') {
                throw new \DomainException(__('Ces poussins sont vendus : annulez la vente :ref, ils reviendront au couvoir.', ['ref' => $ligne->sale?->reference]));
            }

            // Marqué d'abord : le lot né de ce départ redevient annulable.
            $ligne->marquerAnnule($motif);

            if ($ligne->destination_type === 'elevage' && $lot = Batch::lockForUpdate()->find($ligne->batch_id)) {
                if ((int) $lot->current_quantity !== (int) $ligne->quantity || ! $lot->peutEtreAnnule()) {
                    throw new \DomainException(__('Le lot :code a déjà vécu (pointages, ventes, coûts) : ces poussins ne peuvent plus revenir au couvoir.', ['code' => $lot->code]));
                }
                app(UpdateBatch::class)->execute($lot, ['status' => Batch::STATUS_ANNULE]);
            }

            if ($ligne->destination_type === 'stock' && ! StockIntegrationService::syncMovement(
                "Poussins d'un jour", 'produits_finis', (float) $ligne->quantity, 'out',
                "ANNULATION départ couvoir #{$ligne->id}", 'TETE', strictOut: true,
            )) {
                throw new \DomainException(__('Article « :a » introuvable au stock : retour impossible.', ['a' => "Poussins d'un jour"]));
            }

            $ligne->incubation?->recompterLesPoussins();

            return $ligne;
        });
    }
}
