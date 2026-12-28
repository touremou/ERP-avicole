<?php

namespace App\Actions\FeedPurchase;

use App\Models\FeedPurchase;
use App\Models\Provider;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Services\StockIntegrationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class UpdateFeedPurchase
{
    public function execute(FeedPurchase $feedPurchase, array $data): FeedPurchase
    {
        $feedPurchase = DB::transaction(function () use ($feedPurchase, $data) {
            $lot = $feedPurchase->batch;
            // Clôture définitive = verrou d'imputation (Batch::accepteImputation) :
            // un lot actif ou soldé reçoit encore ses derniers coûts, pas après.
            if ($lot && $motif = $lot->motifRefusImputation()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['batch_id' => $motif]);
            }
            $oldType   = $feedPurchase->feed_type;
            $newType   = trim($data['feed_type']);
            $categorie = $feedPurchase->categorieDeStock();
            $avant     = $feedPurchase->quantiteEnStock();
            $apres     = $feedPurchase->quantiteEnStock((float) $data['quantity']);
            $prixAvant = $avant > 0 ? (float) $feedPurchase->total_price / $avant : 0.0;
            $prixApres = $apres > 0 ? (float) $data['unit_price'] / $apres : 0.0;

            /*
             * 1. LE STOCK, DANS L'UNITÉ OÙ IL EST ENTRÉ.
             *
             * L'achat entre converti (10 sacs de 50 kg = 500 kg), dans SA
             * catégorie. La correction envoyait « 10 » sans unité ni catégorie :
             * passer de 10 à 12 sacs ajoutait 2 kg, et corriger des copeaux ne
             * trouvait aucun article. Quantités ici déjà converties, donc
             * exprimées dans l'unité pivot de l'article.
             *
             * Sortie STRICTE : retirer un aliment déjà consommé plafonnait le
             * stock à zéro sans un mot. On le dit.
             */
            $mouvement = function (string $article, float $quantite, string $sens, ?float $cout = null) use ($categorie, $feedPurchase) {
                $stock = \App\Models\Stock::where('category', $categorie)
                    ->where(fn ($q) => $q->where('item_name', $article)->orWhere('feed_type', $article))->first();
                $fait = StockIntegrationService::syncMovement($article, $categorie, $quantite, $sens,
                    "Rectification achat #{$feedPurchase->id}", $stock?->unit ?? 'KG', $cout, strictOut: $sens === 'out');
                if (! $fait) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'feed_type' => __('Article « :a » introuvable au stock : rectification impossible.', ['a' => $article]),
                    ]);
                }
            };

            if ($oldType !== $newType) {
                $mouvement($oldType, $avant, 'out');
                StockIntegrationService::ensureItem($categorie, $newType, $feedPurchase->quantiteEnStock(1) !== 1.0 ? 'KG' : ($feedPurchase->unit ?: 'KG'), $prixApres);
                $mouvement($newType, $apres, 'in', $prixApres);
            } else {
                if (abs($apres - $avant) > 0.0001) {
                    $mouvement($newType, abs($apres - $avant), $apres > $avant ? 'in' : 'out', $apres > $avant ? $prixApres : null);
                }
                // 1 bis. LE PRIX corrigé corrige le coût moyen de ce qui reste.
                $reste = (float) (\App\Models\Stock::where('category', $categorie)
                    ->where(fn ($q) => $q->where('item_name', $newType)->orWhere('feed_type', $newType))->value('current_quantity') ?? 0);
                StockIntegrationService::corrigerValeur($newType, $categorie, ($prixApres - $prixAvant) * min($reste, min($avant, $apres)));
            }

            // 2. UPDATE COMPTABLE
            $feedPurchase->update([
                'feed_type'     => $newType,
                'quantity'      => $data['quantity'],
                'unit_price'    => $data['unit_price'] / $data['quantity'],
                'total_price'   => $data['unit_price'],
                'supplier'      => $data['supplier'] ?? null,
                'purchase_date' => $data['purchase_date'],
                'metadata'      => array_merge($data['metadata'] ?? [], $feedPurchase->metadata ?? [])
            ]);

            return $feedPurchase;
        });

        // 3. PROPAGATION AP (post-commit, non bloquant) : la facture fournisseur
        // liée suit le nouveau montant/fournisseur. On PRÉSERVE l'état de paiement
        // (soldé → règlement re-calé sur le nouveau total ; crédit → reste impayé).
        $this->syncSupplierInvoice($feedPurchase, $data);

        return $feedPurchase;
    }

    private function syncSupplierInvoice(FeedPurchase $feedPurchase, array $data): void
    {
        try {
            $invoice = SupplierInvoice::where('feed_purchase_id', $feedPurchase->id)->first();
            if (! $invoice) {
                return; // pas de facture liée (achat sans fournisseur, ou antérieur)
            }

            $wasPaid    = $invoice->payment_status === 'solde';
            $dateAvant  = $invoice->invoice_date?->toDateString();
            $providerId = $invoice->provider_id;
            if (! empty($data['supplier'])) {
                $providerId = Provider::firstOrCreate(
                    ['name' => trim($data['supplier'])],
                    ['type' => 'Aliment', 'phone' => '—', 'status' => 'Actif']
                )->id;
            }

            DB::transaction(function () use ($invoice, $feedPurchase, $data, $wasPaid, $dateAvant, $providerId) {
                $invoice->update([
                    'provider_id'  => $providerId,
                    'invoice_date' => $data['purchase_date'],
                    'label'        => 'Aliment — ' . $feedPurchase->feed_type . ' (' . $feedPurchase->display_label . ')',
                    'total_amount' => $feedPurchase->total_price,
                ]);

                if ($wasPaid) {
                    $this->recalerLeReglement($invoice, $feedPurchase, $data, $dateAvant);
                }
            });
        } catch (\Throwable $e) {
            Log::warning('AP feed-purchase update sync échouée: ' . $e->getMessage());
        }
    }

    /**
     * RE-CALE LE RÈGLEMENT D'UN ACHAT SOLDÉ SUR SON NOUVEAU TOTAL.
     *
     * Trois règles tiennent ce geste, et chacune répare une sortie d'argent qui
     * tombait au mauvais endroit.
     *
     * ─── 1. PAR LE MODÈLE, JAMAIS PAR LA REQUÊTE ───
     *
     * On écrivait `$invoice->payments()->delete()` : un DELETE direct en base,
     * aucun modèle chargé, donc aucun événement Eloquent.
     * `SupplierPaymentObserver::deleted` ne partait pas, et avec lui la
     * contre-passation en trésorerie. L'écriture de décaissement restait en
     * place — orpheline, sa pièce n'existant plus — pendant que le règlement
     * recréé, porteur d'un identifiant neuf, en postait une SECONDE.
     *
     * Un achat de 500 000 GNF rectifié à 650 000 sortait 1 150 000 de la
     * caisse. Et corriger le seul libellé, à montant inchangé, en sortait
     * 1 000 000 pour 500 000 : le bloc ne demande jamais si le total a bougé.
     *
     * Irrattrapable, de surcroît : `recomputeBalance()` — le recours quand un
     * solde paraît faux — recalcule À PARTIR de ces écritures et fige l'erreur.
     *
     * ─── 2. ON RECTIFIE LE MONTANT, PAS LA FAÇON DONT L'ARGENT EST SORTI ───
     *
     * Le règlement était recréé « especes », payé par celui qui rectifie. Un
     * achat pris à crédit puis réglé PAR VIREMENT devenait donc un règlement en
     * espèces : la banque restait débitée sans retour, la caisse était débitée
     * à son tour. Deux comptes faux, en sens inverses, pour un achat payé une
     * fois.
     *
     * Le mode, le compte, le payeur et le motif sont des faits que le
     * formulaire d'achat ne connaît pas : ils sont repris tels quels.
     *
     * La DATE suit la même logique, avec une nuance : un règlement daté du jour
     * de l'achat est le règlement fait À L'ACHAT — il suit la date rectifiée.
     * Tout autre porte la sienne, qui est le jour où l'argent est réellement
     * sorti.
     *
     * ─── 3. UN SEUL RÈGLEMENT SE RE-CALE ───
     *
     * Plusieurs règlements sont des versements distincts, saisis un par un à
     * l'écran de règlement. Les fondre en une pièce unique détruirait des faits
     * que la rectification d'un achat n'a pas à arbitrer : on les laisse, et la
     * facture dit alors ce qui est vrai — partiellement réglée au nouveau
     * total, ou trop-perçue. C'est précisément ce à quoi sert le registre.
     */
    private function recalerLeReglement(
        SupplierInvoice $invoice,
        FeedPurchase $feedPurchase,
        array $data,
        ?string $dateAvant
    ): void {
        $reglements = $invoice->payments()->get();

        if ($reglements->count() !== 1) {
            return;
        }

        $ancien = $reglements->first();

        // Par le MODÈLE : c'est ce qui déclenche la contre-passation.
        $ancien->delete();

        $dateReglement = $ancien->payment_date?->toDateString();

        SupplierPayment::create([
            'supplier_invoice_id' => $invoice->id,
            'amount'              => $feedPurchase->total_price,
            'payment_date'        => ($dateReglement === null || $dateReglement === $dateAvant)
                ? $data['purchase_date']
                : $dateReglement,
            'method'              => $ancien->method ?: 'especes',
            'treasury_account_id' => $ancien->treasury_account_id,
            'reference'           => $ancien->reference,
            'notes'               => $this->motifRectifie($ancien->notes),
            'paid_by'             => $ancien->paid_by ?: Auth::id(),
        ]);
    }

    /** Le motif du règlement re-calé : le sien, marqué une seule fois. */
    private function motifRectifie(?string $motif): string
    {
        $motif = trim((string) $motif) ?: "Réglé à l'achat (aliment)";

        return str_contains($motif, 'rectifié') ? $motif : $motif . ' — rectifié';
    }
}
