<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Traits\AuditsChanges;
use App\Traits\BelongsToFarm;

class SlaughterOrder extends Model
{
    use HasFactory, SoftDeletes, BelongsToFarm, AuditsChanges;

    /** Modèles de facturation de la prestation d'abattage à façon (E8). */
    public const BILLING_MODELS = [
        'par_sujet'       => 'Par sujet abattu',
        'par_kg_vif'      => 'Au kg vif (pesée réception)',
        'par_kg_carcasse' => 'Au kg carcasse (pesée sortie)',
    ];

    /** Clé de réglage du tarif par défaut de chaque modèle. */
    public const BILLING_RATE_SETTINGS = [
        'par_sujet'       => 'abattoir.facon_rate_per_bird',
        'par_kg_vif'      => 'abattoir.facon_rate_per_kg_live',
        'par_kg_carcasse' => 'abattoir.facon_rate_per_kg_carcass',
    ];

    protected $fillable = [
        'farm_id',
        'order_number', 'batch_id', 'reception_id', 'planned_date', 'actual_date',
        'planned_quantity', 'actual_quantity', 'total_live_weight_kg',
        'status', 'requested_by', 'executed_by', 'client_id', 'notes',
        'service_type', 'billing_model', 'billing_rate',
    ];

    // Blocage/libération HACCP : champs volontairement HORS fillable —
    // posés uniquement par les Actions Block/ReleaseSlaughterOrder
    // (forceFill), tracés par l'audit trail (AuditsChanges).

    protected $casts = [
        'planned_date'         => 'date',
        'actual_date'          => 'date',
        'total_live_weight_kg' => 'decimal:2',
        // Coût des animaux pris au lot, FIGÉ à l'abattage (hors fillable :
        // posé par SlaughterService, jamais par un formulaire).
        'material_cost'        => 'decimal:2',
        'blocked_at'           => 'datetime',
        'released_at'          => 'datetime',
        'closed_at'            => 'datetime',
        'closure_checklist'    => 'array',
        'billing_rate'         => 'decimal:2',
        'service_fee'          => 'decimal:2',
    ];

    /** Confirmations OBLIGATOIRES de la checklist de clôture (déchets + HACCP). */
    public const CLOSURE_CONFIRMATIONS = ['waste_evacuated', 'zone_cleaned', 'marche_avant'];

    public function batch(): BelongsTo { return $this->belongsTo(Batch::class)->withTrashed(); }

    /**
     * Pourquoi cet ordre ne peut pas s'exécuter AUJOURD'HUI — ou null. Mêmes
     * gardes que SlaughterService::execute (lot actif, quarantaine, délai
     * d'attente), servies au terrain : la liste « Abattages à exécuter »
     * proposait un ordre que le serveur refusait, et l'exécution partait au
     * bac « À corriger ». Un ordre qui n'est plus « planifié » n'a rien à
     * exécuter : la question ne se pose pas.
     */
    public function blocage(): ?string
    {
        $lot = $this->batch;
        if (! $lot || $this->status !== 'planifie') {
            return null;
        }
        if ($lot->status !== 'Actif') {
            return __('Lot :code plus actif (:statut).', ['code' => $lot->code, 'statut' => __($lot->status)]);
        }
        return $lot->blocageSanitaire();
    }

    /**
     * Jusqu'à quand court le délai d'attente qui bloque cet ordre — ou null si
     * le blocage ne se lève pas tout seul (quarantaine, lot inactif). Le
     * téléphone hors ligne sait ainsi qu'un blocage reçu hier est échu.
     */
    public function blocageJusquau(): ?string
    {
        if ($this->blocage() === null || $this->batch->status !== 'Actif' || $this->batch->activeQuarantine()) {
            return null;
        }

        return $this->batch->activeWithdrawal()?->withdrawal_until?->toDateString();
    }

    /**
     * Carcasse qui RESTE à découper (kg) : produite à l'abattage, moins les
     * entrées de toutes les sessions de découpe. La règle de conservation de
     * matière de SlaughterService::executeCutting, servie au terrain — qui
     * listait un ordre entièrement découpé, et dont la saisie était refusée.
     */
    public function carcasseADecouper(): float
    {
        $carcasse = (float) ($this->result?->total_carcass_weight_kg ?? 0);

        return round(max(0, $carcasse - (float) ($this->precalcul['decoupe_kg']
            ?? $this->cuttingSessions()->sum('total_input_kg'))), 2);
    }

    /**
     * Valeurs calculées EN GROUPE pour une liste d'ordres (prechargerPourLeTerrain).
     *
     * @var array<string, mixed>
     */
    public array $precalcul = [];

    /**
     * Poids déjà découpé et morceaux par famille, lus une fois pour toute la
     * liste (la synchronisation faisait plusieurs requêtes par ordre).
     */
    public static function prechargerPourLeTerrain(\Illuminate\Support\Collection $ordres): void
    {
        $decoupe = CuttingSession::whereIn('slaughter_order_id', $ordres->pluck('id'))
            ->groupBy('slaughter_order_id')
            ->selectRaw('slaughter_order_id, SUM(total_input_kg) AS kg')
            ->pluck('kg', 'slaughter_order_id');

        Batch::prechargerBlocages($ordres->where('status', 'planifie')->pluck('batch')->filter()->unique('id'));

        $morceaux = [];
        foreach ($ordres as $ordre) {
            $famille = \App\Services\ButcheryNomenclature::familyFor($ordre->batch?->species);
            $morceaux[$famille] ??= $ordre->cuts;
            $ordre->precalcul = [
                'decoupe_kg' => (float) ($decoupe[$ordre->id] ?? 0),
                'morceaux'   => $morceaux[$famille],
            ];
        }
    }

    /** Gammes de sortie de l'espèce, avec leur bande de rendement (terrain). */
    public function presentations(): array
    {
        return \App\Services\ButcheryNomenclature::presentationsPourLeTerrain($this->batch?->species);
    }

    /** Types de sous-produits collectés pour l'espèce (codes). */
    public function byproductTypes(): array
    {
        return array_keys(\App\Services\ButcheryNomenclature::byproductTypesFor($this->batch?->species));
    }

    /**
     * Morceaux de découpe proposés pour cet ordre — ceux de l'ESPÈCE du lot
     * (ButcheryNomenclature::effectiveCutsForSpecies, comme l'écran du bureau).
     * Servis au terrain, qui n'a pas la nomenclature.
     *
     * @return array<int, array{code: string, label: string, destination: string, default: bool}>
     */
    public function getCutsAttribute(): array
    {
        return $this->precalcul['morceaux'] ?? collect(\App\Services\ButcheryNomenclature::effectiveCutsForSpecies($this->batch?->species))
            ->map(fn ($c) => [
                'code' => $c['code'], 'label' => $c['label'],
                'destination' => $c['destination'], 'default' => (bool) ($c['default'] ?? false),
            ])
            ->values()->all();
    }
    public function client(): BelongsTo { return $this->belongsTo(Client::class)->withTrashed(); }
    public function requester(): BelongsTo { return $this->belongsTo(User::class, 'requested_by'); }
    public function executor(): BelongsTo { return $this->belongsTo(User::class, 'executed_by'); }
    public function result(): HasOne { return $this->hasOne(SlaughterResult::class); }
    public function cuttingSessions(): HasMany { return $this->hasMany(CuttingSession::class); }
    /** Transformations (fumage, marinade...) rattachées à cet ordre (cascade). */
    public function transformations(): HasMany { return $this->hasMany(Transformation::class); }
    public function reception(): BelongsTo { return $this->belongsTo(SlaughterReception::class, 'reception_id'); }
    public function ccpRecords(): HasMany { return $this->hasMany(CcpRecord::class); }
    public function byproducts(): HasMany { return $this->hasMany(SlaughterByproduct::class); }
    public function blockedBy(): BelongsTo { return $this->belongsTo(User::class, 'blocked_by_id'); }
    public function releasedBy(): BelongsTo { return $this->belongsTo(User::class, 'released_by_id'); }
    public function closedBy(): BelongsTo { return $this->belongsTo(User::class, 'closed_by'); }

    public function isClosed(): bool { return $this->closed_at !== null; }

    /**
     * Contrôles AUTOMATIQUES de fin de cycle (informatifs) : ce que le système
     * peut vérifier de lui-même avant la clôture. Chaque clé → bool.
     *  - ccp3_recorded : relevé CCP 3 (refroidissement) présent ;
     *  - byproducts_recorded : sous-produits (sang/plumes/viscères) tracés ;
     *  - temperatures_recorded : au moins un relevé de température le jour même.
     */
    public function closureAutoChecks(): array
    {
        $date = $this->actual_date?->toDateString() ?? now()->toDateString();

        return [
            'ccp3_recorded'         => $this->ccpRecords()->where('ccp', CcpRecord::CCP3)->exists(),
            'byproducts_recorded'   => $this->byproducts()->exists(),
            'temperatures_recorded' => \App\Models\TemperatureLog::whereDate('releve_at', $date)->exists(),
        ];
    }

    public function scopePending($query) { return $query->whereIn('status', ['planifie', 'en_cours']); }

    /** RG-03 : un lot bloqué sort du circuit (découpe, stock, vente). */
    public function isBlocked(): bool { return $this->status === 'bloque'; }

    /** RG-07 : façon = produits propriété du client, hors stock vendable. */
    public function isFacon(): bool { return $this->service_type === 'facon'; }

    public function serviceSale(): BelongsTo { return $this->belongsTo(Sale::class, 'service_sale_id')->withTrashed(); }

    public function getAvgLiveWeightAttribute(): ?float
    {
        if (! $this->actual_quantity || ! $this->total_live_weight_kg) return null;
        return round($this->total_live_weight_kg / $this->actual_quantity, 3);
    }

    public static function generateNumber(): string
    {
        return \App\Services\DocumentNumberingService::generate('slaughter_order');
    }

    /**
     * COÛT MATIÈRE DE L'ORDRE — une déclaration, lue par l'entrée en stock de
     * la carcasse, la découpe et le dossier de lot.
     *
     *   • achat vif : le prix payé (réception) ;
     *   • lot interne : le coût de REVIENT des sujets (Batch::coutDeRevientParSujet
     *     — acquisition ET élevage : aliment, santé, eau, énergie, frais),
     *     et non plus leur seul prix d'achat : une carcasse de poulet nourri
     *     42 jours ne coûte pas le prix du poussin. Figé à l'abattage
     *     (material_cost) ; un ordre exécuté avant garde l'ancien calcul.
     *   • façon : rien — les animaux sont au client.
     */
    public function coutMatiere(?int $quantite = null): float
    {
        if ($this->isFacon()) {
            return 0.0;
        }

        if ($this->material_cost !== null) {
            return (float) $this->material_cost;
        }

        if ($this->reception && $this->reception->origin === 'achat' && $this->reception->purchase_total_cost) {
            return (float) $this->reception->purchase_total_cost;
        }

        if (! $this->batch) {
            return 0.0;
        }

        $quantite ??= (int) ($this->actual_quantity ?: $this->planned_quantity);

        // Avant le coût figé : le seul prix d'achat par sujet (historique).
        $perBird = (float) ($this->batch->buy_price_per_unit ?? 0);
        if ($perBird <= 0) {
            $init = (int) ($this->batch->initial_quantity ?? 0);
            $perBird = $init > 0 ? (float) $this->batch->total_acquisition_cost / $init : 0;
        }

        return round($perBird * $quantite, 2);
    }

    /**
     * Résultat économique du lot d'abattage (marge directe) :
     *
     *  - façon : les produits appartiennent au client (RG-07) — le « produit »
     *    est la PRESTATION facturée (service_fee), sans coût matière ;
     *  - achat : coût = achat vif (reception.purchase_total_cost) ; produit =
     *    valeur des découpes valorisées (Σ quantity_kg × unit_price) ;
     *  - interne : coût de revient des sujets pris au lot (coutMatiere) —
     *    acquisition et élevage, figé à l'abattage.
     *
     * `has_unpriced` signale des produits de découpe sans prix (valeur
     * partielle — la marge est un plancher, pas un chiffre définitif).
     * Suppose cuttingSessions.products chargés (dossier de lot).
     */
    public function economicSummary(): array
    {
        if ($this->isFacon()) {
            return [
                'mode' => 'facon', 'cost' => 0.0, 'cost_label' => null,
                'output_value' => (float) $this->service_fee,
                'margin' => (float) $this->service_fee, 'has_unpriced' => false,
            ];
        }

        // ─── Coût matière : celui que la carcasse a porté en stock (coutMatiere) ───
        $cost = $this->coutMatiere();
        $costLabel = null; $mode = 'interne';
        if ($this->reception && $this->reception->origin === 'achat' && $this->reception->purchase_total_cost) {
            $costLabel = 'Achat vif';
            $mode = 'achat';
        } elseif ($this->batch) {
            $costLabel = $this->material_cost !== null ? 'Coût de revient du lot' : 'Coût du lot (acquisition)';
        }

        $carcassKg = (float) ($this->result?->total_carcass_weight_kg ?? 0);
        $costPerKg = $carcassKg > 0 ? $cost / $carcassKg : 0.0;

        // ─── Découpes : valeur (prix × kg) et carcasse consommée (kg entrés) ───
        $cutValue = 0.0; $cutInputKg = 0.0; $hasUnpriced = false;
        foreach ($this->cuttingSessions as $session) {
            $cutInputKg += (float) $session->total_input_kg;
            foreach ($session->products as $product) {
                $price = (float) ($product->unit_price ?? 0);
                if ($price > 0) $cutValue += (float) $product->quantity_kg * $price;
                else $hasUnpriced = true;
            }
        }
        $cutCost = round($costPerKg * $cutInputKg, 2);

        // ─── Carcasse vendue DIRECTE (kg non découpé : PAC / effilé / reste) ───
        $directKg = max(0.0, $carcassKg - $cutInputKg);
        $directCost = round($costPerKg * $directKg, 2);
        $directValue = 0.0;
        if ($directKg > 0) {
            $carcassName = \App\Services\ButcheryNomenclature::presentationProductName(
                $this->result?->presentation, $this->batch?->species
            );
            $unitPrice = (float) (\App\Models\FinishedProduct::where('product_name', $carcassName)
                ->where('product_type', 'entier_frais')->value('unit_price') ?? 0);
            if ($unitPrice > 0) $directValue = round($unitPrice * $directKg, 2);
            else $hasUnpriced = true;
        }

        // ─── Ventilation par gamme ───
        $gammes = [];
        if ($directKg > 0) {
            $label = \App\Services\ButcheryNomenclature::presentation($this->result?->presentation)['label'] ?? 'Carcasse';
            $gammes[] = ['label' => $label, 'value' => $directValue, 'cost' => $directCost, 'margin' => round($directValue - $directCost, 2)];
        }
        if ($cutInputKg > 0) {
            $gammes[] = ['label' => 'Découpes', 'value' => $cutValue, 'cost' => $cutCost, 'margin' => round($cutValue - $cutCost, 2)];
        }

        $outputValue = round($directValue + $cutValue, 2);

        return [
            'mode' => $mode, 'cost' => round($cost, 2), 'cost_label' => $costLabel,
            'cost_per_kg' => round($costPerKg, 2),
            'output_value' => $outputValue, 'margin' => round($outputValue - $cost, 2),
            'has_unpriced' => $hasUnpriced,
            'gammes' => $gammes,
        ];
    }

    /** Pourquoi l'abattage de cet ordre ne s'annule pas — ou null. Lu par l'écran et par l'action. */
    public function refusDAnnulerLAbattage(): ?string
    {
        if ($this->isBlocked()) {
            return __('L’ordre :number est bloqué pour raison sanitaire : libérez-le d’abord.', ['number' => $this->order_number]);
        }
        if ($this->status !== 'termine') {
            return __('L’abattage de l’ordre :number n’est pas exécuté.', ['number' => $this->order_number]);
        }
        if ($this->isClosed()) {
            return __('Le cycle :number est clôturé (checklist HACCP signée).', ['number' => $this->order_number]);
        }
        if ($this->cuttingSessions()->exists()) {
            return __('La carcasse a été découpée : annulez d’abord la découpe.');
        }
        if ($this->transformations()->where('status', '!=', 'annule')->exists()) {
            return __('Une transformation est rattachée à cet abattage : il ne s’annule plus.');
        }
        $facture = $this->isFacon() ? $this->serviceSale : null;
        if ($facture && ! $facture->trashed() && ! in_array($facture->status, ['brouillon', 'annule'], true)) {
            return __('La prestation est déjà facturée (:ref) : annulez d’abord cette vente.', ['ref' => $facture->reference]);
        }

        return null;
    }
}
