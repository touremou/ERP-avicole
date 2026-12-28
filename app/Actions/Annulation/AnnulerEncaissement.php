<?php

namespace App\Actions\Annulation;

use App\Models\Payment;
use App\Models\Sale;
use App\Models\TreasuryTransaction;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Contre-passation d'un encaissement saisi par erreur : un règlement inverse,
 * daté d'AUJOURD'HUI (un mois arrêté ne bouge pas), sur le compte qui avait
 * reçu l'argent. La vente redevient due. L'original reste au registre.
 */
class AnnulerEncaissement
{
    public function execute(Payment $payment, string $motif): Payment
    {
        return DB::transaction(function () use ($payment, $motif) {
            $vente    = Sale::lockForUpdate()->findOrFail($payment->sale_id);
            $original = Payment::lockForUpdate()->findOrFail($payment->id);

            if ($refus = $original->refusDAnnulation()) {
                throw new \DomainException($refus);
            }

            $compte = TreasuryTransaction::where('source_type', $original->getMorphClass())
                ->where('source_id', $original->id)->value('treasury_account_id') ?? $original->treasury_account_id;

            $inverse = Payment::create([
                'sale_id'             => $vente->id,
                'annule_payment_id'   => $original->id,
                'amount'              => -(float) $original->amount,
                'payment_date'        => now()->toDateString(),
                'method'              => $original->method,
                'treasury_account_id' => $compte,
                'reference'           => $original->reference,
                'received_by'         => Auth::id(),
                'notes'               => __('Annulation de l’encaissement du :date — :motif', [
                    'date' => $original->payment_date->format('d/m/Y'), 'motif' => $motif,
                ]),
            ]);

            $vente->refreshPaymentStatus();
            $vente->client?->recalculateBalance();

            return $inverse;
        });
    }
}
