<?php

namespace App\Actions\Annulation;

use App\Models\SlaughterReception;
use Illuminate\Support\Facades\DB;

/**
 * Réception du vif saisie à tort. Le registre reste immuable : la ligne n'est
 * ni modifiée ni retirée, elle porte l'annulation. L'achat qu'elle avait
 * engendré tombe avec elle, sauf s'il est déjà réglé.
 */
class AnnulerReceptionVif
{
    public function execute(SlaughterReception $reception, string $motif): SlaughterReception
    {
        return DB::transaction(function () use ($reception, $motif) {
            $vif = SlaughterReception::verrouillerPourAnnuler($reception->id);

            $ordres = $vif->slaughterOrders()->where('status', '!=', 'annule')->pluck('order_number');
            if ($ordres->isNotEmpty()) {
                throw new \DomainException(__('Des ordres d’abattage en dépendent (:ordres) : annulez-les d’abord.', ['ordres' => $ordres->implode(', ')]));
            }

            $facture = $vif->supplierInvoice;
            if ($facture && $facture->status !== 'annule') {
                if (abs((float) $facture->paid_amount) > 0.001) {
                    throw new \DomainException(__('La facture :ref a été réglée à l’éleveur : enregistrez d’abord un avoir du même montant.', ['ref' => $facture->reference]));
                }
                $facture->update(['status' => 'annule']);
                $facture->expense?->update(['status' => 'annule']);
            }

            $vif->marquerAnnule($motif);

            return $vif;
        });
    }
}
