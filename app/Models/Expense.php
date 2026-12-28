<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Traits\HasStandardUuid;
use App\Traits\BelongsToFarm;
use App\Traits\AuditsChanges;

/**
 * Expense — Registre des dépenses ponctuelles (charges diverses, cash).
 *
 * Une dépense peut être :
 *   - GÉNÉRALE   : rattachée à la ferme uniquement (frais généraux) ;
 *   - DIRECTE    : rattachée à un lot (batch_id) → impacte sa marge nette.
 *
 * Seules les dépenses au statut « valide » entrent dans les résultats
 * financiers (P&L) — mécanisme de confiance contre les saisies non contrôlées.
 */
class Expense extends Model
{
    use HasFactory, SoftDeletes, HasStandardUuid, BelongsToFarm, AuditsChanges;

    protected $fillable = [
        'uuid', 'is_synced', 'last_sync_at',
        'reference', 'farm_id', 'batch_id', 'user_id', 'supplier_invoice_id',
        'category', 'label', 'amount', 'expense_date', 'payment_method', 'treasury_account_id',
        'status', 'supplier_name', 'notes', 'justificatif_path',
        'approved_by', 'approved_at',
    ];

    protected $casts = [
        'is_synced'    => 'boolean',
        'last_sync_at' => 'datetime',
        'amount'       => 'decimal:2',
        'expense_date' => 'date',
        'approved_at'  => 'datetime',
    ];

    // ─── TAXONOMIE (VARCHAR extensible, pas d'ENUM figé) ───

    /** Catégories de dépenses (clé stockée => libellé FR). */
    public const CATEGORIES = [
        'carburant'           => 'Carburant',
        'transport'           => 'Transport / Déplacement',
        'entretien'           => 'Entretien / Réparation',
        'fournitures'         => 'Fournitures & petit matériel',
        'communication'       => 'Communication (crédit, internet)',
        'administratif'       => 'Frais administratifs',
        'taxes'               => 'Taxes & impôts',
        'location'            => 'Location',
        'main_oeuvre'         => "Main-d'œuvre journalière",
        'achat_animaux'       => "Achat d'animaux vifs",
        'sante_animale'       => 'Santé animale (achat ponctuel)',
        'eau_energie'         => 'Eau & énergie (appoint)',
        'divers'              => 'Divers',
    ];

    /** Modes de paiement (clé stockée => libellé FR). */
    public const PAYMENT_METHODS = [
        'especes'      => 'Espèces',
        'mobile_money' => 'Mobile Money (OM / MoMo)',
        'virement'     => 'Virement',
        'cheque'       => 'Chèque',
    ];

    public const STATUSES = ['en_attente', 'valide', 'annule'];

    // ─── RELATIONS ───

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    // ─── SCOPES ───

    /** Dépenses validées (les seules comptées dans les résultats). */
    public function scopeValidated($query)
    {
        return $query->where('status', 'valide');
    }

    /**
     * Dépenses d'un intervalle, BORNES COMPRISES.
     *
     * `whereBetween` comparait la colonne — un DATETIME, donc « 2026-07-31
     * 00:00:00 » — à une borne écrite en date seule, « 2026-07-31 ». La chaîne
     * la plus longue est la plus grande : TOUTE dépense du DERNIER JOUR du mois
     * était exclue.
     *
     * Le défaut ne se voyait qu'au dernier jour, et frappait précisément ce qui
     * s'y calcule : le cumul mensuel. Conséquences silencieuses — un dépassement
     * de budget franchi le 31 n'était jamais alerté, et les états du mois
     * sous-estimaient les charges de la dernière journée.
     *
     * On compare donc les DATES, sans l'heure.
     */
    public function scopeBetweenDates($query, $from, $to)
    {
        return $query->whereDate('expense_date', '>=', $from)
            ->whereDate('expense_date', '<=', $to);
    }

    public function scopeByCategory($query, ?string $category)
    {
        return $category ? $query->where('category', $category) : $query;
    }

    public function scopeByStatus($query, ?string $status)
    {
        return $status ? $query->where('status', $status) : $query;
    }

    // ─── ACCESSORS ───

    public function getCategoryLabelAttribute(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst((string) $this->category);
    }

    public function getPaymentMethodLabelAttribute(): string
    {
        return self::PAYMENT_METHODS[$this->payment_method] ?? ucfirst((string) $this->payment_method);
    }

    public function getIsValidatedAttribute(): bool
    {
        return $this->status === 'valide';
    }

    /** La pièce qui a engendré cette dépense (achat fournisseur, plein de carburant) — ou null. */
    public function pieceDOrigine(): ?string
    {
        if ($facture = SupplierInvoice::where('expense_id', $this->id)->where('status', '!=', 'annule')->first()) {
            return __('l’achat fournisseur :ref', ['ref' => $facture->reference]);
        }

        return FuelPurchase::where('expense_id', $this->id)->exists() ? __('un achat de carburant') : null;
    }
}
