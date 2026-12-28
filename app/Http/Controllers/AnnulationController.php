<?php

namespace App\Http\Controllers;

use App\Actions\Annulation;
use App\Models\ChickDispatch;
use App\Models\CuttingSession;
use App\Models\Dispatch;
use App\Models\Incubation;
use App\Models\MillProduction;
use App\Models\Payment;
use App\Models\Reception;
use App\Models\SlaughterOrder;
use App\Models\SlaughterReception;
use App\Models\WaterReading;
use App\Services\SlaughterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Annulation d'une saisie déjà faite. Une seule porte pour tous : droit S du
 * module (le plus élevé), motif obligatoire, et l'opération entière ou rien.
 *
 * Au BUREAU seulement : le téléphone enregistre, le responsable corrige.
 */
class AnnulationController extends Controller
{
    public function encaissement(Request $request, Payment $payment, Annulation\AnnulerEncaissement $action): RedirectResponse
    {
        return $this->annuler($request, 'commerce.S', fn ($m) => $action->execute($payment, $m), __('Encaissement annulé : la vente redevient due.'));
    }

    public function expedition(Request $request, Dispatch $dispatch, Annulation\AnnulerExpedition $action): RedirectResponse
    {
        return $this->annuler($request, 'logistique.S', fn ($m) => $action->execute($dispatch, $m), __('Expédition annulée.'));
    }

    public function receptionVif(Request $request, SlaughterReception $reception, Annulation\AnnulerReceptionVif $action): RedirectResponse
    {
        return $this->annuler($request, 'abattoir.S', fn ($m) => $action->execute($reception, $m), __('Réception annulée.'));
    }

    public function receptionExpedition(Request $request, Reception $reception, Annulation\AnnulerReceptionExpedition $action): RedirectResponse
    {
        return $this->annuler($request, 'logistique.S', fn ($m) => $action->execute($reception, $m), __('Réception annulée : l’expédition est de nouveau à réceptionner.'));
    }

    public function abattage(Request $request, SlaughterOrder $order, SlaughterService $service): RedirectResponse
    {
        return $this->annuler($request, 'abattoir.S', fn ($m) => $service->annulerAbattage($order, $m), __('Abattage annulé : l’ordre est de nouveau à exécuter.'));
    }

    public function decoupe(Request $request, CuttingSession $session, SlaughterService $service): RedirectResponse
    {
        return $this->annuler($request, 'abattoir.S', fn ($m) => $service->annulerDecoupe($session, $m), __('Découpe annulée : la carcasse est de nouveau à découper.'));
    }

    public function eclosion(Request $request, Incubation $incubation, Annulation\AnnulerEclosion $action): RedirectResponse
    {
        return $this->annuler($request, 'production.S', fn ($m) => $action->execute($incubation, $m), __('Éclosion annulée : le cycle attend une nouvelle saisie.'));
    }

    public function departPoussins(Request $request, ChickDispatch $depart, Annulation\AnnulerDepartPoussins $action): RedirectResponse
    {
        return $this->annuler($request, 'production.S', fn ($m) => $action->execute($depart, $m), __('Départ annulé : les poussins sont de nouveau au couvoir.'));
    }

    public function production(Request $request, MillProduction $production, Annulation\AnnulerProduction $action): RedirectResponse
    {
        return $this->annuler($request, 'provenderie.S', fn ($m) => $action->execute($production, $m), __('Production annulée : aliment retiré, matières premières rendues.'));
    }

    public function ravitaillement(Request $request, WaterReading $releve, Annulation\AnnulerRavitaillement $action): RedirectResponse
    {
        $complet = true;
        $reponse = $this->annuler($request, 'ressources.S', function ($m) use ($action, $releve, &$complet) {
            $complet = $action->execute($releve, $m);
        }, __('Ravitaillement annulé.'));

        return $complet ? $reponse : $reponse->with('warning', __('Une partie de cette eau était déjà consommée : la citerne est à zéro. Vérifiez son niveau réel.'));
    }

    private function annuler(Request $request, string $droit, callable $faire, string $message): RedirectResponse
    {
        if (Gate::denies($droit)) {
            return back()->with('error', __('Annulation réservée aux responsables.'));
        }

        $motif = $request->validate(['motif_annulation' => 'required|string|min:3|max:500'], [
            'motif_annulation.*' => __('Indiquez pourquoi vous annulez.'),
        ])['motif_annulation'];

        try {
            $faire($motif);
        } catch (ValidationException $e) {
            return back()->with('error', $e->validator->errors()->first());
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $message);
    }
}
