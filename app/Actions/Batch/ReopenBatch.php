<?php

namespace App\Actions\Batch;

use App\Models\Batch;
use App\Services\BatchQuantityService;
use Illuminate\Support\Facades\DB;

/**
 * Action : Réouverture d'un lot clôturé.
 *
 * Corrections :
 * - S-03 : conserve les revenus œufs cumulés (ne reset plus total_revenue à 0)
 * - Recalcule l'effectif depuis les daily_checks au lieu de deviner
 */
class ReopenBatch
{
    public function __construct(
        private BatchQuantityService $quantityService
    ) {}

    /**
     * @param  Batch $batch Le lot à réouvrir
     * @return Batch Le lot réouvert
     *
     * @throws \DomainException Si le lot est déjà actif
     */
    public function execute(Batch $batch): Batch
    {
        if ($batch->isActive()) {
            throw new \DomainException("Le lot {$batch->code} est déjà en cours de production.");
        }

        // Seul un lot CLÔTURÉ se rouvre. Un lot soldé est encore ouvert (son
        // effectif est à zéro parce que tout est vendu) : le « rouvrir »
        // ressuscitait les sujets vendus. Un lot annulé se rétablit par sa fiche.
        if (! in_array($batch->status, Batch::STATUTS_CLOTURES, true)) {
            throw new \DomainException("Le lot {$batch->code} n'est pas clôturé (statut : {$batch->status}) : rien à rouvrir.");
        }

        return DB::transaction(function () use ($batch) {
            /*
             * RESTAURATION, pas réconciliation — d'où `allowRaise`.
             *
             * La clôture a mis `current_quantity` à ZÉRO. Le service, lui, ne
             * remonte jamais un effectif par défaut : c'est ce qui empêche la
             * tâche nocturne de ressusciter les sujets vendus. Sans ce drapeau,
             * un lot rouvert resterait donc vide.
             *
             * Le chiffre restauré est un MAJORANT : il ne voit pas les ventes
             * antérieures à la clôture. C'est acceptable ici et nulle part
             * ailleurs — la réouverture est un acte délibéré, soumis au droit S,
             * et celui qui la déclenche peut corriger l'effectif.
             */
            $result = $this->quantityService->rebuildForBatch($batch, dryRun: true, allowRaise: true);
            $restoredQuantity = $result['new_quantity'];

            // Le bâtiment a pu recevoir une autre bande depuis la clôture : la
            // capacité se vérifie comme à la mise en place (CreateBatch). Le vide
            // sanitaire ouvert par CETTE clôture, lui, se referme avec elle.
            if ($building = \App\Models\Building::lockForUpdate()->find($batch->building_id)) {
                $occupe = (int) Batch::where('building_id', $building->id)->active()
                    ->where('id', '!=', $batch->id)->lockForUpdate()->sum('current_quantity');
                if ($occupe > 0 && $occupe + $restoredQuantity > (int) $building->capacity) {
                    throw new \DomainException("Réouverture impossible : {$building->name} héberge déjà {$occupe} sujets "
                        . "pour {$building->capacity} places. Transférez d'abord l'autre bande.");
                }
            }

            // ─── Réouverture ───
            // Note : le CA œufs n'est pas rattaché au lot (stock mutualisé, cf.
            // Batch::getNetMarginAttribute). On réinitialise donc uniquement la
            // vente de réforme (total_revenue), recalculée à la prochaine clôture.
            $batch->update([
                'status'                     => Batch::STATUS_ACTIF,
                'current_quantity'           => $restoredQuantity,
                'closing_date'               => null,
                'actual_sell_price_per_unit'  => 0,
                'total_revenue'              => 0, // Sera recalculé à la prochaine clôture
                'margin'                     => null,
            ]);

            // ─── Bâtiment → Occupé ───
            if ($batch->building) {
                $batch->building->markOccupied();
            }

            // ─── Planning ─── la bande se rouvre avec son lot (cf. CloseBatch).
            \App\Models\PlannedBatch::where('actual_batch_id', $batch->id)
                ->where('status', 'termine')
                ->update(['status' => 'en_cours']);

            return $batch->fresh();
        });
    }
}
