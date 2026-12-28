<?php

namespace App\Http\Controllers;

use App\Actions\Expense\ApproveExpense;
use App\Actions\Expense\CancelExpense;
use App\Actions\Expense\CreateExpense;
use App\Http\Requests\Expense\StoreExpenseRequest;
use App\Http\Requests\Expense\UpdateExpenseRequest;
use App\Models\Batch;
use App\Models\Expense;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * ExpenseController — Registre des dépenses (module: depenses).
 *
 * CRUD + workflow de validation (en_attente → valide / annule). Seules les
 * dépenses validées entrent dans les résultats financiers (cf. ReportController
 * et Batch::getNetMarginAttribute).
 */
class ExpenseController extends Controller
{
    public function index(Request $request)
    {
        if (Gate::denies('depenses.L')) {
            return redirect()->route('dashboard');
        }

        $from = Carbon::parse($request->get('date_from', now()->startOfMonth()->toDateString()))->startOfDay();
        $to   = Carbon::parse($request->get('date_to', now()->toDateString()))->endOfDay();

        $query = Expense::with(['batch:id,code', 'user:id,name'])
            ->betweenDates($from, $to)
            ->byCategory($request->get('category'))
            ->byStatus($request->get('status'));

        if ($request->filled('search')) {
            $search = $request->get('search');
            $query->where(fn ($q) => $q->where('label', 'LIKE', "%{$search}%")
                ->orWhere('reference', 'LIKE', "%{$search}%")
                ->orWhere('supplier_name', 'LIKE', "%{$search}%"));
        }

        $expenses = $query->orderByDesc('expense_date')->orderByDesc('id')
            ->paginate(setting('general.items_per_page', 20))
            ->withQueryString();

        // Statistiques sur la période filtrée.
        $base = Expense::betweenDates($from, $to);
        $stats = [
            'total_valide'   => (float) (clone $base)->where('status', 'valide')->sum('amount'),
            'total_attente'  => (float) (clone $base)->where('status', 'en_attente')->sum('amount'),
            'count_attente'  => (clone $base)->where('status', 'en_attente')->count(),
            'by_category'    => (clone $base)->where('status', 'valide')
                ->selectRaw('category, SUM(amount) as total')
                ->groupBy('category')->pluck('total', 'category'),
        ];

        return view('expenses.index', [
            'expenses'   => $expenses,
            'stats'      => $stats,
            'categories' => Expense::CATEGORIES,
            'from'       => $from,
            'to'         => $to,
        ]);
    }

    public function create()
    {
        if (Gate::denies('depenses.C')) {
            return back()->with('error', 'Action non autorisée.');
        }

        return view('expenses.create', [
            'categories'     => Expense::CATEGORIES,
            'paymentMethods' => Expense::PAYMENT_METHODS,
            'batches'        => Batch::imputable()->live()->orderBy('code')->get(['id', 'code']), // actifs ET soldés : derniers coûts
            'treasuryAccounts' => \App\Models\TreasuryAccount::active()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(StoreExpenseRequest $request, CreateExpense $action)
    {
        $expense = $action->execute($request->validated(), $request->file('justificatif'));

        return redirect()->route('expenses.index')
            ->with('success', "Dépense {$expense->reference} enregistrée (en attente de validation).");
    }

    public function show(Expense $expense)
    {
        if (Gate::denies('depenses.L')) {
            return back();
        }

        $expense->load(['batch:id,code', 'user:id,name', 'approver:id,name']);

        return view('expenses.show', compact('expense'));
    }

    public function edit(Expense $expense)
    {
        if (Gate::denies('depenses.M')) {
            return back();
        }

        if ($expense->status !== 'en_attente') {
            return back()->with('error', 'Seule une dépense en attente peut être modifiée.');
        }

        return view('expenses.edit', [
            'expense'        => $expense,
            'treasuryAccounts' => \App\Models\TreasuryAccount::active()->orderBy('name')->get(['id', 'name']),
            'categories'     => Expense::CATEGORIES,
            'paymentMethods' => Expense::PAYMENT_METHODS,
            'batches'        => Batch::imputable()->live()->orderBy('code')->get(['id', 'code']), // actifs ET soldés : derniers coûts
        ]);
    }

    public function update(UpdateExpenseRequest $request, Expense $expense)
    {
        if ($expense->status !== 'en_attente') {
            return back()->with('error', 'Seule une dépense en attente peut être modifiée.');
        }

        $data = $request->validated();

        // Remplacement du justificatif : on purge l'ancien fichier pour ne pas
        // laisser d'orphelins sur le disque (même garde-fou que UpdateEmployee).
        if ($request->hasFile('justificatif')) {
            // La purge vise les DEUX emplacements : l'ancien fichier peut encore
            // être sur le disque servi en statique, et l'y laisser reviendrait à
            // garder publiquement lisible une pièce qu'on vient de remplacer.
            \App\Support\ReceiptStorage::delete($expense->justificatif_path);

            $data['justificatif_path'] = \App\Support\ReceiptStorage::store($request->file('justificatif'));
        }

        $expense->update($data);

        return redirect()->route('expenses.show', $expense)->with('success', 'Dépense mise à jour.');
    }

    /**
     * Télécharge le justificatif d'une dépense (facture, reçu, note de frais).
     */
    public function downloadJustificatif(Expense $expense)
    {
        if (Gate::denies('depenses.L')) {
            return back()->with('error', 'Action non autorisée.');
        }

        // Le fichier peut être sur le disque privé (nouveau) ou sur l'ancien, si
        // la migration de déplacement n'a pas pu tout traiter : une pièce
        // comptable ne doit pas devenir introuvable pour cette raison.
        $disque = \App\Support\ReceiptStorage::diskFor($expense->justificatif_path);

        if (! $disque) {
            return back()->with('error', 'Aucun justificatif disponible pour cette dépense.');
        }

        $extension = pathinfo($expense->justificatif_path, PATHINFO_EXTENSION);

        return $disque->download(
            $expense->justificatif_path,
            "justificatif-{$expense->reference}.{$extension}"
        );
    }

    public function approve(Expense $expense, ApproveExpense $action)
    {
        if (Gate::denies('depenses.M')) {
            return back()->with('error', 'Action non autorisée.');
        }

        try {
            $action->execute($expense);
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Dépense {$expense->reference} validée et intégrée aux résultats.");
    }

    public function cancel(Request $request, Expense $expense, CancelExpense $action)
    {
        if (Gate::denies('depenses.M')) {
            return back()->with('error', 'Action non autorisée.');
        }

        // Dépense MIROIR d'un achat : l'annuler seule sortait le coût du
        // résultat en laissant la facture due ou les litres dans la cuve.
        if ($origine = $expense->pieceDOrigine()) {
            return back()->with('error', __('Cette dépense vient de :piece : annulez cette pièce, la dépense suivra.', ['piece' => $origine]));
        }

        $action->execute($expense, $request->input('reason'));

        return back()->with('success', "Dépense {$expense->reference} annulée.");
    }

    public function destroy(Expense $expense)
    {
        if (Gate::denies('depenses.S')) {
            return back()->with('error', 'Action non autorisée.');
        }

        /*
         * UNE DÉPENSE VALIDÉE NE SE SUPPRIME PAS — ELLE S'ANNULE.
         *
         * `update()`, vingt lignes plus haut, refuse déjà de toucher une dépense
         * qui n'est plus en attente : « Seule une dépense en attente peut être
         * modifiée. » La suppression, elle, ne vérifiait rien — et c'est le
         * geste le plus destructeur des deux.
         *
         * Mesuré sur une dépense de 2 000 000 GNF validée le 10 juillet,
         * supprimée en août :
         *
         *   • les charges de JUILLET tombent de 2 000 000 à 0 — un mois arrêté,
         *     dont le résultat remonte d'autant ;
         *   • l'écriture de trésorerie passe de 1 à 0. `reverseFor()` SUPPRIME
         *     le mouvement au lieu de le contre-passer : l'argent est bien sorti
         *     de la caisse en juillet, et le grand-livre dit désormais que non.
         *     Le solde étant corrigé du même geste, aucun écart n'est
         *     détectable par le contrôle de cohérence.
         *
         * Le modèle déclare pourtant la sortie : STATUSES = en_attente, valide,
         * ANNULE. L'annulation garde la pièce, sa trace et son motif ; la
         * suppression efface tout. Le refus renvoie donc vers elle.
         */
        if ($expense->status !== 'en_attente') {
            return back()->with('error',
                "La dépense {$expense->reference} est {$expense->status} : elle est entrée dans le compte "
                . "de résultat et au grand-livre de caisse. Annulez-la plutôt — l'annulation conserve la "
                . 'pièce et son motif.'
            );
        }

        $expense->delete();

        return redirect()->route('expenses.index')->with('success', 'Dépense supprimée.');
    }
}
