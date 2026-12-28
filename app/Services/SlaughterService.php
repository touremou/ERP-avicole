<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\CutProduct;
use App\Models\CuttingSession;
use App\Models\FinishedProduct;
use App\Models\SlaughterByproduct;
use App\Models\SlaughterOrder;
use App\Models\SlaughterResult;
use App\Models\Transformation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Exception;

class SlaughterService
{
    /**
     * Exécute un abattage : pesée vif, abattage, pesée carcasse, mise en stock.
     *
     * Motif audit (drills C1/C3/C5) : verrou → relecture verrouillante →
     * contrôle → écriture, DANS la transaction. Statut, effectif et
     * quarantaine sont re-contrôlés sous verrou — un double-clic ne
     * décrémente pas deux fois, un lot qui a maigri depuis l'ordre ne passe
     * pas en négatif, la viande d'un lot en quarantaine n'entre jamais en
     * stock alimentaire.
     */
    public function executeSlaughter(SlaughterOrder $order, array $data): SlaughterResult
    {
        return DB::transaction(function () use ($order, $data) {
            // Anti-rejeu : statut relu SOUS verrou (le contrôle hors
            // transaction laissait passer le double-clic — motif C3).
            $order = SlaughterOrder::lockForUpdate()->findOrFail($order->id);
            if ($order->status !== 'planifie') {
                throw new Exception("L'ordre {$order->order_number} n'est pas en attente (statut: {$order->status}).");
            }

            $actualQty = (int) $data['actual_quantity'];
            $liveWeight = (float) $data['total_live_weight_kg'];
            $carcassWeight = (float) $data['total_carcass_weight_kg'];
            $condemned = (int) ($data['condemned_count'] ?? 0);
            // Gamme de sortie carcasse (PAC / effilé / brut) — repli sur le défaut.
            $presentation = $data['presentation'] ?? ButcheryNomenclature::defaultPresentation();
            if (! array_key_exists($presentation, ButcheryNomenclature::presentations())) {
                $presentation = ButcheryNomenclature::defaultPresentation();
            }

            // Lot source relu SOUS verrou : l'effectif a pu changer depuis la
            // création de l'ordre (mortalité, ventes) et une quarantaine a pu
            // être posée entre-temps.
            $batch = $order->batch_id ? Batch::lockForUpdate()->find($order->batch_id) : null;

            // Gamme d'une AUTRE espèce (PAC ou effilé pour des ovins) : refusée.
            // Elle produisait un article « Mouton PAC » dans le stock.
            if (! array_key_exists($presentation, ButcheryNomenclature::presentationsFor($batch?->species))) {
                throw new Exception(__('La présentation « :p » ne s’applique pas à cette espèce.', [
                    'p' => ButcheryNomenclature::presentation($presentation)['label'],
                ]));
            }

            if ($batch) {
                if ($batch->status !== 'Actif') {
                    throw new Exception("Le lot {$batch->code} n'est plus actif (statut : {$batch->status}) — abattage impossible.");
                }

                // Biosécurité : viande d'un lot sous traitement = délai
                // d'attente non purgé. Blocage dur, levée via le module Santé.
                if ($quarantine = $batch->activeQuarantine()) {
                    throw new Exception(
                        "Le lot {$batch->code} est en QUARANTAINE sanitaire (incident n°{$quarantine->id}) — "
                        . "abattage et mise en stock alimentaire interdits jusqu'à la levée."
                    );
                }

                // DÉLAI D'ATTENTE (résidus médicamenteux) : après un vaccin ou
                // un traitement, la viande n'est pas consommable avant
                // l'échéance de la notice. Levée AUTOMATIQUE à la date — pas
                // de décision qualité à prendre, juste attendre.
                if ($withdrawal = $batch->activeWithdrawal()) {
                    throw new Exception(
                        "Le lot {$batch->code} est sous DÉLAI D'ATTENTE jusqu'au "
                        . $withdrawal->withdrawal_until->format('d/m/Y')
                        . " ({$withdrawal->withdrawal_days_left} j restants) suite à « {$withdrawal->product_name} »"
                        . " du " . $withdrawal->intervention_date->format('d/m/Y')
                        . " — abattage interdit (résidus médicamenteux)."
                    );
                }

                if ($actualQty > (int) $batch->current_quantity) {
                    throw new Exception(
                        "Effectif insuffisant : {$actualQty} sujets à abattre mais le lot {$batch->code} "
                        . "n'en compte plus que {$batch->current_quantity} (mortalité/ventes depuis l'ordre)."
                    );
                }
            }

            // SOLDE DE RÉCEPTION (ordre externe, sans lot interne) : le réel
            // abattu ne peut pas dépasser ce qu'il reste sur la réception —
            // registre immuable, solde dérivé des ordres liés. Réception
            // verrouillée pour sérialiser deux exécutions concurrentes.
            if (! $batch && $order->reception_id) {
                $reception = \App\Models\SlaughterReception::lockForUpdate()->find($order->reception_id);
                if ($reception) {
                    $remaining = $reception->remainingQuantity($order->id);
                    if ($actualQty > $remaining) {
                        throw new Exception(
                            "Effectif insuffisant : {$actualQty} sujets à abattre mais il ne reste que "
                            . "{$remaining} sujet(s) sur la réception n°{$reception->id} "
                            . "({$reception->acceptedQuantity()} acceptés, le reste déjà abattu ou réservé)."
                        );
                    }
                }
            }

            /*
             * COHÉRENCE DES PESÉES — la règle vit sur le modèle
             * (`SlaughterResult::weighingRefusals`), et ce service est la porte
             * COMMUNE du bureau et du terrain. Elle n'était appliquée que dans
             * le contrôleur web : la synchro acceptait donc plus de saisies
             * sanitaires que de sujets abattus, et le calcul juste en dessous
             * partait sur un effectif négatif.
             */
            if ($refusals = SlaughterResult::weighingRefusals($liveWeight, $carcassWeight, $actualQty, $condemned)) {
                throw \Illuminate\Validation\ValidationException::withMessages($refusals);
            }

            // Calculs
            $effectiveQty = $actualQty - $condemned;
            $yieldPercent = $liveWeight > 0 ? round(($carcassWeight / $liveWeight) * 100, 2) : 0;
            $avgLive = $actualQty > 0 ? round($liveWeight / $actualQty, 3) : 0;
            $avgCarcass = $effectiveQty > 0 ? round($carcassWeight / $effectiveQty, 3) : 0;

            // 1. Enregistrer le résultat
            $result = SlaughterResult::create([
                'slaughter_order_id'   => $order->id,
                'total_carcass_weight_kg' => $carcassWeight,
                'carcass_yield_percent' => $yieldPercent,
                'condemned_count'      => $condemned,
                'condemned_reason'     => $data['condemned_reason'] ?? null,
                'avg_live_weight_kg'   => $avgLive,
                'avg_carcass_weight_kg' => $avgCarcass,
                'presentation'         => $presentation,
                'execution_date'       => $data['execution_date'] ?? now()->toDateString(),
                'inspector_notes'      => $data['inspector_notes'] ?? null,
            ]);

            // 2. Mettre à jour l'ordre
            $order->update([
                'status'               => 'termine',
                'actual_date'          => $data['execution_date'] ?? now()->toDateString(),
                'actual_quantity'      => $actualQty,
                'total_live_weight_kg' => $liveWeight,
                'executed_by'          => Auth::id(),
            ]);

            // 3. Décrémenter le lot source (déjà verrouillé et contrôlé en tête).
            //    Un lot entièrement abattu passe SOLDÉ (Batch::constaterEtatOperationnel,
            //    via le hook du modèle) : sa clôture définitive se prononce ensuite
            //    par le formulaire, une fois les derniers coûts imputés.
            if ($batch) {
                $batch->decrement('current_quantity', $actualQty);
            }

            // 4. Entrer les carcasses en stock produits finis (nom selon
            //    l'espèce du lot — multiespèces : "Poulet", "Chèvre", "Mouton"...)
            //    RG-07 : JAMAIS pour un abattage à façon — les produits restent
            //    propriété du client et ne rejoignent pas le stock vendable.
            if (! $order->isFacon()) {
                // Le nom de l'article reflète la GAMME choisie (PAC / effilé /
                // brut). Le type de stock reste 'entier_frais' (carcasse) — la
                // distinction commerciale vit dans le nom (« Poulet PAC »…).
                $productName = ButcheryNomenclature::presentationProductName($presentation, $batch?->species);

                // Coût matière vif (achat OU coût du lot interne) porté par la
                // carcasse → coût de revient/kg propagé ensuite à la découpe.
                $materialCost = $this->materialCost($order, $batch, $actualQty);
                $costPerKg = $carcassWeight > 0 ? $materialCost / $carcassWeight : 0;

                // FIGÉ sur l'ordre : la découpe et le dossier de lot liront ce
                // chiffre, et le lot le compte comme cession à l'abattoir.
                $order->forceFill(['material_cost' => $materialCost])->save();

                $this->addToFinishedStock($productName, 'entier_frais', $carcassWeight, $effectiveQty, 'frais', $costPerKg);
            }

            // 5. Façon (E8) : calcul de la prestation selon le modèle figé sur
            //    l'ordre + facture brouillon dans le module Commerce.
            if ($order->isFacon()) {
                app(\App\Actions\Slaughter\BillTollSlaughter::class)->execute($order->fresh());
            }

            // 6. Registre E9 auto-alimenté : personne ne pèse le sang ou les
            //    plumes après chaque cycle → ESTIMATION zootechnique
            //    (poids vif × ratio d'espèce), méthode « estime » tracée,
            //    ajustable/complétable au registre par une pesée réelle.
            //    Vaut aussi pour la façon : les déchets restent NOTRE
            //    responsabilité sanitaire même si la viande part au client.
            $this->estimateByproducts($order, $batch, $liveWeight, $carcassWeight);

            Log::info("Abattage {$order->order_number} : {$actualQty} sujets, {$liveWeight}kg vif → {$carcassWeight}kg carcasse (rendement {$yieldPercent}%)" . ($order->isFacon() ? ' [FAÇON]' : ''));

            return $result;
        });
    }

    /**
     * Enregistre une session de découpe.
     *
     * Conservation de matière : la somme des entrées de TOUTES les sessions
     * de l'ordre ne peut pas dépasser la carcasse produite par l'abattage
     * (sans ce plafond, removeFromFinishedStock — silencieux et borné —
     * laissait créer des morceaux fantômes au-delà du stock réel). Le verrou
     * de l'ordre sérialise les sessions concurrentes.
     */
    public function executeCutting(SlaughterOrder $order, array $data): CuttingSession
    {
        return DB::transaction(function () use ($order, $data) {
            $order = SlaughterOrder::lockForUpdate()->findOrFail($order->id);

            if ($order->status !== 'termine') {
                throw new Exception("L'abattage de l'ordre {$order->order_number} doit être terminé avant la découpe.");
            }

            // Cycle CLÔTURÉ = zone nettoyée, déchets évacués, checklist signée :
            // plus aucune matière ne peut en sortir (sinon la clôture ne
            // garantit plus rien). La découpe se fait AVANT la clôture.
            if ($order->isClosed()) {
                throw new Exception("Le cycle {$order->order_number} est clôturé (checklist HACCP signée) — la découpe n'est plus possible.");
            }

            $carcassKg  = (float) ($order->result?->total_carcass_weight_kg ?? 0);
            $alreadyCut = (float) $order->cuttingSessions()->sum('total_input_kg');
            $inputKg    = (float) $data['total_input_kg'];

            if ($inputKg > $order->carcasseADecouper() + 0.001) {
                $remaining = $order->carcasseADecouper();
                throw new Exception(
                    "Conservation de matière : {$inputKg} kg demandés mais il ne reste que "
                    . number_format($remaining, 1) . " kg de carcasse à découper sur l'ordre {$order->order_number} "
                    . "(carcasse produite : " . number_format($carcassKg, 1) . " kg, déjà découpé : "
                    . number_format($alreadyCut, 1) . " kg)."
                );
            }

            // L'ordre change : sa carcasse restante (servie au terrain) baisse.
            // Sans ce `touch`, la synchronisation par date ne la renverrait pas.
            $order->touch();

            $session = CuttingSession::create([
                'uuid'               => $data['uuid'] ?? null, // idempotence push mobile
                'slaughter_order_id' => $order->id,
                'session_date'       => $data['session_date'] ?? now()->toDateString(),
                'operator_id'        => Auth::id(),
                'total_input_kg'     => $data['total_input_kg'],
            ]);

            // Retirer du stock "entier frais" le poids découpé (nom selon
            // l'espèce du lot abattu — cf. carcassProductName()).
            // RG-07 : un ordre à façon n'a RIEN mis en stock à l'abattage —
            // sa découpe ne touche donc pas le stock de l'entreprise (les
            // morceaux repartent avec le client, tracés en CutProduct).
            $engagedCost = 0.0; // coût matière total engagé (carcasse consommée)
            if (! $order->isFacon()) {
                $sourceProductName = $this->carcassProductName($order);

                // Coût /kg de LA CARCASSE DE CET ORDRE (coût matière vif /
                // kg carcasse produits) — PAS le CMUP du stock, que les lots
                // précédents diluent : le dossier de lot doit montrer des
                // coûts de découpe cohérents avec le coût d'achat de CE lot.
                // Repli sur le CMUP si l'ordre n'a pas de coût (historique).
                $order->loadMissing('reception', 'batch');
                $orderCarcassKg = (float) ($order->result?->total_carcass_weight_kg ?? 0);
                $orderCost = $this->materialCost($order, $order->batch, (int) ($order->actual_quantity ?? 0));
                $carcassCostPerKg = ($orderCost > 0 && $orderCarcassKg > 0)
                    ? $orderCost / $orderCarcassKg
                    : (float) (FinishedProduct::where('product_name', $sourceProductName)
                        ->where('product_type', 'entier_frais')->value('unit_cost') ?? 0);

                $engagedCost = round($carcassCostPerKg * (float) $data['total_input_kg'], 2);

                $session->update([
                    'carcasse_sortie_kg' => $this->removeFromFinishedStock($sourceProductName, 'entier_frais', (float) $data['total_input_kg']),
                    'carcasse_cout_kg'   => $carcassCostPerKg,
                ]);
            }

            // ── RÉPARTITION DES COÛTS CONJOINTS ──
            // Coût /kg attribué à chaque ligne : par VALEUR MARCHANDE relative
            // quand chaque ligne valorisable a un coefficient (recette, repli
            // prix de vente saisi) — 1 kg de filet absorbe alors plus de coût
            // qu'1 kg de pattes. Sinon, repli au prorata du kg (comportement
            // historique). Les DÉCHETS déclarés ne portent jamais de coût.
            $lineCosts = $this->allocateJointCosts($order, $data['products'], $engagedCost);

            // Enregistrer chaque produit de découpe
            foreach ($data['products'] as $i => $product) {
                $calibre     = $product['calibre'] ?? null;
                $packaging   = $product['packaging'] ?? 'vrac';
                $packCount   = isset($product['pack_count']) ? (int) $product['pack_count'] : null;
                $destination = $product['destination'] ?? 'stock_frais';
                $lineCost    = $lineCosts[$i]; // coût /kg attribué (0 pour un déchet)

                CutProduct::create([
                    'cutting_session_id' => $session->id,
                    'product_type'       => $product['type'],
                    'product_name'       => $product['name'],
                    'quantity_kg'        => $product['kg'],
                    'quantity_pieces'    => $product['pieces'] ?? null,
                    'unit_price'         => $product['price'] ?? null,
                    'unit_cost'          => $lineCost > 0 ? $lineCost : null,
                    'destination'        => $destination,
                    'calibre'            => $calibre,
                    'packaging'          => $packaging,
                    'pack_count'         => $packCount,
                ]);

                // Entrer en stock produits finis selon destination.
                // RG-07 : jamais pour la façon (propriété du client).
                // « dechet » : pesé (balance de masse) mais jamais mis en stock.
                if (! $order->isFacon() && ! in_array($destination, ['transformation', 'dechet'], true)) {
                    [$stockName, $storage] = self::articleDeDecoupe($product['name'], $calibre, $packaging, $destination);

                    $this->addToFinishedStock(
                        $stockName,
                        $product['type'],
                        (float) $product['kg'],
                        (int) ($product['pieces'] ?? 0),
                        $storage,
                        $lineCost
                    );
                }

                // ── ROUTAGE POST-DÉCOUPE ──
                // Destination « transformation » → ordre de transformation ENFANT
                // créé « en cours », lié à l'ordre d'abattage (cascade) : la pesée
                // de sortie se saisit au dashboard (fin de fumage/marinade). Le
                // coût matière est FIGÉ (source_unit_cost) car ces kg ne passent
                // jamais par le stock produits finis. Pas pour la façon (RG-07 :
                // la matière du client ne devient pas un en-cours de l'entreprise).
                if (! $order->isFacon() && $destination === 'transformation' && (float) $product['kg'] > 0) {
                    Transformation::create([
                        'batch_number'        => Transformation::generateBatchNumber(),
                        'slaughter_order_id'  => $order->id,
                        'cutting_session_id'  => $session->id,
                        'product_source'      => $product['name'],
                        'transformation_type' => 'autre', // précisé à la pesée de sortie
                        'input_kg'            => (float) $product['kg'],
                        'output_kg'           => 0,
                        'yield_percent'       => 0,
                        'production_date'     => $data['session_date'] ?? now()->toDateString(),
                        'operator_id'         => Auth::id(),
                        'production_cost'     => 0,
                        'source_unit_cost'    => $lineCost > 0 ? $lineCost : null,
                        'status'              => 'en_cours',
                        'notes'               => "Routage découpe — ordre {$order->order_number}",
                    ]);
                }
            }

            $session->recalculateLoss();

            Log::info("Découpe session #{$session->id} — Entrée: {$data['total_input_kg']}kg, Sortie: {$session->total_output_kg}kg, Perte: {$session->loss_percent}%");

            return $session->fresh('products');
        });
    }

    /**
     * Enregistre une transformation (fumage, grillage, etc.).
     *
     * 1. Vérifie que le stock source est suffisant
     * 2. Déduit le poids entrant du produit source
     * 3. Crée la transformation
     * 4. Ajoute le produit transformé au stock (si terminé)
     */
    public function executeTransformation(array $data): Transformation
    {
        return DB::transaction(function () use ($data) {
            $inputKg = (float) $data['input_kg'];
            $outputKg = (float) ($data['output_kg'] ?? 0);
            $sourceName = $data['product_source'];

            // ═══ 1. VÉRIFIER LE STOCK SOURCE (sous verrou — deux
            //     transformations simultanées du même stock se sérialisent,
            //     le contrôle ne peut plus être doublé : motif C1) ═══
            $sourceProduct = FinishedProduct::where('product_name', $sourceName)
                ->where('current_quantity_kg', '>', 0)
                ->lockForUpdate()
                ->first();

            if (! $sourceProduct) {
                throw new Exception("Produit source \"{$sourceName}\" introuvable ou stock vide.");
            }

            // Cohérence physique : fumage/grillage PERDENT de l'eau, la
            // marinade peut en gagner un peu — au-delà de ×1,5 c'est une
            // erreur de pesée (kg/pièce au lieu du total, etc.).
            if ($outputKg > 0 && $outputKg > $inputKg * 1.5) {
                throw new Exception(
                    "Rendement aberrant : " . number_format($outputKg, 1) . " kg produits pour "
                    . number_format($inputKg, 1) . " kg engagés (" . round(($outputKg / $inputKg) * 100)
                    . " %). Vérifiez les deux pesées."
                );
            }

            if ((float) $sourceProduct->current_quantity_kg < $inputKg) {
                throw new Exception(
                    "Stock insuffisant pour \"{$sourceName}\" : " .
                    number_format($sourceProduct->current_quantity_kg, 1) . " kg disponibles, " .
                    number_format($inputKg, 1) . " kg demandés."
                );
            }

            // Coût de revient du produit transformé : coût du produit source
            // engagé + coût de production (charbon, épices…), rapporté au poids
            // de sortie → « production_cost enfin dans la marge ».
            $sourceUnitCost = (float) $sourceProduct->unit_cost;
            $transformedCostPerKg = $outputKg > 0
                ? round((($sourceUnitCost * $inputKg) + (float) ($data['cost'] ?? 0)) / $outputKg, 2)
                : 0.0;

            // ═══ 2. DÉDUIRE DU STOCK SOURCE ═══
            $sourceProduct->decrement('current_quantity_kg', $inputKg);

            // Déduire aussi les pièces proportionnellement si applicable
            if ($sourceProduct->current_quantity_pieces > 0 && $sourceProduct->current_quantity_kg > 0) {
                $originalKg = (float) $sourceProduct->current_quantity_kg + $inputKg;
                $piecesToRemove = (int) round(($inputKg / $originalKg) * $sourceProduct->current_quantity_pieces);
                if ($piecesToRemove > 0) {
                    $sourceProduct->decrement('current_quantity_pieces', $piecesToRemove);
                }
            }

            Log::info("Transformation: {$inputKg}kg déduits de \"{$sourceName}\" (restant: {$sourceProduct->fresh()->current_quantity_kg}kg)");

            // ═══ 3. CRÉER LA TRANSFORMATION ═══
            $yieldPercent = $inputKg > 0 ? round(($outputKg / $inputKg) * 100, 2) : 0;

            $transformation = Transformation::create([
                'batch_number'        => Transformation::generateBatchNumber(),
                // Traçabilité en cascade : rattachement à l'ordre d'abattage
                // d'origine quand il est connu (dossier de lot complet).
                'slaughter_order_id'  => $data['slaughter_order_id'] ?? null,
                'product_source'      => $sourceName,
                'transformation_type' => $data['type'],
                'input_kg'            => $inputKg,
                'output_kg'           => $outputKg,
                'yield_percent'       => $yieldPercent,
                'production_date'     => $data['production_date'] ?? now()->toDateString(),
                'expiry_date'         => $data['expiry_date'] ?? null,
                'operator_id'         => Auth::id(),
                'production_cost'     => $data['cost'] ?? 0,
                // Coût matière figé à l'engagement (le CMUP du stock source peut
                // bouger avant la pesée de sortie d'une transformation en cours).
                'source_unit_cost'    => $sourceUnitCost > 0 ? $sourceUnitCost : null,
                'status'              => $outputKg > 0 ? 'termine' : 'en_cours',
                'notes'               => $data['notes'] ?? null,
            ]);

            // ═══ 4. ENTRER LE PRODUIT TRANSFORMÉ EN STOCK (si terminé) ═══
            if ($outputKg > 0) {
                $productName = ucfirst($sourceName) . ' ' . $transformation->type_label;
                $this->addToFinishedStock(
                    $productName,
                    $data['type'],
                    $outputKg,
                    0,
                    $data['type'] === 'fume' ? 'fumoir' : 'vitrine',
                    $transformedCostPerKg
                );
            }

            Log::info("Transformation {$transformation->batch_number} : {$inputKg}kg {$data['product_source']} → {$outputKg}kg {$data['type']} (rendement {$yieldPercent}%)");

            return $transformation;
        });
    }

    /**
     * Termine une transformation restée « en cours » (fumage/grillage saisi
     * à l'engagement de la matière, pesée de sortie connue des heures plus
     * tard) : enregistre la sortie, calcule le rendement et entre le produit
     * transformé en stock. Idempotent sous verrou : une transformation déjà
     * terminée ne peut pas être re-terminée (pas de double entrée en stock).
     */
    public function completeTransformation(Transformation $transformation, float $outputKg): Transformation
    {
        return DB::transaction(function () use ($transformation, $outputKg) {
            $transformation = Transformation::lockForUpdate()->findOrFail($transformation->id);

            if ($transformation->status !== 'en_cours') {
                throw new Exception("La transformation {$transformation->batch_number} est déjà terminée.");
            }

            $inputKg = (float) $transformation->input_kg;
            if ($outputKg > $inputKg * 1.5) {
                throw new Exception(
                    "Rendement aberrant : " . number_format($outputKg, 1) . " kg produits pour "
                    . number_format($inputKg, 1) . " kg engagés. Vérifiez la pesée de sortie."
                );
            }

            $transformation->update([
                'output_kg'     => $outputKg,
                'yield_percent' => $inputKg > 0 ? round(($outputKg / $inputKg) * 100, 2) : 0,
                'status'        => 'termine',
            ]);

            // Coût de revient (2 phases) : coût matière FIGÉ à la création
            // (source_unit_cost — cas des transformations routées depuis la
            // découpe, dont la matière n'est jamais passée par le stock),
            // repli sur le coût courant du produit source (CMUP, relu par nom).
            $sourceUnitCost = $transformation->source_unit_cost !== null
                ? (float) $transformation->source_unit_cost
                : (float) (FinishedProduct::where('product_name', $transformation->product_source)
                    ->value('unit_cost') ?? 0);
            $transformedCostPerKg = $outputKg > 0
                ? round((($sourceUnitCost * $inputKg) + (float) $transformation->production_cost) / $outputKg, 2)
                : 0.0;

            $productName = ucfirst($transformation->product_source) . ' ' . $transformation->type_label;
            $this->addToFinishedStock(
                $productName,
                $transformation->transformation_type,
                $outputKg,
                0,
                $transformation->transformation_type === 'fume' ? 'fumoir' : 'vitrine',
                $transformedCostPerKg
            );

            Log::info("Transformation {$transformation->batch_number} terminée : {$inputKg}kg → {$outputKg}kg ({$transformation->yield_percent}%)");

            return $transformation->fresh();
        });
    }

    /**
     * Nom du produit "carcasse entière fraîche" selon l'espèce du lot abattu
     * (multiespèces : "Poulet Entier Frais", "Chèvre Entier Frais"...).
     * Repli sur "Poulet" si le lot n'a pas d'espèce renseignée (rétrocompat).
     */
    /**
     * Coût matière du vif abattu (le coût que la carcasse doit recouvrer) :
     *  - achat vif : coût d'achat total de la réception liée à l'ordre ;
     *  - lot interne : coût d'acquisition du lot au prorata des sujets abattus
     *    (prix d'achat unitaire × quantité, repli sur total/effectif initial).
     * Ne compte QUE l'acquisition — l'aliment reste porté par le P&L des lots.
     */
    /**
     * Répartition des coûts conjoints d'une découpe : coût /kg attribué à
     * chaque ligne (indexé comme $products).
     *
     * Méthode par VALEUR MARCHANDE relative (comptabilité des coûts conjoints) :
     *   coût_ligne_i /kg = coût_engagé × coef_i / Σ(kg_j × coef_j)
     * où coef_i = coefficient de valeur de la recette (prix de référence /kg),
     * repli sur le prix de vente saisi. Appliquée UNIQUEMENT si chaque ligne
     * valorisable (kg > 0, hors déchet) a un coefficient — sinon repli au
     * prorata du kg (comportement historique, prévisible).
     * Les déchets déclarés ne portent jamais de coût (valeur nulle).
     *
     * @param  array<int, array<string, mixed>>  $products
     * @return array<int, float> coût /kg par index de ligne
     */
    private function allocateJointCosts(SlaughterOrder $order, array $products, float $engagedCost): array
    {
        $isWaste = fn (array $p): bool => ($p['destination'] ?? 'stock_frais') === 'dechet';

        if ($engagedCost <= 0) {
            return array_fill(0, count($products), 0.0);
        }

        // Coefficients de valeur de la recette active (par code de morceau).
        $recipeCoefs = [];
        foreach (ButcheryNomenclature::effectiveCutsForSpecies($order->batch?->species) as $cut) {
            if (($cut['value_coefficient'] ?? null) !== null && $cut['value_coefficient'] > 0) {
                $recipeCoefs[$cut['code']] = (float) $cut['value_coefficient'];
            }
        }

        // Valeur relative de chaque ligne valorisable ; null dès qu'une ligne
        // n'a ni coefficient recette ni prix saisi → mode valeur inapplicable.
        $totalValue = 0.0;
        $coefs = [];
        $valueMode = true;
        foreach ($products as $i => $p) {
            $kg = (float) ($p['kg'] ?? 0);
            if ($isWaste($p) || $kg <= 0) {
                $coefs[$i] = 0.0;
                continue;
            }
            $coef = $recipeCoefs[$p['type']] ?? ((float) ($p['price'] ?? 0) > 0 ? (float) $p['price'] : null);
            if ($coef === null) {
                $valueMode = false;
                break;
            }
            $coefs[$i] = $coef;
            $totalValue += $kg * $coef;
        }

        if ($valueMode && $totalValue > 0) {
            return array_map(
                fn ($i) => round($engagedCost * $coefs[$i] / $totalValue, 2),
                array_keys($products)
            );
        }

        // Repli : prorata du kg sur les seuls kg valorisables.
        $valuableKg = array_sum(array_map(fn ($p) => $isWaste($p) ? 0.0 : (float) ($p['kg'] ?? 0), $products));
        $perKg = $valuableKg > 0 ? round($engagedCost / $valuableKg, 2) : 0.0;

        return array_map(fn ($p) => $isWaste($p) ? 0.0 : $perKg, $products);
    }

    /**
     * Estimation automatique des sous-produits non comestibles à l'exécution
     * (registre E9) : quantité = poids vif × ratio d'espèce, méthode « estime ».
     * Garde-fou balance de masse : la somme des estimations ne peut pas
     * dépasser (vif − carcasse) — si des ratios paramétrés l'excèdent, tout
     * est réduit proportionnellement. Best-effort : un échec ici ne défait
     * jamais l'abattage (le registre reste saisissable à la main).
     */
    private function estimateByproducts(SlaughterOrder $order, ?Batch $batch, float $liveWeight, float $carcassWeight): void
    {
        try {
            $ratios = ButcheryNomenclature::byproductRatiosForSpecies($batch?->species);
            $ratios = array_filter($ratios, fn ($pct) => $pct > 0);
            if ($ratios === [] || $liveWeight <= 0) {
                return;
            }

            // Plafond physique : les sous-produits vivent dans (vif − carcasse).
            $envelope = max(0.0, $liveWeight - $carcassWeight);
            $totalPct = array_sum($ratios);
            $estimated = array_map(fn ($pct) => $liveWeight * $pct / 100, $ratios);
            $totalEstimated = array_sum($estimated);
            if ($envelope > 0 && $totalEstimated > $envelope) {
                $scale = $envelope / $totalEstimated;
                $estimated = array_map(fn ($kg) => $kg * $scale, $estimated);
            }

            foreach ($estimated as $type => $kg) {
                if ($kg < 0.01) continue;
                SlaughterByproduct::create([
                    'slaughter_order_id' => $order->id,
                    'type'               => $type,
                    'quantity_kg'        => round($kg, 2),
                    'method'             => 'estime',
                    'destination'        => 'equarrissage',
                    'notes'              => "Estimation automatique ({$ratios[$type]} % du vif)",
                    'operator_id'        => Auth::id(),
                    'collected_at'       => now(),
                    'synced_at'          => now(),
                ]);
            }

            Log::info("Sous-produits estimés pour {$order->order_number} : " . round($totalEstimated, 1) . " kg ({$totalPct} % du vif, plafond " . round($envelope, 1) . " kg).");
        } catch (\Throwable $e) {
            Log::warning("Estimation des sous-produits non enregistrée pour {$order->order_number} : {$e->getMessage()}");
        }
    }

    /**
     * Coût matière d'un ordre : SlaughterOrder::coutMatiere — une déclaration.
     * À l'exécution (rien encore de figé), un lot interne cède ses sujets à leur
     * coût de REVIENT (Batch::coutDeRevientParSujet), plus seulement au prix
     * d'achat du poussin.
     */
    private function materialCost(SlaughterOrder $order, ?Batch $batch, int $actualQty): float
    {
        if ($order->material_cost === null && ! $order->isFacon() && $batch
            && ! ($order->reception && $order->reception->origin === 'achat' && $order->reception->purchase_total_cost)) {
            $parSujet = $batch->coutDeRevientParSujet();
            if ($parSujet !== null) {
                return round($parSujet * $actualQty, 2);
            }
        }

        return $order->coutMatiere($actualQty);
    }

    private function carcassProductName(SlaughterOrder $order): string
    {
        // La carcasse que CET abattage a produite. Le nom était toujours celui
        // du « brut » : découper un PAC laissait son stock intact et retirait
        // des kilos de brut à d'autres lots.
        return ButcheryNomenclature::presentationProductName($order->result?->presentation ?? 'brut', $order->batch?->species);
    }

    /**
     * Ajoute au stock produits finis (upsert).
     */
    private function addToFinishedStock(string $name, string $type, float $kg, int $pieces, string $location, float $unitCost = 0): void
    {
        $product = FinishedProduct::firstOrCreate(
            ['product_name' => $name, 'product_type' => $type, 'storage_location' => $location],
            ['unit' => 'kg', 'unit_price' => 0, 'unit_cost' => 0]
        );

        // Coût de revient au kg en COÛT MOYEN PONDÉRÉ : une entrée à un coût
        // donné se fond dans le stock existant au prorata des quantités. Sans
        // coût fourni (0), on préserve le coût courant plutôt que de l'écraser.
        if ($unitCost > 0 && $kg > 0) {
            $oldQty  = (float) $product->current_quantity_kg;
            $oldCost = (float) $product->unit_cost;
            $newQty  = $oldQty + $kg;
            $product->unit_cost = $newQty > 0
                ? round((($oldQty * $oldCost) + ($kg * $unitCost)) / $newQty, 2)
                : $unitCost;
            $product->save();
        }

        $product->increment('current_quantity_kg', $kg);
        if ($pieces > 0) {
            $product->increment('current_quantity_pieces', $pieces);
        }
    }

    /**
     * Retire du stock produits finis.
     *
     * @return float kilos réellement sortis (plafonnés à ce qui reste)
     */
    private function removeFromFinishedStock(string $name, string $type, float $kg): float
    {
        $product = FinishedProduct::where('product_name', $name)
            ->where('product_type', $type)
            ->lockForUpdate()
            ->first();

        if (! $product) {
            return 0.0;
        }

        $sortie = min($kg, (float) $product->current_quantity_kg);
        $product->decrement('current_quantity_kg', $sortie);

        return $sortie;
    }

    /**
     * Article et rayon où entre un morceau — les mêmes à l'entrée et à l'annulation.
     *
     * @return array{0:string,1:string}
     */
    private static function articleDeDecoupe(string $nom, ?string $calibre, ?string $conditionnement, ?string $destination): array
    {
        return [
            $nom
                . ($calibre ? " · {$calibre}" : '')
                . ($conditionnement && $conditionnement !== 'vrac' ? ' · ' . ucfirst($conditionnement) : ''),
            match ($destination) {
                'stock_congele' => 'congele',
                'vente_directe' => 'vitrine',
                default         => 'frais',
            },
        ];
    }

    /**
     * ANNULE UNE DÉCOUPE : les morceaux sortent, la carcasse revient à son coût.
     * Refusé dès qu'un morceau est vendu, transféré ou transformé.
     */
    public function annulerDecoupe(CuttingSession $session, string $motif): CuttingSession
    {
        return DB::transaction(function () use ($session, $motif) {
            $order   = SlaughterOrder::lockForUpdate()->findOrFail($session->slaughter_order_id);
            $decoupe = CuttingSession::verrouillerPourAnnuler($session->id);

            if ($order->isClosed()) {
                throw new \DomainException(__('Le cycle :number est clôturé (checklist HACCP signée).', ['number' => $order->order_number]));
            }

            if (! $order->isFacon()) {
                $this->annulerLesTransformations($decoupe);

                foreach ($decoupe->products as $morceau) {
                    if (! in_array($morceau->destination, ['transformation', 'dechet'], true)) {
                        $this->retirerLeMorceau($morceau);
                    }
                }

                // Découpes d'avant la colonne : l'entrée pesée, au coût porté par les morceaux.
                $kg   = (float) ($decoupe->carcasse_sortie_kg ?? $decoupe->total_input_kg);
                $cout = (float) ($decoupe->carcasse_cout_kg ?? ($decoupe->total_input_kg > 0
                    ? $decoupe->products->sum(fn ($p) => (float) $p->quantity_kg * (float) $p->unit_cost) / (float) $decoupe->total_input_kg : 0));
                if ($kg > 0) {
                    // … et elles puisaient toujours dans le « brut », quelle que soit la carcasse.
                    $article = $decoupe->carcasse_sortie_kg !== null
                        ? $this->carcassProductName($order)
                        : ButcheryNomenclature::presentationProductName('brut', $order->batch?->species);
                    $this->addToFinishedStock($article, 'entier_frais', $kg, 0, 'frais', $cout);
                }
            }

            $decoupe->marquerAnnule($motif);
            $order->touch();   // sa carcasse restante, servie au terrain, remonte

            return $decoupe;
        });
    }

    private function retirerLeMorceau(CutProduct $morceau): void
    {
        [$nom, $rayon] = self::articleDeDecoupe($morceau->product_name, $morceau->calibre, $morceau->packaging, $morceau->destination);

        $this->retirerStrictement($nom, $morceau->product_type, $rayon, (float) $morceau->quantity_kg, (int) $morceau->quantity_pieces, (float) $morceau->unit_cost);
    }

    /** Défait une entrée en stock : quantité, pièces et valeur — ou refuse si une partie est déjà partie. */
    private function retirerStrictement(string $nom, string $type, string $rayon, float $kg, int $pieces, float $cout): void
    {
        $stock = FinishedProduct::where('product_name', $nom)->where('product_type', $type)
            ->where('storage_location', $rayon)->lockForUpdate()->first();
        $enStock = (float) ($stock?->current_quantity_kg ?? 0);

        if ($kg > $enStock + 0.001) {
            throw new \DomainException(__('« :a » est déjà parti en partie : :r kg en stock pour :q kg à retirer.', [
                'a' => $nom, 'r' => round($enStock, 1), 'q' => round($kg, 1),
            ]));
        }
        if (! $stock) {
            return;
        }

        $reste = max(0, $enStock - $kg);
        $stock->update([
            'current_quantity_kg'     => $reste,
            'current_quantity_pieces' => max(0, (int) $stock->current_quantity_pieces - $pieces),
            'unit_cost'               => $reste > 0.001
                ? round(max(0, ($enStock * (float) $stock->unit_cost - $kg * $cout) / $reste), 2)
                : $stock->unit_cost,
        ]);
    }

    /**
     * ANNULE UN ABATTAGE EXÉCUTÉ : les carcasses sortent du stock, les sujets
     * reviennent à leur lot, la facture à façon encore en brouillon tombe.
     * L'ordre redevient « planifié » : il se ressaisit, ou s'annule.
     *
     * Les sous-produits ESTIMÉS (calculés sur ces pesées) tombent aussi ; les
     * pesées réelles et les relevés CCP restent : ils ont bien eu lieu.
     */
    public function annulerAbattage(SlaughterOrder $order, string $motif): SlaughterOrder
    {
        return DB::transaction(function () use ($order, $motif) {
            $ordre = SlaughterOrder::lockForUpdate()->findOrFail($order->id);

            if ($refus = $ordre->refusDAnnulerLAbattage()) {
                throw new \DomainException($refus);
            }

            $resultat = $ordre->result ? SlaughterResult::verrouillerPourAnnuler($ordre->result->id)
                : throw new \DomainException(__('Le résultat de cet abattage est introuvable : retour impossible.'));

            if ($ordre->isFacon()) {
                $facture = $ordre->serviceSale;
                if ($facture && ! $facture->trashed() && $facture->status === 'brouillon') {
                    app(\App\Actions\Sale\CancelSale::class)->execute($facture, $motif);
                }
            } else {
                $kg = (float) $resultat->total_carcass_weight_kg;
                $this->retirerStrictement(
                    $this->carcassProductName($ordre), 'entier_frais', 'frais', $kg,
                    (int) $ordre->actual_quantity - (int) $resultat->condemned_count,
                    $kg > 0 ? $ordre->coutMatiere() / $kg : 0,
                );
            }

            if ($ordre->batch_id) {
                Batch::lockForUpdate()->findOrFail($ordre->batch_id)->reprendreDesSujets((int) $ordre->actual_quantity);
            }

            $ordre->byproducts()->where('method', 'estime')->get()->each->marquerAnnule($motif);
            $resultat->marquerAnnule($motif);

            $ordre->forceFill([
                'status' => 'planifie', 'actual_date' => null, 'actual_quantity' => null, 'total_live_weight_kg' => null,
                'executed_by' => null, 'material_cost' => null, 'service_fee' => null, 'service_sale_id' => null,
            ])->save();

            return $ordre;
        });
    }

    private function annulerLesTransformations(CuttingSession $decoupe): void
    {
        $envoyes = $decoupe->products->where('destination', 'transformation')->where('quantity_kg', '>', 0);
        if ($envoyes->isEmpty()) {
            return;
        }

        $lancees = Transformation::where('cutting_session_id', $decoupe->id)->lockForUpdate()->get();
        // Découpes d'avant le lien : reconnues à l'ordre et à l'instant de création.
        if ($lancees->isEmpty()) {
            $lancees = Transformation::where('slaughter_order_id', $decoupe->slaughter_order_id)
                ->whereIn('product_source', $envoyes->pluck('product_name'))
                ->whereBetween('created_at', [$decoupe->created_at->copy()->subSeconds(5), $decoupe->created_at->copy()->addSeconds(5)])
                ->lockForUpdate()->get();
        }

        if ($lancees->contains('status', 'termine')) {
            throw new \DomainException(__('Une transformation issue de cette découpe est déjà terminée : elle ne s’annule plus.'));
        }

        $lancees->each->update(['status' => 'annule']);
    }

    /**
     * RENDEMENT CARCASSE PAR FAMILLE D'ESPÈCES, chacune jugée sur SES bornes
     * (ButcheryNomenclature::carcassYieldForSpecies, celles du contrôle à
     * l'enregistrement d'un abattage).
     *
     * Le tableau de bord moyennait toutes les espèces puis jugeait ce chiffre
     * sur les bornes de la VOLAILLE (70 / 65 %) : des ovins à 48 %, normaux,
     * mettaient la tuile au rouge.
     *
     * @return array<string, array{label: string, avg: float, count: int, target_min: int, target_max: int, alert_min: int, status: string}>
     */
    private function rendementParFamille($results): array
    {
        return $results
            ->groupBy(fn ($r) => ButcheryNomenclature::familyFor($r->order?->batch?->species))
            ->map(function ($groupe) {
                $espece = $groupe->first()->order?->batch?->species;
                $bornes = ButcheryNomenclature::carcassYieldForSpecies($espece);
                $moyenne = $this->rendementCarcasse($groupe);

                return [
                    'label'      => __($espece?->family_label ?? 'Volaille'),
                    'avg'        => $moyenne,
                    'count'      => $groupe->count(),
                    'target_min' => $bornes['target_min'],
                    'target_max' => $bornes['target_max'],
                    'alert_min'  => $bornes['alert_min'],
                    'status'     => match (true) {
                        $moyenne >= $bornes['target_min'] => 'ok',
                        $moyenne >= $bornes['alert_min']  => 'attention',
                        default                           => 'alerte',
                    },
                ];
            })
            ->all();
    }

    /**
     * RENDEMENT CARCASSE D'UN ENSEMBLE D'ABATTAGES — Σ poids carcasse ÷ Σ poids
     * vif, en %. La définition de chaque abattage (carcasse ÷ vif), agrégée.
     *
     * L'écran moyennait les rendements de chaque abattage : un abattage de 10
     * sujets pesait autant qu'une bande de 2 000, et le « rendement moyen »
     * contredisait les poids vif et carcasse totaux affichés à côté de lui. La
     * règle que l'exploitation a fixée pour le couvoir — pondérer — vaut ici.
     */
    private function rendementCarcasse($results): float
    {
        // Seuls les abattages PESÉS vifs : sans poids vif, la carcasse gonflerait
        // le numérateur sans rien au dénominateur.
        $peses = $results->filter(fn ($r) => (float) ($r->order?->total_live_weight_kg ?? 0) > 0);
        $vif = (float) $peses->sum(fn ($r) => (float) $r->order->total_live_weight_kg);

        return $vif > 0
            ? round((float) $peses->sum('total_carcass_weight_kg') / $vif * 100, 1)
            : 0.0;
    }

    /**
     * KPI abattoir sur une période.
     */
    public function getKPI(int $days = 30): array
    {
        $from = now()->subDays($days);

        $results = SlaughterResult::where('execution_date', '>=', $from)->with('order.batch.species')->get();
        $orders = SlaughterOrder::where('status', 'termine')->where('actual_date', '>=', $from)->get();

        $totalSlaughtered = $orders->sum('actual_quantity');
        $totalLiveKg = $orders->sum('total_live_weight_kg');
        $totalCarcassKg = $results->sum('total_carcass_weight_kg');
        $totalCondemned = $results->sum('condemned_count');
        $avgYield = $this->rendementCarcasse($results);

        // Pertes de découpe et rendement de transformation : Σ kg ÷ Σ kg, comme
        // le rendement carcasse (voir rendementCarcasse).
        $cuttings = CuttingSession::where('session_date', '>=', $from)->get();
        $entreeDecoupe = (float) $cuttings->sum('total_input_kg');
        $avgCuttingLoss = $entreeDecoupe > 0 ? (float) $cuttings->sum('loss_kg') / $entreeDecoupe * 100 : 0;

        $transformations = Transformation::where('production_date', '>=', $from)->where('status', 'termine')->get();
        $entreeTransfo = (float) $transformations->sum('input_kg');
        $avgTransformYield = $entreeTransfo > 0 ? (float) $transformations->sum('output_kg') / $entreeTransfo * 100 : 0;

        return [
            'total_slaughtered'  => $totalSlaughtered,
            'total_live_kg'      => round($totalLiveKg, 1),
            'total_carcass_kg'   => round($totalCarcassKg, 1),
            'avg_yield'          => round($avgYield, 1),
            'yield_by_family'    => $this->rendementParFamille($results),
            'total_condemned'    => $totalCondemned,
            'condemnation_rate'  => $totalSlaughtered > 0 ? round(($totalCondemned / $totalSlaughtered) * 100, 2) : 0,
            'avg_cutting_loss'   => round($avgCuttingLoss, 1),
            'avg_transform_yield' => round($avgTransformYield, 1),
            'orders_count'       => $orders->count(),
        ];
    }
}
