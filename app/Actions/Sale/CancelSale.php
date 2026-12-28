<?php

namespace App\Actions\Sale;

use App\Models\Sale;
use App\Models\Stock;
use App\Models\Batch;
use App\Services\NotificationHub;
use App\Services\StockIntegrationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Exception;

class CancelSale
{
    /**
     * Annule une vente et restocke si elle était validée.
     */
    public function execute(Sale $sale, string $reason = ''): Sale
    {
        if ($sale->status === 'annule') {
            throw new Exception("La vente {$sale->reference} est déjà annulée.");
        }

        // Le SOLDE des paiements, pas leur existence : une vente remboursée en
        // totalité (encaissement + remboursement) ne s'annulait plus jamais.
        if (abs((float) $sale->payments()->sum('amount')) > 0.01) {
            throw new Exception(
                "Impossible d'annuler : des paiements sont enregistrés sur {$sale->reference}. " .
                "Effectuez d'abord un remboursement."
            );
        }

        // Statut AVANT annulation (pour l'alerte anti-fraude : une vente
        // validée/livrée annulée est un signal fort, à la différence d'un
        // simple brouillon abandonné).
        $previousStatus = $sale->status;

        return DB::transaction(function () use ($sale, $reason, $previousStatus) {

            // Si la vente était validée, il faut RESTOCKER
            if (in_array($sale->status, ['valide', 'livre'])) {
                foreach ($sale->items as $item) {

                    // Restockage articles — sur l'article D'OÙ la marchandise
                    // est sortie (SaleItem::resolveStock, partagé avec la
                    // validation), et non sur une catégorie redéduite du type.
                    if ($item->requiresDestock()) {
                        $stock = $item->resolveStock();

                        if (! $stock) {
                            // On n'empêche PAS l'annulation : elle est
                            // légitime et la marchandise est déjà revenue. Mais
                            // on le dit — c'était jusqu'ici un no-op silencieux
                            // (syncMovement renvoie false sans lever).
                            Log::warning(
                                "Annulation {$sale->reference} : aucun article de stock ne correspond à "
                                . "« {$item->product_name} » — restockage impossible, à corriger à la main."
                            );
                            continue;
                        }

                        StockIntegrationService::syncMovement(
                            $stock->item_name,
                            $stock->category,
                            (float) $item->quantity,
                            'in',
                            "Annulation vente {$sale->reference} — Restockage",
                            $item->stockInputUnit()
                        );
                    }

                    // Restockage animal vif → ré-incrémenter l'effectif du lot
                    // (uniquement si la vente avait décrémenté l'effectif).
                    if ($item->decrementsBatchCount() && $item->batch_id) {
                        Batch::lockForUpdate()->find($item->batch_id)?->reprendreDesSujets((int) $item->quantity);
                    }
                }
            }

            $sale->update([
                'status' => 'annule',
                'notes'  => trim(($sale->notes ?? '') . "\n[ANNULÉ] {$reason}"),
            ]);

            // Poussins vendus depuis le couvoir : ils y reviennent (la vente
            // annulée ne compte plus — ChickDispatch::scopeEffectifs).
            \App\Models\ChickDispatch::where('sale_id', $sale->id)->with('incubation')->get()
                ->each(fn ($depart) => $depart->incubation?->recompterLesPoussins());

            // Recalculer le solde client
            $sale->client->recalculateBalance();

            Log::info("Vente annulée : {$sale->reference} — Raison: {$reason}");

            // Alerte anti-fraude : visibilité immédiate du propriétaire sur
            // toute annulation (surtout d'une vente déjà validée/déstockée).
            app(NotificationHub::class)->alertSaleCancelled($sale->fresh(['client']), $reason, $previousStatus);

            return $sale->fresh();
        });
    }
}
