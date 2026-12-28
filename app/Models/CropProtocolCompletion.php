<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Traits\BelongsToFarm;

/**
 * Validation explicite d'une étape d'itinéraire technique pour un cycle donné.
 *
 * Trace QUI a validé QUOI et QUAND. Consommée par CropProtocolAlertService pour
 * marquer l'étape « done » de façon fiable (prioritaire sur l'inférence par nom).
 */
class CropProtocolCompletion extends Model
{
    use BelongsToFarm;

    protected $fillable = [
        'farm_id', 'crop_cycle_id', 'crop_protocol_item_id',
        'completed_at', 'completed_by', 'notes',
        'cost', 'quantity', 'unit', 'crop_input_id', 'consumed_stock_id',
    ];

    protected $casts = [
        'completed_at' => 'datetime',
        'cost'         => 'decimal:2',
        'quantity'     => 'decimal:3',
    ];

    public function cropInput(): BelongsTo
    {
        return $this->belongsTo(CropInput::class, 'crop_input_id')->withTrashed();
    }

    public function consumedStock(): BelongsTo
    {
        return $this->belongsTo(Stock::class, 'consumed_stock_id')->withTrashed();
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(CropCycle::class, 'crop_cycle_id')->withTrashed();
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CropProtocolItem::class, 'crop_protocol_item_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    /**
     * Rend au stock ce que l'étape avait consommé. Sur le modèle, pour que tout
     * chemin qui efface une étape le fasse — supprimer un cycle les effaçait en
     * base, et l'engrais consommé ne revenait pas.
     */
    public function rendreLeStock(): void
    {
        if (! $this->consumed_stock_id || (float) $this->quantity <= 0) {
            return;
        }

        if ($stock = Stock::find($this->consumed_stock_id)) {
            \App\Services\StockIntegrationService::syncMovement(
                $stock->item_name, $stock->category, (float) $this->quantity, 'in',
                'Annulation consommation itinéraire', $stock->unit
            );
        }
    }
}
