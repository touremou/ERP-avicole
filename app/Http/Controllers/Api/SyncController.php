<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\Building;
use App\Models\Client;
use App\Models\Product;
use App\Models\Stock;
use App\Services\Sync\SyncService;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * API v1 — Synchronisation offline (porte d'entrée UNIQUE).
 *
 * push : reçoit la file d'outbox du terrain (opérations idempotentes à uuid)
 *        et renvoie un statut PAR opération — une opération invalide ne fait
 *        jamais échouer le lot (cf. docs/mobile/phase-0-spec.md §4.2).
 * pull : delta des données de référence depuis `since` (upserts + tombstones),
 *        borné à la ferme courante par FarmScope (middleware farm.api).
 */
class SyncController extends Controller
{
    /** Recouvrement du curseur de synchronisation (cf. pull()). */
    private const RECOUVREMENT_SECONDES = 60;

    /**
     * Colonnes exposées au terrain par entité (liste blanche stricte —
     * on ne sérialise JAMAIS un modèle entier vers l'extérieur).
     *
     * Clés : model, columns (liste blanche), gate (slug ou liste any-of),
     * scope (périmètre sur le modèle), append (attributs dérivés), with
     * (relations préchargées pour ces attributs), full (envoi INTÉGRAL du
     * périmètre, `since` ignoré — pour une liste de travail dont on sort sans
     * tombstone), finances (colonnes de MONTANT de la liste blanche, retirées
     * pour un profil qui ne voit pas l'argent — gate finances.voir),
     * toujours (statuts renvoyés à chaque synchro), precharge (méthode statique
     * du modèle qui calcule les attributs dérivés EN GROUPE), reduit (gate +
     * liste blanche plus courte pour un métier voisin).
     *
     * @var array<string, array{model: class-string, columns: array<int, string>}>
     */
    private const PULL_ENTITIES = [
        'batches' => [
            'model'   => Batch::class,
            'gate'    => 'elevage.L',
            'columns' => ['id', 'uuid', 'code', 'status', 'building_id', 'species_id', 'production_type_id',
                          'employee_id', 'initial_quantity', 'current_quantity', 'qty_dead', 'arrival_date', 'birth_date', 'updated_at'],
            // Attribut dérivé (calculé serveur) : le terrain ne peut pas
            // reproduire la règle d'éligibilité ponte (normes de souche, âge).
            // + le TAUX DE MORTALITÉ du serveur (Batch::mortality_rate) : le
            // terrain affichait « morts du transport / effectif », une troisième
            // définition — ni celle de la fiche, ni celle des rapports.
            // + l'EFFECTIF PONDEUR (Batch::effectifPondeur) : les poules d'un lot
            // de reproducteurs, sans ses coqs.
            // + le STADE calculé (Batch::current_phase), la FAMILLE de l'espèce
            // (formulaires adaptés) et les ALIMENTS du secteur du lot (liste de
            // la réception d'aliment — le champ restreint du bureau).
            // + TRACKS_MILK (Batch::tracksMilk) : la traite ne liste que les
            // lots laitiers — elle proposait des lots de volaille.
            // + ACCEPTE_ALIMENTATION_BRUTE / ACCEPTE_PATURAGE (herbivores,
            // ruminants) et le bilan d'ALIMENTATION NATURELLE sans montant
            // (Batch::alimentationNaturelleTerrain) pour la fiche du lot.
            'append'  => ['can_collect_eggs', 'mortality_rate', 'effectif_pondeur',
                          'current_phase', 'species_family', 'feed_phases', 'tracks_milk',
                          'accepte_alimentation_brute', 'accepte_paturage', 'alimentation_naturelle_terrain'],
            'with'    => ['species', 'productionType', 'breed'],
            // Ni les lots VIRTUELS de traçabilité (effectif initial nul, cf.
            // Batch::isVirtual) : aucun animal à soigner, nourrir ni pointer.
            // (Pas scopeLive : un lot qui passe « Annulé » doit encore
            // descendre, pour que le téléphone apprenne son nouveau statut.)
            'scope'   => 'reelsForSync',
            // Les lots ACTIFS redescendent à chaque fois : une poulette qui
            // atteint l'âge de ponte, un lot qui passe en finition ne changent
            // pas en base — le téléphone gardait l'état du jour de leur dernière
            // modification (pas de collecte proposée, stade figé).
            'toujours' => [Batch::STATUS_ACTIF],
            'precharge' => 'prechargerPourLeTerrain',
            // La RÉCEPTION D'ALIMENT impute un achat à un lot : le magasinier et
            // l'agent provenderie ont le droit de la saisir, sans module Élevage.
            // Leur téléphone recevait zéro lot — l'écran s'ouvrait sur une liste
            // vide. Ils reçoivent de quoi CHOISIR le lot, rien de son suivi.
            'reduit' => [
                'gate'      => ['provenderie.C', 'logistique.C'],
                'columns'   => ['id', 'uuid', 'code', 'status', 'species_id', 'production_type_id',
                                'initial_quantity', 'updated_at'],
                'append'    => ['feed_phases'],
                'precharge' => null,
            ],
        ],
        'buildings' => [
            'model'   => Building::class,
            'gate'    => 'elevage.L',
            'columns' => ['id', 'name', 'type', 'capacity', 'status', 'updated_at'],
            // Pas la zone virtuelle de traçabilité (Building::ZONE_VIRTUELLE).
            'scope'   => 'physical',
            // Jours de vide sanitaire restants (Building::refusDeMiseEnPlace) : le
            // terrain ne propose pas un bâtiment que le serveur refuserait.
            'append'  => ['sanitary_break_remaining_days'],
        ],
        'stocks' => [
            'model'   => Stock::class,
            'gate'    => 'logistique.L',
            'columns' => ['id', 'item_name', 'category', 'unit', 'current_quantity', 'alert_threshold', 'updated_at'],
        ],
        'clients' => [
            'model'   => Client::class,
            'gate'    => 'commerce.L',
            // price_list_id (M6) : le POS mobile re-tarife tout l'écran au
            // changement de client, hors réseau — l'AJAX web ne peut pas.
            //
            // credit_limit : depuis #237, le serveur OPPOSE le plafond aux
            // ventes venues du terrain — mais le terrain ne le recevait pas. Il
            // ne pouvait donc pas voir la règle qu'on lui applique : la vente
            // partait, la marchandise aussi, et le refus n'arrivait qu'à la
            // synchronisation suivante, définitif et sans recours. Le solde
            // descendait déjà ; il manquait la borne à laquelle le comparer.
            'columns' => ['id', 'client_id', 'name', 'category', 'price_list_id', 'phone',
                          'balance', 'credit_limit', 'status', 'updated_at'],
        ],
        // M5 — Couvoir : cycles d'incubation OUVERTS (mirage/éclosion se font
        // en salle). Les cycles clos ne servent plus au terrain.
        'incubations' => [
            'model'   => \App\Models\Incubation::class,
            'gate'    => 'production.L',
            'columns' => ['id', 'uuid', 'code_incubation', 'batch_id', 'incubator_id', 'start_date',
                          'hatch_date_expected', 'eggs_count', 'fertile_eggs', 'hatched_chicks',
                          'status', 'updated_at'],
            'scope'   => 'openForSync',
        ],
        // M5 — Sources d'énergie : relevé du compteur groupe lu sur place.
        'energy_sources' => [
            'model'   => \App\Models\EnergySource::class,
            'gate'    => 'ressources.L',
            'columns' => ['id', 'name', 'type', 'fuel_type', 'current_fuel_level', 'status', 'updated_at'],
            'scope'   => 'activeForSync',
        ],
        // M4 — Machines du moulin : lancer un OP au terrain exige de choisir
        // la (les) machine(s) et de connaître leur état.
        'mill_machines' => [
            'model'   => \App\Models\MillMachine::class,
            'gate'    => 'provenderie.L',
            'columns' => ['id', 'name', 'type', 'capacity_per_hour', 'status', 'updated_at'],
        ],
        // M4/M6 — Employés actifs : superviseur d'un OP, et grille de présence.
        // Colonnes strictement nominatives : ni salaire, ni contrat, ni contact
        // d'urgence ne descendent sur un téléphone de terrain.
        // Gate any-of : qui pointe la présence (rh.C) ou affecte une tâche
        // (planning.C) doit recevoir la liste, même sans lecture RH (rh.L).
        'employees' => [
            'model'   => \App\Models\Employee::class,
            'gate'    => ['provenderie.L', 'elevage.L', 'rh.L', 'rh.C', 'planning.C'],
            // `department` : le terrain peut désormais AFFECTER une tâche
            // (task.dispatch), et le serveur refuse une affectation hors du
            // service concerné. Sans cette colonne, l'écran ne pourrait pas le
            // dire avant l'envoi — le refus n'arriverait qu'à la synchro, comme
            // pour le délai avant récolte avant qu'on ne le descende.
            'columns' => ['id', 'employee_id', 'first_name', 'last_name', 'job_title', 'department', 'status', 'updated_at'],
            'scope'   => 'activeForSync',
        ],
        // M2 — CRÉANCES OUVERTES : ventes non soldées des 90 derniers jours, pour
        // que le livreur puisse encaisser et traiter un retour chez le client
        // sans réseau. Le reste dû est recalculé serveur au push (le montant
        // local n'est qu'un guide de saisie).
        'sales' => [
            'model'   => \App\Models\Sale::class,
            'gate'    => 'commerce.L',
            'columns' => ['id', 'uuid', 'reference', 'client_id', 'sale_date', 'status',
                          'total_amount', 'paid_amount', 'payment_status', 'updated_at'],
            'scope'   => 'openReceivablesForSync',
        ],
        'sale_items' => [
            'model'   => \App\Models\SaleItem::class,
            'gate'    => 'commerce.L',
            'columns' => ['id', 'sale_id', 'product_name', 'product_type', 'quantity', 'unit',
                          'unit_price', 'total', 'updated_at'],
            'scope'   => 'forOpenReceivablesSync',
        ],
        // Citernes / sources d'eau : pour le ravitaillement terrain hors-ligne.
        // Gate any-of : qui peut ravitailler (C) doit recevoir les citernes,
        // même sans lecture explicite (L).
        'water_sources' => [
            'model'   => \App\Models\WaterSource::class,
            'gate'    => ['ressources.L', 'ressources.C'],
            'columns' => ['id', 'name', 'type', 'capacity_liters', 'current_level_liters',
                          'current_level_percent', 'is_active', 'updated_at'],
        ],
        'products' => [
            'model'   => Product::class,
            'gate'    => 'commerce.L',
            'columns' => ['id', 'name', 'sku', 'product_type', 'unit', 'base_price',
                          'stock_id', 'is_favorite', 'is_active', 'updated_at'],
            // available_quantity (M6) : le stock vendable, pour clamper le
            // panier au terrain. Descendu ICI et pas via `stocks` — un vendeur a
            // commerce.L sans forcément logistique.L, il ne recevrait rien.
            // null = article non suivi en stock (vendable librement).
            'append'  => ['available_quantity'],
            'with'    => ['stock'],
        ],
        // M6 — Tarifs par palier client (détail / demi-gros / grossiste). Le web
        // les résout par AJAX (sales.catalog-prices) ; au terrain il faut la
        // table pour appliquer la même cascade hors réseau.
        'sale_price_lists' => [
            'model'   => \App\Models\SalePriceList::class,
            'gate'    => 'commerce.L',
            'columns' => ['id', 'name', 'is_default', 'updated_at'],
        ],
        'sale_price_list_items' => [
            'model'   => \App\Models\SalePriceListItem::class,
            'gate'    => 'commerce.L',
            'columns' => ['id', 'sale_price_list_id', 'product_id', 'product_type', 'unit_price', 'updated_at'],
            'scope'   => 'forFarmSync',
        ],
        // M6 — Congés validés courants : le pointage mobile ne doit pas déclarer
        // présent un employé en congé (parité avec le pré-remplissage web).
        // Aucun motif ne descend : ni type, ni raison, ni validateur.
        'employee_leaves' => [
            'model'   => \App\Models\EmployeeLeave::class,
            // planning.C : l'affectation d'une tâche refuse un agent en congé.
            'gate'    => ['rh.L', 'rh.C', 'planning.C'],
            'columns' => ['id', 'employee_id', 'start_date', 'end_date', 'status', 'updated_at'],
            'scope'   => 'currentForSync',
        ],
        // Référentiel global (non borné ferme) : permet au client de savoir
        // quel lot est en ponte (tâche « collecte d'œufs ») sans dupliquer la
        // taxonomie. Table petite et stable.
        // Taxonomie animale — souches / races paramétrées par l'administrateur.
        // Le terrain crée un lot hors ligne : il lui faut la liste à jour. Petite
        // table globale, sans corbeille : envoyée en entier à chaque synchro.
        'animal_breeds' => [
            'model'   => \App\Models\AnimalBreed::class,
            'gate'    => ['elevage.L', 'elevage.C'],
            'columns' => ['id', 'species_id', 'name', 'is_active', 'updated_at'],
            'full'    => true,
        ],
        'production_types' => [
            'model'   => \App\Models\ProductionType::class,
            'columns' => ['id', 'slug', 'name_fr', 'species_id', 'updated_at'],
            // La famille de l'espèce : le terrain en déduit, comme le web, si
            // les sujets arrivent à un jour (naissance = arrivée) ou non.
            // + UTILISABLE (type ET espèce actifs) et le NOM de l'espèce : la
            // mise en lot ne propose que les espèces activées, regroupées par
            // espèce — comme au bureau. Tous les types descendent (la fiche
            // d'un lot existant affiche le sien) ; `full`, car activer une
            // espèce ne touche pas la date de ses types.
            'with'    => ['species'],
            // + BUILDING_TYPES : les bâtiments qui l'accueillent
            // (Species::buildingIsCompatible).
            'append'  => ['species_family', 'utilisable', 'species_name', 'building_types'],
            'full'    => true,
        ],
        // ── Phase 3 : cultures, abattoir, provenderie ──
        'plots' => [
            'model'   => \App\Models\Plot::class,
            // elevage.C : « herbe coupée sur la parcelle X » (alimentation brute).
            // Colonnes d'identification seulement.
            'gate'    => ['cultures.L', 'elevage.C'],
            'columns' => ['id', 'code', 'name', 'status', 'area_ha', 'updated_at'],
        ],
        'crop_cycles' => [
            'model'   => \App\Models\CropCycle::class,
            'gate'    => 'cultures.L',
            'columns' => ['id', 'uuid', 'plot_id', 'code', 'crop_name', 'variety', 'status',
                          'employee_id', 'planting_date', 'area_used_ha', 'updated_at'],
            // DÉLAI AVANT RÉCOLTE : le serveur refuse DÉFINITIVEMENT une récolte
            // sous délai (résidus). Sans cette information au terrain, le refus
            // n'arrivait qu'à la synchronisation — après la récolte.
            'append'  => ['harvest_blocked_until'],
        ],
        'slaughter_orders' => [
            'model'   => \App\Models\SlaughterOrder::class,
            'gate'    => 'abattoir.L',
            'columns' => ['id', 'order_number', 'batch_id', 'planned_date', 'planned_quantity',
                          'status', 'closed_at', 'requested_by', 'executed_by', 'updated_at'],
            // Morceaux de découpe de l'ESPÈCE abattue (recette active, sinon
            // nomenclature) : l'écran terrain proposait les morceaux de volaille
            // — ailes et cuisses — pour un ordre d'ovins.
            // + BLOCAGE (SlaughterOrder::blocage : lot inactif, quarantaine,
            // délai d'attente) — renvoyé chaque jour pour un ordre planifié,
            // le délai d'attente se lève à la date sans que l'ordre change.
            // + PRESENTATIONS et BYPRODUCT_TYPES de l'espèce : le terrain
            // proposait PAC/effilé et les plumes pour un ordre d'ovins.
            // + CARCASSE_A_DECOUPER : la découpe ne liste plus un ordre déjà
            // entièrement découpé (SlaughterOrder::carcasseADecouper).
            'append'  => ['cuts', 'blocage', 'blocage_jusquau', 'presentations', 'byproduct_types', 'carcasse_a_decouper'],
            'with'    => ['batch.species', 'result'],
            'toujours' => ['planifie'],
            'precharge' => 'prechargerPourLeTerrain',
        ],
        'formulas' => [
            'model'   => \App\Models\Formula::class,
            'gate'    => 'provenderie.L',
            'columns' => ['id', 'name', 'code', 'target_type', 'is_active', 'updated_at'],
        ],
        // Éleveurs livreurs pour la réception du vif (CCP 1) — pas de
        // données financières ni de coordonnées complètes. Référentiel
        // partagé : accessible à qui lit un module qui l'utilise (arrivée de
        // lot, réception abattoir, achats aliment, commerce).
        'providers' => [
            'model'   => \App\Models\Provider::class,
            'gate'    => ['annuaire.L', 'elevage.L', 'abattoir.L', 'provenderie.L', 'commerce.L'],
            'columns' => ['id', 'name', 'type', 'status', 'updated_at'],
        ],
        // Pas de SoftDeletes sur mill_productions/formulas : jamais de
        // tombstones — un OP annulé reste visible avec son statut « Annulé ».
        'mill_productions' => [
            'model'   => \App\Models\MillProduction::class,
            'gate'    => 'provenderie.L',
            'columns' => ['id', 'batch_number', 'formula_id', 'quantity_produced', 'status',
                          'operator_id', 'supervisor_id', 'started_at', 'updated_at'],
            // + BLOCAGE DE CLÔTURE (machine en panne, MillProduction::blocageDeCloture),
            // renvoyé à chaque synchro pour un OP ouvert : la panne ou la
            // réparation d'une machine ne change pas la date de l'OP.
            'append'  => ['blocage_de_cloture'],
            'with'    => ['machines'],
            'toujours' => ['Planifié', 'En cours'],
        ],
        // T2 — Lots en conservation OUVERTS : le contrôle périodique se fait au
        // magasin, balance en main. On descend aussi l'objectif de prix et
        // l'échéance : le contrôleur doit savoir ce qu'il cherche à décider.
        'stored_lots' => [
            'model'   => \App\Models\StoredLot::class,
            'gate'    => ['logistique.L', 'logistique.C'],
            'columns' => ['id', 'uuid', 'stock_id', 'label', 'quantity_initial', 'quantity_current',
                          'unit', 'unit_cost', 'target_unit_price', 'last_market_price',
                          'opened_at', 'hold_until', 'check_interval_days', 'status', 'updated_at'],
            // Coût de revient et prix : à qui voit l'argent. Sans eux, l'écran de
            // contrôle n'affiche ni marge ni objectif — il pèse et relève le cours.
            'finances' => ['unit_cost', 'target_unit_price', 'last_market_price'],
            'scope'   => 'open',
            // Un lot vendu ou détruit quitte le périmètre SANS tombstone (il
            // change juste de statut) : sans envoi intégral, il resterait dans la
            // liste de contrôle du terrain, qui pèserait un lot qui n'existe plus.
            'full'    => true,
        ],
        // T1 — Recettes de transformation végétale : le séchoir a besoin du
        // rendement de référence pour que l'opérateur voie tout de suite si sa
        // sortie est plausible (même jauge que la découpe d'abattoir).
        'crop_recipes' => [
            'model'   => \App\Models\CropRecipe::class,
            'gate'    => 'cultures.L',
            'columns' => ['id', 'code', 'name', 'transformation_type', 'output_product',
                          'output_unit', 'expected_yield_percent', 'shelf_life_days',
                          'is_active', 'updated_at'],
            'scope'   => 'active',
            // + INTRANTS : le terrain ne propose que les recettes de la culture
            // récoltée (CropRecipe::convientA) — « Gari » pour du maïs.
            'append'  => ['intrants'],
            'with'    => ['items'],
        ],
        // T1 — Récoltes EN ATTENTE DE TRANSFORMATION : la liste de travail de
        // l'atelier. Choisir la récolte donne la traçabilité au lot ET le coût
        // matière ; sans elle, le terrain devrait ressaisir les deux.
        'pending_harvests' => [
            'model'   => \App\Models\Harvest::class,
            'gate'    => 'cultures.L',
            'columns' => ['id', 'uuid', 'crop_cycle_id', 'harvest_date', 'quantity', 'unit',
                          'net_weight_kg', 'quality', 'destination', 'stock_item_name', 'updated_at'],
            'scope'   => 'awaitingTransformationForSync',
            // ENVOI INTÉGRAL : une récolte transformée quitte ce périmètre SANS
            // tombstone (elle n'est pas supprimée, juste plus « en attente »).
            // Un delta la laisserait dans la liste de travail de l'atelier et
            // l'opérateur engagerait deux fois la même matière. Le client
            // remplace donc la liste entière à chaque pull — d'où l'envoi
            // complet, borné par la fenêtre de 60 jours du scope.
            'full'    => true,
        ],
        // Catalogue agronomique des cultures (espèces) — référentiel GLOBAL
        // (non cloisonné par ferme), pour proposer la liste des cultures au
        // pointage de semis mobile (parité avec le datalist du formulaire web).
        'crop_species' => [
            'model'   => \App\Models\CropSpecies::class,
            'gate'    => 'cultures.L',
            // Matériel de plantation : le mobile adapte le même libellé que le
            // web (« Nombre de rejets » pour un ananas). Sans ces colonnes,
            // l'écran de semis resterait bloqué sur « semence en kg » — une
            // divergence entre les deux supports pour la même culture.
            'columns' => ['id', 'name', 'local_name', 'type',
                'planting_material', 'planting_unit', 'planting_density',
                // Poids moyen de l'unité récoltée : au champ, le technicien COMPTE
                // des fruits. L'application peut alors proposer le poids net, que
                // T1 exige pour valoriser une récolte conservée — sinon le champ
                // reste vide et la matière n'a pas de valeur.
                'avg_unit_weight_kg', 'harvest_unit_label',
                // Culture désactivée du catalogue : le semis du bureau ne la
                // propose plus (CropSpecies::active()) — le terrain non plus.
                'is_active', 'updated_at'],
        ],
    ];

    public function push(Request $request, SyncService $sync): JsonResponse
    {
        $validated = $request->validate([
            'operations'            => 'required|array|min:1|max:100',
            'operations.*.op_uuid'  => 'required|uuid',
            'operations.*.type'     => 'required|string|max:50',
            'operations.*.payload'  => 'required|array',
        ]);

        $results = [];

        foreach ($validated['operations'] as $operation) {
            try {
                $result = $sync->handle($operation['type'], $operation['payload']);
            } catch (\Illuminate\Validation\ValidationException $e) {
                // Règle métier violée au plus profond de l'Action (ex. stock
                // aliment insuffisant, capacité bâtiment) : refus NON REJOUABLE.
                // Sans ce catch dédié, l'op tomberait en 'error' générique et le
                // terrain la retenterait indéfiniment — ici elle sort de la file
                // vers le bac « À corriger » avec le motif exact.
                $result = [
                    'status'  => 'conflict',
                    'message' => $e->getMessage(),
                    'errors'  => $e->errors(),
                ];
            } catch (\Throwable $e) {
                // Une opération ne doit JAMAIS faire échouer le lot : on logue
                // et on renvoie un statut d'erreur ciblé au client (retenté).
                Log::error("Sync push: échec op {$operation['op_uuid']} ({$operation['type']}) : {$e->getMessage()}", [
                    'exception' => $e,
                ]);

                $result = ['status' => 'error', 'message' => __('Erreur interne lors de la réconciliation.')];
            }

            $results[] = array_merge(['op_uuid' => $operation['op_uuid']], $result);
        }

        return response()->json([
            'server_time' => now()->toIso8601String(),
            'results'     => $results,
        ]);
    }

    public function pull(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'since' => 'nullable|date',
        ]);

        /*
         * LE CURSEUR SE PREND AVANT DE LIRE, ET SE RECOUVRE.
         *
         * L'heure rendue au téléphone (son prochain `since`) était prise APRÈS
         * les requêtes. Tout ce qui s'enregistrait pendant la lecture portait
         * une date antérieure au curseur sans figurer dans la réponse : le
         * téléphone ne le recevait jamais, jusqu'à la modification suivante.
         * Même trou à la seconde près (`updated_at` n'a pas de fraction) et pour
         * une transaction longue, datée au début mais visible à la fin.
         *
         * On relit donc la dernière minute : un enregistrement reçu deux fois
         * s'écrase à l'identique, un enregistrement manqué ne se voit pas.
         */
        $curseur = now();
        $since = isset($validated['since'])
            ? Carbon::parse($validated['since'])->subSeconds(self::RECOUVREMENT_SECONDES)
            : null;

        $entities = [];
        // Ce que ce compte a le droit de recevoir, entité par entité.
        $perimetre = ['finances' => Gate::allows('finances.voir')];

        foreach (self::PULL_ENTITIES as $key => $config) {
            // Cloisonnement RBAC : on ne descend au terrain QUE les référentiels
            // des modules que l'utilisateur a le droit de lire (L). Un vendeur ne
            // reçoit ainsi ni les lots (élevage) ni les formules (provenderie)…
            // 'gate' peut être un slug ou une liste (accès si l'un au moins passe).
            if (isset($config['gate'])) {
                $autorise = fn (array $portes) => collect($portes)->contains(fn ($porte) => Gate::allows($porte));
                $allowed = $autorise((array) $config['gate']);

                // Version RÉDUITE pour un métier voisin (cf. `reduit`) : le strict
                // nécessaire à SA saisie, pas le référentiel de l'autre module.
                if (! $allowed && ! empty($config['reduit']) && $autorise((array) $config['reduit']['gate'])) {
                    $config = array_merge($config, $config['reduit']);
                    $allowed = true;
                    $perimetre[$key] = 'reduit';
                }
                $perimetre[$key] ??= $allowed;

                if (! $allowed) {
                    // `forbidden` : le téléphone PURGE son miroir. Une liste vide
                    // ne suffisait pas — un droit retiré laissait hors ligne les
                    // clients ou les coûts téléchargés avant.
                    $entities[$key] = ['upserts' => [], 'deletes' => [], 'forbidden' => true];
                    continue;
                }
            }

            // Montants de la liste blanche : retirés pour qui ne voit pas l'argent.
            if (! empty($config['finances']) && Gate::denies('finances.voir')) {
                $config['columns'] = array_values(array_diff($config['columns'], $config['finances']));
            }

            /** @var class-string<\Illuminate\Database\Eloquent\Model> $model */
            $model = $config['model'];

            // Upserts : enregistrements (de la ferme courante — FarmScope actif)
            // créés/modifiés depuis `since`. Bootstrap complet si since absent.
            // `full` : listes de travail dont on sort sans tombstone — on renvoie
            // tout le périmètre courant, le client remplace intégralement.
            $useDelta = $since !== null && empty($config['full']);

            // `toujours` : statut(s) dont les enregistrements sont renvoyés à
            // CHAQUE synchronisation, même inchangés — leurs attributs dérivés
            // dépendent de la date (l'âge d'un lot fait sa ponte et son stade)
            // et `updated_at` ne bouge pas quand un jour passe.
            $toujours = $config['toujours'] ?? null;
            $query = $model::query()
                ->when($useDelta, fn ($q) => $q->where(fn ($w) => $w->where('updated_at', '>', $since)
                    ->when($toujours, fn ($t) => $t->orWhereIn('status', (array) $toujours))))
                ->orderBy('id');

            // Périmètre optionnel : certains référentiels seraient trop lourds
            // (ou hors sujet) descendus en entier — ex. seules les ventes NON
            // SOLDÉES récentes intéressent l'encaissement terrain. Le scope vit
            // sur le modèle, jamais dans le contrôleur.
            if (! empty($config['scope'])) {
                $query->{$config['scope']}();
            }

            // Relation(s) préchargée(s) : un attribut dérivé qui traverse une
            // relation (ex. products.available_quantity → stock) ferait sinon
            // une requête PAR enregistrement.
            if (! empty($config['with'])) {
                $query->with($config['with']);
            }

            if (! empty($config['append'])) {
                // Attribut(s) dérivé(s) : on hydrate le modèle complet (la règle
                // peut dépendre de colonnes hors liste blanche), puis on ne
                // sérialise que la liste blanche + les attributs calculés.
                $records = $query->get();
                if (! empty($config['precharge'])) {
                    $model::{$config['precharge']}($records);
                }

                $upserts = $records->map(function ($record) use ($config) {
                    $row = [];
                    foreach ($config['columns'] as $column) {
                        $row[$column] = $record->getAttribute($column);
                    }
                    foreach ($config['append'] as $attribute) {
                        // camelCase → méthode (can_collect_eggs → canCollectEggs).
                        $method = \Illuminate\Support\Str::camel($attribute);
                        $row[$attribute] = method_exists($record, $method)
                            ? $record->{$method}()
                            : $record->getAttribute($attribute);
                    }

                    return $row;
                });
            } else {
                $upserts = $query->get($config['columns']);
            }

            // Tombstones : ids soft-supprimés depuis `since`, pour purger le
            // miroir local. Entités sans SoftDeletes → liste vide.
            $deletes = [];
            if (in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
                $deletes = $model::onlyTrashed()
                    ->when($since, fn ($q) => $q->where('deleted_at', '>', $since))
                    ->orderBy('id')
                    ->pluck('id');
            }

            $entities[$key] = [
                'upserts' => $upserts,
                'deletes' => $deletes,
            ];
        }

        return response()->json([
            'server_time' => $curseur->toIso8601String(),
            // Un droit ACCORDÉ ouvre une entité dont les enregistrements, plus
            // anciens que `since`, ne descendraient jamais : le téléphone voit
            // l'empreinte changer et repart d'un chargement complet.
            'perimetre'   => md5(json_encode($perimetre)),
            'entities'    => $entities,
        ]);
    }
}
