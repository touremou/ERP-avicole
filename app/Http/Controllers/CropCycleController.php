<?php

namespace App\Http\Controllers;

use App\Actions\Crop\RecordCropInput;
use App\Actions\Crop\RecordHarvest;
use App\Models\CropCampaign;
use App\Models\CropCycle;
use App\Models\CropInput;
use App\Models\CropProtocol;
use App\Models\CropProtocolCompletion;
use App\Models\CropProtocolItem;
use App\Models\CropSpecies;
use App\Models\Employee;
use App\Models\Harvest;
use App\Models\Plot;
use App\Models\Provider;
use App\Models\Stock;
use App\Services\CropAdvisorService;
use App\Services\CropProtocolAlertService;
use App\Services\StockIntegrationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Cycles de culture (module: cultures) — du semis à la clôture, avec saisie
 * des récoltes.
 */
class CropCycleController extends Controller
{
    public function index(Request $request)
    {
        if (Gate::denies('cultures.L')) {
            return back()->with('error', 'Accès restreint.');
        }

        $query = CropCycle::with(['plot:id,name', 'harvests:id,crop_cycle_id,quantity']);

        if ($request->get('filter') === 'archives') {
            $query->archived();
        } else {
            $query->whereNotIn('status', CropCycle::STATUS_ARCHIVED);
        }

        $cycles = $query->orderByDesc('planting_date')
            ->paginate((int) setting('general.items_per_page', 20))
            ->withQueryString();

        return view('cultures.cycles.index', [
            'cycles' => $cycles,
            'filter' => $request->get('filter', 'actifs'),
        ]);
    }

    public function create()
    {
        if (Gate::denies('cultures.C')) {
            return back()->with('error', 'Action non autorisée.');
        }

        $plots = Plot::whereNotIn('status', [Plot::STATUS_INACTIVE])
            ->withSum(['cropCycles as used_ha' => function ($query) {
                $query->whereIn('status', CropCycle::IN_PROGRESS_STATUSES);
            }], 'area_used_ha')
            ->orderBy('name')
            ->get()
            ->each(function ($plot) {
                $plot->remaining_ha = max(0.0, (float) $plot->area_ha - (float) ($plot->used_ha ?? 0));
            })
            ->filter(fn ($plot) => $plot->remaining_ha > 0)
            ->values();

        $plotData = $plots->keyBy('id')->map(fn ($p) => [
            'area_ha' => (float) $p->area_ha,
            'remaining_ha' => (float) $p->remaining_ha,
        ])->toArray();

        return view('cultures.cycles.create', [
            'plots' => $plots,
            'plotData' => $plotData,
            'employees' => Employee::assignableInCurrentFarm()->orderBy('first_name')->get(['id', 'first_name', 'last_name']),
            'campaigns' => CropCampaign::where('status', '!=', CropCampaign::STATUS_CLOTUREE)->orderByDesc('start_date')->get(['id', 'name', 'year']),
            'species' => CropSpecies::active()->with('varieties:id,crop_species_id,name,cycle_days,avg_yield_tha')->orderBy('name')->get(),
            'protocols' => CropProtocol::active()->orderBy('name')->get(['id', 'name', 'crop_name']),
        ]);
    }

    public function store(Request $request)
    {
        if (Gate::denies('cultures.C')) {
            return back()->with('error', 'Action non autorisée.');
        }

        $validated = $request->validate([
            'plot_id' => ['required', \App\Support\Ferme::existe('plots')],
            'campaign_id' => 'nullable|exists:crop_campaigns,id',
            'crop_protocol_id' => 'nullable|exists:crop_protocols,id',
            'employee_id' => ['nullable', \App\Support\Ferme::employe()],
            'code' => 'nullable|string|max:50',
            'crop_name' => 'required|string|max:255',
            'variety' => 'nullable|string|max:255',
            'area_used_ha' => 'required|numeric|min:0.001',
            // Un cycle naît « semé, en croissance » (aucun statut « prévu ») : un
            // semis futur contredit son propre statut. La règle du terrain.
            'planting_date' => 'required|date|before_or_equal:today',
            'expected_harvest_date' => 'nullable|date|after_or_equal:planting_date',
            'seed_quantity' => 'nullable|numeric|min:0',
            'seed_unit' => 'nullable|string|max:20',
            'expected_yield_kg' => 'nullable|numeric|min:0',
            // Culture fourragère : rendement estimé en kg de matière sèche.
            'is_forage' => 'nullable|boolean',
            'expected_dm_yield_kg' => 'nullable|numeric|min:0',
            'total_acquisition_cost' => 'nullable|numeric|min:0',
            'additional_costs' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:1000',
        ]);

        $validated['total_acquisition_cost'] = $validated['total_acquisition_cost'] ?? 0;
        $validated['is_forage'] = $request->boolean('is_forage');
        $validated['additional_costs'] = $validated['additional_costs'] ?? 0;

        $plot = Plot::findOrFail($validated['plot_id']);
        $usedByOthers = (float) CropCycle::where('plot_id', $plot->id)
            ->whereIn('status', CropCycle::IN_PROGRESS_STATUSES)
            ->sum('area_used_ha');
        $remaining = max(0.0, (float) $plot->area_ha - $usedByOthers);
        if ((float) $validated['area_used_ha'] > $remaining + 0.0001) {
            return back()->withInput()->withErrors([
                'area_used_ha' => sprintf(
                    'Surface demandée (%.2f ha) dépasse la surface disponible sur cette parcelle (%.2f ha restant sur %.2f ha total).',
                    $validated['area_used_ha'], $remaining, (float) $plot->area_ha
                ),
            ]);
        }

        $cycle = DB::transaction(function () use ($validated) {
            $cycle = CropCycle::create($validated);
            // Démarrer un cycle met la parcelle en culture (y compris si elle
            // était en jachère — action utilisateur explicite).
            $cycle->plot()->update(['status' => Plot::STATUS_EN_CULTURE]);

            return $cycle;
        });

        return redirect()->route('crop-cycles.show', $cycle)
            ->with('success', "Cycle de culture « {$cycle->crop_name} » démarré.");
    }

    public function show(CropCycle $cropCycle)
    {
        if (Gate::denies('cultures.L')) {
            return back()->with('error', 'Accès restreint.');
        }

        $cropCycle->load([
            'plot', 'campaign:id,name', 'employee:id,first_name,last_name',
            'protocol.items',
            'harvests.employee:id,first_name,last_name',
            'inputs.provider:id,name',
            'protocolCompletions.completedBy:id,name',
        ]);

        // Conseils agronomiques (uniquement pour un cycle non archivé).
        $advisories = [];
        $schedule = [];
        if (! $cropCycle->isArchived()) {
            $advisor = new CropAdvisorService;
            $advisories = array_merge(
                $advisor->cycleRisks($cropCycle),
                $cropCycle->plot ? $advisor->weatherAlerts($cropCycle->plot) : []
            );

            // Itinéraire technique : calendrier projeté + alertes (retard / dû).
            if ($cropCycle->protocol) {
                $protocolService = new CropProtocolAlertService;
                $schedule = $protocolService->getCycleSchedule($cropCycle);
                $advisories = array_merge($advisories, $protocolService->getCycleAlerts($cropCycle));
            }
        }

        // Plan de suivi & conseils du cycle (fenêtre de semis, récolte recommandée…).
        $monitoring = (new CropAdvisorService)->monitoringPlan($cropCycle);

        return view('cultures.cycles.show', [
            'cycle' => $cropCycle,
            'advisories' => $advisories,
            'schedule' => $schedule,
            'monitoring' => $monitoring,
            'qualities' => Harvest::QUALITIES,
            'inputTypes' => CropInput::TYPES,
            'employees' => Employee::assignableInCurrentFarm()->orderBy('first_name')->get(['id', 'first_name', 'last_name']),
            'providers' => Provider::orderBy('name')->get(['id', 'name']),
            // Intrants en stock proposables au déstockage depuis une étape.
            'intrantStocks' => Stock::where('category', Stock::CAT_INTRANTS)
                ->orderBy('item_name')->get(['id', 'item_name', 'unit', 'current_quantity']),
        ]);
    }

    /**
     * Valide (marque « fait ») une étape de l'itinéraire technique du cycle.
     *
     * Idempotent : revalider une étape déjà validée ne crée pas de doublon
     * (updateOrCreate sur la clé cycle × étape) et rafraîchit horodatage/auteur.
     */
    public function completeStep(Request $request, CropCycle $cropCycle, CropProtocolItem $item)
    {
        if (Gate::denies('cultures.M')) {
            return back()->with('error', 'Action non autorisée.');
        }

        if ($refus = $this->refusSiCloture($cropCycle, 'validée')) {
            return $refus;
        }

        // L'étape doit appartenir au protocole rattaché à ce cycle.
        if (! $cropCycle->crop_protocol_id || $item->crop_protocol_id !== $cropCycle->crop_protocol_id) {
            return back()->with('error', 'Cette étape n\'appartient pas à l\'itinéraire du cycle.');
        }

        $data = $request->validate([
            'completed_at' => 'nullable|date',
            'cost' => 'nullable|numeric|min:0',
            'quantity' => 'nullable|numeric|min:0',
            'unit' => 'nullable|string|max:20',
            'notes' => 'nullable|string|max:500',
            'record_as_input' => 'nullable|boolean',
            'consume_stock_id' => ['nullable', \App\Support\Ferme::existe('stocks')],
        ]);

        $completedAt = isset($data['completed_at']) ? Carbon::parse($data['completed_at']) : now();
        $qty = (float) ($data['quantity'] ?? 0);

        // Déstockage optionnel d'un intrant existant (consommation).
        $consumeStock = null;
        if (! empty($data['consume_stock_id'])) {
            $consumeStock = Stock::where('id', $data['consume_stock_id'])
                ->where('category', Stock::CAT_INTRANTS)->first();
            if (! $consumeStock) {
                return back()->with('error', 'Stock d\'intrant à déduire introuvable.');
            }
            if ($qty <= 0) {
                return back()->with('error', 'Indiquez la quantité à déduire du stock.');
            }
            if ($qty > (float) $consumeStock->current_quantity) {
                return back()->with('error', "Stock insuffisant pour « {$consumeStock->item_name} » (disponible : {$consumeStock->current_quantity} {$consumeStock->unit}).");
            }
        }

        // Coût : valeur saisie, ou — en cas de déstockage — valorisé au prix
        // unitaire du stock consommé (coût moyen pondéré).
        $cost = (float) ($data['cost'] ?? 0);
        if ($cost <= 0 && $consumeStock) {
            $cost = round($qty * (float) ($consumeStock->last_unit_price ?? $consumeStock->unit_price ?? 0), 2);
        }

        DB::transaction(function () use ($cropCycle, $item, $request, $data, $completedAt, $cost, $qty, $consumeStock) {
            $completion = CropProtocolCompletion::firstOrNew([
                'crop_cycle_id' => $cropCycle->id,
                'crop_protocol_item_id' => $item->id,
            ]);

            // Re-validation : on repart d'un état propre — l'intrant rattaché est
            // supprimé et la consommation précédente est RESTITUÉE au stock,
            // avant de réappliquer selon les nouvelles données (anti double-comptage).
            if ($completion->crop_input_id) {
                CropInput::find($completion->crop_input_id)?->delete();
                $completion->crop_input_id = null;
            }
            $completion->rendreLeStock();
            $completion->consumed_stock_id = null;

            // Le déstockage implique la comptabilisation (la consommation est une charge).
            $recordAsInput = (bool) ($data['record_as_input'] ?? false) || $consumeStock !== null;
            $inputType = $item->suggestedInputType();

            // Déstockage de l'intrant consommé (sortie de stock).
            if ($consumeStock) {
                StockIntegrationService::syncMovement(
                    $consumeStock->item_name, $consumeStock->category, $qty, 'out',
                    "Itinéraire {$cropCycle->code} — étape « {$item->action_name} »", $consumeStock->unit
                );
                $completion->consumed_stock_id = $consumeStock->id;
            }

            if ($recordAsInput && $inputType && ($cost > 0 || $qty > 0)) {
                $input = $cropCycle->inputs()->create([
                    'farm_id' => $cropCycle->farm_id,
                    'type' => $inputType,
                    'name' => $consumeStock?->item_name ?: ($item->product_suggested ?: $item->action_name),
                    'quantity' => $qty,
                    'unit' => $consumeStock?->unit ?: ($data['unit'] ?? 'kg'),
                    'unit_cost' => $qty > 0 ? round($cost / $qty, 2) : 0,
                    'total_cost' => $cost,
                    'input_date' => $completedAt->toDateString(),
                    'notes' => "Étape itinéraire : {$item->action_name}".($consumeStock ? ' (déstockage)' : ''),
                    'synced_to_stock' => false, // le mouvement de stock est géré ici, pas via l'entrée
                ]);
                $completion->crop_input_id = $input->id;
            }

            $completion->fill([
                'completed_at' => $completedAt,
                'completed_by' => $request->user()?->id,
                'notes' => $data['notes'] ?? null,
                'cost' => $cost > 0 ? $cost : null,
                'quantity' => $qty > 0 ? $qty : null,
                'unit' => $qty > 0 ? ($consumeStock?->unit ?: ($data['unit'] ?? null)) : null,
            ])->save();
        });

        return back()->with('success', "Étape « {$item->action_name} » validée.");
    }

    /** Annule la validation d'une étape : retire l'intrant lié + restitue le stock consommé. */
    public function uncompleteStep(CropCycle $cropCycle, CropProtocolItem $item)
    {
        if (Gate::denies('cultures.M')) {
            return back()->with('error', 'Action non autorisée.');
        }

        if ($refus = $this->refusSiCloture($cropCycle, 'annulée')) {
            return $refus;
        }

        $completion = CropProtocolCompletion::where('crop_cycle_id', $cropCycle->id)
            ->where('crop_protocol_item_id', $item->id)
            ->first();

        if ($completion) {
            DB::transaction(function () use ($completion) {
                if ($completion->crop_input_id) {
                    CropInput::find($completion->crop_input_id)?->delete();
                }
                $completion->rendreLeStock();
                $completion->delete();
            });
        }

        return back()->with('success', "Validation de l'étape « {$item->action_name} » annulée.");
    }


    public function update(Request $request, CropCycle $cropCycle)
    {
        if (Gate::denies('cultures.M')) {
            return back()->with('error', 'Action non autorisée.');
        }

        /*
         * UN CYCLE CLÔTURÉ NE SE MODIFIE PLUS PAR CE FORMULAIRE.
         *
         * Il l'était : avec le simple droit M, on pouvait rouvrir un cycle
         * terminé ET réécrire ses coûts. Or le compte de résultat sélectionne
         * les cycles végétaux par leur DATE DE CLÔTURE : changer le coût
         * d'acquisition d'un cycle clos en juillet réécrit le résultat de
         * juillet — un mois déjà arrêté, peut-être déjà imprimé et transmis.
         *
         * Mesuré : un coût passé de 500 000 à 5 000 000 sur un cycle clos le
         * mois précédent, sans un mot.
         *
         * La réouverture reste possible, mais devient un geste DISTINCT et
         * réservé au droit S — comme la réouverture d'un lot d'élevage.
         */
        if (in_array($cropCycle->status, CropCycle::STATUS_ARCHIVED, true)) {
            return back()->with('error',
                "Ce cycle est clôturé ({$cropCycle->status}) : ses chiffres sont entrés dans le compte de "
                ."résultat de sa période. Rouvrez-le d'abord si une correction est nécessaire."
            );
        }

        $validated = $request->validate([
            'campaign_id' => 'nullable|exists:crop_campaigns,id',
            'crop_protocol_id' => 'nullable|exists:crop_protocols,id',
            'crop_name' => 'required|string|max:255',
            'variety' => 'nullable|string|max:255',
            'employee_id' => ['nullable', \App\Support\Ferme::employe()],
            'area_used_ha' => 'required|numeric|min:0.001',
            // Un cycle naît « semé, en croissance » (aucun statut « prévu ») : un
            // semis futur contredit son propre statut. La règle du terrain.
            'planting_date' => 'required|date|before_or_equal:today',
            'expected_harvest_date' => 'nullable|date|after_or_equal:planting_date',
            'seed_quantity' => 'nullable|numeric|min:0',
            'seed_unit' => 'nullable|string|max:20',
            'expected_yield_kg' => 'nullable|numeric|min:0',
            // Culture fourragère : rendement estimé en kg de matière sèche.
            'is_forage' => 'nullable|boolean',
            'expected_dm_yield_kg' => 'nullable|numeric|min:0',
            'total_acquisition_cost' => 'nullable|numeric|min:0',
            'additional_costs' => 'nullable|numeric|min:0',
            'status' => 'required|in:'.implode(',', CropCycle::EDITABLE_STATUSES),
            'notes' => 'nullable|string|max:1000',
        ]);

        if (in_array($validated['status'], CropCycle::IN_PROGRESS_STATUSES)) {
            $plot = $cropCycle->plot;
            $usedByOthers = (float) CropCycle::where('plot_id', $plot->id)
                ->whereIn('status', CropCycle::IN_PROGRESS_STATUSES)
                ->where('id', '!=', $cropCycle->id)
                ->sum('area_used_ha');
            $remaining = max(0.0, (float) $plot->area_ha - $usedByOthers);
            if ((float) $validated['area_used_ha'] > $remaining + 0.0001) {
                return back()->withInput()->withErrors([
                    'area_used_ha' => sprintf(
                        'Surface (%.2f ha) dépasse la surface disponible sur la parcelle (%.2f ha disponible).',
                        $validated['area_used_ha'], $remaining
                    ),
                ]);
            }
        }

        $validated['is_forage'] = $request->boolean('is_forage');

        DB::transaction(function () use ($cropCycle, $validated) {
            $cropCycle->update($validated);

            // À la clôture/abandon, on horodate la fermeture. La libération de
            // la parcelle (si plus aucun cycle actif) est assurée par
            // CropCycleObserver dès que le statut change — source unique.
            if (in_array($cropCycle->status, CropCycle::STATUS_ARCHIVED, true)) {
                $cropCycle->update(['closing_date' => $cropCycle->closing_date ?? now()]);
            }
        });

        return redirect()->route('crop-cycles.show', $cropCycle)
            ->with('success', 'Cycle de culture mis à jour.');
    }

    /**
     * Saisie d'une récolte sur le cycle (avec intégration stock optionnelle).
     */
    /**
     * RÉOUVERTURE d'un cycle clôturé — geste distinct, droit S.
     *
     * Elle se faisait par le formulaire ordinaire, avec le droit M, et sans
     * effacer la date de clôture : le cycle repartait « en cours » tout en
     * restant compté parmi les cycles CLÔTURÉS du compte de résultat, où il
     * continuait d'accumuler récoltes et intrants. Une période arrêtée bougeait
     * donc encore, sans que personne ne l'ait décidé.
     *
     * On EFFACE la date de clôture : un cycle en cours n'en a pas, et c'est
     * elle qui décide de son rattachement comptable.
     */
    public function reopen(CropCycle $cropCycle)
    {
        if (Gate::denies('cultures.S')) {
            return back()->with('error', 'Réouverture réservée aux administrateurs.');
        }

        if (! in_array($cropCycle->status, CropCycle::STATUS_ARCHIVED, true)) {
            return back()->with('error', "Ce cycle n'est pas clôturé (statut : {$cropCycle->status}).");
        }

        // La parcelle a pu être ressemée depuis : la surface se vérifie comme à
        // la création et à la modification.
        $prisParAutres = (float) CropCycle::where('plot_id', $cropCycle->plot_id)
            ->whereIn('status', CropCycle::IN_PROGRESS_STATUSES)->where('id', '!=', $cropCycle->id)->sum('area_used_ha');
        $libre = max(0.0, (float) ($cropCycle->plot?->area_ha ?? 0) - $prisParAutres);
        if ((float) $cropCycle->area_used_ha > $libre + 0.0001) {
            return back()->with('error', __('Parcelle déjà occupée : :libre ha libres pour :besoin ha. Clôturez ou réduisez l’autre cycle avant de rouvrir.', [
                'libre' => round($libre, 2), 'besoin' => round((float) $cropCycle->area_used_ha, 2),
            ]));
        }

        $anciennecloture = $cropCycle->closing_date;

        $cropCycle->update([
            'status' => CropCycle::STATUS_EN_COURS,
            'closing_date' => null,
        ]);

        Log::info(
            "Cycle {$cropCycle->code} rouvert par ".(Auth::user()?->name ?? 'inconnu')
            .' — clôture du '.optional($anciennecloture)->format('d/m/Y').' annulée.'
        );

        return back()->with('success',
            "Cycle {$cropCycle->code} rouvert. Ses chiffres quittent le résultat de la période close ;"
            .' ils y reviendront à la prochaine clôture.'
        );
    }

    public function storeHarvest(Request $request, CropCycle $cropCycle, RecordHarvest $action)
    {
        if (Gate::denies('cultures.C')) {
            return back()->with('error', 'Action non autorisée.');
        }

        if ($cropCycle->isArchived()) {
            return back()->with('error', 'Ce cycle est clôturé : aucune récolte ne peut y être ajoutée.');
        }

        $validated = $request->validate([
            'harvest_date' => 'required|date|before_or_equal:today',
            'quantity' => 'required|numeric|min:0.001',
            'unit' => 'nullable|string|max:20',
            'net_weight_kg' => 'nullable|numeric|min:0',
            'loss_quantity' => 'nullable|numeric|min:0',
            'quality' => 'nullable|in:'.implode(',', Harvest::QUALITIES),
            'destination' => 'nullable|in:'.implode(',', array_keys(Harvest::DESTINATIONS)),
            'employee_id' => ['nullable', \App\Support\Ferme::employe()],
            'unit_price' => 'nullable|numeric|min:0',
            'sync_to_stock' => 'nullable|boolean',
            'stock_item_name' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000', // = terrain (SyncService)
        ]);

        $action->execute($cropCycle, $validated);

        return redirect()->route('crop-cycles.show', $cropCycle)->with('success', 'Récolte enregistrée.');
    }

    /**
     * Saisie d'un intrant itémisé sur le cycle (avec intégration stock optionnelle).
     */
    public function storeInput(Request $request, CropCycle $cropCycle, RecordCropInput $action)
    {
        if (Gate::denies('cultures.C')) {
            return back()->with('error', 'Action non autorisée.');
        }

        if ($cropCycle->isArchived()) {
            return back()->with('error', 'Ce cycle est clôturé : aucun intrant ne peut y être ajouté.');
        }

        $validated = $request->validate([
            'type' => 'required|in:'.implode(',', array_keys(CropInput::TYPES)),
            'name' => 'required|string|max:255',
            'quantity' => 'nullable|numeric|min:0',
            'unit' => 'nullable|string|max:20',
            'unit_cost' => 'nullable|numeric|min:0',
            'total_cost' => 'nullable|numeric|min:0',
            'input_date' => 'required|date|before_or_equal:today',
            // Délai avant récolte (DAR) de la notice : bloque la récolte tant
            // qu'il court. Absent de la validation web jusqu'ici, il ne pouvait
            // donc pas être saisi au bureau — seul le mobile l'envoyait.
            'preharvest_days' => 'nullable|integer|min:0|max:365',
            'provider_id' => ['nullable', \App\Support\Ferme::existe('providers')],
            'synced_to_stock' => 'nullable|boolean',
            'stock_item_name' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000', // = terrain (SyncService)
        ]);

        $action->execute($cropCycle, $validated);

        return redirect()->route('crop-cycles.show', $cropCycle)->with('success', 'Intrant enregistré.');
    }

    /**
     * Édition du cycle (fiche complète) — page dédiée, à l'image de batches.edit.
     */
    public function edit(CropCycle $cropCycle)
    {
        if (Gate::denies('cultures.M')) {
            return back()->with('error', 'Action non autorisée.');
        }

        // Surface mobilisable pour CE cycle = surface parcelle − surfaces des AUTRES cycles actifs.
        $usedByOthers = (float) CropCycle::where('plot_id', $cropCycle->plot_id)
            ->whereIn('status', CropCycle::IN_PROGRESS_STATUSES)
            ->where('id', '!=', $cropCycle->id)
            ->sum('area_used_ha');
        $maxAreaHa = max(0.0, (float) $cropCycle->plot->area_ha - $usedByOthers);

        return view('cultures.cycles.edit', [
            'cycle' => $cropCycle,
            'campaigns' => CropCampaign::orderByDesc('start_date')->get(['id', 'name', 'year']),
            'employees' => Employee::assignableInCurrentFarm()->orderBy('first_name')->get(['id', 'first_name', 'last_name']),
            'statuses' => CropCycle::EDITABLE_STATUSES,
            'species' => CropSpecies::active()->with('varieties:id,crop_species_id,name,cycle_days,avg_yield_tha')->orderBy('name')->get(),
            'protocols' => CropProtocol::active()->orderBy('name')->get(['id', 'name', 'crop_name']),
            'maxAreaHa' => $maxAreaHa,
        ]);
    }

    /** Formulaire de saisie d'une récolte (page dédiée). */
    public function createHarvest(CropCycle $cropCycle)
    {
        if (Gate::denies('cultures.C')) {
            return back()->with('error', 'Action non autorisée.');
        }

        if ($cropCycle->isArchived()) {
            return redirect()->route('crop-cycles.show', $cropCycle)
                ->with('error', 'Ce cycle est clôturé : aucune récolte ne peut y être ajoutée.');
        }

        return view('cultures.cycles.harvests.create', [
            'cycle' => $cropCycle,
            'qualities' => Harvest::QUALITIES,
            'employees' => Employee::assignableInCurrentFarm()->orderBy('first_name')->get(['id', 'first_name', 'last_name']),
        ]);
    }

    /** Formulaire d'édition d'une récolte (page dédiée). */
    public function editHarvest(CropCycle $cropCycle, Harvest $harvest)
    {
        if (Gate::denies('cultures.M')) {
            return back()->with('error', 'Action non autorisée.');
        }

        abort_unless($harvest->crop_cycle_id === $cropCycle->id, 404);

        return view('cultures.cycles.harvests.edit', [
            'cycle' => $cropCycle,
            'harvest' => $harvest,
            'qualities' => Harvest::QUALITIES,
            'employees' => Employee::assignableInCurrentFarm()->orderBy('first_name')->get(['id', 'first_name', 'last_name']),
        ]);
    }

    /** Mise à jour d'une récolte. La re-synchro stock est gérée par
     *  HarvestObserver::updated() si quantity/unit/net_weight_kg/stock_item_name changent. */
    public function updateHarvest(Request $request, CropCycle $cropCycle, Harvest $harvest)
    {
        if (Gate::denies('cultures.M')) {
            return back()->with('error', 'Action non autorisée.');
        }

        abort_unless($harvest->crop_cycle_id === $cropCycle->id, 404);

        if ($refus = $this->refusSiCloture($cropCycle, 'modifiée')) {
            return $refus;
        }

        $validated = $request->validate([
            'harvest_date' => 'required|date|before_or_equal:today',
            'quantity' => 'required|numeric|min:0.001',
            'unit' => 'nullable|string|max:20',
            'net_weight_kg' => 'nullable|numeric|min:0',
            'loss_quantity' => 'nullable|numeric|min:0',
            'quality' => 'nullable|in:'.implode(',', Harvest::QUALITIES),
            'destination' => 'nullable|in:'.implode(',', array_keys(Harvest::DESTINATIONS)),
            'employee_id' => ['nullable', \App\Support\Ferme::employe()],
            'unit_price' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ]);

        // Matière ENGAGÉE dans une transformation : la modifier retirait ses
        // kilos du stock une seconde fois, au détriment des autres récoltes.
        // Le prix, la qualité et les notes restent corrigeables.
        if ($harvest->isEngaged() && ((float) $validated['quantity'] !== (float) $harvest->quantity
            || (isset($validated['net_weight_kg']) && (float) $validated['net_weight_kg'] !== (float) $harvest->net_weight_kg)
            || (($validated['destination'] ?? $harvest->destination) !== $harvest->destination))) {
            return back()->withInput()->with('error', __('Cette récolte a déjà été transformée : supprimez d’abord la transformation pour corriger sa quantité ou sa destination.'));
        }

        // Délai avant récolte (résidus) : la règle de RecordHarvest vaut aussi
        // pour une date déplacée après coup.
        if (\Carbon\Carbon::parse($validated['harvest_date'])->toDateString() !== $harvest->harvest_date?->toDateString()
            && $blocage = $cropCycle->activePreharvestInterval(\Carbon\Carbon::parse($validated['harvest_date']))) {
            return back()->withInput()->withErrors(['harvest_date' => __('Délai avant récolte en cours à cette date, jusqu’au :date (« :produit »).', [
                'date' => $blocage->harvest_allowed_from->format('d/m/Y'), 'produit' => $blocage->name,
            ])]);
        }

        // Poids net non saisi mais récolte en kg → on le recale sur la quantité.
        if (($validated['net_weight_kg'] ?? null) === null
            && strtolower($validated['unit'] ?? 'kg') === 'kg') {
            $validated['net_weight_kg'] = $validated['quantity'];
        }

        // Cohérence de destination (mêmes règles que RecordHarvest) : une
        // récolte conservée doit être pesée, et ne porte aucun prix de vente.
        $destination = $validated['destination'] ?? $harvest->destination ?? Harvest::DEST_VENTE;
        if (in_array($destination, Harvest::DEST_HELD, true)) {
            $kg = Harvest::effectiveWeightKgFrom(
                $validated['net_weight_kg'] ?? null,
                $validated['unit'] ?? 'kg',
                $validated['quantity'],
            );
            if ($kg <= 0) {
                return back()->withInput()->with('error', sprintf(
                    'Une récolte « %s » doit être pesée en kg : c\'est cette pesée qui la valorise en stock.',
                    Harvest::DESTINATIONS[$destination],
                ));
            }
            $validated['unit_price'] = null;

            // Conservée = en stock, TOUJOURS (RecordHarvest). Passée de
            // « vente » à « stockée », elle quittait le revenu sans entrer nulle
            // part : la matière disparaissait. L'observateur fait l'entrée.
            if (! $harvest->synced_to_stock) {
                $validated['synced_to_stock'] = true;
                $validated['stock_item_name'] = $harvest->stock_item_name ?: $cropCycle->crop_name;
            }
        }

        $harvest->update($validated);

        return redirect()->route('crop-cycles.show', $cropCycle)->with('success', 'Récolte mise à jour.');
    }

    /** Formulaire de saisie d'un intrant (page dédiée). */
    public function createInput(CropCycle $cropCycle)
    {
        if (Gate::denies('cultures.C')) {
            return back()->with('error', 'Action non autorisée.');
        }

        if ($cropCycle->isArchived()) {
            return redirect()->route('crop-cycles.show', $cropCycle)
                ->with('error', 'Ce cycle est clôturé : aucun intrant ne peut y être ajouté.');
        }

        return view('cultures.cycles.inputs.create', [
            'cycle' => $cropCycle,
            'inputTypes' => CropInput::TYPES,
            'providers' => Provider::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Formulaire d'édition d'un intrant (page dédiée). */
    public function editInput(CropCycle $cropCycle, CropInput $input)
    {
        if (Gate::denies('cultures.M')) {
            return back()->with('error', 'Action non autorisée.');
        }

        abort_unless($input->crop_cycle_id === $cropCycle->id, 404);

        return view('cultures.cycles.inputs.edit', [
            'cycle' => $cropCycle,
            'input' => $input,
            'inputTypes' => CropInput::TYPES,
            'providers' => Provider::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Mise à jour d'un intrant. La re-synchro stock est gérée par
     *  CropInputObserver::updated() si quantity/unit/stock_item_name changent. */
    public function updateInput(Request $request, CropCycle $cropCycle, CropInput $input)
    {
        if (Gate::denies('cultures.M')) {
            return back()->with('error', 'Action non autorisée.');
        }

        abort_unless($input->crop_cycle_id === $cropCycle->id, 404);

        if ($refus = $this->refusSiCloture($cropCycle, 'modifié')) {
            return $refus;
        }

        $validated = $request->validate([
            'type' => 'required|in:'.implode(',', array_keys(CropInput::TYPES)),
            'name' => 'required|string|max:255',
            'quantity' => 'nullable|numeric|min:0',
            'unit' => 'nullable|string|max:20',
            'unit_cost' => 'nullable|numeric|min:0',
            'total_cost' => 'nullable|numeric|min:0',
            'input_date' => 'required|date|before_or_equal:today',
            /*
             * LE DÉLAI AVANT RÉCOLTE — LA PORTE QUI RESTAIT SOURDE.
             *
             * `preharvest_days` est validé à la création (web, mobile, import)
             * depuis qu'un audit a corrigé son rejet silencieux : le docblock de
             * `PhytoWithdrawalService` dit que « le stockage est corrigé ».
             * L'ÉCRAN DE MODIFICATION, lui, n'avait jamais été repris.
             *
             * Le formulaire rend pourtant le champ, pré-rempli de la valeur
             * enregistrée. Le technicien qui reprend la notice d'un produit et
             * corrige le délai voyait « Intrant mis à jour. » — et rien n'était
             * écrit.
             *
             * Mesuré : traitement phyto saisi sans délai, corrigé à 21 jours par
             * l'écran → `preharvest_days` reste null, et
             * `activePreharvestInterval()` ne bloque toujours pas la récolte.
             * L'écran confirmait une correction de sécurité alimentaire qu'il
             * n'avait pas faite, et la récolte sous résidus restait permise.
             *
             * Même règle que `storeInput` et que le terrain hors-ligne : une
             * seule déclaration du délai, trois portes qui l'appliquent.
             */
            'preharvest_days' => 'nullable|integer|min:0|max:365',
            'provider_id' => ['nullable', \App\Support\Ferme::existe('providers')],
            'notes' => 'nullable|string|max:500',
        ]);

        // Recalculate total_cost if quantity and unit_cost are provided but total_cost is not.
        if (! isset($validated['total_cost']) || $validated['total_cost'] === null) {
            $qty = (float) ($validated['quantity'] ?? $input->quantity);
            $unitCost = (float) ($validated['unit_cost'] ?? $input->unit_cost);
            if ($qty > 0 && $unitCost > 0) {
                // round(...,2) : cohérent avec la création (RecordCropInput) et la
                // précision décimale de la colonne — évite des total_cost à >2 décimales.
                $validated['total_cost'] = round($qty * $unitCost, 2);
            }
        }

        $input->update($validated);

        return redirect()->route('crop-cycles.show', $cropCycle)->with('success', 'Intrant mis à jour.');
    }

    public function destroy(CropCycle $cropCycle)
    {
        if (Gate::denies('cultures.S')) {
            return back()->with('error', 'Action non autorisée.');
        }

        // Un cycle abandonné porte sa perte dans le résultat de sa période :
        // le supprimer l'effaçait d'un mois arrêté.
        if ($refus = $this->refusSiCloture($cropCycle, 'supprimée')) {
            return $refus;
        }

        if ($cropCycle->harvests()->exists()) {
            return back()->with('error', 'Impossible de supprimer un cycle ayant des récoltes enregistrées.');
        }

        // La cascade applicative (intrants, validations d'étapes) et la
        // libération de la parcelle sont assurées par CropCycleObserver, quel
        // que soit le chemin de suppression. On enveloppe en transaction pour
        // l'atomicité de la cascade.
        DB::transaction(fn () => $cropCycle->delete());

        return redirect()->route('crop-cycles.index')->with('success', 'Cycle supprimé.');
    }

    public function destroyHarvest(CropCycle $cropCycle, Harvest $harvest)
    {
        if (Gate::denies('cultures.S')) {
            return back()->with('error', 'Action non autorisée.');
        }

        abort_unless($harvest->crop_cycle_id === $cropCycle->id, 404);

        if ($refus = $this->refusSiCloture($cropCycle, 'supprimée')) {
            return $refus;
        }

        if ($harvest->isEngaged()) {
            return back()->with('error', __('Cette récolte a déjà été transformée : supprimez d’abord la transformation.'));
        }

        // HarvestObserver::deleted reverse le stock synchronisé et réouvre le
        // cycle (RECOLTE → EN_COURS) s'il s'agissait de la dernière récolte.
        $harvest->delete();

        return back()->with('success', 'Récolte supprimée.');
    }

    public function destroyInput(CropCycle $cropCycle, CropInput $input)
    {
        if (Gate::denies('cultures.S')) {
            return back()->with('error', 'Action non autorisée.');
        }

        abort_unless($input->crop_cycle_id === $cropCycle->id, 404);

        if ($refus = $this->refusSiCloture($cropCycle, 'supprimé')) {
            return $refus;
        }

        // Intrant né d'une étape de l'itinéraire : c'est l'étape qui a sorti le
        // stock, et elle seule sait le rendre (uncompleteStep).
        if (CropProtocolCompletion::where('crop_input_id', $input->id)->exists()) {
            return back()->with('error', __('Cet intrant vient d’une étape de l’itinéraire : annulez l’étape, son stock sera rendu.'));
        }

        // CropInputObserver::deleted reverse l'entrée stock synchronisée.
        $input->delete();

        return back()->with('success', 'Intrant supprimé.');
    }

    /**
     * UNE PÉRIODE ARRÊTÉE NE SE RÉÉCRIT PAS — par aucune des six portes.
     *
     * La règle existait déjà à la CRÉATION d'une récolte et d'un intrant
     * (« Ce cycle est clôturé : aucune récolte ne peut y être ajoutée »), et
     * depuis peu sur le cycle lui-même. Elle manquait aux quatre portes du
     * milieu : modifier ou supprimer une récolte, modifier ou supprimer un
     * intrant.
     *
     * Ce n'était pas un trou théorique. `HarvestObserver::updated/deleted`
     * appelle `recalculateRevenue()` sur le cycle, et le compte de résultat
     * lit le `total_revenue` des cycles clos ainsi que la somme des
     * `crop_inputs.total_cost` qui leur sont rattachés. Corriger la quantité
     * d'une récolte d'un cycle clos en juillet déplaçait donc le résultat de
     * JUILLET — un mois déjà arrêté, peut-être déjà transmis — sans laisser
     * la moindre trace côté rapport.
     *
     * Interdire l'entrée d'une nouvelle ligne tout en laissant réécrire les
     * lignes existantes ne protégeait rien : c'est le même chiffre.
     *
     * L'issue reste la même que pour le cycle : rouvrir. Un refus sans recours
     * pousse à contourner.
     */
    private function refusSiCloture(CropCycle $cropCycle, string $geste)
    {
        if (! in_array($cropCycle->status, CropCycle::STATUS_ARCHIVED, true)) {
            return null;
        }

        return back()->with('error',
            "Ce cycle est clôturé ({$cropCycle->status}) : ses chiffres sont entrés dans le compte de "
            ."résultat de sa période, aucune ligne ne peut y être {$geste}. "
            ."Rouvrez-le d'abord si une correction est nécessaire."
        );
    }
}
