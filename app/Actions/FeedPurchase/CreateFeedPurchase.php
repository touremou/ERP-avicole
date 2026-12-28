<?php

namespace App\Actions\FeedPurchase;

use App\Services\UnitConverter;

use App\Models\FeedPurchase;
use App\Models\Batch;
use App\Models\Provider;
use App\Models\Stock;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Services\StockIntegrationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Exception;

class CreateFeedPurchase
{
    public function execute(array $data): FeedPurchase
    {
        $purchase = DB::transaction(function () use ($data) {
            $batch = Batch::findOrFail($data['batch_id']);
            // Clôture définitive = verrou d'imputation (Batch::accepteImputation) :
            // un lot actif ou soldé reçoit encore ses derniers coûts, pas après.
            if ($batch && $motif = $batch->motifRefusImputation()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['batch_id' => $motif]);
            }
            $metadata = $data['metadata'] ?? [];

            // Catégorie de stock RÉELLE de l'achat. Tout entrait en « conso » de
            // nature « Aliment » : un vaccin, des copeaux ou une mangeoire
            // achetés depuis la fiche apparaissaient parmi les aliments.
            $category  = $data['category'] ?? Stock::CAT_CONSO;
            $consoType = $category === Stock::CAT_CONSO ? ($metadata['conso_type'] ?? 'Aliment') : null;
            $metadata  = array_filter(['conso_type' => $consoType, 'category' => $category] + $metadata, fn ($v) => $v !== null);
            // Poids du sac FIGÉ sur l'achat : si la ferme change son réglage, une
            // correction ultérieure doit retirer ce que l'achat a ajouté.
            if ($category === Stock::CAT_CONSO && UnitConverter::isSac($data['unit'])) {
                $metadata['poids_sac_applique'] = UnitConverter::bagWeight($metadata['bag_weight'] ?? null);
            }
            $data['metadata'] = $metadata;

            // Un sac ne se convertit en kilos que pour l'ALIMENT : un sac de
            // copeaux n'est pas un sac d'aliment de 50 kg.
            $enSacsDAliment = $category === Stock::CAT_CONSO && UnitConverter::isSac($data['unit']);

            // 1. GESTION DYNAMIQUE DU RÉFÉRENTIEL STOCK
            $stockRef = trim($data['feed_type']);
            $stockItem = Stock::firstOrCreate(
                ['item_name' => $stockRef, 'category' => $category],
                [
                    'feed_type'        => $stockRef,
                    'unit'             => $enSacsDAliment ? 'KG' : $data['unit'],
                    'current_quantity' => 0,
                    'alert_threshold'  => 100,
                    'metadata'         => [
                        'poultry_type' => $metadata['poultry_type'] ?? $batch->type,
                        'conso_type'   => $consoType,
                        'supplier'     => $data['supplier'] ?? null
                    ]
                ]
            );
            // Backfill pour les enregistrements antérieurs sans feed_type
            if (! $stockItem->feed_type) {
                $stockItem->update(['feed_type' => $stockRef]);
            }

            // 2. ENREGISTREMENT DE LA TRANSACTION FINANCIÈRE
            $realUnitPrice = $data['unit_price'] / $data['quantity']; // quantité > 0 (validée)

            $purchase = FeedPurchase::create(array_merge($data, [
                'unit_price'  => $realUnitPrice,
                'total_price' => $data['unit_price'],
            ]));

            // 3. SYNCHRONISATION PHYSIQUE DU MAGASIN (valorisée au prix d'achat)
            // Coût par unité PIVOT (KG) : prix total ÷ quantité normalisée, afin
            // que le CMP de l'article reflète le coût réel d'acquisition.
            // Poids du sac : surcharge de l'achat, SINON le réglage de la ferme,
            // sinon 50 kg. Le repli était écrit « ?? 50 » ici, ce qui SAUTAIT le
            // réglage `general.feed_bag_weight` — pourtant honoré partout ailleurs,
            // y compris par le modèle FeedPurchase qui affiche la fiche.
            //
            // Une ferme achetant en sacs de 25 kg voyait donc, pour un même achat :
            // 500 kg sur la fiche, 1 000 kg crédités au magasin, et un coût pivot
            // de moitié. Le stock était gonflé du double et le CMP sous-évalué —
            // donc le coût de revient de chaque bande nourrie sur ce stock.
            $bagWeight       = UnitConverter::bagWeight($metadata['bag_weight'] ?? null);
            $normalizedQty   = UnitConverter::toStockBase((float) $data['quantity'], $data['unit'], $category, $bagWeight);
            $costPerPivotKg  = $normalizedQty > 0
                ? (float) $purchase->total_price / $normalizedQty
                : 0.0;

            $synced = StockIntegrationService::syncMovement(
                $purchase->feed_type,
                $category,
                (float)$data['quantity'],
                'in',
                "Ravitaillement {$data['unit']} - Lot {$batch->code} (" . ($consoType ?? $category) . ")",
                $data['unit'],
                $costPerPivotKg,
                false,
                // Le MÊME poids de sac que celui qui a servi au coût : sans quoi la
                // quantité et le prix au kilo ne parleraient pas de la même chose.
                $bagWeight
            );

            if (!$synced) {
                throw new Exception("Désaccord critique entre le mouvement et l'état de l'inventaire.");
            }

            // On charge la relation batch pour générer un message de succès précis dans le controller
            return $purchase->load('batch');
        });

        // 4. UNIFICATION AP (POST-COMMIT, non bloquant) : l'achat d'aliment entre au
        // registre fournisseurs (relevé, journal des achats) comme un achat SOLDÉ
        // — « unit_price » est le montant total PAYÉ. On NE poste PAS de dépense
        // (posts_expense=false) : le coût aliment est déjà compté dans la marge des
        // lots → zéro double comptage. Hors transaction : un souci AP ne casse ni
        // ne rollback le ravitaillement.
        if (! empty($data['supplier'])) {
            try {
                $provider = Provider::firstOrCreate(
                    ['name' => trim($data['supplier'])],
                    ['type' => 'Aliment', 'phone' => '—', 'status' => 'Actif']
                );

                $onCredit = ($data['payment_mode'] ?? 'comptant') === 'credit';

                DB::transaction(function () use ($provider, $purchase, $data, $onCredit) {
                    /*
                     * DEUX AUTORITÉS SUR LA MÊME COLONNE UNIQUE.
                     *
                     * La référence se calculait ici à partir du MAX(id) — pas de
                     * la séquence des références — alors que l'écran d'achat la
                     * tire de DocumentNumberingService, qui lit le MAX de la
                     * COLONNE. Deux règles pour `supplier_invoices.reference`,
                     * qui est unique en base : elles ne coïncident que tant que
                     * les identifiants et les séquences restent en phase.
                     *
                     * Il suffit d'un achat supprimé, ou d'un préfixe changé dans
                     * les Réglages (il est configurable), pour qu'elles
                     * divergent — et l'écriture éclate alors sur la contrainte
                     * d'unicité, du côté de celui qui saisit.
                     */
                    $invoice = SupplierInvoice::create([
                        'provider_id'      => $provider->id,
                        'reference'        => \App\Services\DocumentNumberingService::generate('supplier_invoice'),
                        'invoice_date'     => $data['purchase_date'],
                        'category'         => 'aliment',
                        'label'            => 'Aliment — ' . $purchase->feed_type . ' (' . $purchase->display_label . ')',
                        'total_amount'     => $purchase->total_price,
                        'status'           => 'valide',
                        'posts_expense'    => false,
                        'feed_purchase_id' => $purchase->id,
                        'user_id'          => Auth::id(),
                    ]);

                    // Comptant → règlement intégral (soldé). À crédit → aucune
                    // écriture : la facture reste impayée = dette fournisseur.
                    if (! $onCredit) {
                        SupplierPayment::create([
                            'supplier_invoice_id' => $invoice->id,
                            'amount'              => $purchase->total_price,
                            'payment_date'        => $data['purchase_date'],
                            'method'              => 'especes',
                            // La caisse qui a réellement payé, quand la ferme en a
                            // plusieurs. Sans elle, la sortie tombe toujours sur la
                            // première caisse active.
                            'treasury_account_id' => $data['treasury_account_id'] ?? null,
                            'notes'               => "Réglé à l'achat (aliment)",
                            'paid_by'             => Auth::id(),
                        ]);
                    }
                });
            } catch (\Throwable $e) {
                Log::warning('AP feed-purchase sync échouée: ' . $e->getMessage());
            }
        }

        return $purchase;
    }
}