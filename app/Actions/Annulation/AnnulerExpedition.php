<?php

namespace App\Actions\Annulation;

use App\Models\Batch;
use App\Models\Dispatch;
use App\Models\Stock;
use App\Services\StockIntegrationService;
use Illuminate\Support\Facades\DB;

/**
 * Le camion n'est pas parti, ou le bon est faux : la marchandise revient —
 * seulement si CE bon l'avait sortie. Liée à une vente validée, elle est sortie
 * par la vente : seul le bon s'annule, et la vente peut être réexpédiée.
 */
class AnnulerExpedition
{
    public function execute(Dispatch $dispatch, string $motif): Dispatch
    {
        return DB::transaction(function () use ($dispatch, $motif) {
            $bon = Dispatch::verrouillerPourAnnuler($dispatch->id);

            if ($bon->reception()->exists() || $bon->is_received) {
                throw new \DomainException(__('Expédition déjà réceptionnée : la marchandise est arrivée, réglez l’écart par le rapport de réception.'));
            }

            // Bons d'avant la colonne : rattachés à une vente, ils n'ont rien sorti.
            if ($bon->destocke ?? ($bon->sale_id === null)) {
                foreach ($bon->items as $ligne) {
                    if ($ligne->requiresDestock() && ! StockIntegrationService::syncMovement(
                        $ligne->product_name, Stock::categoryForProductType($ligne->product_type), (float) $ligne->quantity_dispatched,
                        'in', "ANNULATION expédition {$bon->dispatch_number}", $ligne->uniteDeStock(),
                    )) {
                        throw new \DomainException(__('Article « :a » introuvable au stock : retour impossible.', ['a' => $ligne->product_name]));
                    }

                    if ($ligne->decrementsBatchCount()) {
                        Batch::lockForUpdate()->findOrFail($ligne->batch_id)->reprendreDesSujets((int) $ligne->quantity_dispatched);
                    }
                }
            }

            $bon->marquerAnnule($motif);

            return $bon;
        });
    }
}
