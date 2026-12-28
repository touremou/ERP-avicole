<?php

namespace App\Http\Controllers;

use App\Models\Batch;
use App\Models\DailyCheck;
use App\Models\Stock;
use App\Actions\DailyCheck\RecordDailyCheck;
use App\Actions\DailyCheck\SyncManureCollection;
use App\Http\Requests\DailyCheck\StoreDailyCheckRequest;
use App\Http\Requests\DailyCheck\UpdateDailyCheckRequest;
use App\Services\StockIntegrationService;
use App\Services\UnitConverter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Controller des pointages journaliers.
 *
 * Bugs corrigés :
 * - S-10 : suppression du try/catch PDO (le faux mode offline)
 * - B-13 : l'Action utilise updateOrCreate avec UNIQUE index garanti (Phase 1)
 * - S-11 : lockForUpdate géré par DailyCheck::booted() (Phase 2)
 */
class DailyCheckController extends Controller
{
    /**
     * Liste des pointages.
     */
    public function index(): View
    {
        if (Gate::denies('elevage.L')) {
            abort(403, 'Accès restreint.');
        }

        $dailyChecks = DailyCheck::with('batch.building')
            ->latest('check_date')
            ->paginate((int) setting('general.items_per_page', 20));

        return view('daily-checks.index', compact('dailyChecks'));
    }

    /**
     * Formulaire de création d'un pointage.
     */
    public function create(Request $request): View|RedirectResponse
    {
        if (Gate::denies('elevage.C')) {
            return back()->with('error', 'Action non autorisée.');
        }
        $batchId = $request->query('batch_id');

        if (! $batchId) {
            return redirect()->route('batches.index')
                ->with('error', 'Aucun lot spécifié.');
        }

        $batch = Batch::with(['building', 'protocol.steps'])->findOrFail($batchId);

        // Le jour à pointer : aujourd'hui, ou un jour oublié (?date=…).
        $jour = rescue(fn () => \Carbon\Carbon::parse($request->query('date', 'today'))->startOfDay(), today(), false);
        $jour = $jour->gt(today()) ? today() : $jour;

        // Déjà pointé CE JOUR-LÀ : on rectifie sa fiche (édition) au lieu d'en
        // ouvrir une seconde, refusée à l'envoi — comme la traite. Le jour
        // manqué le plus récent reste proposé : une première version renvoyait
        // toujours à la fiche du jour, et la veille ne se rattrapait plus.
        $dejaPointe = \App\Models\DailyCheck::where('batch_id', $batch->id)->whereDate('check_date', $jour)->first();
        if ($dejaPointe && Gate::allows('elevage.M')) {
            return redirect()->route('daily-checks.edit', $dejaPointe)
                ->with('info', __('Ce lot est déjà pointé le :date : corrigez cette fiche.', ['date' => $jour->format('d/m/Y')]));
        }

        // Préparation des phases aliment et stocks disponibles, selon le
        // secteur du lot (cf. Batch::feedSector()/feedPhases()).
        $phases = $batch->feedPhases();

        $stockData = [];
        foreach ($phases as $phase) {
            // 1. Recherche par la nouvelle clé stricte
            $item = Stock::where('feed_type', $phase)
                ->where('category', Stock::CAT_CONSO)
                ->first();
                
            // 2. Conversion automatique en KG
            if ($item) {
                $stockData[$phase] = UnitConverter::toStockBase(
                    (float) $item->current_quantity,
                    $item->unit,
                    Stock::CAT_CONSO,
                    $item->metadata['bag_weight'] ?? null
                );
            } else {
                $stockData[$phase] = 0;
            }
        }

        // Pré-remplissage météo : priorité au relevé du jour de la ferme (rempli
        // par weather:fetch) ; sinon repli sur une récupération live mise en
        // cache. Sert à fiabiliser le THI (BatchAdvisorService::environment).
        $weather = $this->suggestedWeather($batch);

        // Dose recommandée du jour : barème de la souche interpolé à la semaine
        // d'âge puis ajusté à l'environnement (chaleur/saison), identique à la
        // « Recommandation du jour » de la fiche lot. Source unique de vérité
        // (BatchAdvisorService) au lieu d'une moyenne glissante approximative.
        $advisor = new \App\Services\BatchAdvisorService();
        $recommendation = $advisor->recommendation($batch);
        $suggestedFeed  = $recommendation['total']['feed_kg'] ?? null;

        // Dose d'eau recommandée du jour : même barème de souche interpolé à
        // l'âge puis ajusté à l'environnement (chaleur → soif majorée). C'est
        // le pendant hydrique de $suggestedFeed, pour pré-remplir le champ Eau.
        $suggestedWater = $recommendation['total']['water_l'] ?? null;

        // Température CAPTEUR du bâtiment (IoT) : min/max des relevés du jour
        // en zone tampon. Prioritaire sur la météo régionale quand un capteur
        // équipe le bâtiment — la source est tracée (temp_source = iot).
        $iotTemp = $this->iotTemperature($batch);

        // Solde d'infirmerie courant : affiché dans le bloc Soins & Mouvements
        // (ces sujets sont hors effectif sain — cheptel réel = effectif + solde).
        $infirmaryCount = $batch->infirmary_count;

        return view('daily-checks.create', compact('jour', 'batch', 'stockData', 'phases', 'weather', 'suggestedFeed', 'suggestedWater', 'iotTemp', 'infirmaryCount'));
    }

    /**
     * Météo suggérée pour pré-remplir le pointage (temp min/max + humidité).
     *
     * @return array{temp_min: ?float, temp_max: ?float, humidity: ?float, label: ?string}|null
     */
    private function suggestedWeather(Batch $batch): ?array
    {
        $farmId = $batch->farm_id ?? session('current_farm_id') ?? \App\Models\Farm::defaultId();

        // 1. Relevé agronomique du jour déjà en base (aucun appel réseau).
        $reading = \App\Models\WeatherReading::where('farm_id', $farmId)
            ->whereDate('reading_date', now()->toDateString())
            ->latest('id')
            ->first();

        if ($reading) {
            return [
                'temp_min' => $reading->temperature_min !== null ? (float) $reading->temperature_min : null,
                'temp_max' => $reading->temperature_max !== null ? (float) $reading->temperature_max : null,
                'humidity' => $reading->humidity_pct !== null ? (float) $reading->humidity_pct : null,
                'label'    => 'relevé du jour',
            ];
        }

        // 2. Repli live (mis en cache 1 h) — jamais bloquant pour le formulaire.
        $farm = $farmId ? \App\Models\Farm::find($farmId) : null;
        if (! $farm) {
            return null;
        }

        $live = app(\App\Services\WeatherService::class)->currentForFarm($farm);

        return $live ? array_merge($live, ['label' => $live['label'] ?? 'météo du jour']) : null;
    }

    /**
     * Température IoT du jour pour le bâtiment du lot : min/max des relevés
     * capteur en zone tampon (telemetry_logs), avec l'identité du capteur.
     *
     * Retourne null si AUCUN capteur n'est enrôlé pour le bâtiment (rien à
     * afficher). Si un capteur est enrôlé mais sans relevé aujourd'hui :
     * count = 0 — la vue affiche l'état « aucun relevé » plutôt que rien
     * (l'opérateur sait que le canal IoT existe).
     *
     * @return array{temp_min: ?float, temp_max: ?float, sensor: string, count: int}|null
     */
    private function iotTemperature(Batch $batch): ?array
    {
        if (! $batch->building_id) {
            return null;
        }

        $sensor = \App\Models\TelemetrySensor::where('building_id', $batch->building_id)
            ->where('is_active', true)
            ->first();

        if (! $sensor) {
            return null; // pas de capteur enrôlé : le canal IoT n'existe pas ici
        }

        $today = \App\Models\TelemetryLog::where('building_id', $batch->building_id)
            ->where('metric', 'temperature')
            ->whereDate('recorded_at', now()->toDateString())
            ->selectRaw('MIN(value) as tmin, MAX(value) as tmax, COUNT(*) as n')
            ->first();

        return [
            'temp_min' => $today?->n ? (float) $today->tmin : null,
            'temp_max' => $today?->n ? (float) $today->tmax : null,
            'sensor'   => $sensor->label ?: $sensor->sensor_id,
            'count'    => (int) ($today->n ?? 0),
        ];
    }

    /**
     * Enregistrement d'un pointage.
     *
     * La logique métier (stock aliment, updateOrCreate, compensation) est dans RecordDailyCheck.
     * L'impact sur current_quantity est dans DailyCheck::booted().
     */
    public function store(StoreDailyCheckRequest $request, RecordDailyCheck $action): RedirectResponse
    {
        if (Gate::denies('elevage.C')) {
            return back()->with('error', 'Action non autorisée.');
        }

        // ── Traçabilité de la SOURCE de température (IoT vs manuel) ──
        // Le champ temp_source vient du formulaire ('iot' si l'opérateur a
        // appliqué la valeur capteur sans la retoucher, 'manuel' sinon).
        // temp_recorded_by = capteur OU nom de l'opérateur.
        $validated = $request->validated();
        $calibrationWarning = null;

        if (($validated['temp_min'] ?? null) !== null || ($validated['temp_max'] ?? null) !== null) {
            $source = $validated['temp_source'] ?? 'manuel';
            $validated['temp_source']      = $source;
            $validated['temp_recorded_by'] = $source === 'iot'
                ? ($validated['temp_recorded_by'] ?? 'capteur')
                : (\Illuminate\Support\Facades\Auth::user()?->name ?? 'Opérateur');

            // Règle de conflit : la saisie MANUELLE prime, mais un écart
            // significatif avec le capteur du jour signale une calibration à
            // vérifier (non bloquant).
            if ($source === 'manuel') {
                $batch = Batch::find($validated['batch_id'] ?? null);
                $iot   = $batch ? $this->iotTemperature($batch) : null;
                $manualMax = (float) ($validated['temp_max'] ?? $validated['temp_min']);
                if ($iot && abs($manualMax - $iot['temp_max']) > (float) setting('telemetry.calibration_gap_c', 2)) {
                    $calibrationWarning = 'Écart de ' . number_format(abs($manualMax - $iot['temp_max']), 1)
                        . ' °C entre la saisie manuelle et le capteur ' . $iot['sensor']
                        . ' — vérifier la calibration (saisie manuelle conservée).';
                }
            }
        }

        $check = $action->execute($validated);

        if ($calibrationWarning) {
            session()->flash('warning', $calibrationWarning);
        }

        // Save species-specific extension if applicable
        if ($check->batch->isGmqTracked() || $check->batch->isAquaculture()) {
            $extData = [];

            if ($check->batch->isGmqTracked()) {
                $extData = array_merge($extData, [
                    'qty_born'     => $request->integer('ext_qty_born', 0),
                    'qty_weaned'   => $request->integer('ext_qty_weaned', 0),
                    'milk_liters'  => $request->input('ext_milk_liters'),
                    'milk_fat_pct' => $request->input('ext_milk_fat_pct'),
                ]);
            }

            if ($check->batch->isAquaculture()) {
                $extData = array_merge($extData, [
                    'water_temp'        => $request->input('ext_water_temp'),
                    'water_ph'          => $request->input('ext_water_ph'),
                    'water_o2_ppm'      => $request->input('ext_water_o2_ppm'),
                    'water_ammonia_ppm' => $request->input('ext_water_ammonia_ppm'),
                    'biomass_kg'        => $request->input('ext_biomass_kg'),
                    'survival_rate'     => $request->input('ext_survival_rate'),
                ]);
            }

            if (!empty(array_filter($extData, fn($v) => $v !== null))) {
                \App\Models\DailyCheckExtension::updateOrCreate(
                    ['daily_check_id' => $check->id],
                    $extData
                );
            }
        }

        return redirect()->route('batches.show', $check->batch_id)
            ->with('success', 'Pointage enregistré et stock mis à jour.');
    }

    /**
     * Formulaire d'édition.
     */
    public function edit(DailyCheck $daily_check): View|RedirectResponse
    {
        if (Gate::denies('elevage.M')) {
            return back()->with('error', 'Modification interdite.');
        }

        $check = $daily_check->load(['batch.species', 'extension']);

        // Lot actif, ou soldé pour un profil autorisé (Batch::motifRefusCorrection).
        if ($motif = $check->batch->motifRefusCorrection()) {
            return redirect()->route('batches.show', $check->batch_id)->with('error', $motif);
        }

        // PRÉPARATION DES STOCKS POUR LA VUE (Évite les requêtes DB dans le Blade)
        $phases = $check->batch->feedPhases();

        $stockData = [];
        foreach ($phases as $phase) {
            $item = Stock::where('feed_type', $phase) // Utilisation propre de la façade importée
                ->where('category', Stock::CAT_CONSO)
                ->first();
                
            if ($item) {
                $stockData[$phase] = UnitConverter::toStockBase(
                    (float) $item->current_quantity,
                    $item->unit,
                    Stock::CAT_CONSO,
                    $item->metadata['bag_weight'] ?? null
                );
            } else {
                $stockData[$phase] = 0;
            }
        }

        // Solde d'infirmerie SANS ce pointage : c'est le disponible réel pour
        // les sorties (rétablis/morts) que l'opérateur peut ressaisir ici.
        $infirmaryCount = $check->batch->infirmaryCountExcluding($check->id);

        return view('daily-checks.edit', compact('check', 'phases', 'stockData', 'infirmaryCount'));
    }

    /**
     * Mise à jour d'un pointage.
     *
     * Gère la compensation de stock aliment et le recalcul d'impact sur le lot.
     * Les hooks de DailyCheck::booted() gèrent la mise à jour de current_quantity.
     */
    public function update(UpdateDailyCheckRequest $request, DailyCheck $daily_check): RedirectResponse
    {
        $check = $daily_check;
        $batch = $check->batch;

        // La règle du formulaire, à la route aussi : elle ne vérifiait rien.
        if ($motif = $batch->motifRefusCorrection()) {
            return redirect()->route('batches.show', $check->batch_id)->with('error', $motif);
        }
        $lotSolde = $batch->isSolde();
        $avant = $check->only($check->getFillable());

        $validated = $request->validated();

        // Uniformité AUTOMATISÉE : mêmes règles que le store (le serveur
        // recalcule moyenne + uniformité depuis les pesées fournies).
        if (! empty($validated['weight_samples']) && is_array($validated['weight_samples'])) {
            $stats = DailyCheck::computeSampleStats($validated['weight_samples']);
            if ($stats) {
                $validated['weight_samples'] = $stats['samples'];
                $validated['avg_weight']     = $stats['avg_weight'];
                if ($stats['uniformity_pct'] !== null) {
                    $validated['uniformity_pct'] = $stats['uniformity_pct'];
                }
            } else {
                unset($validated['weight_samples']);
            }
        }

        // Vérification effectif
        $oldImpact = $check->calculateNetImpact();
        $newImpact = ((int) $validated['mortality'] + (int) $validated['qty_quarantine_in'] + (int) ($validated['qty_sorted_out'] ?? 0))
                   - (int) $validated['qty_quarantine_out'];
        $diff = $newImpact - $oldImpact;

        if (($batch->current_quantity - $diff) < 0) {
            return back()->withErrors(['mortality' => "L'effectif du lot deviendrait négatif."])->withInput();
        }

        // Cohérence infirmerie : sorties (rétablis + morts isolés) ≤ solde
        // disponible — le pointage corrigé ne se compte pas lui-même.
        $infirmaryOutflow = (int) ($validated['qty_quarantine_out'] ?? 0)
                          + (int) ($validated['mortality_infirmary'] ?? 0);
        if ($infirmaryOutflow > 0) {
            $available = $batch->infirmaryCountExcluding($check->id)
                       + (int) ($validated['qty_quarantine_in'] ?? 0);
            if ($infirmaryOutflow > $available) {
                return back()->withErrors([
                    'qty_quarantine_out' => "Infirmerie : {$infirmaryOutflow} sortie(s) déclarée(s) "
                        . "(rétablis + morts) mais seulement {$available} sujet(s) isolé(s) disponible(s).",
                ])->withInput();
            }
        }

        // Vérification stock aliment
        $availableKg = $this->getAvailableStockInKg($validated['feed_type']);
        if (trim($check->feed_type) === trim($validated['feed_type'])) {
            $availableKg += (float) $check->feed_consumed;
        }
        if ($validated['feed_consumed'] > $availableKg) {
            return back()->withErrors([
                'feed_consumed' => "Stock insuffisant pour {$validated['feed_type']}. Disponible : " . number_format($availableKg, 1) . " kg",
            ])->withInput();
        }

        // Fumier : quantité avant rectification, pour compensation du stock.
        $oldManure = (float) $check->manure_collected_kg;
        $newManure = (float) ($validated['manure_collected_kg'] ?? 0);

        // Eau : litres avant rectification, pour réajuster le niveau de la citerne.
        $oldWater = (float) $check->water_consumed;
        $newWater = (float) ($validated['water_consumed'] ?? 0);

        return DB::transaction(function () use ($request, $check, $batch, $validated, $oldManure, $newManure, $oldWater, $newWater, $lotSolde, $avant) {
            // Restitution de l'ancien stock
            if ((float) $check->feed_consumed > 0) {
                StockIntegrationService::syncMovement(
                    $check->feed_type, 'conso', (float) $check->feed_consumed, 'in',
                    "Rectification pointage #{$check->id} (annulation)", 'KG'
                );
            }

            // Nouveau mouvement de sortie
            if ((float) $validated['feed_consumed'] > 0) {
                StockIntegrationService::syncMovement(
                    $validated['feed_type'], 'conso', (float) $validated['feed_consumed'], 'out',
                    "Rectification pointage #{$check->id} (nouvelle conso)", 'KG'
                );
            }

            // litter_changed et qty_sorted_out sont déjà normalisés par
            // UpdateDailyCheckRequest::prepareForValidation().

            // Re-snapshot du coût de revient de l'aliment consommé (CMP courant),
            // pour que la rectification revalorise correctement la marge du lot.
            if ((float) $validated['feed_consumed'] > 0) {
                $name = trim($validated['feed_type']);
                $stock = Stock::where('category', Stock::CAT_CONSO)
                    ->where(fn ($q) => $q->where('item_name', $name)->orWhere('feed_type', $name))
                    ->first();
                $validated['feed_unit_cost'] = (float) ($stock?->last_unit_price ?? $stock?->unit_price ?? 0);
            } else {
                $validated['feed_unit_cost'] = 0;
            }

            // Les hooks de DailyCheck::booted() gèrent le diff sur current_quantity
            $check->update($validated);

            // Lot soldé : la correction est JOURNALISÉE (qui, quand, avant/après).
            if ($lotSolde) {
                $this->journaliserCorrectionSurLotSolde($check, $avant, 'Correction d’un pointage sur lot soldé');
            }

            // Compensation du stock fumier (restitue l'ancien ramassage,
            // applique le nouveau) pour ne pas double-compter le fertilisant.
            app(SyncManureCollection::class)->execute($batch, $oldManure, $newManure);

            // Réajuste le niveau de la citerne selon le delta d'eau consommée.
            app(\App\Actions\DailyCheck\SyncWaterConsumption::class)->execute($batch, $oldWater, $newWater);

            // Save species-specific extension if applicable
            if ($check->batch->isGmqTracked() || $check->batch->isAquaculture()) {
                $extData = [];

                if ($check->batch->isGmqTracked()) {
                    $extData = array_merge($extData, [
                        'qty_born'     => $request->integer('ext_qty_born', 0),
                        'qty_weaned'   => $request->integer('ext_qty_weaned', 0),
                        'milk_liters'  => $request->input('ext_milk_liters'),
                        'milk_fat_pct' => $request->input('ext_milk_fat_pct'),
                    ]);
                }

                if ($check->batch->isAquaculture()) {
                    $extData = array_merge($extData, [
                        'water_temp'        => $request->input('ext_water_temp'),
                        'water_ph'          => $request->input('ext_water_ph'),
                        'water_o2_ppm'      => $request->input('ext_water_o2_ppm'),
                        'water_ammonia_ppm' => $request->input('ext_water_ammonia_ppm'),
                        'biomass_kg'        => $request->input('ext_biomass_kg'),
                        'survival_rate'     => $request->input('ext_survival_rate'),
                    ]);
                }

                if (!empty(array_filter($extData, fn($v) => $v !== null))) {
                    \App\Models\DailyCheckExtension::updateOrCreate(
                        ['daily_check_id' => $check->id],
                        $extData
                    );
                }
            }

            return redirect()->route('batches.show', $check->batch_id)
                ->with('success', 'Pointage et stocks rectifiés.');
        });
    }

    /**
     * Suppression d'un pointage.
     */
    public function destroy(DailyCheck $daily_check): RedirectResponse
    {
        if (Gate::denies('elevage.S')) {
            return back()->with('error', 'Suppression réservée aux administrateurs.');
        }

        $check = $daily_check;
        $batchId = $check->batch_id;

        // Même règle que la correction : rien sur un lot clôturé, journal sur un lot soldé.
        if ($check->batch && ($motif = $check->batch->motifRefusCorrection())) {
            return redirect()->route('batches.show', $batchId)->with('error', $motif);
        }
        if ($check->batch?->isSolde()) {
            activity('audit')->performedOn($check)->causedBy(auth()->user())
                ->withProperties(['lot' => $check->batch->code, 'old' => $check->only($check->getFillable()), 'attributes' => []])
                ->log('Suppression d’un pointage sur lot soldé');
        }

        return DB::transaction(function () use ($check, $batchId) {
            // Restitution du stock aliment
            if ((float) $check->feed_consumed > 0) {
                StockIntegrationService::syncMovement(
                    $check->feed_type, 'conso', (float) $check->feed_consumed, 'in',
                    "Suppression pointage - Restitution stock", 'KG'
                );
            }

            // Restitution du stock fumier (le ramassage supprimé sort du stock).
            if ((float) $check->manure_collected_kg > 0 && $check->batch) {
                app(SyncManureCollection::class)->execute($check->batch, (float) $check->manure_collected_kg, 0);
            }

            // Restitution du niveau de citerne (la conso d'eau supprimée est rendue).
            if ((float) $check->water_consumed > 0 && $check->batch) {
                app(\App\Actions\DailyCheck\SyncWaterConsumption::class)->execute($check->batch, (float) $check->water_consumed, 0);
            }

            // Les hooks de DailyCheck::booted() gèrent la restitution de current_quantity
            $check->delete();

            return redirect()->route('batches.show', $batchId)
                ->with('success', 'Pointage supprimé et stocks restitués.');
        });
    }

    /**
     * Helper : stock disponible en KG pour un type d'aliment.
     */
    private function getAvailableStockInKg(?string $feedType): float
    {
        if (blank($feedType)) {
            return 0;   // aucun aliment consommé : rien à prélever
        }

        // 1. Recherche stricte
        $stock = Stock::where('feed_type', trim($feedType))
            ->where('category', Stock::CAT_CONSO)
            ->first();

        if (!$stock) {
            return 0;
        }

        // 2. Conversion en KG (poids du sac configuré)
        return UnitConverter::toStockBase(
            (float) $stock->current_quantity,
            $stock->unit,
            Stock::CAT_CONSO,
            $stock->metadata['bag_weight'] ?? null
        );
    }

    /**
     * JOURNAL D'AUDIT d'une correction sur lot soldé — décision de
     * l'exploitation : le dossier n'est pas clos, la correction reste possible,
     * mais elle se trace (spatie/laravel-activitylog, journal « audit »).
     */
    private function journaliserCorrectionSurLotSolde(DailyCheck $check, array $avant, string $quoi): void
    {
        $apres = $check->fresh()?->only($check->getFillable()) ?? [];

        // Les seuls champs qui changent (une suppression garde tout l'« avant »).
        $changes = array_keys(array_filter($avant, fn ($v, $k) => ! array_key_exists($k, $apres)
            || json_encode($v) !== json_encode($apres[$k]), ARRAY_FILTER_USE_BOTH));

        activity('audit')
            ->performedOn($check)
            ->causedBy(auth()->user())
            ->withProperties([
                'lot'   => $check->batch?->code,
                // Les clés du journal d'audit (old / attributes) : la page « Journal
                // d'audit » les affiche, comme pour les autres modèles.
                'old'        => array_intersect_key($avant, array_flip($changes)),
                'attributes' => array_intersect_key($apres, array_flip($changes)),
            ])
            ->log($quoi);
    }
}
