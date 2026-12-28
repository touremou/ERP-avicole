<?php

namespace App\Models;

use App\Traits\Annulable;
use App\Traits\BelongsToFarm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChickDispatch extends Model
{
    use BelongsToFarm, Annulable;

    protected $fillable = [
        'farm_id', 'incubation_id', 'destination_type', 'quantity',
        'batch_id', 'client_id', 'sale_id', 'unit_price', 'total_amount',
        'quality_grade', 'notes', 'dispatched_by', 'dispatch_date',
    ];

    protected $casts = [
        'dispatch_date' => 'date',
        'unit_price'    => 'float',
        'total_amount'  => 'float',
    ];

    public function incubation(): BelongsTo { return $this->belongsTo(Incubation::class)->withTrashed(); }
    public function batch(): BelongsTo { return $this->belongsTo(Batch::class)->withTrashed(); }
    public function client(): BelongsTo { return $this->belongsTo(Client::class)->withTrashed(); }
    public function dispatcher(): BelongsTo { return $this->belongsTo(User::class, 'dispatched_by'); }

    /** La vente engendrée par un dispatch « vente » — null pour les autres destinations. */
    public function sale(): BelongsTo { return $this->belongsTo(Sale::class)->withTrashed(); }

    /** Départs RÉELS : une vente annulée ou supprimée a rendu ses poussins au couvoir. */
    public function scopeEffectifs($query)
    {
        return $query->where(fn ($q) => $q->whereNull('sale_id')
            ->orWhereHas('sale', fn ($s) => $s->whereNull('sales.deleted_at')->where('status', '!=', 'annule')));
    }

    public function getDestinationLabelAttribute(): string
    {
        return match($this->destination_type) {
            'elevage' => '🏠 Démarrage ' . ($this->batch?->code ?? 'lot'),
            'vente'   => '💰 Vente ' . ($this->client?->name ?? 'client'),
            'stock'   => '📦 Stock poussins',
            'perte'   => '⚠️ Perte / Non-viable',
            default   => $this->destination_type,
        };
    }
}
