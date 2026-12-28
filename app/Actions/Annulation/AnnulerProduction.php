<?php

namespace App\Actions\Annulation;

use App\Models\MillProduction;
use App\Models\RawMaterial;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Services\StockIntegrationService;
use Illuminate\Support\Facades\DB;

/**
 * Ordre de production clôturé par erreur : l'aliment ressort, les matières
 * reviennent à leur coût, les heures machines sont rendues. Refusé dès qu'une
 * partie de l'aliment a été consommée.
 */
class AnnulerProduction
{
    public function execute(MillProduction $production, string $motif): MillProduction
    {
        return DB::transaction(function () use ($production, $motif) {
            $op = MillProduction::with(['formula.items', 'machines'])->lockForUpdate()->findOrFail($production->id);

            if ($op->status !== 'Terminé') {
                throw new \DomainException(__('L’OP #:op n’est pas clôturée.', ['op' => $op->batch_number]));
            }

            $matieres = $this->matieresConsommees($op);
            $this->retirerLAliment($op);

            foreach ($matieres as $m) {
                $matiere = RawMaterial::lockForUpdate()->find($m['raw_material_id']);
                if (! $matiere) {
                    throw new \DomainException(__('Une matière première de cette OP a été supprimée : retour impossible.'));
                }
                $total = (float) $matiere->stock_qty + $m['quantite'];
                $matiere->update([
                    'stock_qty' => $total,
                    'unit_cost' => $total > 0
                        ? round(((float) $matiere->stock_qty * (float) $matiere->unit_cost + $m['quantite'] * $m['cout']) / $total, 2)
                        : $matiere->unit_cost,
                ]);
            }

            foreach ($op->machines as $machine) {
                $cadence = (float) $machine->pivot->snapshot_capacity_per_hour;
                if ($cadence > 0) {
                    $machine->update(['total_hours_run' => max(0, (float) $machine->total_hours_run - (float) $op->quantity_produced / $cadence)]);
                }
            }

            $op->update(['status' => 'Annulé']);
            $op->forceFill(['annule_le' => now(), 'annule_par' => auth()->id(), 'motif_annulation' => $motif])->save();
            activity('audit')->performedOn($op)->withProperties(['motif' => $motif])->log('annulation');

            return $op;
        });
    }

    /** @return array<int, array{raw_material_id:int, quantite:float, cout:float}> */
    private function matieresConsommees(MillProduction $op): array
    {
        if ($op->consommation !== null) {
            return $op->consommation;
        }

        // OP d'avant la photographie des matières : la formule ne fait foi que
        // si elle n'a pas bougé depuis la clôture.
        $items = $op->formula?->items ?? collect();
        if ($items->isEmpty() || $items->contains(fn ($i) => $i->updated_at?->gt($op->finished_at) || $i->created_at?->gt($op->finished_at))) {
            throw new \DomainException(__('La formule a changé depuis cette OP : ses matières ne sont plus connues. Corrigez par un ajustement d’inventaire.'));
        }

        return $items->map(fn ($i) => [
            'raw_material_id' => (int) $i->raw_material_id,
            'quantite'        => (float) $i->percentage / 100 * (float) $op->quantity_produced,
            'cout'            => (float) (RawMaterial::find($i->raw_material_id)?->unit_cost ?? 0),
        ])->all();
    }

    private function retirerLAliment(MillProduction $op): void
    {
        // L'article crédité à la clôture se lit sur SON mouvement : la formule
        // a pu être renommée.
        $entree = StockMovement::where('notes', 'like', "%Production OP #{$op->batch_number} |%")->where('type', 'in')->latest('id')->first();
        $stock  = $entree ? Stock::lockForUpdate()->find($entree->stock_id) : null;
        $kg     = (float) $op->quantity_produced;

        if (! $stock) {
            throw new \DomainException(__('L’aliment produit par cette OP est introuvable au stock : corrigez par un ajustement d’inventaire.'));
        }
        if ($kg > (float) $stock->current_quantity + 0.0001) {
            throw new \DomainException(__('Aliment déjà consommé en partie : il reste :r kg de « :a » pour :q kg produits.', [
                'r' => round((float) $stock->current_quantity, 1), 'a' => $stock->item_name, 'q' => round($kg, 1),
            ]));
        }

        $cmp = (float) ($stock->last_unit_price ?? 0);
        StockIntegrationService::syncMovement($stock->item_name, $stock->category, $kg, 'out', "ANNULATION OP #{$op->batch_number}", 'KG', strictOut: true);
        StockIntegrationService::corrigerValeur($stock->item_name, $stock->category, $kg * ($cmp - (float) $op->real_cost_per_kg));
    }
}
