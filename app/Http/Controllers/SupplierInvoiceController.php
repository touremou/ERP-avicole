<?php

namespace App\Http\Controllers;

use App\Models\Provider;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\TreasuryAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * SupplierInvoiceController — Achats fournisseurs & dettes (module: depenses).
 *
 * Compte à payer symétrique des ventes : achat = débit, règlement = crédit.
 * À la validation, l'achat poste UNE dépense au registre (source unique P&L).
 */
class SupplierInvoiceController extends Controller
{
    /** Journal des achats fournisseurs + synthèse des dettes. */
    public function index(Request $request)
    {
        if (Gate::denies('depenses.L')) return redirect()->route('dashboard')->with('error', 'Accès restreint au module Dépenses.');

        $query = SupplierInvoice::with(['provider', 'payments'])->latest('invoice_date')->latest('id');

        if ($request->filled('status'))      $query->where('status', $request->status);
        if ($request->filled('provider_id')) $query->where('provider_id', $request->provider_id);
        if ($request->filled('search'))      $query->where('label', 'LIKE', '%' . $request->search . '%');

        $invoices = $query->paginate((int) setting('general.items_per_page', 20))->withQueryString();

        // Aging : on charge les achats comptés (hors annulés) avec leurs règlements
        // pour chiffrer le reste dû et la part ÉCHUE (échéance dépassée, reste > 0).
        $counted = SupplierInvoice::counted()->with('payments')
            ->get(['id', 'total_amount', 'status', 'due_date']);

        $today = now()->startOfDay();
        $overdue = 0.0;
        $overdueCount = 0;
        foreach ($counted as $i) {
            $rem = $i->remaining_amount;
            if ($rem <= 0.01) {
                continue;
            }
            if ($i->due_date && $i->due_date->lt($today)) {
                $overdue += $rem;
                $overdueCount++;
            }
        }

        $stats = [
            'total_billed'  => (float) $counted->sum('total_amount'),
            'total_paid'    => (float) $counted->sum(fn ($i) => $i->paid_amount),
            'total_due'     => round((float) $counted->sum(fn ($i) => $i->remaining_amount), 2),
            'open_count'    => $counted->count(),
            'overdue'       => round($overdue, 2),
            'overdue_count' => $overdueCount,
        ];

        return view('purchases.index', [
            'invoices'  => $invoices,
            'stats'     => $stats,
            'providers' => Provider::active()->orderBy('name')->get(['id', 'name']),
            'filters'   => $request->only(['status', 'provider_id', 'search']),
        ]);
    }

    public function create()
    {
        if (Gate::denies('depenses.C')) return back()->with('error', 'Création d\'achat non autorisée.');

        return view('purchases.create', [
            'providers'  => Provider::active()->orderBy('name')->get(['id', 'name']),
            'categories' => SupplierInvoice::CATEGORIES,
        ]);
    }

    public function store(Request $request)
    {
        if (Gate::denies('depenses.C')) return back()->with('error', 'Création d\'achat non autorisée.');

        $data = $request->validate([
            'provider_id'  => ['required', \App\Support\Ferme::existe('providers')],
            'invoice_date' => 'required|date',
            'due_date'     => 'nullable|date|after_or_equal:invoice_date',
            'category'     => 'required|string|max:50',
            'label'        => 'required|string|max:255',
            'total_amount' => 'required|numeric|min:0',
            'notes'        => 'nullable|string|max:500',
        ]);

        $invoice = SupplierInvoice::create($data + [
            'reference' => \App\Services\DocumentNumberingService::generate('supplier_invoice'),
            'status'    => 'brouillon',
            'user_id'   => Auth::id(),
        ]);

        return redirect()->route('purchases.show', $invoice)
            ->with('success', "Achat {$invoice->reference} enregistré (brouillon). Validez-le pour l'imputer aux dépenses.");
    }

    public function show(SupplierInvoice $invoice)
    {
        if (Gate::denies('depenses.L')) return back()->with('error', 'Accès restreint.');

        $invoice->load(['provider', 'payments.payer', 'payments.account', 'expense', 'user']);

        /*
         * DE QUEL COMPTE SORT L'ARGENT — la question que cet écran ne posait pas.
         *
         * `supplier_payments.treasury_account_id` existe, et
         * `TreasuryPostingService::resolveAccount()` le lit EN PRIORITÉ sur le
         * mode de paiement. Mais aucun des chemins de règlement fournisseur ne
         * le remplissait : colonne lue, jamais écrite.
         *
         * Les trois autres portes le proposent pourtant déjà — `CreateExpense`,
         * `RecordPayment`, `CreateSale` acceptent toutes un compte explicite, et
         * l'écran de dépense offre le même sélecteur « Auto (selon le mode) ».
         * Le règlement fournisseur était le seul à ne pas le faire.
         *
         * Conséquence pour une ferme à deux caisses : le décaissement tombait
         * toujours sur la PREMIÈRE caisse active, quelle que soit celle qui
         * avait réellement payé. Les deux soldes étaient faux, en sens inverses,
         * et aucun écran ne permettait de le dire.
         */
        $treasuryAccounts = TreasuryAccount::active()->orderBy('name')->get(['id', 'name']);

        return view('purchases.show', compact('invoice', 'treasuryAccounts'));
    }

    /** Validation : poste la dépense miroir (coût au P&L, une seule fois). */
    public function validateInvoice(SupplierInvoice $invoice)
    {
        if (Gate::denies('depenses.M')) return back()->with('error', 'Validation non autorisée.');

        if ($invoice->status !== 'brouillon') {
            return back()->with('error', 'Seul un achat en brouillon peut être validé.');
        }

        DB::transaction(function () use ($invoice) {
            $invoice->update(['status' => 'valide']);
            $invoice->refresh()->syncLedgerExpense(); // dépense « valide » liée
        });

        return back()->with('success', "Achat {$invoice->reference} validé et imputé aux dépenses.");
    }

    /** Annulation : retire l'achat de la dette ET sa dépense du P&L. */
    public function cancel(SupplierInvoice $invoice)
    {
        if (Gate::denies('depenses.M')) return back()->with('error', 'Annulation non autorisée.');

        if ($invoice->status === 'annule') {
            return back()->with('error', 'Cet achat est déjà annulé.');
        }

        // Facture d'un achat d'aliment : l'annuler seule effaçait la dette en
        // laissant l'aliment au stock. L'achat s'annule sur la fiche du lot,
        // avec son stock ET sa facture (DeleteFeedPurchase).
        if ($invoice->feed_purchase_id) {
            return back()->with('error', __('Cette facture vient d’un achat d’aliment : annulez l’achat depuis la fiche du lot, sa facture suivra.'));
        }

        /*
         * LA MÊME RÈGLE QUE CÔTÉ VENTE. `CancelSale` refuse d'annuler une vente
         * porteuse de paiements et renvoie vers le remboursement. Ici, rien ne
         * regardait les règlements — alors que les conséquences sont pires.
         *
         * Le relevé fournisseur ne charge les règlements que des achats NON
         * annulés : annuler un achat déjà payé retirait du compte du fournisseur
         * la facture ET le règlement, comme si l'argent n'était jamais sorti.
         * La trésorerie, elle, gardait le décaissement — posté par l'observateur
         * de règlement, que personne n'annule. Et la dépense miroir passait
         * « annulé », donc le coût quittait aussi le compte de résultat.
         *
         * On renvoie vers l'AVOIR, que `pay()` sait déjà enregistrer (montant
         * négatif) : l'argent revient par un geste qui laisse une trace, au lieu
         * d'un effacement qui n'en laisse aucune.
         */
        if (abs($invoice->paid_amount) > 0.001) {
            return back()->with('error',
                "Impossible d'annuler : des règlements sont enregistrés sur {$invoice->reference} ("
                . money($invoice->paid_amount) . '). Enregistrez d\'abord un avoir du même montant.');
        }

        DB::transaction(function () use ($invoice) {
            $invoice->update(['status' => 'annule']);
            $invoice->expense?->update(['status' => 'annule']); // sort du P&L
        });

        return back()->with('success', "Achat {$invoice->reference} annulé.");
    }

    /** Règlement fournisseur (crédit). Solde la dette, ne crée aucune dépense. */
    public function pay(Request $request, SupplierInvoice $invoice)
    {
        if (Gate::denies('depenses.C')) return back()->with('error', 'Action non autorisée.');

        if (! $invoice->is_validated) {
            return back()->with('error', 'Validez l\'achat avant de le régler.');
        }

        $data = $request->validate([
            'amount'       => 'required|numeric|not_in:0',
            'method'       => 'required|in:especes,mobile_money,virement,cheque',
            'payment_date' => 'required|date|before_or_equal:today',
            'reference'    => 'nullable|string|max:255',
            'notes'        => 'nullable|string|max:500',
            // Même contrat que StoreExpenseRequest et StorePaymentRequest : le
            // compte est FACULTATIF, « vide » laissant la résolution par le mode.
            'treasury_account_id' => 'nullable|exists:treasury_accounts,id',
        ]);

        $amount = round((float) $data['amount'], 2);

        /*
         * CONTRÔLE SOUS VERROU. Les bornes ci-dessous étaient vérifiées sur une
         * facture lue sans verrou et hors transaction : deux règlements
         * simultanés du même achat passaient TOUS LES DEUX le contrôle du reste
         * dû, et le fournisseur était payé deux fois.
         *
         * C'est exactement le défaut prouvé par drill parallèle sur
         * l'encaissement CLIENT (« AUDIT C3 », RecordPayment) et corrigé là-bas
         * par ce même verrou. Le côté qui fait SORTIR l'argent était resté en
         * l'état.
         */
        $erreur = DB::transaction(function () use ($invoice, $amount, $data) {
            $invoice = SupplierInvoice::lockForUpdate()->findOrFail($invoice->id);

            // Règlement positif borné au reste dû ; avoir négatif borné au déjà payé.
            if ($amount > 0 && $amount > $invoice->remaining_amount + 0.001) {
                return 'Le règlement dépasse le reste dû (' . money($invoice->remaining_amount) . ').';
            }
            if ($amount < 0 && abs($amount) > $invoice->paid_amount + 0.001) {
                return 'L\'avoir dépasse le montant déjà réglé.';
            }

            SupplierPayment::create([
                'supplier_invoice_id' => $invoice->id,
                'amount'              => $amount,
                'payment_date'        => $data['payment_date'],
                'method'              => $data['method'],
                'treasury_account_id' => $data['treasury_account_id'] ?? null,
                'reference'           => $data['reference'] ?? null,
                'notes'               => $data['notes'] ?? null,
                'paid_by'             => Auth::id(),
            ]);

            return null;
        });

        if ($erreur) {
            return back()->with('error', $erreur);
        }

        return back()->with('success', ($amount >= 0 ? 'Règlement' : 'Avoir') . ' enregistré : ' . money(abs($amount)) . '.');
    }

    /** Relevé de compte fournisseur (achats débit / règlements crédit, solde glissant). */
    public function statement(Provider $provider)
    {
        if (Gate::denies('depenses.L')) return back()->with('error', 'Accès restreint au relevé fournisseur.');

        return view('purchases.statement', [
            'provider'  => $provider,
            'statement' => $this->buildStatement($provider),
        ]);
    }

    public function statementPdf(Provider $provider)
    {
        if (Gate::denies('depenses.L')) return back()->with('error', 'Accès restreint au relevé fournisseur.');

        $pdf = \Pdf::loadView('purchases.pdf.statement', [
            'provider'  => $provider,
            'statement' => $this->buildStatement($provider),
        ])->setPaper('a4', 'portrait');

        return $pdf->download('releve-fournisseur-' . $provider->provider_id . '.pdf');
    }

    /** Timeline + totaux du relevé fournisseur (partagé écran/PDF). */
    private function buildStatement(Provider $provider): array
    {
        $all = $provider->supplierInvoices()
            ->get(['id', 'reference', 'invoice_date', 'total_amount', 'status']);

        // Les achats ANNULÉS ne sont pas des dettes : ils ne figurent pas au
        // débit. Mais leurs RÈGLEMENTS restent de l'argent versé, et le relevé
        // les chargeait sur la seule liste des achats vivants — ils
        // disparaissaient donc avec la facture. On les charge sur TOUS les
        // achats du fournisseur : un règlement porté sur un achat annulé reste
        // au crédit, et le solde dit alors la vérité — le fournisseur nous doit
        // ce montant.
        $invoices = $all->where('status', '!=', 'annule');

        $payments = SupplierPayment::whereIn('supplier_invoice_id', $all->pluck('id'))
            ->with('invoice:id,reference')
            ->get();

        // Achat = débit (on doit). Règlement = crédit signé (un avoir est négatif).
        $lines = collect();
        foreach ($invoices as $i) {
            $lines->push([
                'date'   => $i->invoice_date,
                'type'   => 'achat',
                'label'  => 'Achat ' . $i->reference,
                'debit'  => (float) $i->total_amount,
                'credit' => 0.0,
                'seq'    => 0,
            ]);
        }
        foreach ($payments as $p) {
            $isRefund = (float) $p->amount < 0;
            $lines->push([
                'date'   => $p->payment_date,
                'type'   => $isRefund ? 'avoir' : 'reglement',
                'label'  => ($isRefund ? 'Avoir' : 'Règlement') . ' · ' . $p->method_label
                            . ($p->invoice ? ' (' . $p->invoice->reference . ')' : ''),
                'debit'  => 0.0,
                'credit' => (float) $p->amount,
                'seq'    => 1,
            ]);
        }

        $running = 0.0;
        $rows = $lines
            ->sortBy(fn ($l) => $l['date']->format('Y-m-d') . '-' . $l['seq'])
            ->values()
            ->map(function ($l) use (&$running) {
                $running += $l['debit'] - $l['credit'];
                $l['balance'] = round($running, 2);
                return $l;
            });

        $totalDebit  = (float) $invoices->sum('total_amount');
        $totalCredit = (float) $payments->sum('amount');

        return [
            'rows'         => $rows,
            'total_debit'  => $totalDebit,
            'total_credit' => $totalCredit,
            'balance'      => round($totalDebit - $totalCredit, 2),
            'count'        => $invoices->count(),
        ];
    }
}
