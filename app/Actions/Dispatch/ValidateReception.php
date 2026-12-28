<?php

namespace App\Actions\Dispatch;

use App\Models\Dispatch;
use App\Models\Reception;
use App\Models\ReceptionItem;
use App\Services\ReconciliationService;
use App\Services\Discrepancy\DiscrepancyEvaluator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Exception;

class ValidateReception
{
    /**
     * Enregistre la réception et lance la réconciliation automatique.
     *
     * Le responsable magasin saisit ce qu'il reçoit RÉELLEMENT.
     * Le système compare avec ce qui a été expédié et génère un rapport d'écart.
     *
     * RÈGLE : Le réceptionnaire NE PEUT PAS être l'expéditeur.
     */
    public function execute(Dispatch $dispatch, array $data): Reception
    {
        if ($dispatch->estAnnule()) {
            throw new Exception(__('Cette expédition est annulée.'));
        }

        if ($dispatch->reception()->exists()) {
            throw new Exception("L'expédition {$dispatch->dispatch_number} a déjà été réceptionnée.");
        }

        if (! in_array($dispatch->status, ['expedie', 'en_route'])) {
            throw new Exception("L'expédition {$dispatch->dispatch_number} n'est pas en cours (statut: {$dispatch->status}).");
        }

        // ANTI-FRAUDE : le réceptionnaire ne peut pas être l'expéditeur
        if (Auth::id() === $dispatch->dispatched_by) {
            throw new Exception(
                "Anti-fraude : le réceptionnaire ne peut pas être la même personne que l'expéditeur. " .
                "Demandez à un autre collaborateur de valider la réception."
            );
        }

        // HABILITATION : seul le récepteur DÉSIGNÉ ou un responsable logistique.M
        // (secours) peut valider — défense en profondeur, en plus du contrôle
        // d'accès du contrôleur.
        $isDesignated = $dispatch->intended_receiver_id !== null
            && $dispatch->intended_receiver_id === Auth::id();
        if (! $isDesignated && Gate::denies('logistique.M')) {
            throw new Exception(
                "Seul le récepteur désigné ou un responsable logistique (droit M) peut valider cette réception."
            );
        }

        return DB::transaction(function () use ($dispatch, $data) {
            // Relu SOUS verrou : deux réceptions simultanées, ou une annulation
            // de l'expédition pendant la saisie, passaient les gardes ci-dessus.
            $dispatch = Dispatch::avecAnnules()->lockForUpdate()->findOrFail($dispatch->id);
            if ($dispatch->estAnnule()) {
                throw new Exception(__('Cette expédition est annulée.'));
            }
            if ($dispatch->reception()->exists()) {
                throw new Exception("L'expédition {$dispatch->dispatch_number} a déjà été réceptionnée.");
            }

            // ─── 1. CRÉER LA RÉCEPTION ───
            // Numérotation par le service central. Elle se faisait ici à la main,
            // sans verrou — et sans regarder les enregistrements SUPPRIMÉS : le
            // compteur pouvait donc réémettre le numéro d'une réception effacée.
            $reception = Reception::create([
                'dispatch_id'      => $dispatch->id,
                'reception_number' => \App\Services\DocumentNumberingService::generate('reception'),
                'received_by'      => Auth::id(),
                'reception_date'   => $data['reception_date'],
                'reception_time'   => $data['reception_time'] ?? null,
                'status'           => 'en_attente',
                'notes'            => $data['notes'] ?? null,
            ]);

            // ─── 3. CRÉER LES LIGNES DE RÉCEPTION ───
            $evaluator = app(DiscrepancyEvaluator::class);

            foreach ($data['items'] as $itemData) {
                $dispatchItem = $dispatch->items()->find($itemData['dispatch_item_id']);

                if (! $dispatchItem) {
                    throw new Exception("Ligne d'expédition #{$itemData['dispatch_item_id']} introuvable.");
                }

                $received   = (float) $itemData['quantity_received'];
                $damaged    = (float) ($itemData['quantity_damaged'] ?? 0);
                $dispatched = (float) $dispatchItem->quantity_dispatched;

                // GARDE-FOU : reçu + endommagé ne peut pas dépasser l'expédié.
                // (Double sécurité en plus de la validation du contrôleur :
                //  la transaction est annulée si l'invariant est violé.)
                if ($received + $damaged > $dispatched + 1e-6) {
                    throw new Exception(
                        "Incohérence sur « {$dispatchItem->product_name} » : reçu ({$received}) + endommagé ({$damaged}) " .
                        "dépasse la quantité expédiée ({$dispatchItem->quantity_dispatched})."
                    );
                }

                // Manquant calculé par le moteur d'écart (source unique).
                $missing = $evaluator->evaluateLine($dispatchItem->product_type, $dispatched, $received, $damaged)->missing;

                $recItem = ReceptionItem::create([
                    'reception_id'          => $reception->id,
                    'dispatch_item_id'      => $dispatchItem->id,
                    'quantity_received'     => $received,
                    'quantity_damaged'      => $damaged,
                    'quantity_missing'      => $missing,
                    'condition_at_reception' => $itemData['condition'] ?? 'bon',
                    'notes'                 => $missing > 0
                        ? ($itemData['notes'] ?? 'Écart non justifié')
                        : ($itemData['notes'] ?? null),
                ]);
            }

            // ─── 4. RÉCONCILIATION AUTOMATIQUE ───
            $reconciliation = new ReconciliationService();
            $report = $reconciliation->reconcile($reception);

            return $reception->fresh(['items', 'discrepancyReport']);
        });
    }
}
