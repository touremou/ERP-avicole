<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeLeave;
use App\Models\PayrollPeriod;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Services\NotificationHub;
use App\Services\PayrollService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PayrollController extends Controller
{
    // ─── PAIE ───

    public function index()
    {
        if (Gate::denies('rh.L')) return redirect()->route('dashboard')->with('error', 'Accès restreint.');

        $periods = PayrollPeriod::withCount('payslips')
            ->orderByDesc('year')->orderByDesc('month')
            ->paginate((int) setting('general.items_per_page', 20));

        $currentMonth = now()->format('Y-m');
        $hasCurrent = PayrollPeriod::where('year', now()->year)->where('month', now()->month)->exists();

        return view('payroll.index', compact('periods', 'currentMonth', 'hasCurrent'));
    }

    public function createPeriod(Request $request)
    {
        if (Gate::denies('rh.C')) return back()->with('error', 'Non autorisé.');

        $validated = $request->validate([
            'year'  => 'required|integer|min:2024|max:2030',
            'month' => 'required|integer|min:1|max:12',
        ]);

        $start = Carbon::create($validated['year'], $validated['month'], 1);
        $end = $start->copy()->endOfMonth();

        $period = PayrollPeriod::firstOrCreate(
            ['year' => $validated['year'], 'month' => $validated['month']],
            [
                'label'      => $start->translatedFormat('F Y'),
                'start_date' => $start,
                'end_date'   => $end,
                'status'     => 'brouillon',
            ]
        );

        return redirect()->route('payroll.show', $period)
            ->with('success', "Période {$period->label} créée.");
    }

    public function show(PayrollPeriod $period)
    {
        if (Gate::denies('rh.L')) return back()->with('error', 'Accès restreint.');

        $period->load(['payslips.employee', 'payslips.lines']);

        $kpi = [
            'total_employees' => $period->payslips->count(),
            'total_brut'      => $period->payslips->sum('base_salary'),
            'total_primes'    => $period->payslips->sum('total_primes'),
            'total_deductions' => $period->payslips->sum('total_deductions'),
            'total_net'       => $period->payslips->sum('net_salary'),
            'paid_count'      => $period->payslips->where('payment_status', 'paye')->count(),
            'pending_count'   => $period->payslips->where('payment_status', 'en_attente')->count(),
        ];

        return view('payroll.show', compact('period', 'kpi'));
    }

    public function generate(Request $request, PayrollPeriod $period, PayrollService $service)
    {
        if (Gate::denies('rh.M')) return back()->with('error', 'Non autorisé.');

        /*
         * UNE APPROBATION NE SE DÉFAIT PAS PAR EFFET DE BORD.
         *
         * Ce refus ne connaissait que « payé », et `PayrollService` réécrit le
         * statut sans condition (`$period->update(['status' => 'calcule'])`).
         * Une période VALIDÉE y redescendait donc en « calculée » en conservant
         * `validated_by` et `validated_at` : une période « calculée » portant la
         * signature d'un validateur, alors que `validatePeriod` déclare quinze
         * lignes plus bas « on ne ré-horodate JAMAIS une validation ».
         *
         * L'écran cache bien le bouton hors brouillon, mais la route l'accepte :
         * un retour arrière du navigateur ou un second onglet suffisait.
         *
         * Pour re-générer une paie approuvée, on la ROUVRE d'abord — `rh.S`, le
         * rang de l'approbation, ce qui en retire la signature.
         */
        if (in_array($period->status, ['valide', 'paye'], true)) {
            return back()->with('error', $period->status === 'paye'
                ? 'Cette période est déjà payée et verrouillée.'
                : "La période {$period->label} est validée : rouvrez-la (administrateur) "
                    . 'avant de la re-générer — cela retire la validation.');
        }

        // BLOCAGE DOUX : une période sans AUCUN pointage produit la même paie
        // qu'un mois de présence parfaite — les jours non pointés sont présumés
        // travaillés. Générer sans le savoir, c'est payer des absences.
        //
        // On refuse UNE FOIS, en disant quoi faire, puis on laisse passer sur
        // confirmation explicite. Un blocage dur ferait saisir n'importe quoi
        // pour débloquer la paie : le pointage deviendrait une formalité, et la
        // mesure perdrait tout sens.
        if (! $request->boolean('confirm_no_attendance') && $service->pointedDaysIn($period) === 0) {
            return back()->with('error',
                "Aucun pointage n'a été enregistré sur {$period->label}. La paie présumerait "
                . 'TOUS les jours travaillés et les règlerait en entier — une absence non pointée '
                . 'serait payée. Saisissez les présences, ou confirmez la génération sans pointage.'
            )->with('confirm_no_attendance_period', $period->id);
        }

        $result = $service->generatePayroll($period);

        $message = "{$result['created']} fiches générées, {$result['skipped']} déjà existantes.";

        // Un dossier « Actif » dont le contrat ne couvre AUCUN jour de la période
        // ne produit pas de bulletin — le dire, sinon l'absence de fiche passe
        // pour un oubli du logiciel.
        if (($result['out_of_contract'] ?? 0) > 0) {
            $message .= " {$result['out_of_contract']} dossier(s) hors contrat sur la période"
                . " (embauche postérieure ou terme dépassé) : aucun bulletin produit.";
        }

        // Aucun pointage sur la période : la paie a tout présumé travaillé. Le
        // rapport de présence affichera des zéros, et le rapprochement des deux
        // écrans est impossible sans cette phrase.
        if (($result['pointed_days'] ?? null) === 0) {
            $message .= " ⚠️ Aucun pointage n'a été enregistré sur cette période :"
                . ' tous les jours sont présumés travaillés. Les déductions affichées'
                . " proviennent des dates de contrat, pas des absences.";
        }

        return back()->with('success', $message);
    }

    public function addLine(Request $request, Payslip $payslip)
    {
        if (Gate::denies('rh.M')) return back()->with('error', 'Non autorisé.');

        if ($payslip->isLocked()) {
            return back()->with('error', 'Bulletin déjà payé : aucune prime ni déduction ne peut être ajoutée.');
        }

        $validated = $request->validate([
            'type'     => 'required|in:prime,deduction',
            'label'    => 'required|string|max:255',
            'amount'   => 'required|integer|min:1',
            'category' => 'nullable|string|max:50',
        ]);

        PayslipLine::create(array_merge($validated, ['payslip_id' => $payslip->id]));
        $payslip->recalculate();

        $label = $validated['type'] === 'prime' ? 'Prime' : 'Déduction';
        return back()->with('success', "{$label} \"{$validated['label']}\" ajoutée : " . number_format($validated['amount']) . " GNF.");
    }

    /**
     * Enregistre des heures supplémentaires : crée/maj une prime calculée au
     * taux horaire majoré (paramètre rh.overtime_rate). Base mensuelle de
     * référence : 26 jours × 8 h = 208 h.
     */
    public function recordOvertime(Request $request, Payslip $payslip)
    {
        if (Gate::denies('rh.M')) return back()->with('error', 'Non autorisé.');

        if ($payslip->isLocked()) {
            return back()->with('error', 'Bulletin déjà payé : impossible d\'enregistrer des heures supplémentaires.');
        }

        $validated = $request->validate([
            'hours' => 'required|numeric|min:0.5|max:300',
        ]);

        // Taux horaire = salaire mensuel / durée mensuelle contractuelle. La base
        // (208 h = 26 j × 8 h) est paramétrable selon la convention applicable ;
        // garde-fou contre une valeur nulle/absente (division par zéro).
        $monthlyHours = max(1, (float) setting('rh.monthly_hours', 208));
        $rate         = (float) setting('rh.overtime_rate', 1.5);
        $hourlyRate   = (float) $payslip->base_salary / $monthlyHours;
        $amount       = (int) round($hourlyRate * $validated['hours'] * $rate);

        PayslipLine::updateOrCreate(
            ['payslip_id' => $payslip->id, 'category' => 'heures_sup'],
            [
                'type'   => 'prime',
                'label'  => "Heures sup. ({$validated['hours']} h × {$rate})",
                'amount' => $amount,
            ]
        );

        $payslip->update(['overtime_hours' => $validated['hours']]);
        $payslip->recalculate();

        return back()->with('success', "Heures sup. enregistrées : {$validated['hours']} h → +" . number_format($amount) . ' GNF.');
    }

    public function removeLine(PayslipLine $line)
    {
        if (Gate::denies('rh.M')) return back()->with('error', 'Non autorisé.');

        $payslip = $line->payslip;

        if ($payslip->isLocked()) {
            return back()->with('error', 'Bulletin déjà payé : ses lignes ne peuvent plus être supprimées.');
        }

        $line->delete();
        $payslip->recalculate();

        return back()->with('success', 'Ligne supprimée.');
    }

    public function markPaid(Request $request, Payslip $payslip)
    {
        if (Gate::denies('rh.M')) return back()->with('error', 'Non autorisé.');

        /*
         * DEUX GARDES QUI MANQUAIENT — c'était la SEULE écriture de ce
         * contrôleur à n'en avoir aucune.
         *
         * 1. LA VALIDATION DE LA PÉRIODE ÉTAIT CONTOURNABLE. `validatePeriod`
         *    exige le droit `rh.S` (administrateur) : c'est le moment où
         *    quelqu'un approuve la paie AVANT que l'argent sorte. Mais payer se
         *    fait bulletin par bulletin avec `rh.M` — un responsable pouvait
         *    donc régler toute la paie sans que la période soit validée, et la
         *    garde d'approbation ne servait à rien.
         *
         * 2. UN BULLETIN DÉJÀ PAYÉ POUVAIT ÊTRE REPAYÉ. `update()` réécrivait
         *    `paid_at`, le mode et la référence : la trace du versement réel —
         *    quand, comment, sous quelle référence — était effacée par la
         *    seconde saisie. Pour un promoteur qui suit ses versements de
         *    l'étranger, c'est la seule preuve qu'il possède.
         */
        if ($payslip->payment_status === 'paye') {
            return back()->with('error',
                'Ce bulletin est déjà réglé le ' . optional($payslip->paid_at)->format('d/m/Y')
                . ' : le re-marquer effacerait la trace du versement réel.'
            );
        }

        if (! in_array($payslip->period?->status, ['valide', 'paye'], true)) {
            return back()->with('error',
                "La période {$payslip->period?->label} n'est pas validée (statut : {$payslip->period?->status})."
                . ' La validation par un administrateur précède le paiement.'
            );
        }

        $validated = $request->validate([
            'payment_method'    => 'required|in:especes,orange_money,virement',
            'payment_reference' => 'nullable|string|max:100',
        ]);

        /*
         * LES DEUX GARDES CI-DESSUS SONT EN CARTON EN PARALLÈLE.
         *
         * Elles lisent un bulletin SANS VERROU et HORS TRANSACTION : deux
         * requêtes simultanées — un double-clic sur « Marquer payé » — les
         * passent toutes les deux et marquent le bulletin deux fois. Le
         * versement en trésorerie suit, deux fois, pour un salaire versé une.
         *
         * Même défaut, même remède que la validation de dépense, C1 et C3 :
         * verrou → relecture verrouillante → contrôle → écriture, dans la
         * transaction. Le re-contrôle sous verrou est ce qui sérialise
         * réellement les deux requêtes.
         */
        $dejaRegle = DB::transaction(function () use ($payslip, $validated) {
            $verrouille = Payslip::lockForUpdate()->findOrFail($payslip->id);

            if ($verrouille->payment_status === 'paye') {
                return true;
            }

            $verrouille->update([
                'payment_method'    => $validated['payment_method'],
                'payment_reference' => $validated['payment_reference'] ?? null,
                'payment_status'    => 'paye',
                'paid_at'           => now(),
            ]);

            return false;
        });

        if ($dejaRegle) {
            return back()->with('error',
                'Ce bulletin vient d\'être réglé par une autre saisie : le re-marquer'
                . ' effacerait la trace du versement réel.'
            );
        }

        // Le salaire sort de la caisse : il doit s'y voir. Jamais bloquant —
        // perdre l'enregistrement d'un versement déjà effectué serait pire que
        // perdre son écriture de trésorerie.
        rescue(
            fn () => app(\App\Services\TreasuryPostingService::class)->postPayslip($payslip->fresh(['employee', 'period'])),
            fn ($e) => \Illuminate\Support\Facades\Log::warning("Salaire non comptabilisé en trésorerie : {$e->getMessage()}"),
            report: false
        );

        /*
         * L'ÉTAT TERMINAL DE LA PÉRIODE N'ÉTAIT ÉCRIT PAR PERSONNE.
         *
         * `payroll_periods.status` déclare « paye », et DEUX gardes le lisent —
         * `generate()` refuse de recalculer une période payée, `isLocked()`
         * verrouille les bulletins d'une période payée. Aucune ligne de code ne
         * l'écrivait jamais : les deux gardes étaient donc mortes, et la période
         * restait indéfiniment « validée » alors que tout était réglé.
         *
         * On la clôt quand le DERNIER bulletin est payé : c'est le seul moment
         * où l'affirmation « cette période est payée » devient vraie.
         */
        $periode = $payslip->period;

        if ($periode && $periode->status !== 'paye'
            && $periode->payslips()->where('payment_status', '!=', 'paye')->doesntExist()) {
            $periode->update(['status' => 'paye']);
        }

        return back()->with('success', "Paiement enregistré pour {$payslip->employee->first_name} {$payslip->employee->last_name}.");
    }

    public function validatePeriod(PayrollPeriod $period)
    {
        if (Gate::denies('rh.S')) return back()->with('error', 'Validation réservée aux administrateurs.');

        // Garde de machine à états (audit W1) : brouillon (jamais calculée),
        // déjà validée ou payée → refus ; on ne ré-horodate jamais une validation.
        if ($period->status !== 'calcule') {
            return back()->with('error', "Seule une période calculée peut être validée (statut actuel : {$period->status}).");
        }

        $period->update([
            'status'       => 'valide',
            'validated_by' => Auth::id(),
            'validated_at' => now(),
        ]);

        return back()->with('success', "Période {$period->label} validée.");
    }

    /**
     * Retire l'approbation d'une période et la ramène en « calculée ».
     *
     * Approuver GÈLE les montants : `Payslip::isLocked()` refuse désormais toute
     * prime, déduction ou heure supplémentaire sur une période validée, et
     * `generate()` refuse de la recalculer. Sans marche arrière, une paie
     * approuvée portant une erreur serait incorrigible — et la seule sortie
     * serait justement la porte dérobée qu'on vient de fermer.
     *
     * Cette marche arrière est de MÊME RANG que l'approbation (`rh.S`) : si
     * `rh.M` pouvait rouvrir, il retirerait la validation puis modifierait, et le
     * verrou ne vaudrait pas plus qu'avant.
     *
     * Elle EFFACE la signature. C'est ce qui rend vraie la phrase de
     * `validatePeriod` : on ne ré-horodate pas une validation — on la retire,
     * puis on en pose une neuve, sur les montants qu'on approuve vraiment.
     *
     * Une période PAYÉE ne se rouvre pas : l'argent est sorti.
     */
    public function reopenPeriod(PayrollPeriod $period)
    {
        if (Gate::denies('rh.S')) return back()->with('error', 'Réouverture réservée aux administrateurs.');

        if ($period->status !== 'valide') {
            return back()->with('error',
                "Seule une période validée peut être rouverte (statut actuel : {$period->status})."
            );
        }

        $period->update([
            'status'       => 'calcule',
            'validated_by' => null,
            'validated_at' => null,
        ]);

        return back()->with('success',
            "Période {$period->label} rouverte : la validation a été retirée, les bulletins "
            . 'sont de nouveau modifiables. Une nouvelle validation sera nécessaire avant paiement.'
        );
    }

    // ─── CONGÉS ───

    public function leaves()
    {
        if (Gate::denies('rh.L')) return back()->with('error', 'Accès restreint.');

        // Le sélecteur suit la règle des affectations : `where status = Actif`
        // était filtré par ferme et EXCLUAIT les agents prêtés. Sur un site tenu
        // par des agents prêtés, la liste était donc entièrement VIDE — aucun
        // congé n'y était saisissable.
        $employees = Employee::onStaffInCurrentFarm()->orderBy('first_name')->get();

        // Un congé est classé au dossier de l'agent, donc sur son site d'origine.
        // L'écran doit néanmoins montrer les absences de TOUS ceux qu'on peut
        // affecter ici : sinon on saisit un congé et il disparaît de la liste où
        // on vient de l'inscrire.
        $scope = fn ($query) => $query
            ->withoutGlobalScope(\App\Scopes\FarmScope::class)
            ->whereIn('employee_id', $employees->pluck('id'));

        // NB : $employees porte l'effectif (congés compris), pas seulement les
        // « Actif » — sans quoi approuver un congé en ferait disparaître la ligne.

        $leaves = $scope(EmployeeLeave::with('employee'))
            ->orderByDesc('start_date')
            ->paginate((int) setting('general.items_per_page', 20));

        // KPI congés — sur le même périmètre que la liste, sans quoi les compteurs
        // annonceraient des congés introuvables en dessous.
        $kpi = [
            'pending'    => $scope(EmployeeLeave::query())->where('status', 'demande')->count(),
            // « Qui est absent AUJOURD'HUI » — validé et couvrant la date. Ce
            // compteur lisait `where('status', 'en_cours')`, valeur qu'aucun
            // chemin de l'application n'écrit : il affichait 0 en permanence.
            // Règle unique : cf. EmployeeLeave::scopeActiveOn(), jumeau requête
            // d'isActiveOn().
            'on_leave'   => $scope(EmployeeLeave::query())->activeOn(today())->count(),
            'this_month' => $scope(EmployeeLeave::query())->where('start_date', '>=', now()->startOfMonth())->count(),
        ];

        return view('payroll.leaves', compact('leaves', 'employees', 'kpi'));
    }

    public function storeLeave(Request $request)
    {
        if (Gate::denies('rh.C')) return back()->with('error', 'Non autorisé.');

        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\Ferme::employe()],
            'type'        => 'required|in:conge_annuel,maladie,maternite,sans_solde,absence,formation,autre',
            'start_date'  => 'required|date',
            'end_date'    => 'required|date|after_or_equal:start_date',
            'reason'      => 'nullable|string|max:500',
        ]);

        // Même règle que le sélecteur qui l'a proposé : à l'effectif du site,
        // plus strict que la seule visibilité validée ci-dessus.
        $employee = Employee::onStaffInCurrentFarm()->find($validated['employee_id']);

        if (! $employee) {
            return back()->with('error', "Cet employé n'est pas rattaché à cette ferme.")->withInput();
        }

        // ABSENCE DÉJÀ ENREGISTRÉE SUR CES JOURS. Rien ne l'empêchait : le
        // responsable de site saisissait l'absence, le bureau la ressaisissait,
        // et la paie SOMME les congés qui recoupent la période — les mêmes jours
        // étaient donc déduits DEUX FOIS du salaire, et le solde de congés
        // annuels amputé deux fois à l'approbation. L'agent était sous-payé sans
        // que rien ne le signale.
        if ($conflit = EmployeeLeave::overlapping($employee->id, $validated['start_date'], $validated['end_date'])) {
            return back()->with('error', sprintf(
                'Une absence est déjà enregistrée pour %s du %s au %s (%s, statut : %s).'
                . ' Deux absences sur les mêmes jours seraient déduites deux fois du salaire.',
                $employee->first_name . ' ' . $employee->last_name,
                $conflit->start_date->format('d/m/Y'),
                $conflit->end_date->format('d/m/Y'),
                $conflit->type,
                $conflit->status,
            ))->withInput();
        }

        /*
         * EN JOURS OUVRÉS, comme la paie — le dimanche n'est pas un jour de congé.
         *
         * Ce décompte était CALENDAIRE, et `applyLeaveApproval` en retire autant
         * du droit à congé annuel. La paie, elle, compte en jours ouvrés depuis
         * qu'on l'y a corrigée : « le dimanche n'est pas un jour de congé ». Le
         * raisonnement vaut mot pour mot ici — on ne prélève pas du droit à congé
         * un jour que personne ne travaille.
         *
         * Mesuré : un congé du lundi 8 au lundi 15 juin 2026 (8 calendaires,
         * 7 ouvrés) faisait passer le solde de 30 à 22, quand le bulletin ne
         * portait que 7 jours de congé. L'agent perdait un jour de droit que la
         * paie ne lui décomptait pas, et « Jours de congé utilisés » annonçait 8
         * là où le bulletin montrait 7.
         *
         * `PayrollService::workingDaysBetween()` est la MÊME déclaration que
         * celle dont la paie se sert, elle-même bâtie sur le réglage
         * `rh.rest_day` : il n'y a toujours qu'un seul endroit qui dise quel jour
         * est chômé.
         */
        $days = PayrollService::workingDaysBetween(
            Carbon::parse($validated['start_date'])->startOfDay(),
            Carbon::parse($validated['end_date'])->startOfDay(),
        );

        // Habilité (RH / Manager / Admin = droit rh.S) : la saisie vaut
        // approbation immédiate. Sinon, c'est une simple demande à valider.
        $autoApprove = Gate::allows('rh.S');

        $leave = EmployeeLeave::create(array_merge($validated, [
            // Le congé est classé au DOSSIER de l'agent, donc sur son site
            // d'origine — celui qui le paie. Le classer sur le site de saisie
            // l'aurait rendu invisible à la paie qui doit le compter, et son site
            // d'origine aurait pu lui donner du travail pendant la même absence.
            'farm_id'      => $employee->farm_id,
            'days_count'   => $days,
            'status'       => $autoApprove ? 'approuve' : 'demande',
            'requested_by' => Auth::id(),
            'approved_by'  => $autoApprove ? Auth::id() : null,
            'approved_at'  => $autoApprove ? now() : null,
        ]));

        if ($autoApprove) {
            $this->applyLeaveApproval($leave);
            return back()->with('success', "Congé approuvé : {$days} jours.");
        }

        // Notifier les responsables RH de la nouvelle demande
        rescue(fn() => app(NotificationHub::class)->notifyLeaveRequested($leave));

        return back()->with('success', "Demande de congé enregistrée ({$days} jours) — en attente d'approbation.");
    }

    /**
     * Approuve une demande de congé (réservé aux habilités, droit S).
     */
    public function approveLeave(EmployeeLeave $leave)
    {
        if (Gate::denies('rh.S')) return back()->with('error', "Approbation réservée aux responsables RH (droit S).");

        if ($leave->status !== 'demande') {
            return back()->with('error', 'Cette demande a déjà été traitée.');
        }

        // Le conflit se vérifie AUSSI ici : une demande peut avoir été déposée
        // avant qu'une autre absence soit approuvée sur les mêmes jours. Contrôler
        // à la seule saisie laisserait passer le doublon par le chemin le plus
        // lent — celui qui attend une décision.
        $conflit = EmployeeLeave::overlapping(
            $leave->employee_id,
            $leave->start_date->toDateString(),
            $leave->end_date->toDateString(),
            $leave->id,
        );

        if ($conflit && $conflit->status !== 'demande') {
            return back()->with('error', sprintf(
                'Une absence approuvée couvre déjà ces jours (%s au %s, %s) :'
                . ' l\'approuver déduirait deux fois les mêmes journées.',
                $conflit->start_date->format('d/m/Y'),
                $conflit->end_date->format('d/m/Y'),
                $conflit->type,
            ));
        }

        $leave->update([
            'status'      => 'approuve',
            'approved_by' => Auth::id(),
            'approved_at' => now(),
        ]);
        $this->applyLeaveApproval($leave);

        rescue(fn() => app(NotificationHub::class)->notifyLeaveApproved($leave->fresh()));

        return back()->with('success', "Congé de {$leave->employee->first_name} approuvé.");
    }

    /**
     * Refuse une demande de congé (réservé aux habilités, droit S).
     */
    public function rejectLeave(Request $request, EmployeeLeave $leave)
    {
        if (Gate::denies('rh.S')) return back()->with('error', "Refus réservé aux responsables RH (droit S).");

        $validated = $request->validate(['rejection_reason' => 'required|string|max:500']);

        /*
         * Une demande se refuse ; un congé ACCORDÉ qui n'a pas commencé s'annule
         * par la même porte, et ses jours reviennent au solde. « Retour » disait
         * déjà qu'un tel congé s'annule, sans qu'aucun écran ne le permette : il
         * restait prélevé, et bloquait les mêmes dates.
         */
        $fait = DB::transaction(function () use ($leave, $validated) {
            $conge   = EmployeeLeave::lockForUpdate()->findOrFail($leave->id);
            $accorde = $conge->peutEtreAnnule();
            if ($conge->status !== 'demande' && ! $accorde) {
                return false;
            }

            $conge->update([
                'status'           => 'refuse',
                'approved_by'      => Auth::id(),
                'rejection_reason' => $validated['rejection_reason'],
            ]);
            if ($accorde && $conge->type === 'conge_annuel') {
                $conge->employee?->increment('annual_leave_balance', (int) $conge->days_count);
            }

            return true;
        });

        if (! $fait) {
            return back()->with('error', 'Cette demande a déjà été traitée.');
        }

        rescue(fn() => app(NotificationHub::class)->notifyLeaveRejected($leave->fresh()));

        return back()->with('success', "Demande de {$leave->employee->first_name} refusée.");
    }

    /**
     * Effets d'un congé approuvé : décompte du solde (congé annuel) et bascule
     * du statut employé en « Congé » si le congé est actif aujourd'hui.
     */
    private function applyLeaveApproval(EmployeeLeave $leave): void
    {
        if ($leave->type === 'conge_annuel'
            && \Illuminate\Support\Facades\Schema::hasColumn('employees', 'annual_leave_balance')) {
            $leave->employee?->decrement('annual_leave_balance', $leave->days_count);
        }

        // Le statut « Congé » ne s'applique que si l'absence couvre aujourd'hui.
        if ($leave->isActiveOn(now())) {
            $leave->employee?->update(['status' => 'Congé']);
        }
    }

    /**
     * Délègue les tâches en attente d'un employé absent (sur la fenêtre du
     * congé) vers un collègue disponible. Couvre le cas « un employé en congé
     * doit pouvoir confier ses tâches à un collègue pendant son absence ».
     */
    public function delegateLeaveTasks(Request $request, EmployeeLeave $leave)
    {
        // Un gestionnaire (rh.M) OU l'employé absent lui-même peut déléguer.
        $isManager  = Gate::allows('rh.M');
        $isOwnLeave = $leave->employee?->user_id === Auth::id();

        if (! $isManager && ! $isOwnLeave) {
            return back()->with('error', 'Non autorisé.');
        }

        $validated = $request->validate([
            'delegate_to' => ['required', \App\Support\Ferme::employe()],
        ]);

        // Le délégataire vient du menu « Collègue », alimenté par le même écran :
        // `findOrFail()` réappliquait le filtre de ferme et renvoyait 404 sur un
        // agent prêté — une page « INTROUVABLE » là où le collègue était proposé
        // deux lignes plus haut. On délègue à quelqu'un qui peut travailler ici,
        // donc la règle d'affectation.
        $delegate = Employee::assignableInCurrentFarm()->find($validated['delegate_to']);

        if (! $delegate) {
            return back()->with('error', "Ce collègue n'est pas disponible sur cette ferme.");
        }

        if ($delegate->id === $leave->employee_id) {
            return back()->with('error', "Impossible de déléguer à l'employé absent lui-même.");
        }

        $reassigned = \App\Models\TaskAssignment::where('employee_id', $leave->employee_id)
            ->whereIn('status', ['a_faire', 'en_retard'])
            ->whereDate('scheduled_date', '>=', $leave->start_date->toDateString())
            ->whereDate('scheduled_date', '<=', $leave->end_date->toDateString())
            ->update(['employee_id' => $delegate->id]);

        return back()->with('success',
            "{$reassigned} tâche(s) de {$leave->employee->first_name} déléguée(s) à {$delegate->first_name} {$delegate->last_name}."
        );
    }

    /**
     * RETOUR ANTICIPÉ — l'agent rentre avant la fin de son congé.
     *
     * Cette méthode posait `status = 'termine'` et n'en tirait AUCUNE
     * conséquence. Elle laissait donc la date de fin, le décompte et le solde
     * décrire un congé qui n'a pas eu lieu.
     *
     * ─── MESURÉ ───
     *
     * Un congé annuel du 8 au 22 juin — quinze jours calendaires, TREIZE
     * ouvrés — fait passer le solde de 30 à 17. L'agent est rappelé et revient
     * le 10, après DEUX jours ouvrés :
     *
     *   • son solde reste à 17 — les ONZE jours non pris sont perdus ;
     *   • `end_date` annonce toujours le 22 et `days_count` toujours 13 ;
     *   • il ne peut pas REPOSER ces jours : `overlapping()` compte « termine »
     *     parmi les statuts qui occupent le calendrier, et le congé occupe
     *     encore sa durée d'origine. Il est bloqué par son propre congé ;
     *   • la paie compte TREIZE jours de congé (`['approuve','en_cours',
     *     'termine']`) sur des jours qu'il a travaillés.
     *
     * ─── ET UN CONTRÔLE QUI SAUTAIT ───
     *
     * Aucune garde de statut : « terminer » une demande JAMAIS APPROUVÉE la
     * faisait passer à « termine ». Or approuver exige `rh.S`, terminer se
     * contente de `rh.M` — et la paie compte « termine ». Un gestionnaire
     * pouvait donc faire reconnaître un congé sans l'approbation que le système
     * présente comme le point de contrôle, et sans rien prélever du solde,
     * puisque le décompte n'a lieu qu'à l'approbation.
     *
     * ─── LA RÈGLE POSÉE ───
     *
     * On ne termine que ce qui est EN COURS, et on enregistre ce qui s'est
     * réellement passé : la fin au dernier jour réellement absent, le décompte
     * recalculé par la MÊME déclaration que la paie
     * (`PayrollService::workingDaysBetween`), et les jours non pris RENDUS —
     * symétrique exact de `applyLeaveApproval`.
     */
    public function endLeave(EmployeeLeave $leave)
    {
        if (Gate::denies('rh.M')) return back()->with('error', 'Non autorisé.');

        if (! in_array($leave->status, ['approuve', 'en_cours'], true)) {
            return back()->with('error',
                "Seul un congé approuvé peut être clos par un retour : celui-ci est « {$leave->status} »."
                . ' Une demande se refuse ou s\'approuve, elle ne se termine pas.'
            );
        }

        // Un congé qui n'a pas commencé s'annule ; le clore poserait un jour
        // d'absence que personne n'a pris.
        if ($leave->start_date->copy()->startOfDay()->gt(today())) {
            return back()->with('error',
                'Ce congé ne commence que le ' . $leave->start_date->format('d/m/Y')
                . " : il n'y a pas de retour à enregistrer."
            );
        }

        $rendus = DB::transaction(function () use ($leave) {
            $decompteAvant = (int) $leave->days_count;

            /*
             * Le dernier jour réellement absent est HIER — l'agent est là
             * aujourd'hui. Borné au premier jour du congé : rentrer le jour même
             * de son départ enregistre cette journée-là, et jamais moins.
             */
            // Jamais au-delà de la fin PRÉVUE : cliquer « Retour » trois semaines
            // après la fin d'un congé l'allongeait jusqu'à hier — solde et
            // retenue de salaire compris.
            $finReelle = today()->subDay()
                ->min($leave->end_date->copy()->startOfDay())
                ->max($leave->start_date->copy()->startOfDay());

            $decompteApres = PayrollService::workingDaysBetween(
                $leave->start_date->copy()->startOfDay(),
                $finReelle->copy()->startOfDay(),
            );

            $leave->update([
                'status'     => 'termine',
                'end_date'   => $finReelle->toDateString(),
                'days_count' => $decompteApres,
            ]);

            $leave->employee?->update(['status' => 'Actif']);

            // Symétrique d'`applyLeaveApproval` : elle ne prélève que sur le
            // congé annuel, on ne rend que là.
            $rendus = max(0, $decompteAvant - $decompteApres);

            if ($rendus > 0 && $leave->type === 'conge_annuel'
                && \Illuminate\Support\Facades\Schema::hasColumn('employees', 'annual_leave_balance')) {
                $leave->employee?->increment('annual_leave_balance', $rendus);
            }

            return $rendus;
        });

        $message = "{$leave->employee->first_name} est de retour.";

        if ($rendus > 0) {
            $message .= " {$rendus} jour" . ($rendus > 1 ? 's' : '') . ' non pris'
                . ($rendus > 1 ? ' rendus' : ' rendu') . ' à son solde de congés.';
        }

        return back()->with('success', $message);
    }

    /**
     * Impression d'un bon de paie (avant paiement) ou fiche de paie (après paiement).
     */
    public function printPayslip(Payslip $payslip, Request $request)
    {
        if (Gate::denies('rh.L')) return back()->with('error', 'Accès restreint.');

        $payslip->load(['employee', 'period', 'lines']);
        $type = $request->input('type', $payslip->payment_status === 'paye' ? 'fiche' : 'bon');

        return view('payroll.print', compact('payslip', 'type'));
    }

    /**
     * Historique de paie d'un employé (pour la fiche employé).
     */
    public function employeeHistory(Employee $employee)
    {
        if (Gate::denies('rh.L')) return back()->with('error', 'Accès restreint.');

        $payslips = Payslip::where('employee_id', $employee->id)
            ->with(['period', 'lines'])
            ->orderByDesc('created_at')
            ->paginate((int) setting('general.items_per_page', 20));

        /*
         * PAR LA RELATION DE L'AGENT, pas par une requête filtrée par ferme.
         *
         * Un congé est classé au DOSSIER de l'agent, donc sur son site d'ORIGINE
         * (`storeLeave` : 'farm_id' => $employee->farm_id) — décision métier qui
         * permet à la paie, faite depuis ce site, de compter ses jours.
         * `Employee::leaves()` en tire la conséquence et retire le scope de
         * ferme ; la paie lit par là.
         *
         * Ces deux lectures-ci ne le faisaient pas. Pour un agent PRÊTÉ, consulté
         * depuis son site d'accueil — le seul endroit d'où on le voit travailler
         * — la même page affichait donc un bulletin portant 5 jours de congé, un
         * total « Jours de congé utilisés » à 0, et une liste de congés vide.
         * Deux blocs de la même page se contredisaient, et celui qui se taisait
         * était celui qu'on consulte pour vérifier l'autre.
         */
        $leaves = $employee->leaves()
            ->orderByDesc('start_date')
            ->get();

        $totals = [
            'total_earned'    => Payslip::where('employee_id', $employee->id)->sum('net_salary'),
            'total_primes'    => Payslip::where('employee_id', $employee->id)->sum('total_primes'),
            'total_deductions' => Payslip::where('employee_id', $employee->id)->sum('total_deductions'),
            'months_paid'     => Payslip::where('employee_id', $employee->id)->where('payment_status', 'paye')->count(),
            // Même relation que la liste juste au-dessus, et que la paie : sans
            // elle, ce total annonçait 0 pour un agent prêté.
            'leave_days_used' => $employee->leaves()->whereIn('status', ['approuve', 'en_cours', 'termine'])->sum('days_count'),
        ];

        return view('employees.payroll-history', compact('employee', 'payslips', 'leaves', 'totals'));
    }
}
