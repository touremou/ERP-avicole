<?php

namespace App\Http\Controllers;

use App\Models\FeedPurchase;
use App\Models\Provider;
use App\Http\Requests\FeedPurchase\StoreFeedPurchaseRequest;
use App\Http\Requests\FeedPurchase\UpdateFeedPurchaseRequest;
use App\Actions\FeedPurchase\CreateFeedPurchase;
use App\Actions\FeedPurchase\UpdateFeedPurchase;
use App\Actions\FeedPurchase\DeleteFeedPurchase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Exception;

class FeedPurchaseController extends Controller
{
    /**
     * RÉCEPTION D'ALIMENT, hors de la fiche du lot.
     *
     * La seule porte du bureau était la fiche d'une bande, qui exige le module
     * Élevage. Le magasinier et l'agent provenderie ont le droit de réceptionner
     * (aliment.receptionner) mais pas ce module : leur droit ne s'exerçait
     * nulle part. Ils choisissent ici le lot destinataire — son code et ses
     * aliments, rien de son suivi — comme sur le téléphone.
     */
    public function create()
    {
        $lots = \App\Models\Batch::imputable()->live()->with(['species', 'productionType'])->orderBy('code')->get();

        return view('feed-purchases.create', [
            'lots'         => $lots,
            'alimentsDuLot' => $lots->mapWithKeys(fn ($l) => [$l->id => collect($l->feedPhases())->map(fn ($p) => ['valeur' => $p, 'libelle' => __($p)])]),
            'fournisseurs' => Provider::active()->orderBy('name')->pluck('name'),
            'poidsSac'     => (float) setting('general.feed_bag_weight', 50),
        ]);
    }

    public function store(StoreFeedPurchaseRequest $request, CreateFeedPurchase $createPurchase)
    {
        try {
            $purchase = $createPurchase->execute($request->validated());
            $consoType = $purchase->metadata['conso_type'] ?? 'Article';
            
            return back()->with('success', "✅ {$consoType} ajouté au stock et affecté au lot {$purchase->batch->code}.");
        } catch (Exception $e) {
            Log::error("Échec Ravitaillement: " . $e->getMessage());
            return back()->with('error', "Erreur lors du ravitaillement : " . $e->getMessage());
        }
    }

    /**
     * Formulaire de rectification d'un ravitaillement.
     *
     * La vue (`feed-purchases/edit.blade.php`), la validation
     * (UpdateFeedPurchaseRequest), l'action (UpdateFeedPurchase) et la route
     * existaient ; seule cette méthode manquait. Le crayon affiché en face de
     * chaque achat sur la fiche de bande menait donc à une erreur serveur :
     * corriger un achat d'aliment était impossible, alors que tout était en place
     * pour le faire.
     */
    public function edit(FeedPurchase $feedPurchase)
    {
        if (Gate::denies('provenderie.M')) {
            return back()->with('error', 'Rectification réservée aux managers.');
        }

        $batch = $feedPurchase->batch;

        // La relation rend aussi une bande ARCHIVÉE (l'historique garde son
        // parent) : rectifier l'achat d'une bande à la corbeille modifierait
        // le stock et le coût d'un lot qu'on a retiré — on le refuse.
        if (! $batch || $batch->trashed()) {
            return redirect()->route('batches.index')
                ->with('error', $batch
                    ? 'La bande de cet achat est à la corbeille : restaurez-la pour rectifier l\'achat.'
                    : 'Cet achat n\'est rattaché à aucune bande : rectification impossible.');
        }

        // Même source que le formulaire de création (cf. BatchController) : une
        // seconde liste divergerait au premier fournisseur désactivé.
        $providers = Provider::orderBy('name')->get();

        return view('feed-purchases.edit', compact('feedPurchase', 'batch', 'providers'));
    }

    public function update(UpdateFeedPurchaseRequest $request, FeedPurchase $feedPurchase, UpdateFeedPurchase $updatePurchase)
    {
        $updatedPurchase = $updatePurchase->execute($feedPurchase, $request->validated());

        return redirect()->route('batches.show', $updatedPurchase->batch_id)
            ->with('success', '✅ Achat rectifié et stock synchronisé.');
    }

    public function destroy(FeedPurchase $feedPurchase, DeleteFeedPurchase $deletePurchase)
    {
        if (Gate::denies('provenderie.S')) return back()->with('error', 'Seul un superviseur peut annuler un achat validé.');

        $deletePurchase->execute($feedPurchase);
        
        return back()->with('success', 'Achat annulé. L\'inventaire a été décrémenté.');
    }
}