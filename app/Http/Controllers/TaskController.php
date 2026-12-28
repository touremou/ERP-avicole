<?php

namespace App\Http\Controllers;

use App\Models\Building;
use App\Models\Employee;
use App\Models\TaskAssignment;
use App\Models\TaskTemplate;
use App\Services\TaskSchedulerService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * TÂCHES OPÉRATIONNELLES — droits du module PLANNING, pas de la RH.
 *
 * Décision de l'exploitation : le technicien d'élevage n'avait pas accès aux
 * tâches. Elles étaient gardées par la RH (`rh.*`) : pour répartir le travail
 * de son équipe, un chef d'équipe aurait dû recevoir aussi les fiches du
 * personnel, la présence et la paie. Elles relèvent désormais du planning
 * (Module::routePrefixMap : 'tasks.' → 'planning'), comme sur le terrain :
 *
 *   • titulaire (fiche employé liée au compte) — voit et coche SES tâches,
 *     sans aucun droit ;
 *   • planning.L — voit le planning de toute l'équipe du site ;
 *   • sans aucun droit — ajoute une tâche à SA propre liste ;
 *   • planning.C — crée une tâche et l'affecte à autrui ou au libre-service ;
 *   • planning.M — modifie, réaffecte, clôt pour autrui, génère, gère les modèles ;
 *   • planning.S — supprime (Direction).
 *
 * Les mêmes droits gardent les opérations du terrain (SyncService : task.*)
 * et leur miroir hors-ligne (mobile/src/offline/access.ts).
 */
class TaskController extends Controller
{
    /**
     * Farm ID courante (session multi-site).
     */
    private function farmId(): ?int
    {
        return session('current_farm_id') ?: null;
    }

    /**
     * Départements autorisés par catégorie de tâche. Empêche d'affecter une
     * tâche d'élevage à un employé d'un autre service (ex. un vendeur) — la
     * cohérence métier du planning. Une catégorie absente d'ici n'est pas
     * contrainte ; un employé sans département renseigné n'est jamais bloqué.
     */
    /**
     * Renvoie un message d'erreur si l'employé n'est pas du bon service pour
     * la catégorie de tâche, sinon null.
     */
    private function departmentMismatch(?Employee $employee, ?string $category): ?string
    {
        if (! $employee || ! $category) {
            return null;
        }

        // Les services autorisés vivent avec la catégorie (TaskTemplate::CATEGORIES).
        // Cette carte, portée ici, ne connaissait que les six catégories d'élevage.
        $allowed = TaskTemplate::categoryDepartments($category);

        if ($allowed === null || empty($employee->department) || in_array($employee->department, $allowed, true)) {
            return null;
        }

        $services = collect($allowed)->map(fn ($key) => Employee::departmentLabel($key))->implode(' / ');
        $categoryLabel = TaskTemplate::categoryMeta($category)['label'];
        $employeeService = Employee::departmentLabel($employee->department);

        return "{$employee->first_name} ({$employeeService}) n'est pas du service concerné : une tâche « {$categoryLabel} » revient au service {$services}. Choisissez un employé de ce service.";
    }

    public function index(Request $request, TaskSchedulerService $service)
    {
        // ACCÈS : planning de l'équipe (planning.L) OU titulaire de tâches.
        $myEmployee = Auth::user()?->employee;

        if (Gate::denies('planning.L') && ! $myEmployee) {
            return redirect()->route('dashboard')->with('error', 'Accès restreint.');
        }

        $date = Carbon::parse($request->input('date', now()->toDateString()));
        $view = $request->input('view', 'day');
        $filter = $request->input('filter', 'all');
        $employeeId = $request->input('employee');
        $buildingId = $request->input('building');
        $plotId = $request->input('plot');
        $category = $request->input('category');
        $priority = $request->input('priority');

        // ═══ PORTÉE : espace perso vs planning de l'équipe ═══
        // Sans planning.L, on ne voit QUE ses propres tâches : le filtre employé
        // est verrouillé sur sa fiche, quels que soient les paramètres d'URL.
        // Le lien « Mes tâches » du menu profil passe ?mine=1 pour présélectionner
        // l'utilisateur courant — y compris pour un encadrant, qui peut ensuite
        // élargir à toute l'équipe.
        $myEmployeeId = $myEmployee?->id;
        $canSeeAll    = Gate::allows('planning.L');

        if (! $canSeeAll) {
            $employeeId = $myEmployeeId;
        } elseif ($request->boolean('mine') && $myEmployeeId) {
            $employeeId = $myEmployeeId;
        }

        $activeFilters = array_filter([
            'employee' => $employeeId,
            'building' => $buildingId,
            'plot'     => $plotId,
            'category' => $category,
            'priority' => $priority,
        ]);

        // FarmScope s'applique automatiquement sur ces modèles
        $employees = Employee::assignableInCurrentFarm()->orderBy('first_name')->get();
        $buildings = Building::physical()->orderBy('name')->get();
        // Même vivier que le sélecteur juste au-dessus : filtrer les tâches par
        // un agent prêté ne trouvait personne, et l'étiquette du filtre restait
        // muette alors que la liste, elle, était bien filtrée.
        $filteredEmployee = $employeeId ? $employees->firstWhere('id', (int) $employeeId) : null;

        // ═══ VUE MENSUELLE ═══
        $calendarData = [];
        if ($view === 'month') {
            $startOfMonth = $date->copy()->startOfMonth();
            $endOfMonth = $date->copy()->endOfMonth();

            $monthQuery = TaskAssignment::whereBetween('scheduled_date', [$startOfMonth, $endOfMonth]);
            if ($employeeId) $monthQuery->where('employee_id', $employeeId);
            if ($buildingId) $monthQuery->where('building_id', $buildingId);
            if ($category)   $monthQuery->where('category', $category);

            $monthTasks = $monthQuery->get()->groupBy(fn($t) => $t->scheduled_date->format('Y-m-d'));

            $cursor = $startOfMonth->copy();
            while ($cursor->lte($endOfMonth)) {
                $key = $cursor->format('Y-m-d');
                $dayTasks = $monthTasks[$key] ?? collect();
                $total = $dayTasks->count();
                $done = $dayTasks->where('status', 'fait')->count();
                $calendarData[$key] = [
                    'total' => $total,
                    'done'  => $done,
                    // La règle « en retard » du modèle (non terminée, d'avant
                    // aujourd'hui) — pas le seul statut posé par le passage du matin.
                    'late'  => $dayTasks->filter(fn ($t) => $t->is_overdue)->count(),
                    'rate'  => TaskAssignment::tauxDeRealisation($dayTasks),
                ];
                $cursor->addDay();
            }
        }

        // ═══ VUE JOURNALIÈRE ═══
        // Tri par criticité décroissante. CASE portable (MySQL + SQLite) plutôt
        // que FIELD(), qui n'existe pas en SQLite.
        $query = TaskAssignment::with(['employee', 'building', 'plot', 'template'])
            ->forDate($date)
            ->orderBy('scheduled_time')
            ->orderByRaw("CASE priority WHEN 'critique' THEN 1 WHEN 'haute' THEN 2 WHEN 'normale' THEN 3 WHEN 'basse' THEN 4 ELSE 5 END");

        if ($employeeId) $query->where('employee_id', $employeeId);
        if ($buildingId) $query->where('building_id', $buildingId);
        if ($plotId)     $query->where('plot_id', $plotId);
        if ($category)   $query->where('category', $category);
        if ($priority)   $query->where('priority', $priority);
        if ($filter === 'pending') $query->pending();
        elseif ($filter === 'done') $query->completed();

        $tasks = $query->get();
        $stats = $service->getDashboardStats($date, $this->farmId());

        $overdueQuery = TaskAssignment::overdue()->with(['employee', 'building']);
        if ($employeeId) $overdueQuery->where('employee_id', $employeeId);
        $overdueTasks = $overdueQuery->get();

        return view('tasks.index', compact(
            'tasks', 'stats', 'date', 'view', 'filter', 'employees', 'buildings',
            'overdueTasks', 'filteredEmployee', 'activeFilters', 'calendarData', 'canSeeAll'
        ));
    }

    public function generate(Request $request, TaskSchedulerService $service)
    {
        if (Gate::denies('planning.M')) return back()->with('error', 'Non autorisé.');

        $date = Carbon::parse($request->input('date', now()->toDateString()));
        $result = $service->generateForDate($date, $this->farmId());

        return back()->with('success', "{$result['created']} tâches générées pour le {$date->format('d/m/Y')}, {$result['overdue']} marquées en retard.");
    }

    public function complete(Request $request, TaskAssignment $task)
    {
        // Le TITULAIRE coche sa tâche sans aucun droit ; l'encadrement
        // (planning.M) peut la clore pour autrui. Même règle que
        // SyncService::taskComplete côté terrain.
        $myEmployeeId = Auth::user()?->employee?->id;
        $isOwner = $task->employee_id !== null && $task->employee_id === $myEmployeeId;

        if (! $isOwner && Gate::denies('planning.M')) {
            return back()->with('error', 'Non autorisé.');
        }

        // Déjà faite : rien à refaire. Re-cocher écrasait QUI l'avait faite et
        // QUAND, relançait la validation d'étape du protocole et la journalisait
        // à nouveau. Le terrain répond déjà « déjà synchronisé ».
        if ($task->status === 'fait') {
            return back()->with('info', __('Cette tâche est déjà faite.'));
        }

        /*
         * VERROU DE PRISE — la deuxième règle que seule la synchro tenait.
         *
         * Une tâche PRISE par un autre technicien (« en cours », prise non
         * expirée) ne peut pas être clôturée à sa place : sinon le verrou est
         * contournable en passant par le bureau au lieu du téléphone. C'est
         * exactement ce que la synchro dit éviter, en sautant l'étape
         * « prendre ».
         */
        if ($task->isClaimedByOther(Auth::id())) {
            return back()->with('error',
                'Tâche en cours par ' . ($task->claimant?->name ?? '—')
                . ' — impossible de la valider à sa place.'
            );
        }

        /*
         * PREUVE D'EXÉCUTION.
         *
         * La valeur chiffrée se saisit ici (le champ est proposé par la liste) ;
         * la photo, non — elle atteste d'un geste fait AU TERRAIN, et rien au
         * bureau ne peut en tenir lieu. Le refus dit par où passer.
         */
        $proofValue = $request->input('proof_value');

        if ($manque = $task->missingProof($request->input('photo_path'), $proofValue)) {
            return back()->with('error', $task->proof_type === 'photo'
                ? $manque . ' Validez-la depuis l\'application mobile, sur place.'
                : $manque
            );
        }

        $task->update([
            'status'           => 'fait',
            'completed_at'     => now(),
            'completed_by'     => Auth::id(),
            'completion_notes' => $request->input('notes'),
            'proof_value'      => $task->proof_type === 'valeur' ? $proofValue : $task->proof_value,
        ]);

        // Boucle de retour itinéraire technique (S1) : sans elle, le calendrier
        // dirait « fait » et l'itinéraire continuerait d'afficher « en retard ».
        $task->recordProtocolCompletion(Auth::id(), $request->input('notes'));

        $task->logLifecycle('completed', ['statut' => 'fait', 'origine' => 'bureau']);

        return back()->with('success', "✅ \"{$task->title}\" terminée.");
    }

    public function assign(Request $request, TaskAssignment $task)
    {
        if (Gate::denies('planning.M')) return back()->with('error', 'Non autorisé.');

        if ($task->status === 'fait') return back()->with('error', __('Cette tâche est déjà faite.'));

        $validated = $request->validate(['employee_id' => ['required', \App\Support\Ferme::employe()]]);

        // On relit l'employé par la MÊME règle que le sélecteur qui l'a proposé.
        // `Employee::find()` réappliquait le filtre de ferme : pour un agent
        // PRÊTÉ il renvoyait null, et les deux garde-fous ci-dessous étaient
        // alors SILENCIEUSEMENT sautés (`if ($employee && …)`) — on pouvait
        // affecter une tâche à quelqu'un en congé sans qu'un mot soit dit.
        $employee = \App\Models\Employee::assignableInCurrentFarm()->find($validated['employee_id']);

        if (! $employee) {
            return back()->with('error', "Cet employé n'est pas affectable sur cette ferme.");
        }

        // Garde-fou disponibilité : pas d'affectation à un employé en congé à la date prévue.
        $date = \Illuminate\Support\Carbon::parse($task->scheduled_date);
        if ($employee->isOnLeaveOn($date)) {
            return back()->with('error', "{$employee->first_name} est en congé le {$date->format('d/m/Y')}. Choisissez un collègue disponible.");
        }

        if ($mismatch = $this->departmentMismatch($employee, $task->category)) {
            return back()->with('error', $mismatch);
        }

        $task->update($validated);

        // On nomme l'employé DÉJÀ chargé : relire par la relation exposait au
        // même trou (agent prêté, dossier archivé entre-temps) et faisait planter
        // la confirmation d'une affectation pourtant enregistrée.
        return back()->with('success', "Tâche assignée à {$employee->first_name}.");
    }

    /** Sa propre tâche : sans droit Planning, comme au terrain (CreatePersonalTask). */
    public function storePersonal(Request $request, \App\Actions\Task\CreatePersonalTask $action)
    {
        if (! $action::autorise(Auth::user())) {
            return back()->with('error', __('Votre compte n’est rattaché à aucune fiche employé.'));
        }

        $tache = $action->execute($request->validate($action::regles()), Auth::user());

        return back()->with('success', __('Tâche « :titre » ajoutée à votre liste.', ['titre' => $tache->title]));
    }

    public function storeManual(Request $request)
    {
        if (Gate::denies('planning.C')) return back()->with('error', 'Non autorisé.');

        $validated = $request->validate([
            'title'           => 'required|string|max:255',
            // Liste contrainte, dérivée de TaskTemplate::CATEGORIES : « string »
            // acceptait n'importe quel libellé, y compris une faute de frappe
            // qui rendait la tâche invisible de tous les filtres.
            'category'        => ['required', \Illuminate\Validation\Rule::in(array_keys(\App\Models\TaskTemplate::CATEGORIES))],
            'employee_id'     => ['nullable', \App\Support\Ferme::employe()],
            'building_id'     => ['nullable', \App\Support\Ferme::existe('buildings')],
            'scheduled_date'  => 'required|date',
            'scheduled_time'  => 'nullable|date_format:H:i',
            'priority'        => 'required|in:basse,normale,haute,critique',
            'description'     => 'nullable|string|max:500',
        ]);

        if ($motif = $this->refusDAffectation($validated)) {
            return back()->with('error', $motif)->withInput();
        }

        TaskAssignment::create(array_merge($validated, [
            'farm_id'           => $this->farmId(),
            'status'            => 'a_faire',
            'is_auto_generated' => false,
            // Sans employé désigné → tâche de POOL (libre-service) : le premier
            // ouvrier qui la prend se l'attribue.
            'is_pool'           => empty($validated['employee_id']),
        ]));

        return back()->with('success', "Tâche \"{$validated['title']}\" créée.");
    }

    /**
     * Pourquoi cet employé ne peut pas recevoir cette tâche — ou null.
     * Affectable sur ce site, présent à la date, du bon service : à la création
     * COMME à la modification, qui ne vérifiait rien.
     */
    private function refusDAffectation(array $saisie): ?string
    {
        if (empty($saisie['employee_id'])) {
            return null;
        }

        // Même règle que le sélecteur (cf. assign) : `find()` sautait les
        // garde-fous pour un agent prêté au lieu de les appliquer.
        $employee = Employee::assignableInCurrentFarm()->find($saisie['employee_id']);
        if (! $employee) {
            return "Cet employé n'est pas affectable sur cette ferme.";
        }

        $date = \Illuminate\Support\Carbon::parse($saisie['scheduled_date']);
        if ($employee->isOnLeaveOn($date)) {
            return "{$employee->first_name} est en congé le {$date->format('d/m/Y')}. Choisissez un collègue disponible.";
        }

        return $this->departmentMismatch($employee, $saisie['category']);
    }

    public function edit(TaskAssignment $task)
    {
        if (Gate::denies('planning.M')) return back()->with('error', 'Non autorisé.');
        if ($task->status === 'fait') return back()->with('error', 'Impossible de modifier une tâche terminée.');

        $employees = Employee::assignableInCurrentFarm()->orderBy('first_name')->get();
        $buildings = Building::physical()->orderBy('name')->get();

        return view('tasks.edit', compact('task', 'employees', 'buildings'));
    }

    public function update(Request $request, TaskAssignment $task)
    {
        if (Gate::denies('planning.M')) return back()->with('error', 'Non autorisé.');
        if ($task->status === 'fait') return back()->with('error', 'Impossible de modifier une tâche terminée.');

        $validated = $request->validate([
            'title'           => 'required|string|max:255',
            // Liste contrainte, dérivée de TaskTemplate::CATEGORIES : « string »
            // acceptait n'importe quel libellé, y compris une faute de frappe
            // qui rendait la tâche invisible de tous les filtres.
            'category'        => ['required', \Illuminate\Validation\Rule::in(array_keys(\App\Models\TaskTemplate::CATEGORIES))],
            'employee_id'     => ['nullable', \App\Support\Ferme::employe()],
            'building_id'     => ['nullable', \App\Support\Ferme::existe('buildings')],
            'scheduled_date'  => 'required|date',
            'scheduled_time'  => 'nullable',
            'priority'        => 'required|in:basse,normale,haute,critique',
            'description'     => 'nullable|string|max:500',
            'status'          => 'nullable|in:a_faire,en_cours,annule',
        ]);

        // Titulaire, date ou catégorie changés : l'affectation se revérifie. Une
        // simple correction de titre passe, même si l'agent est parti en congé.
        $change = (int) ($validated['employee_id'] ?? 0) !== (int) $task->employee_id
            || \Illuminate\Support\Carbon::parse($validated['scheduled_date'])->toDateString() !== $task->scheduled_date->toDateString()
            || $validated['category'] !== $task->category;
        if ($change && $motif = $this->refusDAffectation($validated)) {
            return back()->with('error', $motif)->withInput();
        }

        $task->update($validated);

        return redirect()->route('tasks.index', ['date' => $task->scheduled_date->toDateString()])
            ->with('success', "Tâche \"{$task->title}\" mise à jour.");
    }

    public function destroy(TaskAssignment $task)
    {
        if (Gate::denies('planning.S')) return back()->with('error', 'Non autorisé.');

        $date = $task->scheduled_date->toDateString();
        $task->delete();

        return redirect()->route('tasks.index', ['date' => $date])->with('success', 'Tâche supprimée.');
    }

    // ─── TEMPLATES ───

    public function templates()
    {
        if (Gate::denies('planning.M')) return back()->with('error', 'Non autorisé.');

        // Les modèles GLOBAUX plus ceux de ce site — même règle que le
        // générateur (`TaskTemplate::forFarm`). Cet écran listait ceux de TOUS
        // les sites : le responsable d'un site pouvait désactiver ou supprimer
        // le modèle d'un autre.
        $templates = TaskTemplate::forFarm($this->farmId())
            ->orderBy('category')->orderBy('scheduled_time')->get();
        $buildings = Building::physical()->orderBy('name')->get();
        $batchTypeOptions = TaskTemplate::batchTypeOptions();
        $plotTypeOptions = TaskTemplate::plotTypeOptions();

        return view('tasks.templates', compact('templates', 'buildings', 'batchTypeOptions', 'plotTypeOptions'));
    }

    public function storeTemplate(Request $request)
    {
        if (Gate::denies('planning.M')) return back()->with('error', 'Non autorisé.');

        $validated = $request->validate([
            'name'             => 'required|string|max:255',
            'category'         => ['required', \Illuminate\Validation\Rule::in(array_keys(\App\Models\TaskTemplate::CATEGORIES))],
            'frequency'        => 'required|in:quotidien,hebdo,mensuel,ponctuel',
            'days_of_week'     => 'nullable|array',
            'days_of_week.*'   => 'integer|min:1|max:7',
            // Saisonnalité (S1) : aucun mois coché = toute l'année.
            'months'           => 'nullable|array',
            'months.*'         => 'integer|min:1|max:12',
            /*
             * UN MODÈLE MENSUEL SANS JOUR NE SE DÉCLENCHE JAMAIS.
             *
             * `shouldRunOnDay` compare `$date->day === $this->day_of_month` :
             * avec `null`, c'est faux les 31 jours du mois, indéfiniment. Le
             * formulaire proposait « Mensuel » et ne demandait pas le jour —
             * la tâche était créée, active, et invisible pour toujours.
             */
            'day_of_month'     => 'required_if:frequency,mensuel|nullable|integer|min:1|max:31',
            'scheduled_time'   => 'nullable',
            'duration_minutes' => 'required|integer|min:5|max:480',
            'priority'         => 'required|in:basse,normale,haute,critique',
            'per_building'     => 'nullable',
            'per_plot'         => 'nullable',
            'batch_types'      => 'nullable|array',
            'batch_types.*'    => 'string',
            'plot_types'       => 'nullable|array',
            'plot_types.*'     => 'string',
            'description'      => 'nullable|string|max:500',
            'is_pool'          => 'nullable',
            'proof_type'       => 'nullable|in:aucune,photo,valeur',
            'proof_label'      => 'nullable|string|max:255',
            'proof_unit'       => 'nullable|string|max:20',
        ]);

        $icons = ['alimentation' => 'fa-bowl-food', 'collecte' => 'fa-egg', 'controle' => 'fa-clipboard-check',
                   'nettoyage' => 'fa-broom', 'sante' => 'fa-heart-pulse', 'maintenance' => 'fa-wrench'];
        $icons += ['irrigation' => 'fa-droplet', 'sarclage' => 'fa-trowel', 'traitement' => 'fa-spray-can-sparkles', 'fertilisation' => 'fa-flask', 'recolte' => 'fa-basket-shopping', 'semis' => 'fa-seedling', 'controle' => 'fa-clipboard-check'];
        $colors = ['alimentation' => 'amber', 'collecte' => 'emerald', 'controle' => 'blue',
                    'nettoyage' => 'purple', 'sante' => 'rose', 'maintenance' => 'slate'];
        $colors += ['irrigation' => 'cyan', 'sarclage' => 'amber', 'traitement' => 'rose', 'fertilisation' => 'green', 'recolte' => 'emerald', 'semis' => 'lime'];

        if (isset($validated['per_building'])) {
            $targetType = 'building';
        } elseif (isset($validated['per_plot'])) {
            $targetType = 'plot';
        } else {
            $targetType = 'farm';
        }

        TaskTemplate::create([
            'name'             => $validated['name'],
            'category'         => $validated['category'],
            'frequency'        => $validated['frequency'],
            'days_of_week'     => $validated['days_of_week'] ?? null,
            'months'           => $validated['months'] ?? null,
            'day_of_month'     => $validated['frequency'] === 'mensuel' ? $validated['day_of_month'] : null,
            'scheduled_time'   => $validated['scheduled_time'] ?? null,
            'duration_minutes' => $validated['duration_minutes'],
            'priority'         => $validated['priority'],
            'per_building'     => isset($validated['per_building']),
            'batch_types'      => !empty($validated['batch_types']) ? $validated['batch_types'] : null,
            'plot_types'       => !empty($validated['plot_types']) ? $validated['plot_types'] : null,
            'description'      => $validated['description'] ?? null,
            'is_pool'          => $request->boolean('is_pool'),
            'proof_type'       => $validated['proof_type'] ?? 'aucune',
            'proof_label'      => ($validated['proof_type'] ?? 'aucune') !== 'aucune' ? ($validated['proof_label'] ?? null) : null,
            'proof_unit'       => ($validated['proof_type'] ?? 'aucune') === 'valeur' ? ($validated['proof_unit'] ?? null) : null,
            'icon'             => $icons[$validated['category']] ?? 'fa-circle',
            'color'            => $colors[$validated['category']] ?? 'slate',
            'target_type'      => $targetType,
            'is_active'        => true,
        ]);

        return back()->with('success', "Template \"{$validated['name']}\" créé.");
    }

    public function editTemplate(TaskTemplate $template)
    {
        if (Gate::denies('planning.M')) return back()->with('error', 'Non autorisé.');
        $batchTypeOptions = TaskTemplate::batchTypeOptions();
        return view('tasks.edit-template', compact('template', 'batchTypeOptions'));
    }

    public function updateTemplate(Request $request, TaskTemplate $template)
    {
        if (Gate::denies('planning.M')) return back()->with('error', 'Non autorisé.');

        $validated = $request->validate([
            'name'             => 'required|string|max:255',
            'category'         => ['required', \Illuminate\Validation\Rule::in(array_keys(\App\Models\TaskTemplate::CATEGORIES))],
            'frequency'        => 'required|in:quotidien,hebdo,mensuel,ponctuel',
            'days_of_week'     => 'nullable|array',
            'days_of_week.*'   => 'integer|min:1|max:7',
            /*
             * LES MOIS ÉTAIENT PROPOSÉS PAR L'ÉCRAN ET IGNORÉS PAR LA PORTE.
             *
             * `edit-template.blade.php` rend douze cases `months[]`, pré-cochées
             * depuis le modèle. La création les enregistre ; la MODIFICATION ne
             * les validait ni ne les écrivait. Décocher « saison des pluies »
             * puis enregistrer ne changeait rien, sans le moindre message.
             *
             * La saisonnalité ne pouvait donc se régler qu'à la création, et
             * jamais se corriger — alors que c'est précisément un réglage qu'on
             * ajuste après une première saison.
             */
            'months'           => 'nullable|array',
            'months.*'         => 'integer|min:1|max:12',
            'day_of_month'     => 'required_if:frequency,mensuel|nullable|integer|min:1|max:31',
            'scheduled_time'   => 'nullable',
            'duration_minutes' => 'required|integer|min:5|max:480',
            'priority'         => 'required|in:basse,normale,haute,critique',
            'per_building'     => 'nullable',
            'per_plot'         => 'nullable',
            'batch_types'      => 'nullable|array',
            'plot_types'       => 'nullable|array',
            'plot_types.*'     => 'string',
            'description'      => 'nullable|string|max:500',
            'is_pool'          => 'nullable',
            'proof_type'       => 'nullable|in:aucune,photo,valeur',
            'proof_label'      => 'nullable|string|max:255',
            'proof_unit'       => 'nullable|string|max:20',
        ]);

        if (isset($validated['per_building'])) {
            $targetType = 'building';
        } elseif (isset($validated['per_plot'])) {
            $targetType = 'plot';
        } else {
            $targetType = 'farm';
        }

        $template->update([
            'name'             => $validated['name'],
            'category'         => $validated['category'],
            'frequency'        => $validated['frequency'],
            'days_of_week'     => $validated['days_of_week'] ?? null,
            'months'           => $validated['months'] ?? null,
            'day_of_month'     => $validated['frequency'] === 'mensuel' ? $validated['day_of_month'] : null,
            'scheduled_time'   => $validated['scheduled_time'] ?? null,
            'duration_minutes' => $validated['duration_minutes'],
            'priority'         => $validated['priority'],
            'per_building'     => isset($validated['per_building']),
            'batch_types'      => !empty($validated['batch_types']) ? $validated['batch_types'] : null,
            'plot_types'       => !empty($validated['plot_types']) ? $validated['plot_types'] : null,
            'description'      => $validated['description'] ?? null,
            'is_pool'          => $request->boolean('is_pool'),
            'proof_type'       => $validated['proof_type'] ?? 'aucune',
            'proof_label'      => ($validated['proof_type'] ?? 'aucune') !== 'aucune' ? ($validated['proof_label'] ?? null) : null,
            'proof_unit'       => ($validated['proof_type'] ?? 'aucune') === 'valeur' ? ($validated['proof_unit'] ?? null) : null,
            'target_type'      => $targetType,
        ]);

        return redirect()->route('tasks.templates')->with('success', "Template \"{$template->name}\" mis à jour.");
    }

    public function destroyTemplate(TaskTemplate $template)
    {
        if (Gate::denies('planning.S')) return back()->with('error', 'Non autorisé.');

        $name = $template->name;
        $template->delete();

        return back()->with('success', "Template \"{$name}\" supprimé.");
    }

    public function toggleTemplate(TaskTemplate $template)
    {
        if (Gate::denies('planning.M')) return back()->with('error', 'Non autorisé.');

        $template->update(['is_active' => ! $template->is_active]);
        $state = $template->is_active ? 'activé' : 'désactivé';

        return back()->with('success', "\"{$template->name}\" {$state}.");
    }
}
