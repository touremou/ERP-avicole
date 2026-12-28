<?php

namespace App\Http\Controllers;

use App\Models\HealthIncident;
use App\Models\Batch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class HealthIncidentController extends Controller
{
    public function index()
    {
        if (Gate::denies('elevage.L')) return redirect()->route('dashboard')->with('error', 'Accès restreint.');

        // 1. KPIs sanitaires (indicateurs de pilotage).
        $slaDays = (int) setting('elevage.incident_diagnosis_sla_days', 2);
        $stats = [
            'open'     => HealthIncident::open()->count(),
            'critical' => HealthIncident::open()->critical()->count(),
            'overdue'  => HealthIncident::pending()
                ->whereDate('incident_date', '<=', now()->subDays($slaDays)->toDateString())
                ->count(),
            'cost'     => (float) HealthIncident::sum('treatment_cost'),
            'sla_days' => $slaDays,
        ];
        $pendingIncidentsCount = $stats['open'];

        // 2. Liste paginée (tri : en attente → diagnostiqué → résolu).
        $incidents = HealthIncident::with(['building', 'user', 'batch', 'dailyCheck'])
            // Tri portable (CASE) : FIELD() est spécifique à MySQL et casse en SQLite.
            ->orderByRaw("CASE status WHEN 'en_attente' THEN 0 WHEN 'diagnostique' THEN 1 ELSE 2 END")
            ->orderBy('created_at', 'desc')
            ->paginate((int) setting('general.items_per_page', 20));

        return view('health.incidents', compact('incidents', 'pendingIncidentsCount', 'stats'));
    }

    /** Fiche détaillée d'un incident (chronologie complète). */
    public function show(HealthIncident $incident)
    {
        if (Gate::denies('elevage.L')) return redirect()->route('dashboard')->with('error', 'Accès restreint.');

        $incident->load(['building', 'batch', 'user', 'diagnosedBy', 'resolvedBy', 'dailyCheck']);

        return view('health.incident-show', compact('incident'));
    }

    public function store(Request $request)
    {
        if (Gate::denies('elevage.C')) return back()->with('error', 'Action non autorisée.');
        // 1. Validation des données de l'incident.
        //    Symptômes : checklist standardisée (symptom_tags[]) et/ou texte
        //    libre — au moins l'un des deux (compat API/sync : symptoms seul).
        //    Mortalité, gravité et action prise : la règle commune au terrain
        //    (HealthIncident::reglesDeDeclaration) — un incident sans mort se
        //    déclare, et l'action prise est exigée.
        $validated = $request->validate([
            'batch_id'        => ['required', \App\Support\Ferme::existe('batches')],
            'daily_check_id'  => 'nullable|exists:daily_checks,id', // pointage d'origine (traçabilité)
            'symptom_tags'    => 'required_without:symptoms|nullable|array',
            'symptom_tags.*'  => 'string|max:100',
            'symptoms'        => 'required_without:symptom_tags|nullable|string|max:2000', // = terrain (SyncService)
            'photo'           => 'nullable|image|mimes:jpg,jpeg,png|max:5120',
            'quarantine_now'  => 'nullable|boolean',
        ] + HealthIncident::reglesDeDeclaration());

        // 2. Traitement de la photo d'autopsie
        $photoPath = null;
        if ($request->hasFile('photo')) {
            $photoPath = \App\Support\PrivateUpload::store($request->file('photo'), 'autopsies');
        }

        $batch = Batch::findOrFail($validated['batch_id']);

        // La vie du lot (Batch::refusDeSaisie) : un incident est un événement
        // d'élevage — lot actif. La règle du terrain aussi.
        if ($refus = $batch->refusDeSaisie(now()->toDateString(), 'incident_date')) {
            return back()->withErrors($refus)->withInput()->with('error', reset($refus));
        }

        // 2.bis Composition des symptômes : tags standardisés puis détails libres.
        $symptoms = collect($validated['symptom_tags'] ?? [])->implode(', ');
        if (! empty($validated['symptoms'])) {
            $symptoms = $symptoms !== '' ? $symptoms . ' — ' . $validated['symptoms'] : $validated['symptoms'];
        }

        // 2.ter Quarantaine immédiate : geler le lot dès la déclaration, sans
        //       attendre le diagnostic. Réservé à elevage.M (même niveau que
        //       toggleQuarantine) — la case est aussi masquée côté vue.
        $quarantineNow = (bool) ($validated['quarantine_now'] ?? false) && Gate::allows('elevage.M');

        // 3. Enregistrement du registre qualitatif (rattaché au LOT, pas seulement
        //    au bâtiment — traçabilité par bande). Pas de déduction d'inventaire ici.
        $incident = HealthIncident::create([
            'building_id'     => $batch->building_id,
            'batch_id'        => $batch->id,
            'daily_check_id'  => $validated['daily_check_id'] ?? null,
            'user_id'         => Auth::id(),
            'incident_date'   => now()->toDateString(),
            'mortality_count' => (int) ($validated['mortality_count'] ?? 0),
            'severity'        => $validated['severity'],
            'symptoms'        => $symptoms,
            'action_taken'    => $validated['action_taken'],
            'photo_path'      => $photoPath,
            'status'          => HealthIncident::STATUS_PENDING,
            'is_quarantined'        => $quarantineNow,
            'quarantine_started_at' => $quarantineNow ? now() : null,
        ]);

        // 4. Alerte temps réel (escaladée si gravité critique).
        try {
            app(\App\Services\NotificationHub::class)->alertHealthIncident($incident->load(['batch', 'building']));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Alerte incident sanitaire non envoyée : {$e->getMessage()}");
        }

        // 5. Message de succès avec un rappel UX pour l'agent
        $message = 'Alerte sanitaire transmise au vétérinaire.';
        if ($quarantineNow) {
            $message .= " Lot {$batch->code} placé en QUARANTAINE : vente, mutation et collecte suspendues.";
        }
        $message .= ' Pensez à déduire cette mortalité lors du relevé quotidien ce soir.';

        return back()->with('success', $message);
    }
    public function diagnose(Request $request, HealthIncident $incident)
    {
        if (Gate::denies('elevage.M')) return back()->with('error', 'Action non autorisée.');

        // 1. Validation (coût de traitement optionnel, pour l'imputation au lot).
        $validated = $request->validate([
            'suspected_disease' => 'required|string|max:255',
            'vet_prescription'  => 'nullable|string',
            'treatment_cost'    => 'nullable|numeric|min:0',
        ]);

        // Résolu = archivé. Le re-diagnostiquer le rouvrait en silence.
        if ($incident->status === HealthIncident::STATUS_RESOLVED) {
            return back()->with('error', __('Cet incident est résolu : déclarez-en un nouveau si le cas reprend.'));
        }
        if ($motif = $incident->batch?->motifRefusImputation()) {
            return back()->with('error', $motif);
        }

        // 2. Diagnostic + traçabilité (qui / quand).
        $incident->update([
            'suspected_disease' => $validated['suspected_disease'],
            'vet_prescription'  => $validated['vet_prescription'] ?? null,
            // Coût non transmis = inchangé (il retombait à zéro).
            'treatment_cost'    => round((float) ($validated['treatment_cost'] ?? $incident->treatment_cost ?? 0), 2),
            'status'            => HealthIncident::STATUS_DIAGNOSED,
            'diagnosed_by'      => Auth::id(),
            'diagnosed_at'      => now(),
        ]);

        return back()->with('success', 'Le diagnostic vétérinaire a été enregistré avec succès.');
    }

    public function resolve(Request $request, HealthIncident $incident)
    {
        if (Gate::denies('elevage.M')) return back()->with('error', 'Action non autorisée.');

        // Note de résolution OBLIGATOIRE : un incident ne se clôt pas sans
        // conclusion (issue, mesures prises) — traçabilité sanitaire.
        $validated = $request->validate([
            'resolution_notes' => 'required|string|max:1000',
        ]);

        $incident->update([
            'status'                => HealthIncident::STATUS_RESOLVED,
            'resolution_notes'      => $validated['resolution_notes'],
            'resolved_by'           => Auth::id(),
            'resolved_at'           => now(),
            // La résolution lève la quarantaine si elle était active.
            'is_quarantined'        => false,
            'quarantine_ended_at'   => $incident->is_quarantined ? now() : $incident->quarantine_ended_at,
        ]);

        return back()->with('success', 'Le cas sanitaire a été marqué comme résolu et archivé.');
    }

    public function closeFast(Request $request, HealthIncident $incident)
    {
        if (Gate::denies('elevage.M')) return back()->with('error', 'Action non autorisée.');

        $request->validate([
            'justification' => 'required|string|max:1000',
        ]);

        // Clôture non médicale : traçabilité du résolveur conservée.
        $incident->update([
            'status'            => HealthIncident::STATUS_RESOLVED,
            'suspected_disease' => 'Cause non médicale',
            'vet_prescription'  => 'Justification technique : ' . $request->justification,
            'resolution_notes'  => 'Clôture rapide (non médicale) : ' . $request->justification,
            'resolved_by'       => Auth::id(),
            'resolved_at'       => now(),
            'is_quarantined'    => false,
        ]);

        return back()->with('success', 'L\'incident a été clôturé (Cause non médicale).');
    }

    /** Place ou lève la quarantaine du lot concerné par l'incident. */
    public function toggleQuarantine(HealthIncident $incident)
    {
        if (Gate::denies('elevage.M')) return back()->with('error', 'Action non autorisée.');

        if ($incident->is_quarantined) {
            $incident->update(['is_quarantined' => false, 'quarantine_ended_at' => now()]);
            return back()->with('success', 'Quarantaine levée.');
        }

        $incident->update([
            'is_quarantined'        => true,
            'quarantine_started_at' => now(),
            'quarantine_ended_at'   => null,
        ]);

        return back()->with('success', 'Lot placé en quarantaine sanitaire.');
    }
}