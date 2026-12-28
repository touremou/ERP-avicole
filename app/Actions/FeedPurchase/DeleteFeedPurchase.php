<?php

namespace App\Actions\FeedPurchase;

use App\Models\FeedPurchase;
use App\Models\Stock;
use App\Models\SupplierInvoice;
use App\Services\StockIntegrationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * ANNULER UN ACHAT — tout ce que CreateFeedPurchase a écrit, et rien d'autre.
 *
 *   • le stock, dans l'unité et la catégorie où il est entré : 10 sacs de 50 kg
 *     n'en retiraient que 10 kg, des copeaux n'en retiraient rien ;
 *   • la facture fournisseur et le règlement fait à l'achat : ils restaient,
 *     laissant une dette ou une sortie de caisse pour un achat disparu.
 *
 * Refusé quand l'annulation serait fausse : aliment déjà consommé, ou facture
 * réglée par des versements ultérieurs (à annuler d'abord, ils ont leur vie).
 */
class DeleteFeedPurchase
{
    public function execute(FeedPurchase $feedPurchase): void
    {
        DB::transaction(function () use ($feedPurchase) {
            $lot = $feedPurchase->batch;
            // Clôture définitive = verrou d'imputation (Batch::accepteImputation) :
            // un lot actif ou soldé reçoit encore ses derniers coûts, pas après.
            if ($lot && $motif = $lot->motifRefusImputation()) {
                throw ValidationException::withMessages(['batch_id' => $motif]);
            }

            $this->annulerLaFacture($feedPurchase);
            $this->retirerDuStock($feedPurchase);

            $feedPurchase->delete();
        });
    }

    private function retirerDuStock(FeedPurchase $achat): void
    {
        $categorie = $achat->categorieDeStock();
        $quantite = $achat->quantiteEnStock();
        $stock = Stock::where('category', $categorie)
            ->where(fn ($q) => $q->where('item_name', $achat->feed_type)->orWhere('feed_type', $achat->feed_type))->first();

        if (! $stock) {
            // L'article a été supprimé depuis : il n'y a plus rien à retirer.
            Log::warning("Annulation achat #{$achat->id} : article « {$achat->feed_type} » absent du stock.");

            return;
        }

        if ($quantite > (float) $stock->current_quantity + 0.0001) {
            throw ValidationException::withMessages(['quantity' => __(
                'Achat déjà consommé en partie : il reste :r :u de « :a » pour :q achetés. Corrigez la quantité au lieu d’annuler.',
                ['r' => round((float) $stock->current_quantity, 1), 'u' => $stock->unit, 'a' => $stock->item_name, 'q' => round($quantite, 1)],
            )]);
        }

        $cmp = (float) ($stock->last_unit_price ?? 0);
        StockIntegrationService::syncMovement($achat->feed_type, $categorie, $quantite, 'out',
            "ANNULATION ACHAT #{$achat->id}", $stock->unit, strictOut: true);
        // Sorti au prix de CET achat, pas au coût moyen : le reste retrouve le sien.
        StockIntegrationService::corrigerValeur($achat->feed_type, $categorie, $quantite * $cmp - (float) $achat->total_price);
    }

    private function annulerLaFacture(FeedPurchase $achat): void
    {
        $facture = SupplierInvoice::where('feed_purchase_id', $achat->id)->first();
        if (! $facture || $facture->status === 'annule') {
            return;
        }

        $reglements = $facture->payments()->get();
        $faitALAchat = $reglements->count() <= 1
            && $reglements->every(fn ($r) => str_contains((string) $r->notes, "Réglé à l'achat"));

        if (! $faitALAchat) {
            throw ValidationException::withMessages(['supplier' => __(
                'La facture :ref de cet achat a été réglée au fournisseur : enregistrez d’abord un avoir du même montant.',
                ['ref' => $facture->reference],
            )]);
        }

        // Par le MODÈLE : l'observateur contre-passe la sortie de caisse.
        $reglements->each->delete();
        $facture->update(['status' => 'annule']);
    }
}
