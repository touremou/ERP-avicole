<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Traits\BelongsToFarm;
use App\Traits\AuditsChanges;

class Payment extends Model
{
    use BelongsToFarm, AuditsChanges;
    protected $fillable = [
        'farm_id', 'uuid', 'sale_id', 'amount', 'payment_date',
        'method', 'treasury_account_id', 'reference', 'received_by', 'notes', 'annule_payment_id',
    ];

    protected $casts = [
        'amount'       => 'decimal:2',
        'payment_date' => 'date',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withTrashed();
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** Modes d'encaissement d'une vente — ceux du bureau, du terrain et des libellés ci-dessous. */
    public const METHODES = ['especes', 'orange_money', 'virement', 'cheque'];

    /**
     * Le mode d'encaissement dans la langue des ventes. L'écran de vente du
     * terrain proposait « mobile_money » quand l'écran de règlement, le bureau
     * et ce modèle disent « orange_money » : l'encaissement passait, mais sans
     * libellé, et hors du total « Orange Money du jour ». Les opérations déjà en
     * file sur les téléphones sont traduites ici.
     */
    public static function normaliserMethode(?string $methode): ?string
    {
        return $methode === 'mobile_money' ? 'orange_money' : $methode;
    }

    public function getMethodLabelAttribute(): string
    {
        return match ($this->method) {
            'especes'      => 'Espèces',
            'orange_money' => 'Orange Money',
            'virement'     => 'Virement bancaire',
            'cheque'       => 'Chèque',
            default        => $this->method,
        };
    }

    /** L'écriture inverse qui a annulé cet encaissement (AnnulerEncaissement). */
    public function annulation(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(self::class, 'annule_payment_id');
    }

    /** Encaissements réels, encore valables : ni remboursement, ni annulé. */
    public function scopeValables($query)
    {
        return $query->where('amount', '>', 0)->whereDoesntHave('annulation');
    }

    /** Pourquoi cet encaissement ne s'annule pas — ou null. Lu par l'écran et par l'action. */
    public function refusDAnnulation(): ?string
    {
        if ($this->annulation !== null) {
            return __('Cet encaissement est déjà annulé.');
        }
        if ((float) $this->amount <= 0) {
            return __('Un remboursement ne s’annule pas : enregistrez un nouvel encaissement.');
        }
        // Une partie de cet argent est déjà rendue au client (retour).
        if ((float) $this->sale?->payments()->sum('amount') + 0.01 < (float) $this->amount) {
            return __('Une partie a déjà été remboursée au client : cet encaissement ne s’annule plus.');
        }

        return null;
    }
}
