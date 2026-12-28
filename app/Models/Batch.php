<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Carbon\Carbon;
use App\Traits\HasStandardUuid;
use App\Traits\BelongsToFarm;
use App\Traits\ReferencesEmployee;
use App\Actions\DailyCheck\SyncManureCollection;
use App\Models\WaterReading;
use App\Models\EnergyReading;

/**
 * Model Batch — Cœur métier de l'ERP AviSmart.
 *
 * Décisions d'architecture (AUDIT §2.1) :
 * - current_quantity = SEULE source de vérité pour l'effectif vivant
 * - qty_alive = accessor (alias de current_quantity), PAS stocké
 * - qty_dead = mortalité d'arrivage uniquement, figé après création
 * - total_mortality = accessor calculé depuis qty_dead + SUM(daily_checks.mortality)
 *
 * Hooks d'effectif :
 * - BatchObserver (enregistré dans AppServiceProvider) : alertes mortalité, cascade soft-delete
 * - DailyCheck::booted() : impact sur current_quantity (lockForUpdate)
 */
class Batch extends Model
{
    use HasFactory, SoftDeletes, HasStandardUuid, BelongsToFarm, ReferencesEmployee;

    /**
     * Les MONTANTS du lot (achat, vente, marge, frais). Ils suivent la règle
     * « voir l'argent » (gate finances.voir) : l'API terrain les retire de la
     * fiche d'un profil qui ne la voit pas (Api\BatchController::show).
     */
    public const COLONNES_FINANCIERES = [
        'buy_price_per_unit', 'total_acquisition_cost', 'transport_loss_cost',
        'actual_sell_price_per_unit', 'total_revenue', 'margin', 'additional_costs',
    ];

    /**
     * Statuts du cycle de vie d'un lot (valeurs stockées en base dans la
     * colonne `status`). Source unique de vérité référencée par les
     * Actions (CreateBatch, CloseBatch, ReopenBatch, TransferBatch,
     * UpdateBatch), les Requests de validation et les vues `batches/*`.
     *
     * ⚠️ Ces valeurs sont historiques (françaises, avec accents) — un
     * renommage casserait les enregistrements existants.
     */
    public const STATUS_ACTIF   = 'Actif';
    public const STATUS_TERMINE = 'Terminé';
    public const STATUS_CLOTURE = 'Clôturé';
    public const STATUS_VENDU   = 'Vendu';
    public const STATUS_ANNULE  = 'Annulé';

    /**
     * SOLDÉ — en cours de clôture : l'effectif est tombé à zéro (abattage,
     * vente totale, mortalité totale), mais le lot n'est pas encore clôturé.
     *
     * Décision de l'exploitation : une fermeture en DEUX TEMPS. Le dernier
     * sujet parti, des coûts arrivent encore (carburant, désinfection, vide
     * sanitaire, analyses, aliment livré en fin de bande) ; la clôture
     * définitive, par son formulaire, valide ces coûts, établit le bilan et
     * verrouille le lot. Entre les deux, le lot est SOLDÉ :
     *   • posé et retiré AUTOMATIQUEMENT selon l'effectif
     *     (constaterEtatOperationnel) ;
     *   • absent des lots vivants (il n'est pas « Actif ») — plus de pointage,
     *     de pesée ni de collecte ;
     *   • encore ouvert aux imputations de coûts (accepteImputation).
     */
    public const STATUS_SOLDE   = 'Soldé';

    /**
     * AVORTÉ / SINISTRÉ — clôturé avant terme. Décision de l'exploitation : le
     * lot a été reçu ou engagé, ses coûts sont RÉELS (achat des animaux, frais
     * engagés), mais son cycle s'est arrêté prématurément (mortalité totale au
     * démarrage, vide sanitaire obligatoire, sinistre au transport).
     *   • son achat paraît au compte de résultat sur une ligne dédiée
     *     (« Pertes sur lots avortés / sinistrés ») ;
     *   • il est EXCLU des moyennes zootechniques (IC, ponte, mortalité des
     *     bandes terminées), qui ne retiennent que le statut « Terminé ».
     * Posé par la clôture (CloseBatch), comme « Terminé ».
     *
     * À ne pas confondre avec « Annulé » : un lot créé par ERREUR, sans aucun
     * flux réel, exclu de tout (cf. scopeLive, peutEtreAnnule).
     */
    public const STATUS_AVORTE  = 'Avorté';

    /** Statuts d'un lot CLÔTURÉ par sa procédure : son cycle s'arrête à closing_date. */
    public const STATUTS_CLOTURES = [self::STATUS_TERMINE, self::STATUS_AVORTE];

    /**
     * Statuts « archivés » : le lot n'est plus en production active.
     * Référencé par scopeArchived() et les rapports/plannings.
     */
    public const STATUS_ARCHIVED = [
        self::STATUS_TERMINE,
        self::STATUS_AVORTE,
        self::STATUS_CLOTURE,
        self::STATUS_VENDU,
        self::STATUS_ANNULE,
    ];

    /**
     * Statuts qu'une MODIFICATION du lot peut poser. « Terminé », « Clôturé »
     * et « Vendu » sont posés exclusivement par des actions dédiées (clôture,
     * vente de réforme) et ne sont donc pas proposés ici.
     *
     * « Terminé » en faisait partie : la modification fermait un lot sans
     * bilan ni marge, avec ses sujets encore comptés vivants et son bâtiment
     * jamais mis en vide sanitaire. Cf. statutsModifiables().
     */
    public const EDITABLE_STATUSES = [
        self::STATUS_ACTIF,
        self::STATUS_ANNULE,
    ];

    /**
     * STATUTS QU'UNE MODIFICATION PEUT DONNER À CE LOT — déclaration unique
     * (formulaire, requête, action `UpdateBatch`, donc aussi le terrain).
     *
     * Un lot actif ou annulé passe de l'un à l'autre. Un lot clôturé garde son
     * statut : il se rouvre par sa propre action (ReopenBatch), comme il se
     * ferme par la sienne (CloseBatch). Le statut courant reste toujours
     * permis, pour qu'on puisse corriger le reste de la fiche.
     */
    public function statutsModifiables(): array
    {
        if (! in_array($this->status, self::EDITABLE_STATUSES, true)) {
            return [$this->status];
        }

        // « Annulé » est l'erreur de saisie : réservé au lot SANS flux réel.
        return $this->status === self::STATUS_ANNULE || $this->peutEtreAnnule()
            ? self::EDITABLE_STATUSES
            : [self::STATUS_ACTIF];
    }

    /**
     * Le lot peut-il être ANNULÉ (erreur de saisie) ? Seulement s'il n'a
     * enregistré aucun flux : ni pointage, ni collecte, ni soin, ni achat, ni
     * dépense, ni vente, ni abattage, ni traite. Un lot qui en a vécu un est
     * un lot réel : interrompu, il se clôture comme « avorté / sinistré ».
     */
    public function peutEtreAnnule(): bool
    {
        if (! $this->exists) {
            return true;
        }

        return ! $this->dailyChecks()->exists()
            && ! $this->eggProductions()->exists()
            && ! $this->healthChecks()->exists()
            && ! $this->feedPurchases()->exists()
            && ! $this->expenses()->exists()
            && ! $this->slaughterOrders()->exists()
            && ! $this->healthIncidents()->exists()
            && ! $this->rawFeedings()->exists()
            && ! $this->grazingSessions()->exists()
            && ! \App\Models\DispatchItem::where('batch_id', $this->id)->exists()
            && ! \App\Models\ChickDispatch::where('batch_id', $this->id)->exists()
            && ! \App\Models\SaleItem::where('batch_id', $this->id)->exists()
            && ! \App\Models\MilkProduction::where('batch_id', $this->id)->exists();
    }

    /** Motif du refus d'un statut que la modification ne peut pas poser. */
    public function motifStatutRefuse(string $statut): string
    {
        if ($statut === self::STATUS_ANNULE) {
            return "Le lot {$this->code} a des flux enregistrés : ce n'est pas une erreur de saisie. "
                . "S'il a été interrompu, clôturez-le comme « avorté / sinistré ».";
        }

        return $statut === self::STATUS_TERMINE
            ? "Un lot se clôture par le formulaire de clôture : c'est lui qui établit le bilan, "
                . 'enregistre la marge et lance le vide sanitaire du bâtiment.'
            : "Le lot {$this->code} est {$this->status} : il se rouvre par l'action « Rouvrir », "
                . 'pas par une modification.';
    }

    protected $fillable = [
        // Sync offline
        'uuid', 'is_synced', 'last_sync_at',
        // Souche du référentiel (AnimalBreed)
        'breed_id',

        // Identité
        'farm_id','code', 'model_name',

        // Relations FK
        'building_id', 'employee_id', 'provider_id',
        'protocol_id', 'current_protocol_id',
        'species_id', 'production_type_id',

        // Effectifs — current_quantity est la source de vérité
        'birth_date',
        'initial_quantity', 'current_quantity', 'qty_dead',
        'qty_males', 'qty_females', 'mating_ratio',

        // Technique
        'production_phase', 'planned_density', 'avg_weight_start',
        'chick_state', 'allocated_surface', 'arrival_mortality_rate',

        // Dates
        'arrival_date', 'expected_end_date', 'start_date',
        'transfer_date', 'closing_date',

        // Financier
        'buy_price_per_unit', 'total_acquisition_cost', 'doa_policy', 'transport_loss_cost',
        'actual_sell_price_per_unit', 'total_revenue',
        'margin', 'additional_costs',

        // État
        'status', 'observations', 'photo_path',

        // Vaccinations
        'vaccination_received', 'vaccination_details',

        // Transfert
        'transfer_history',

        // Scission
        'parent_batch_id',

        // Campagne saisonnière (Tabaski...)
        'campaign_id',
    ];

    // Note : 'qty_alive' est VOLONTAIREMENT absent de $fillable.
    // C'est un accessor calculé (alias de current_quantity).

    protected $casts = [
        'is_synced' => 'boolean',
        'last_sync_at' => 'datetime',
        'arrival_date' => 'date',
        'birth_date'   => 'date',
        'expected_end_date' => 'date',
        'closing_date' => 'date',
        'start_date' => 'date',
        'transfer_date' => 'date',
        'buy_price_per_unit' => 'decimal:2',
        'total_acquisition_cost' => 'decimal:2',
        'transport_loss_cost'    => 'decimal:2',
        'actual_sell_price_per_unit' => 'decimal:2',
        'total_revenue' => 'decimal:2',
        'additional_costs' => 'decimal:2',
        'margin' => 'decimal:2',
        'avg_weight_start' => 'decimal:3',
        'planned_density' => 'float',
        'arrival_mortality_rate' => 'float',
        'mating_ratio' => 'float',
        'transfer_history' => 'array',
        'current_quantity' => 'integer',
        'initial_quantity' => 'integer',
        'qty_dead' => 'integer',
        'vaccination_received' => 'boolean',
    ];

    // ═══════════════════════════════════════════════
    // RELATIONS
    // ═══════════════════════════════════════════════

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class)->withTrashed();
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class)->withTrashed();
    }


    public function protocol(): BelongsTo
    {
        return $this->belongsTo(Protocol::class)->withTrashed();
    }

    public function currentProtocol(): BelongsTo
    {
        return $this->belongsTo(Protocol::class, 'current_protocol_id')->withTrashed();
    }

    public function parentBatch(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_batch_id');
    }

    public function childBatches(): HasMany
    {
        return $this->hasMany(self::class, 'parent_batch_id');
    }

    public function dailyChecks(): HasMany
    {
        return $this->hasMany(DailyCheck::class);
    }

    /**
     * Dernier pointage du lot (par date). Permet de charger uniquement le
     * pointage le plus récent (eager loading) au lieu de tout l'historique —
     * évite un N+1 / une surcharge mémoire dans les listes (cf. dashboard).
     */
    public function latestDailyCheck(): HasOne
    {
        return $this->hasOne(DailyCheck::class)->latestOfMany('check_date');
    }

    /**
     * Date du dernier renouvellement de litière (pointage avec litière changée).
     * Null si aucune litière n'a encore été renouvelée sur le lot.
     */
    public function getLastLitterChangeAtAttribute(): ?\Carbon\Carbon
    {
        $date = $this->dailyChecks()
            ->where('litter_changed', true)
            ->max('check_date');

        return $date ? \Carbon\Carbon::parse($date) : null;
    }

    /**
     * Nombre de jours écoulés depuis le dernier renouvellement de litière.
     * Indicateur de biosécurité (ammoniac, coccidiose…) affiché au pointage.
     * Null si la litière n'a jamais été changée sur le lot.
     */
    public function getDaysSinceLitterChangeAttribute(): ?int
    {
        $last = $this->last_litter_change_at;

        return $last ? (int) $last->startOfDay()->diffInDays(now()->startOfDay()) : null;
    }

    public function healthChecks(): HasMany
    {
        return $this->hasMany(HealthCheck::class);
    }

    public function healthIncidents(): HasMany
    {
        return $this->hasMany(HealthIncident::class);
    }

    /**
     * Incident sanitaire OUVERT plaçant ce lot en quarantaine (null sinon).
     *
     * Biosécurité : tant qu'une quarantaine est active, la vente à la tête
     * (ValidateSale), la mutation (TransferBatch) et la collecte d'œufs
     * (RecordEggCollection) sont refusées CÔTÉ SERVEUR. La levée passe
     * exclusivement par le circuit santé (résolution ou toggle incident).
     */
    public function activeQuarantine(): ?HealthIncident
    {
        return $this->healthIncidents()
            ->where('is_quarantined', true)
            ->where('status', '!=', HealthIncident::STATUS_RESOLVED)
            ->latest('quarantine_started_at')
            ->first();
    }

    public function isQuarantined(): bool
    {
        return $this->healthIncidents()
            ->where('is_quarantined', true)
            ->where('status', '!=', HealthIncident::STATUS_RESOLVED)
            ->exists();
    }

    /**
     * DÉLAI D'ATTENTE EN COURS (sécurité alimentaire) : intervention sanitaire
     * dont le délai avant consommation n'est pas purgé — ni la viande ni les
     * ŒUFS du lot ne peuvent partir à la vente. Renvoie l'intervention qui court le plus
     * loin (celle qui contraint la date de sortie), null si le lot est libre.
     * Distinct de la quarantaine : ici pas de décision qualité, juste le temps
     * qui passe (la levée est automatique à l'échéance).
     */
    public function activeWithdrawal(): ?HealthCheck
    {
        return $this->withdrawalOn(now());
    }

    /**
     * L'intervention dont le délai d'attente couvre une DATE DE PRODUCTION
     * donnée — celle qui rend impropre ce qui a été produit ce jour-là.
     *
     * `activeWithdrawal()` n'en est que le cas « aujourd'hui » : la viande sort
     * le jour où on abat, la question ne se posait donc jamais autrement. Les
     * œufs, eux, se trient après coup : une ponte du 3 reste une ponte du 3,
     * qu'on la calibre le 4 ou le 10.
     */
    public function withdrawalOn(\Carbon\Carbon|string $date): ?HealthCheck
    {
        return $this->healthChecks()
            ->whereNotNull('withdrawal_days')
            ->where('withdrawal_days', '>', 0)
            ->get()
            ->filter(fn (HealthCheck $check) => $check->coversDate($date))
            ->sortByDesc(fn (HealthCheck $check) => $check->withdrawal_until)
            ->first();
    }

    /** Le lot est-il sous délai d'attente aujourd'hui (denrée non consommable) ? */
    public function isUnderWithdrawal(): bool
    {
        return $this->activeWithdrawal() !== null;
    }

    public function feedPurchases(): HasMany
    {
        return $this->hasMany(FeedPurchase::class);
    }

    public function eggProductions(): HasMany
    {
        return $this->hasMany(EggProduction::class);
    }

    /**
     * Dépenses directes rattachées au lot (registre des dépenses).
     * Seules les dépenses validées sont comptées dans la marge nette.
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function milkProductions(): HasMany
    {
        return $this->hasMany(MilkProduction::class);
    }

    public function species(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Species::class);
    }

    /** Alimentations brutes / spontanées (herbe, fanes…) — preuves de travail. */
    public function rawFeedings(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\RawFeeding::class)->latest('fed_at');
    }

    /** Sorties au pâturage (ruminants en autonomie ou gardés). */
    public function grazingSessions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\GrazingSession::class)->latest('left_at');
    }

    /** Imputations analytiques (main-d'œuvre…) — hors trésorerie. */
    public function costAllocations(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\BatchCostAllocation::class);
    }

    /** Main-d'œuvre imputée au lot (GNF) : une ligne du coût d'exploitation. */
    public function getLaborCostAttribute(): float
    {
        return (float) $this->costAllocations()->sum('amount');
    }

    /** Souche / race du référentiel (AnimalBreed) ; model_name en garde le nom. */
    public function breed(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\AnimalBreed::class, 'breed_id');
    }

    public function productionType(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ProductionType::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class)->withTrashed();
    }

    // ═══════════════════════════════════════════════
    // HOOKS DE CYCLE DE VIE
    // ═══════════════════════════════════════════════

    protected static function booted(): void
    {
        // Invariant taxonomique : quand un type de production est rattaché, il
        // est la SOURCE DE VÉRITÉ. On en dérive `species_id` pour que les deux
        // champs ne divergent jamais. S'exécute avant creating/updating, donc
        // calculateExpectedEndDate voit déjà la taxonomie synchronisée.
        static::saving(function (Batch $batch) {
            $batch->syncTaxonomyFromProductionType();
        });

        // Effectif changé par une écriture Eloquent (vente, abattage, annulation,
        // retour…) : l'état opérationnel suit (Actif ↔ Soldé).
        static::updated(function (Batch $batch) {
            if ($batch->wasChanged('current_quantity')) {
                $batch->constaterEtatOperationnel();
            }
        });

        static::creating(function (Batch $batch) {
            $batch->status = $batch->status ?? self::STATUS_ACTIF;
            $batch->chick_state = $batch->chick_state ?? 'Normal';
            $batch->calculateExpectedEndDate();
        });

        static::updating(function (Batch $batch) {
            // Tout ce dont dépend la fin : la souche (sa durée propre) et la
            // naissance (point d'ancrage du cycle) comptent autant que l'arrivée.
            if ($batch->isDirty(['arrival_date', 'birth_date', 'production_type_id', 'model_name'])) {
                $batch->calculateExpectedEndDate();
            }
        });

        // NOTE : Les hooks d'impact sur current_quantity sont dans DailyCheck::booted()
        // Les hooks d'alerte mortalité et cascade soft-delete sont dans BatchObserver
    }

    /**
     * Aligne `species_id` sur le type de production rattaché, qui fait foi.
     * Sans effet si aucun production_type_id n'est défini.
     *
     * Ne requête le référentiel qu'à la création ou lorsque le type de
     * production change réellement, pour éviter une requête à chaque save.
     */
    public function syncTaxonomyFromProductionType(): void
    {
        if (! $this->production_type_id) {
            return;
        }

        if ($this->exists && ! $this->isDirty('production_type_id')) {
            return;
        }

        $productionType = ProductionType::find($this->production_type_id);
        if (! $productionType) {
            return;
        }

        $this->species_id = $productionType->species_id;
    }

    /**
     * Slug legacy du type de production rattaché (ex. 'chair', 'ponte').
     *
     * `type` n'est plus une colonne de `batches` (cf. migration
     * 2026_06_13_000005_drop_type_column_from_batches) : c'est désormais un
     * accessor calculé à partir de `productionType`, conservé pour la
     * compatibilité ascendante avec le code existant (filtres, libellés,
     * calculs de phase/secteur d'aliment).
     */
    public function getTypeAttribute(): ?string
    {
        return $this->productionType?->slug;
    }

    /**
     * No-op : `type` n'étant plus une colonne, toute affectation directe
     * (legacy, factories, tests) est silencieusement ignorée. Piloter la
     * taxonomie via `production_type_id`.
     */
    public function setTypeAttribute($value): void
    {
        // Intentionnellement vide.
    }

    /**
     * DURÉE DU CYCLE DE CETTE BANDE, en jours — UNE déclaration.
     *
     * Lue par la fin prévisionnelle (calculateExpectedEndDate), la phase
     * d'aliment présélectionnée (feedPreselectPhase) et les barres
     * d'avancement des écrans. Chacun recalculait la sienne sur le seul type de
     * production : une fois la fin calée sur la souche (#408), un poulet local
     * Cou Nu (112 j) finissait au jour 112 mais s'affichait « 100 % » au jour 45
     * et passait en aliment de finition au jour 27.
     *
     * Priorité : souche (ProductionNorm::cycleDaysFor) → réglage piscicole de
     * l'espèce → type de production → réglages historiques par type → 45 j.
     */
    public function cycleDays(): int
    {
        // 0. Durée PROPRE à la souche, quand elle en déclare une. Sans elle, la
        //    fin ne dépendait que du type : Ross 308 et poulet local Cou Nu
        //    (16 semaines) finissaient le même jour. Même règle que la
        //    planification (ProductionNorm::cycleDaysFor).
        // 0 a. Durée réglée par l'ADMINISTRATEUR sur la souche (Administration ›
        //    Taxonomie animale) : elle prime, c'est le paramétrage de la ferme.
        if ($this->breed_id && ($reglee = (int) $this->breed?->cycle_days) > 0) {
            return $reglee;
        }

        if ($strainDays = $this->precalcul['cycle_souche'] ?? \App\Models\ProductionNorm::cycleDaysFor($this->model_name)) {
            return $strainDays;
        }

        // 0 bis. Durée de grossissement réglée par espèce piscicole (Réglages ›
        //    Pisciculture). Le rapport piscicole la lisait seul ; la fin de la
        //    bande l'ignorait.
        $reglagePiscicole = [
            'tilapia' => 'pisciculture.cycle_tilapia',
            'carpe'   => 'pisciculture.cycle_carpe',
        ][$this->species?->slug] ?? null;

        if ($reglagePiscicole && ($fish = (int) setting($reglagePiscicole, 0)) > 0) {
            return $fish;
        }

        // 1. Depuis le type de production (table production_types) — source de vérité multiespèces
        if ($this->production_type_id && $this->productionType?->cycle_days_default) {
            return (int) $this->productionType->cycle_days_default;
        }

        // 2. Depuis les settings (rétrocompat poulet + nouvelles espèces via settings)
        return match (strtolower($this->type ?? 'chair')) {
            'chair' => match ($this->species?->slug) {
                'dinde'  => self::cycleJours('elevage.cycle_dinde_chair'),
                'caille' => self::cycleJours('elevage.cycle_caille_chair'),
                default  => self::cycleJours('elevage.cycle_chair'),
            },
            'ponte' => match ($this->species?->slug) {
                'caille' => self::cycleJours('elevage.cycle_caille_ponte'),
                default  => self::cycleJours('elevage.cycle_ponte'),
            },
            'poussiniere'              => self::cycleJours('elevage.cycle_poussiniere'),
            'repro', 'reproducteur'    => match ($this->species?->slug) {
                'mouton' => self::cycleJours('elevage.cycle_ovin_reproducteur'),
                default  => self::cycleJours('elevage.cycle_reproducteur'),
            },
            'laitiere'                 => self::cycleJours('elevage.cycle_caprin_lait'),
            'engraissement'            => self::cycleJours('elevage.cycle_ovin_engraissement'),
            default                    => self::CYCLE_DEFAUTS['elevage.cycle_chair'],
        };
    }

    /**
     * Calcule la date de fin prévisionnelle.
     * Priorité : souche (ProductionNorm::cycleDaysFor) → production_type.cycle_days_default
     * → type legacy → settings → 45j.
     */
    public function calculateExpectedEndDate(): void
    {
        if (! $this->arrival_date) {
            return;
        }

        /*
         * Le cycle se compte depuis la NAISSANCE, et la fin ne tombe jamais avant
         * l'arrivée.
         *
         * Cette méthode ajoutait le cycle entier à la date d'arrivée : un poulet de
         * chair reçu à 21 jours se voyait planifier 45 jours de plus au lieu des 24
         * qui lui restaient. Le cas limite compte aussi — un sujet repris au-delà de
         * son cycle théorique donnerait une fin déjà passée, qui ferait clignoter
         * tous les écrans de planning. On la ramène alors au jour de l'arrivée.
         */
        // Naissance pour un cycle exprimé en âge, arrivée pour une durée
        // (cf. cycleCompteDepuisLaNaissance).
        $ancrage = $this->debutDuCycle();

        $days = $this->cycleDays();

        $fin = $ancrage->copy()->addDays($days);
        $arrivee = Carbon::parse($this->arrival_date);

        $this->expected_end_date = $fin->lessThan($arrivee) ? $arrivee : $fin;
    }


    /**
     * DURÉE DE CYCLE — déclaration UNIQUE du repli.
     *
     * `elevage.cycle_chair` était lu à deux endroits avec deux replis : 45 ici,
     * 42 dans l'écran de création d'un plan de bande. Et la migration qui SÈME
     * ce réglage livre 42 — le 45 d'ici ne correspondait donc à rien : ni à la
     * valeur livrée, ni à celle qu'annonce l'écran.
     *
     * Tant que le réglage est renseigné, les deux s'accordent. Vidé à l'écran
     * des Réglages — cas désormais traité comme une absence (cf. `Setting::get`)
     * — le planning propose l'abattage à J+42 pendant que la bande, elle, porte
     * une fin de cycle à J+45. Trois jours d'écart sur la seule date que les
     * deux écrans servent à donner.
     *
     * Les replis vivent donc ici, une fois, et l'écran les lit. Ils reprennent
     * les valeurs SEMÉES par les migrations : un repli qui contredit ce qui est
     * livré est un troisième chiffre de plus, pas une sécurité.
     *
     * Même remède que `Building::sanitaryBreakDays()` et
     * `Sale::paymentDelayDays()`, pour la même raison.
     */
    public const CYCLE_DEFAUTS = [
        'elevage.cycle_chair'               => 42,
        'elevage.cycle_dinde_chair'         => 120,
        'elevage.cycle_caille_chair'        => 42,
        'elevage.cycle_ponte'               => 540,
        'elevage.cycle_caille_ponte'        => 240,
        'elevage.cycle_poussiniere'         => 90,
        'elevage.cycle_reproducteur'        => 450,
        'elevage.cycle_ovin_reproducteur'   => 180,
        'elevage.cycle_caprin_lait'         => 210,
        'elevage.cycle_ovin_engraissement'  => 90,
    ];

    /** Durée de cycle réglée pour cette clef, ou son repli déclaré ci-dessus. */
    public static function cycleJours(string $cle): int
    {
        return (int) setting($cle, self::CYCLE_DEFAUTS[$cle] ?? 42);
    }

    /** Retourne le label de l'espèce (avec fallback sur type legacy pour le poulet) */
    public function getSpeciesLabelAttribute(): string
    {
        return $this->species?->name_fr ?? ucfirst($this->type ?? 'Inconnu');
    }

    /**
     * CE QUE LA BANDE A ACHETÉ, dans les mots de son espèce : des jeunes
     * (« poussins », « alevins », « porcelets »…) ou des animaux faits.
     *
     * Âge à l'arrivée quand la naissance est connue (au-delà d'un mois, ce ne
     * sont plus des jeunes) ; sinon le type : reproducteurs et laitières se
     * mettent en place adultes.
     */
    public function libelleAcquisition(): string
    {
        $arriveJeune = $this->birth_date && $this->arrival_date
            ? $this->ageLe($this->arrival_date) <= 30
            : ! in_array($this->type, ['reproducteur', 'laitiere'], true);

        return $arriveJeune ? ($this->species?->jeunes() ?? 'poussins') : 'animaux';
    }

    /** Ce que la bande vend vif : « volaille », « poissons », « ovins »… */
    public function libelleVente(): string
    {
        return $this->species?->vente() ?? 'volaille';
    }

    /** Indique si le lot suit des ruminants */
    public function isRuminant(): bool
    {
        return $this->species?->isRuminant() ?? false;
    }

    /** Indique si le lot est piscicole */
    public function isAquaculture(): bool
    {
        return $this->species?->isAquaculture() ?? false;
    }

    /** Indique si le lot est avicole (poulet ou autre volaille) */
    public function isVolaille(): bool
    {
        return $this->species === null || $this->species->isVolaille();
    }

    /** Indique si le lot est suivi via le GMQ (ruminants, porcins, lapins) */
    public function isGmqTracked(): bool
    {
        return $this->species?->isGmqTracked() ?? false;
    }

    /**
     * Le lot est-il élevé sur litière (suivi du renouvellement + valorisation
     * du fumier) ? Concerne les volailles et les lapins (litière profonde).
     * Pilote l'affichage du bloc « Litière / Fumier » du pointage journalier.
     */
    public function usesLitter(): bool
    {
        return $this->isVolaille() || $this->species?->family === 'lagomorphe';
    }

    /**
     * Le picage / cannibalisme est un trouble comportemental propre aux
     * volailles : on ne le suit que pour ces lots.
     */
    public function tracksPecking(): bool
    {
        return $this->isVolaille();
    }

    /**
     * Suivi de la boiterie (bien-être locomoteur) : pertinent pour les
     * volailles (pododermatite, croissance rapide) comme pour les mammifères
     * d'élevage (ruminants, porcins).
     */
    public function tracksLameness(): bool
    {
        return $this->isVolaille() || $this->isGmqTracked();
    }

    /**
     * Suivi de l'ambiance « air » (température/hygrométrie du bâtiment,
     * litière, abreuvement classique). Sans objet en pisciculture, où le
     * milieu est l'eau elle-même (cf. section qualité d'eau dédiée).
     */
    public function tracksAirAmbiance(): bool
    {
        return ! $this->isAquaculture();
    }

    /** Indique si le lot est actuellement en production (statut Actif). */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIF;
    }

    /** Indique si le lot est archivé (terminé, clôturé, vendu ou annulé). */
    public function isArchived(): bool
    {
        return in_array($this->status, self::STATUS_ARCHIVED, true);
    }

    /** Lot soldé : effectif à zéro, en attente de sa clôture définitive. */
    public function isSolde(): bool
    {
        return $this->status === self::STATUS_SOLDE;
    }

    /**
     * Le lot reçoit-il encore des COÛTS (dépense, achat, soin) ? Oui tant qu'il
     * n'est pas clôturé : actif ou soldé. La clôture définitive le verrouille
     * contre toute imputation — c'est elle qui arrête son bilan.
     */
    public function accepteImputation(): bool
    {
        return $this->isActive() || $this->isSolde();
    }

    /** Motif du refus d'un coût sur ce lot ; null s'il en reçoit encore. */
    public function motifRefusImputation(): ?string
    {
        return $this->accepteImputation()
            ? null
            : "Le lot {$this->code} est clôturé définitivement : plus aucune imputation.";
    }

    /**
     * Des sujets vendus REVIENNENT au lot (vente annulée, retour client).
     *
     * Refusé après la clôture : sa marge est arrêtée avec la vente dedans, et un
     * lot « Terminé » retrouvait des sujets vivants. On le rouvre d'abord.
     */
    public function reprendreDesSujets(int $sujets): void
    {
        if (! $this->accepteImputation()) {
            throw new \DomainException(__('Le lot :code est clôturé : rouvrez-le avant d’y faire revenir des sujets, sa marge devra être recalculée.', ['code' => $this->code]));
        }

        $this->increment('current_quantity', $sujets);
    }

    /** La clôture définitive s'applique à un lot encore ouvert : actif ou soldé. */
    public function peutEtreCloture(): bool
    {
        return $this->accepteImputation();
    }

    /**
     * ÉTAT OPÉRATIONNEL — tiré de l'effectif, pour toutes les portes.
     *
     * Actif vidé (abattage, vente totale, mortalité totale) → Soldé ; Soldé
     * qui retrouve des sujets (vente annulée, retour, pointage corrigé) →
     * Actif. Appelé par le hook du modèle et par les deux écritures directes
     * de l'effectif (pointage, reconstruction), qui n'émettent pas
     * d'événements. Écrit sans événement non plus : ce n'est qu'un constat.
     * Un lot virtuel (effectif initial nul) n'est jamais concerné.
     */
    public function constaterEtatOperationnel(): void
    {
        if ($this->isVirtual()) {
            return;
        }

        $vivants = (int) $this->current_quantity;
        $etat = match (true) {
            $this->isActive() && $vivants <= 0 => self::STATUS_SOLDE,
            $this->isSolde() && $vivants > 0   => self::STATUS_ACTIF,
            default                            => null,
        };

        if ($etat === null) {
            return;
        }

        \Illuminate\Support\Facades\DB::table('batches')->where('id', $this->id)->update(['status' => $etat, 'updated_at' => now()]);
        $this->status = $etat;
        $this->syncOriginalAttribute('status');

        // Le bâtiment suit l'effectif physique (décision de l'exploitation) :
        // le dernier animal sorti ouvre le vide sanitaire ; des animaux revenus
        // (correction d'un pointage) le referment.
        $batiment = Building::find($this->building_id);
        if (! $batiment) {
            return;
        }

        if ($etat === self::STATUS_SOLDE) {
            $batiment->constaterLaSortieDuDernierAnimal($this->id);
        } elseif ($batiment->isInSanitaryBreak()) {
            $batiment->markOccupied();
        }
    }

    /**
     * CORRIGER UN POINTAGE PASSÉ — décision de l'exploitation :
     *   • lot actif : le droit de modification (elevage.M), comme avant ;
     *   • lot SOLDÉ : un profil autorisé (elevage.S), et la correction est
     *     journalisée — le dossier n'est pas clos, les chiffres peuvent encore
     *     être justes ou faux ;
     *   • lot CLÔTURÉ (terminé, avorté, annulé) : plus aucune correction.
     *
     * Le formulaire d'édition refusait tout lot non actif ; la route de mise à
     * jour, elle, ne vérifiait rien.
     */
    public function motifRefusCorrection(): ?string
    {
        if ($this->isActive()) {
            return null;
        }

        if ($this->isSolde()) {
            return \Illuminate\Support\Facades\Gate::allows('elevage.S')
                ? null
                : "Lot {$this->code} soldé : la correction d'un pointage est réservée aux profils autorisés (droit S), et journalisée.";
        }

        return "Lot {$this->code} clôturé : modification impossible.";
    }

    /**
     * La date tombe-t-elle AVANT l'arrivée physique du lot ? Sans date
     * d'arrivée connue, on ne bloque pas. Partagée par la règle de formulaire
     * `AfterBatchArrival` et par `refusDeSaisie()`.
     */
    public function precedeArrivee(mixed $date): bool
    {
        return $this->arrival_date !== null
            && Carbon::parse($date)->startOfDay()->lt(Carbon::parse($this->arrival_date)->startOfDay());
    }

    /**
     * UN ÉVÉNEMENT D'ÉLEVAGE PEUT-IL ÊTRE CONSIGNÉ SUR CE LOT, À CETTE DATE ?
     *
     * Trois règles de vie du lot — lot ACTIF, date PAS FUTURE, date APRÈS
     * L'ARRIVÉE — vivaient dans les seules requêtes web du pointage et de la
     * collecte. Le terrain passe par les mêmes actions (`RecordDailyCheck`,
     * `RecordEggCollection`), mais pas par ces requêtes : il n'en appliquait
     * aucune. Mesuré, un pointage de cinq morts rejoué après la clôture du lot
     * était accepté, et l'effectif d'un lot fermé baissait APRÈS son bilan.
     *
     * Déclarées ici une fois, appliquées par chaque action commune.
     *
     * @param  string  $champDate  Champ auquel rattacher un refus de date.
     * @param  bool    $lotOuvert  Exiger un lot ACTIF (événement biologique :
     *                             pointage, collecte). Sinon, un lot encore
     *                             ouvert aux coûts suffit — actif ou soldé — :
     *                             un soin se consigne après le départ du dernier
     *                             sujet, pas après la clôture définitive.
     * @return array<string, string>  Champ => motif ; vide si la saisie est recevable.
     */
    public function refusDeSaisie(mixed $date, string $champDate, bool $lotOuvert = true): array
    {
        if ($lotOuvert && ! $this->isActive()) {
            return ['batch_id' => $this->isSolde()
                ? "Le lot {$this->code} est soldé (effectif à zéro) : plus d'événement d'élevage à y consigner."
                : "Le lot {$this->code} est clôturé. Saisie impossible."];
        }

        if (! $lotOuvert && $motif = $this->motifRefusImputation()) {
            return ['batch_id' => $motif];
        }

        if (Carbon::parse($date)->startOfDay()->gt(today())) {
            return [$champDate => 'La date ne peut pas être dans le futur.'];
        }

        if ($this->precedeArrivee($date)) {
            $arrivee = Carbon::parse($this->arrival_date)->format('d/m/Y');

            return [$champDate => "La date ne peut pas précéder l'arrivée du lot ({$arrivee})."];
        }

        return [];
    }

    /**
     * Indique si le lot fait l'objet d'un suivi de ponte (collecte d'œufs,
     * couvoir...). Piloté par le type de production de l'espèce, avec
     * repli sur l'ancienne logique (type legacy) pour les lots volaille
     * sans species_id.
     */
    public function tracksEggs(): bool
    {
        return $this->productionType
            ? $this->productionType->tracks('eggs')
            : in_array($this->type, ['ponte', 'repro', 'reproducteur']);
    }

    /**
     * Âge minimal (en jours) à partir duquel une collecte d'œufs est
     * biologiquement plausible pour ce lot — garde-fou zootechnique : une
     * pondeuse n'entre en ponte qu'à maturité sexuelle (≈ 18 semaines pour
     * une poule, mais ~6 pour la caille), il est aberrant de collecter des
     * œufs sur un lot en phase démarrage/croissance.
     *
     * Source pilotée par les données : première semaine où la norme de la
     * souche (production_norms.target_laying_rate > 0) prévoit une ponte, ce
     * qui gère nativement les espèces à maturité atypique. Repli sur l'entrée
     * en pré-ponte (cf. getLayerPhase) si aucune norme n'est renseignée.
     */
    public const DEFAULT_MIN_LAYING_AGE_DAYS = 126; // 18 semaines : entrée en pré-ponte

    /**
     * DEPUIS QUAND SE COMPTENT LE CYCLE ET LA COURBE DE NORMES ?
     *
     * Deux conventions coexistaient sans être dites :
     *   • la VOLAILLE arrive à un jour : cycle (45 j de chair) et courbes sont
     *     des âges — naissance et arrivée se confondent ;
     *   • les mammifères et les poissons arrivaient avec des DURÉES depuis
     *     l'arrivée — 90 j d'embouche, 180 j de reproducteur, 305 j de
     *     lactation, grossissement piscicole.
     * Le code comptait tout depuis la naissance : un agneau né cinq mois avant
     * son arrivée avait une fin « naissance + 90 j », déjà passée, ramenée au
     * jour de l'arrivée — la bande était échue en arrivant.
     *
     * Décision de l'exploitation : l'ENGRAISSEMENT des ovins, caprins, porcs et
     * lapins passe en âge (courbes et cycle ré-exprimés depuis la naissance,
     * cf. ProductionNormSeeder). Le reste — poissons, laitières, reproducteurs
     * adultes, bovins — se compte depuis l'arrivée.
     */
    public function cycleCompteDepuisLaNaissance(): bool
    {
        if ($this->isVolaille()) {
            return true;
        }

        return $this->type === 'engraissement'
            && in_array($this->species?->family, ['petit_ruminant', 'porcin', 'lagomorphe'], true);
    }

    /** Premier jour du cycle : la naissance (si le cycle est un âge) ou l'arrivée. */
    public function debutDuCycle(): ?Carbon
    {
        $debut = $this->cycleCompteDepuisLaNaissance()
            ? ($this->birth_date ?? $this->arrival_date)
            : $this->arrival_date;

        return $debut ? Carbon::parse($debut)->startOfDay() : null;
    }

    /**
     * Semaine du cycle à une date (aujourd'hui, ou la clôture d'une bande
     * terminée) : la ligne de la courbe de normes qui s'applique. Pour la
     * volaille, c'est la semaine d'âge.
     */
    public function semaineDuCycle(\DateTimeInterface|string|null $date = null): int
    {
        $debut = $this->debutDuCycle();
        if (! $debut) {
            return 1;
        }

        $fin = $date ?? ((in_array($this->status, self::STATUTS_CLOTURES, true) && $this->closing_date) ? $this->closing_date : now());

        return max(1, (int) ceil((\App\Support\Jours::entre($debut, $fin) + 1) / 7));
    }

    /**
     * EFFECTIF PONDEUR — les poules, pas les coqs.
     *
     * Le taux de ponte se rapporte aux femelles. Collecte, analyse, tableau de
     * bord et liste divisaient par l'effectif VIVANT : pour un lot de
     * reproducteurs (100 poules + 10 coqs), 90 œufs faisaient 82 % au lieu de
     * 90 %, et le garde-fou « 1 œuf par sujet » laissait passer 110 œufs.
     * L'effectif vivant est réparti selon la proportion de femelles à la mise
     * en place ; un lot sans mâles déclarés reste entier.
     */
    public function effectifPondeur(): int
    {
        $vivants = (int) $this->current_quantity;
        $males = (int) $this->qty_males;
        $femelles = (int) $this->qty_females;

        if ($males <= 0 || $femelles <= 0) {
            return $vivants;
        }

        return (int) round($vivants * $femelles / ($males + $femelles));
    }

    /**
     * SEMAINE D'ÂGE de la bande (1 = jours 1 à 7) — UNE règle, celle des
     * courbes de normes (ceil(âge / 7), au moins 1). L'analyse HDP comptait en
     * floor : six jours sur sept, elle jugeait la ponte sur la norme de la
     * semaine PRÉCÉDENTE.
     */
    public function semaineDAge(): int
    {
        return max(1, (int) ceil((int) $this->age / 7));
    }

    public function minLayingAgeDays(): int
    {
        if (isset($this->precalcul['age_ponte'])) {
            return $this->precalcul['age_ponte'];
        }

        // Type de norme : on retombe sur « ponte » pour tout lot suivi en œufs
        // dont le type legacy ne serait pas explicitement ponte/repro.
        $type = strtolower((string) ($this->type ?? ''));
        if (! in_array($type, ['ponte', 'repro', 'reproducteur'], true)) {
            $type = $this->tracksEggs() ? 'ponte' : $type;
        }

        $base = ProductionNorm::where('target_laying_rate', '>', 0);
        if (in_array($type, ['ponte', 'repro', 'reproducteur'], true)) {
            $base->where('batch_type', $type);
        }

        // Priorité à la souche du lot (maturité propre à l'espèce/souche) —
        // nom EXACT : « LIKE %Lohmann% » appariait Lohmann Brown ET Lohmann LSL.
        if ($this->model_name) {
            $strainWeek = (clone $base)
                ->where('model_name', $this->model_name)
                ->min('week_number');
            if ($strainWeek) {
                return max(0, ((int) $strainWeek - 1) * 7);
            }
        }

        // Repli : les normes de SON espèce (ou génériques). Sans ce filtre, le
        // minimum de toutes les espèces l'emportait — la caille pond dès la
        // semaine 6 : une poulette de 5 semaines se voyait autoriser la collecte.
        $typeWeek = $base->forSpecies($this->species_id)->min('week_number');
        if ($typeWeek) {
            return max(0, ((int) $typeWeek - 1) * 7);
        }

        return self::DEFAULT_MIN_LAYING_AGE_DAYS;
    }

    /**
     * Le lot est-il en âge de pondre ? (suivi œufs ET âge ≥ seuil d'entrée
     * en ponte). Garde-fou partagé par la validation de collecte et la vue.
     */
    public function canCollectEggs(): bool
    {
        return $this->tracksEggs() && $this->age >= $this->minLayingAgeDays();
    }

    /**
     * LES LOTS QUI COMPTENT DANS LA PONTE D'UNE PÉRIODE — déclaration unique.
     *
     * En âge de pondre (`canCollectEggs`), OU ayant réellement pondu sur la
     * période : un lot dont les œufs sont au numérateur reste au dénominateur.
     *
     * La règle était recopiée par le tableau de bord (HDP du jour), le prix de
     * revient de l'œuf (mois) et le résumé quotidien (veille). Le résumé y
     * ajoutait un filtre sur le seul type « ponte », qui en écartait les
     * REPRODUCTEURS : leurs œufs à couver sont collectés, mais ils manquaient
     * au total du matin et leur absence de collecte ne sonnait jamais.
     */
    public static function pondeusesSur(\Illuminate\Support\Collection $lots, mixed $du, mixed $au = null): \Illuminate\Support\Collection
    {
        $ontPondu = EggProduction::whereDate('production_date', '>=', Carbon::parse($du)->toDateString())
            ->whereDate('production_date', '<=', Carbon::parse($au ?? $du)->toDateString())
            ->pluck('batch_id')
            ->all();

        // Un lot VIRTUEL (œufs externes en transit, effectif nul) n'est jamais
        // une bande de ponte : son type « reproducteur » suit les œufs, et le
        // résumé du matin lui réclamait une collecte dès l'âge de ponte passé.
        return $lots
            ->reject(fn (self $lot) => $lot->isVirtual())
            ->filter(fn (self $lot) => $lot->canCollectEggs() || in_array($lot->id, $ontPondu, true))
            ->values();
    }

    /**
     * Indique si le lot fait l'objet d'une collecte de lait (chèvres
     * laitières, vaches...). Piloté par le type de production, avec repli
     * sur le flag tracks_milk de l'espèce.
     */
    public function tracksMilk(): bool
    {
        return $this->productionType
            ? $this->productionType->tracks('milk')
            : ($this->species?->tracks_milk ?? false);
    }

    /**
     * Phases d'aliment (noms d'articles de stock attendus dans la catégorie
     * « conso »), par secteur. Source unique de vérité partagée par la vue
     * show (cartes de stock par phase), le modal d'achat direct (feed-modal),
     * le Daily Check et le calcul du prix moyen de l'aliment (BatchController).
     *
     * Secteurs volaille : Chair / Ponte (cf. feedSector()).
     * Secteurs ruminants/lapin/porc : Engraissement, Laitière, Reproducteur.
     * Secteurs aquaculture : Grossissement, Alevinage.
     */
    public const FEED_PHASES = [
        'Chair' => [
            'Chair Démarrage',
            'Chair Croissance',
            'Chair Finition',
        ],
        'Ponte' => [
            'Ponte Démarrage (Poussin)',
            'Ponte Croissance (Poulette)',
            'Ponte 1 (Pic de ponte)',
            'Ponte 2 (Entretien)',
        ],
        'Reproducteur' => [
            'Reproducteur Entretien',
            'Reproducteur Gestation',
            'Reproducteur Lactation',
        ],
        'Engraissement' => [
            'Engraissement Démarrage',
            'Engraissement Croissance',
            'Engraissement Finition',
        ],
        'Laitière' => [
            'Laitière Préparation vêlage',
            'Laitière Lactation',
            'Laitière Tarissement',
        ],
        'Grossissement' => [
            'Grossissement Pré-grossissement',
            'Grossissement Grossissement',
            'Grossissement Finition',
        ],
        'Alevinage' => [
            'Alevinage 1er âge',
            'Alevinage 2e âge',
        ],
    ];

    /**
     * Seuils d'âge FIXES (en jours) de présélection de la phase d'aliment dans
     * le Daily Check, par secteur (cf. FEED_PHASES). Chaque paire [âge max,
     * index de phase] est évaluée dans l'ordre ; PHP_INT_MAX sert de défaut.
     *
     * Utilisé tel quel pour les secteurs « physiologiques » (Ponte, Laitière,
     * Reproducteur), pilotés par un événement (mise en ponte, mise bas) plutôt
     * que par la durée du cycle ; et comme repli pour les secteurs de
     * croissance quand la durée de cycle est inconnue (cf.
     * FEED_GROWOUT_FRACTIONS et feedPreselectPhase()).
     */
    private const FEED_AGE_THRESHOLDS = [
        'Chair'         => [[14, 0], [28, 1], [PHP_INT_MAX, 2]],
        'Ponte'         => [[42, 0], [126, 1], [PHP_INT_MAX, 2]],
        'Reproducteur'  => [[60, 0], [180, 1], [PHP_INT_MAX, 2]],
        'Engraissement' => [[30, 0], [60, 1], [PHP_INT_MAX, 2]],
        'Laitière'      => [[60, 0], [180, 1], [PHP_INT_MAX, 2]],
        'Grossissement' => [[30, 0], [90, 1], [PHP_INT_MAX, 2]],
        'Alevinage'     => [[15, 0], [PHP_INT_MAX, 1]],
    ];

    /**
     * Fractions cumulées de la durée de cycle (production_types.cycle_days_default)
     * délimitant les phases d'aliment des secteurs de CROISSANCE — l'aliment y
     * suit l'âge proportionnellement à la durée de cycle réelle de l'espèce.
     * Ainsi un poulet de chair (cycle 45 j) et une dinde de chair (cycle 120 j)
     * basculent de phase à des âges différents mais aux mêmes stades relatifs.
     *
     * Chaque valeur est la borne haute (fraction du cycle) de la phase de même
     * index ; la dernière vaut 1.0 (fin de cycle).
     */
    private const FEED_GROWOUT_FRACTIONS = [
        'Chair'         => [0.30, 0.60, 1.0],
        'Engraissement' => [0.30, 0.65, 1.0],
        'Grossissement' => [0.20, 0.60, 1.0],
        'Alevinage'     => [0.50, 1.0],
    ];

    /**
     * Secteur d'aliment du lot, déterminé par son type de production.
     *
     * Volaille : « Chair » ou « Ponte » (ponte/repro/reproducteur relèvent
     * de Ponte ; chair et poussinière relèvent de Chair).
     * Autres espèces : Engraissement / Laitière / Reproducteur / Grossissement
     * / Alevinage selon le slug du type de production.
     */
    public function feedSector(): string
    {
        // Source de vérité : le type de production (cf. ProductionType::feedSector()).
        if ($this->productionType) {
            return $this->productionType->feedSector();
        }

        // Repli legacy : lot sans type de production (volaille mono-espèce).
        return in_array(strtolower((string) $this->type), ['ponte', 'repro', 'reproducteur'], true)
            ? 'Ponte'
            : 'Chair';
    }

    /**
     * Liste des phases d'aliment attendues pour ce lot (cf. feedSector()).
     *
     * @return array<int, string>
     */
    public function feedPhases(): array
    {
        return self::FEED_PHASES[$this->feedSector()];
    }

    /**
     * CET ALIMENT PEUT-IL ÊTRE REÇU POUR CETTE BANDE ? — la liste du formulaire
     * du bureau (les phases du secteur du lot), tenue pour toutes les portes
     * (CreateFeedPurchase). Le terrain l'affiche en liste (synchro
     * `feed_phases`) ; un texte libre n'entre plus.
     */
    public function refusAlimentRecu(?string $feedType): ?string
    {
        return in_array(trim((string) $feedType), $this->feedPhases(), true)
            ? null
            : __('Aliment hors liste pour ce lot (:secteur) : choisissez parmi :liste.', [
                'secteur' => $this->feedSector(), 'liste' => implode(', ', $this->feedPhases()),
            ]);
    }

    /**
     * CET ALIMENT CONVIENT-IL À CETTE BANDE ? — lu par le pointage du bureau ET
     * par la synchronisation terrain.
     *
     * Un nom de phase STANDARD d'un autre secteur est refusé : « Ponte 1 (Pic
     * de ponte) » était accepté pour un lot de poulets de chair, et sortait du
     * stock de pondeuses. Un nom LIBRE (aliment maison, provende achetée sous
     * sa marque) reste accepté — le terrain choisit parmi tout le stock.
     */
    public function accepteAliment(?string $feedType): bool
    {
        $feedType = trim((string) $feedType);
        if ($feedType === '') {
            return true;
        }

        $phaseStandard = collect(self::FEED_PHASES)->flatten()->contains($feedType);

        return ! $phaseStandard || in_array($feedType, $this->feedPhases(), true);
    }

    /**
     * Phase d'aliment à présélectionner dans le Daily Check selon l'âge du lot.
     *
     * Secteurs de croissance (Chair, Engraissement, Grossissement, Alevinage) :
     * seuils calés sur la durée de cycle de la bande
     * (cycleDays() × fractions, cf.
     * FEED_GROWOUT_FRACTIONS). Secteurs physiologiques ou cycle inconnu : repli
     * sur les seuils fixes (cf. FEED_AGE_THRESHOLDS).
     */
    public function feedPreselectPhase(int $ageInDays): ?string
    {
        $sector = $this->feedSector();
        $phases = $this->feedPhases();

        // Secteurs de croissance : seuils proportionnels au cycle DE LA BANDE —
        // celui de sa souche s'il en a un (cycleDays), comme sa date de fin.
        $cycle = $this->cycleDays();
        if ($cycle > 0 && isset(self::FEED_GROWOUT_FRACTIONS[$sector])) {
            foreach (self::FEED_GROWOUT_FRACTIONS[$sector] as $index => $fraction) {
                if ($ageInDays <= $fraction * $cycle) {
                    return $phases[$index] ?? null;
                }
            }

            return $phases[count(self::FEED_GROWOUT_FRACTIONS[$sector]) - 1] ?? null;
        }

        // Ponte : bornes rapportées à l'âge d'entrée en ponte de la souche (comme
        // la phase de vie) — la caille pond dès 35 j, la poule vers 126.
        if ($sector === 'Ponte' && $this->tracksEggs()) {
            $ponte = max(1, $this->minLayingAgeDays());

            return $phases[match (true) {
                $ageInDays <= intdiv($ponte, 3) => 0,
                $ageInDays <= $ponte            => 1,
                default                         => 2,
            }] ?? null;
        }

        // Secteurs physiologiques (repro, laitière) ou cycle inconnu.
        foreach (self::FEED_AGE_THRESHOLDS[$sector] ?? [] as [$maxAge, $phaseIndex]) {
            if ($ageInDays <= $maxAge) {
                return $phases[$phaseIndex] ?? null;
            }
        }

        return $phases[0] ?? null;
    }

    // ═══════════════════════════════════════════════
    // ACCESSEURS — EFFECTIFS
    // ═══════════════════════════════════════════════

    /**
     * Alias de current_quantity pour compatibilité ascendante.
     *
     * DÉCISION ARCHITECTURE §2.1 : qty_alive n'est plus stocké en DB.
     * Tout code lisant $batch->qty_alive fonctionnera toujours.
     *
     * @deprecated Utiliser $batch->current_quantity directement.
     */
    public function getQtyAliveAttribute(): int
    {
        return (int) ($this->attributes['current_quantity'] ?? 0);
    }

    /**
     * Mortalité totale cumulée (arrivage + élevage).
     *
     * Correction B-06 : distinction claire entre qty_dead (arrivage)
     * et daily_checks.mortality (élevage).
     */
    public function getTotalMortalityAttribute(): int
    {
        // Mortalité troupeau (impacte l'effectif) + mortalité EN INFIRMERIE
        // (sujets déjà isolés : aucun impact effectif, mais bien des pertes).
        return (int) ($this->qty_dead ?? 0) + (int) ($this->precalcul['pertes_elevage']
            ?? $this->dailyChecks()->sum('mortality') + $this->dailyChecks()->sum('mortality_infirmary'));
    }

    /**
     * Solde de sujets ACTUELLEMENT isolés en infirmerie :
     * Σ mises en infirmerie − Σ retours (rétablis) − Σ morts en infirmerie.
     *
     * Ces sujets sont déjà DÉCOMPTÉS de current_quantity (l'isolement les
     * sort de l'effectif sain) : cheptel total réel = current_quantity +
     * infirmary_count.
     */
    public function getInfirmaryCountAttribute(): int
    {
        return $this->infirmaryCountExcluding(null);
    }

    /**
     * Même solde en EXCLUANT un pointage donné — utilisé par la garde de
     * saisie lors de la rectification (le pointage modifié ne doit pas se
     * compter lui-même dans le disponible).
     */
    public function infirmaryCountExcluding(?int $exceptCheckId): int
    {
        $query = $this->dailyChecks();
        if ($exceptCheckId !== null) {
            $query->where('id', '!=', $exceptCheckId);
        }

        $sums = $query->selectRaw('
            COALESCE(SUM(qty_quarantine_in), 0)  as q_in,
            COALESCE(SUM(qty_quarantine_out), 0) as q_out,
            COALESCE(SUM(mortality_infirmary), 0) as q_dead
        ')->first();

        return max(0, (int) $sums->q_in - (int) $sums->q_out - (int) $sums->q_dead);
    }

    /**
     * GMQ — GAIN MOYEN QUOTIDIEN (g/jour). Une déclaration, lue par la fiche,
     * le rapport GMQ, le tableau de bord et l'API du terrain.
     *
     * Deux définitions coexistaient : (dernière pesée − première pesée) / jours
     * ENTRE les pesées au bureau ; (dernière pesée − poids d'arrivée) / ÂGE du
     * lot pour le terrain. Depuis que l'âge part de la naissance, un bélier de
     * deux ans ayant pris 3 kg en 30 jours affichait 4 g/j au téléphone.
     *
     * Origine : la première pesée (la règle du bureau, inchangée) ; le poids à
     * l'arrivée ne sert que s'il n'y a qu'UNE pesée. Fin : la dernière pesée.
     * Jours de calendrier entre les deux. Null sans deux points distincts.
     *
     * @param iterable<object{check_date: mixed, avg_weight: mixed}>|null $pesees
     *        pesées déjà chargées (évite une requête par lot dans les agrégats)
     */
    public function gmq(?iterable $pesees = null): ?float
    {
        $points = collect($pesees ?? ($this->relationLoaded('dailyChecks') ? $this->dailyChecks : $this->dailyChecks()->get()))
            ->filter(fn ($c) => (float) ($c->avg_weight ?? 0) > 0)
            ->sortBy(fn ($c) => Carbon::parse($c->check_date)->timestamp)
            ->map(fn ($c) => [Carbon::parse($c->check_date)->startOfDay(), (float) $c->avg_weight])
            ->values();

        if ($points->count() === 1 && (float) $this->avg_weight_start > 0 && $this->arrival_date) {
            $points->prepend([Carbon::parse($this->arrival_date)->startOfDay(), (float) $this->avg_weight_start]);
        }

        if ($points->count() < 2) {
            return null;
        }

        [$debut, $poidsDebut] = $points->first();
        [$fin, $poidsFin] = $points->last();
        $jours = \App\Support\Jours::entre($debut, $fin);

        return $jours >= 1 ? round(($poidsFin - $poidsDebut) * 1000 / $jours, 1) : null;
    }

    /**
     * GMQ CIBLE (g/j) — une déclaration, lue par la fiche du lot et par le
     * rapport GMQ (écran et PDF).
     *
     * Deux cibles coexistaient. La fiche prenait le réglage OVIN pour toute
     * espèce autre que la chèvre : un porc à 700 g/j y dépassait « sa cible » de
     * 120 g, un lapin à 35 g/j restait en rouge, un taureau à l'entretien aussi.
     * Le rapport appliquait 150 / 80 g/j en dur, réglages ignorés : un agneau à
     * 130 g/j, vert sur sa fiche, sortait orange au rapport.
     *
     *   1. Bande d'ENGRAISSEMENT ovine ou caprine : le réglage de la ferme
     *      (elevage.gmq_cible_ovin / elevage.gmq_cible_caprin), inchangé.
     *   2. Sinon : la pente de la courbe de la souche (ProductionNorm), prise sur
     *      la MÊME fenêtre que le GMQ mesuré (première → dernière pesée) — une
     *      moyenne se compare à une moyenne.
     *   3. Courbe plate (adulte à l'entretien, laitière en production) ou
     *      absente : null. Aucune croissance n'est attendue, rien à colorer.
     *
     * @param iterable<object{check_date: mixed, avg_weight: mixed}>|null $pesees
     */
    public function gmqCible(?iterable $pesees = null): ?float
    {
        if ($this->type === 'engraissement') {
            $reglage = match ($this->species?->slug) {
                'mouton' => setting('elevage.gmq_cible_ovin', 120),
                'chevre' => setting('elevage.gmq_cible_caprin', 100),
                default  => null,
            };
            if ((float) $reglage > 0) {
                return (float) $reglage;
            }
        }

        $courbe = ProductionNorm::courbePour($this);
        if ($courbe->count() < 2) {
            return null;
        }

        // La fenêtre du GMQ mesuré (cf. gmq()) : pesées > 0, poids d'arrivée
        // en origine s'il n'y a qu'une pesée.
        $dates = collect($pesees ?? ($this->relationLoaded('dailyChecks') ? $this->dailyChecks : $this->dailyChecks()->get()))
            ->filter(fn ($c) => (float) ($c->avg_weight ?? 0) > 0)
            ->map(fn ($c) => Carbon::parse($c->check_date)->startOfDay())
            ->sort()
            ->values();
        if ($dates->count() === 1 && (float) $this->avg_weight_start > 0 && $this->arrival_date) {
            $dates->prepend(Carbon::parse($this->arrival_date)->startOfDay());
        }

        $de = $dates->isNotEmpty() ? $this->semaineDuCycle($dates->first()) : $this->semaineDuCycle();
        $a  = $dates->count() >= 2 ? $this->semaineDuCycle($dates->last()) : $de + 1;
        if ($a <= $de) {
            $a = $de + 1;
        }

        $poidsDe = ProductionNorm::interpoler($courbe, $de)['weight'];
        $poidsA  = ProductionNorm::interpoler($courbe, $a)['weight'];
        if ($poidsDe === null || $poidsA === null) {
            return null;
        }

        // target_weight est en grammes : la pente se lit directement en g/j.
        $pente = ($poidsA - $poidsDe) / (($a - $de) * 7);

        return $pente > 0 ? round($pente) : null;
    }

    /**
     * Niveau d'un GMQ face à sa cible — LA règle de couleur : au moins la cible
     * « bon », au moins 60 % « moyen », en deçà « faible ». Null sans cible.
     */
    public static function niveauGmq(?float $gmq, ?float $cible): ?string
    {
        if ($gmq === null || $cible === null || $cible <= 0) {
            return null;
        }

        return $gmq >= $cible ? 'bon' : ($gmq >= $cible * 0.6 ? 'moyen' : 'faible');
    }

    /**
     * DERNIÈRE PESÉE ET SA CIBLE — la « performance pondérale », une déclaration
     * pour la tuile poids de la fiche et l'alerte « retard de croissance » du
     * conseiller.
     *
     * Toutes deux lisaient le DERNIER POINTAGE : un jour sans pesée, la tuile
     * affichait 0 g et le conseiller se taisait. Et la pesée était comparée à la
     * cible d'AUJOURD'HUI : pesé il y a deux semaines, un lot dans les clous
     * paraissait en retard. La courbe de croissance de la même page compare
     * déjà chaque pesée à la cible de SA semaine — c'est la règle retenue.
     *
     * @return array{date: Carbon, poids_g: float, precedente_g: ?float, cible_g: ?float, pct: ?float}|null
     */
    public function dernierePesee(?iterable $pointages = null): ?array
    {
        $pesees = collect($pointages ?? ($this->relationLoaded('dailyChecks') ? $this->dailyChecks : $this->dailyChecks()->get()))
            ->filter(fn ($c) => (float) ($c->avg_weight ?? 0) > 0)
            ->sortBy(fn ($c) => Carbon::parse($c->check_date)->timestamp)
            ->values();

        if ($pesees->isEmpty()) {
            return null;
        }

        $derniere = $pesees->last();
        $date     = Carbon::parse($derniere->check_date)->startOfDay();
        $poids    = round((float) $derniere->avg_weight * 1000, 1);
        $cible    = ProductionNorm::cibleA($this, $this->semaineDuCycle($date))['weight'] ?? null;
        $cible    = $cible !== null && (float) $cible > 0 ? (float) $cible : null;

        return [
            'date'         => $date,
            'poids_g'      => $poids,
            'precedente_g' => $pesees->count() >= 2 ? round((float) $pesees[$pesees->count() - 2]->avg_weight * 1000, 1) : null,
            'cible_g'      => $cible,
            'pct'          => $cible !== null ? round($poids / $cible * 100, 1) : null,
        ];
    }

    /**
     * Niveau d'un poids rapporté à sa cible (%) — LA règle : au moins 90 %
     * « bon », au moins 80 % « moyen », en deçà « faible ». Ce sont les seuils
     * de l'alerte « retard de croissance » ; la tuile en avait d'autres
     * (95 / 85) : orange sur la fiche, rien au conseiller.
     */
    public static function niveauPoids(?float $pct): ?string
    {
        if ($pct === null) {
            return null;
        }

        return $pct >= 90 ? 'bon' : ($pct >= 80 ? 'moyen' : 'faible');
    }

    /**
     * Cible d'uniformité (%) du guide de la souche à une date : la dernière
     * valeur fixée par la courbe à cette semaine (ou la première, avant elle).
     * Null quand la courbe n'en fixe aucune.
     */
    public function uniformiteGuide(\DateTimeInterface|string|null $date = null): ?float
    {
        $semaine = $this->semaineDuCycle($date);
        $lignes  = ProductionNorm::courbePour($this)->filter(fn ($n) => $n->uniformity_target !== null)->values();

        $ligne = $lignes->filter(fn ($n) => $n->week_number <= $semaine)->last() ?? $lignes->first();

        return $ligne ? (float) $ligne->uniformity_target : null;
    }

    /**
     * DERNIÈRE MESURE D'UNIFORMITÉ ET SA CIBLE — une déclaration pour la tuile
     * de la fiche et le conseiller.
     *
     * La tuile lisait la dernière MESURE contre 80 % fixe (sa variable de norme
     * n'était jamais définie) ; le conseiller, la cible du guide contre le
     * pointage du JOUR — muet dès que ce jour-là n'avait pas de pesée. Pour une
     * souche sans guide, le conseiller se taisait (décision : pas de bruit tant
     * que la fiche officielle n'est pas intégrée) quand la tuile passait au
     * rouge. La cible est désormais celle du guide, ou aucune : sans guide, la
     * mesure s'affiche sans jugement, et rien n'alerte.
     *
     * @return array{date: Carbon, pct: float, cible: ?float}|null
     */
    public function derniereUniformite(?iterable $pointages = null): ?array
    {
        $mesure = collect($pointages ?? ($this->relationLoaded('dailyChecks') ? $this->dailyChecks : $this->dailyChecks()->get()))
            ->filter(fn ($c) => $c->uniformity_pct !== null)
            ->sortBy(fn ($c) => Carbon::parse($c->check_date)->timestamp)
            ->last();

        if (! $mesure) {
            return null;
        }

        $date = Carbon::parse($mesure->check_date)->startOfDay();

        return [
            'date'  => $date,
            'pct'   => (float) $mesure->uniformity_pct,
            'cible' => $this->uniformiteGuide($date),
        ];
    }

    /**
     * Taux de mortalité cumulé (%).
     *
     * Base de calcul : mortalité totale / (initial_quantity + qty_dead)
     * car initial_quantity = sujets vivants reçus (hors morts au transport).
     */
    public function getMortalityRateAttribute(): float
    {
        $base = $this->initial_quantity + ($this->qty_dead ?? 0);

        if ($base <= 0) {
            return 0;
        }

        return round(($this->total_mortality / $base) * 100, 2);
    }

    /**
     * Taux de mortalité d'un GROUPE de bandes — la règle de mortality_rate,
     * agrégée : toutes les pertes (transport, troupeau, infirmerie) sur
     * l'effectif livré (vivants reçus + morts au transport).
     *
     * Tableau de bord, liste des bâtiments et fiche fournisseur avaient chacun
     * la leur : sans les morts en infirmerie, ou sans les morts au transport,
     * ou rapportées aux seuls vivants reçus. Un même lot y affichait trois taux.
     */
    public static function tauxMortaliteDe(iterable $bandes): float
    {
        $bandes = collect($bandes);
        $base   = $bandes->sum(fn (self $b) => (int) $b->initial_quantity + (int) ($b->qty_dead ?? 0));
        if ($base <= 0) {
            return 0.0;
        }

        $enElevage = (int) DailyCheck::whereIn('batch_id', $bandes->pluck('id'))
            ->selectRaw('COALESCE(SUM(mortality), 0) + COALESCE(SUM(mortality_infirmary), 0) AS morts')
            ->value('morts');

        return round(((int) $bandes->sum('qty_dead') + $enElevage) / $base * 100, 2);
    }

    // ═══════════════════════════════════════════════
    // ACCESSEURS — PERFORMANCE ZOOTECHNIQUE
    // ═══════════════════════════════════════════════

    /**
     * Âge actuel en jours (J1 = jour d'arrivée).
     *
     * Correction S-13 : Carbon::parse safe en cas de type inattendu.
     */
    /**
     * ÉCHÉANCE D'UNE ÉTAPE DE PROTOCOLE — déclaration UNIQUE.
     *
     * Les `day_number` d'un protocole sont des ÂGES. C'est la convention de tous
     * les programmes de vaccination avicoles — J1 Marek au couvoir, J7 Newcastle,
     * J14 Gumboro, J21 rappel — et l'exploitation l'a confirmée.
     *
     * #293 avait laissé la question ouverte faute de réponse dans le code, et
     * retenait l'ancrage de la mise en place. L'échéance se compte désormais
     * depuis la NAISSANCE.
     *
     * ─── ET LA SECONDE MOITIÉ DE LA RÈGLE, SANS LAQUELLE C'ÉTAIT UN DÉGÂT ───
     *
     * `SanitaryAlertService` n'a aucune fenêtre : toute étape passée et non
     * soldée alerte, indéfiniment. Basculer le seul ancrage aurait donc réclamé à
     * un lot acheté à 16 semaines son J7, son J14, son J21 — des actes faits chez
     * l'éleveur PRÉCÉDENT, qui ne figureront jamais dans notre registre. Des
     * dizaines d'alertes impossibles à solder, sur le canal sanitaire.
     *
     * Une étape ne nous incombe donc que si elle tombe APRÈS l'arrivée du lot.
     * Ce qui était dû avant relevait de son détenteur d'alors : on ne le réclame
     * pas, et on ne prétend pas non plus l'avoir fait.
     *
     * C'est ce qui explique les deux ancrages trouvés en #293 : l'un cherchait à
     * dire l'âge, l'autre notre responsabilité. Il fallait les deux.
     *
     * @return Carbon|null  L'échéance, ou null si l'étape précède notre arrivée.
     */
    public function protocolStepDue(int $dayNumber): ?Carbon
    {
        if (! $this->arrival_date) {
            return null;
        }

        $due = Carbon::parse($this->birth_date ?? $this->arrival_date)
            ->startOfDay()
            ->addDays($dayNumber);

        return $due->lt(Carbon::parse($this->arrival_date)->startOfDay()) ? null : $due;
    }

    /**
     * L'ÉTAPE DE PROTOCOLE A-T-ELLE ÉTÉ FAITE ? — déclaration UNIQUE.
     *
     * Cette question se posait à TROIS endroits, avec trois réponses :
     *
     *   • SanitaryAlertService : minuscules, espaces SUPPRIMÉS, et comparaison
     *     BIDIRECTIONNELLE — l'acte contient l'étape OU l'étape contient l'acte ;
     *   • DashboardController : minuscules, espaces conservés, comparaison à
     *     sens unique. Son commentaire annonçait pourtant « réutilise EXACTEMENT
     *     la convention de la fiche lot » ;
     *   • la fiche lot elle-même : comme le tableau de bord.
     *
     * Sur la même donnée, ils ne disaient donc pas la même chose. Un acte saisi
     * « Newcastle HB1 » face à une étape « NewcastleHB1 » était FAIT pour le
     * service d'alertes et DÛ pour les deux écrans. Sur une vaccination.
     *
     * ─── LE SENS DE LA COMPARAISON N'EST PAS SYMÉTRIQUE ───
     *
     * On exige que l'acte enregistré CONTIENNE le nom de l'étape, et pas
     * l'inverse. La réciproque disait : un acte nommé « Newcastle » solde une
     * étape « Newcastle Lasota » — un rappel réputé fait parce qu'une primo l'a
     * précédé. Sur un calendrier vaccinal, se tromper dans ce sens fait manquer
     * une injection ; se tromper dans l'autre fait une alerte de trop.
     *
     * On garde en revanche l'insensibilité aux ESPACES, qui ne change pas le
     * sens du nom et rattrape les saisies de terrain.
     */
    public function protocolStepDone(ProtocolStep $step, ?iterable $healthChecks = null): bool
    {
        $normaliser = fn (?string $texte) => strtolower(preg_replace('/\s+/', '', (string) $texte));

        $attendu = $normaliser($step->action_name ?? $step->name ?? '');

        if ($attendu === '') {
            return false;   // une étape sans nom ne peut être soldée par aucun acte
        }

        foreach ($healthChecks ?? $this->healthChecks as $acte) {
            if (str_contains($normaliser($acte->product_name), $attendu)) {
                return true;
            }
        }

        return false;
    }

    public function getAgeAttribute(): int
    {
        if (! $this->arrival_date) {
            return 0;
        }

        /*
         * L'ÂGE SE COMPTE DEPUIS LA NAISSANCE, PAS DEPUIS LA RÉCEPTION.
         *
         * Ce calcul partait de `arrival_date` : la réception valait jour 1 de vie.
         * Or un lot s'achète à n'importe quel âge — des poulettes prêtes à pondre
         * arrivent à 16 semaines. Toute l'application les traitait alors comme des
         * sujets d'un jour : ponte BLOQUÉE sous le minimum d'âge, seuils de
         * mortalité du démarrage (les plus tolérants) appliqués à des adultes,
         * phase de production fausse, GMQ divisé par le mauvais dénominateur.
         *
         * Repli sur `arrival_date` quand la naissance n'est pas renseignée : c'est
         * le comportement historique, à la journée près, pour les lots antérieurs.
         */
        $end = (in_array($this->status, self::STATUTS_CLOTURES, true) && $this->closing_date)
            ? $this->closing_date
            : now();

        return $this->ageLe($end);
    }

    /**
     * ÂGE DES SUJETS À UNE DATE DONNÉE (J1 = jour de naissance) — la même
     * règle que `age`, pour un pointage passé. L'historique de la fiche
     * comptait ses « Jour N » depuis l'ARRIVÉE pendant que l'en-tête comptait
     * depuis la naissance : un lot reçu à 16 semaines affichait J-112 en haut
     * et « Jour 1 » sur sa première ligne.
     */
    public function ageLe(\DateTimeInterface|string $date): int
    {
        if (! $this->arrival_date) {
            return 0;
        }

        return \App\Support\Jours::entre($this->birth_date ?? $this->arrival_date, $date) + 1;
    }

    /**
     * BIOMASSE PRODUITE (kg) — la convention de calcul, en un seul endroit.
     *
     * Un lot qui a subi de la mortalité était doublement pénalisé par les écrans
     * qui ne comptaient que la biomasse VIVANTE : les sujets morts ont mangé sans
     * figurer au dénominateur. On leur impute conventionnellement la moitié du
     * poids moyen courant — ils sont morts en cours de croissance.
     *
     * Renvoie null quand aucune pesée moyenne n'existe : la conversion n'est
     * alors pas mesurable, et 0 se lirait comme une conversion parfaite.
     *
     * @param  float  $avgWeightKg  poids moyen de la dernière pesée
     * @param  int    $mortality    mortalité troupeau (daily_checks.mortality)
     */
    public function producedBiomassKg(float $avgWeightKg, int $mortality): ?float
    {
        if ($avgWeightKg <= 0) {
            return null;
        }

        // Effectif de référence : initial − mortalité, et non current_quantity
        // (lequel intègre aussi ventes et transferts, hors périmètre du FCR).
        $alive = max(0, (int) $this->initial_quantity - $mortality);
        $biomass = ($alive * $avgWeightKg) + ($mortality * $avgWeightKg * 0.5);

        return $biomass > 0 ? $biomass : null;
    }

    /**
     * FCR CORRIGÉ — indice de consommation tenant compte de la biomasse PERDUE.
     *
     * Le FCR simple (getFcrAttribute) divise l'aliment par la seule biomasse
     * vivante : il pénalise donc doublement un lot qui a subi de la mortalité,
     * puisque les sujets morts ont mangé sans figurer au dénominateur. On leur
     * impute conventionnellement la moitié du poids moyen courant (ils sont morts
     * en cours de croissance, à un poids inférieur au poids final).
     *
     * IMPLÉMENTATION UNIQUE de l'indice de consommation. Elle l'était pour le
     * rapport technique, la fiche hebdomadaire et la vue consolidée — mais la
     * FICHE DU LOT et le tableau de bord affichaient, sous le même intitulé
     * « indice de consommation », un chiffre calculé sur la seule biomasse
     * vivante : systématiquement plus mauvais, du montant exact de la correction
     * de mortalité. Trois écrans, trois valeurs pour un même lot.
     *
     * Une nuance assumée, héritée de la formule d'origine : la mortalité retenue
     * est celle du TROUPEAU (daily_checks.mortality), sans la mortalité en
     * infirmerie ni les morts au transport que compte total_mortality.
     */
    public function getFcrCorrectedAttribute(): ?float
    {
        $totalFeedKg = (float) $this->dailyChecks()->sum('feed_consumed');
        $mortality   = (int) $this->dailyChecks()->sum('mortality');

        // Une PESÉE : poids > 0, comme le GMQ et le tableau de bord. Un « 0 »
        // saisi pour « pas pesé » rendait l'indice introuvable.
        $lastCheck = $this->dailyChecks()
            ->where('avg_weight', '>', 0)
            ->latest('check_date')
            ->first();

        $biomassKg = $this->producedBiomassKg(
            $lastCheck ? (float) $lastCheck->avg_weight : 0.0,
            $mortality
        );

        return $biomassKg === null ? null : round($totalFeedKg / $biomassKg, 2);
    }

    /**
     * INDICE DE CONSOMMATION D'UN GROUPE DE BANDES — Σ aliment ÷ Σ biomasse
     * produite, bande par bande à la convention de fcr_corrected (dernière
     * pesée, morts comptés à demi-poids). Les bandes sans pesée n'entrent ni
     * au numérateur ni au dénominateur.
     *
     * Le tableau de bord le calculait ainsi ; la fiche hebdomadaire du
     * technicien et la vue multi-sites faisaient la MOYENNE SIMPLE des indices
     * de chaque lot : un lot d'essai de 50 sujets pesait autant qu'une bande de
     * 5 000 — la règle que l'exploitation a écartée pour le couvoir. Un seul
     * calcul désormais, en trois requêtes quel que soit le nombre de bandes.
     *
     * @return array{fcr: ?float, aliment_kg: float, cout_aliment: float, biomasse_kg: float}
     */
    public static function consommationDe(iterable $bandes): array
    {
        $bandes = collect($bandes);
        $ids    = $bandes->pluck('id')->all();
        $vide   = ['fcr' => null, 'aliment_kg' => 0.0, 'cout_aliment' => 0.0, 'biomasse_kg' => 0.0];
        if ($ids === []) {
            return $vide;
        }

        $aliment = DailyCheck::whereIn('batch_id', $ids)
            ->select('batch_id',
                \Illuminate\Support\Facades\DB::raw('COALESCE(SUM(feed_consumed), 0) AS kg'),
                \Illuminate\Support\Facades\DB::raw('COALESCE(SUM(feed_consumed * COALESCE(feed_unit_cost, 0)), 0) AS cout'),
                \Illuminate\Support\Facades\DB::raw('COALESCE(SUM(mortality), 0) AS morts'))
            ->groupBy('batch_id')->get()->keyBy('batch_id');

        // Dernière pesée de chaque bande (poids > 0, comme fcr_corrected).
        $pesees = DailyCheck::whereIn('batch_id', $ids)->where('avg_weight', '>', 0)
            ->orderBy('check_date')->get(['batch_id', 'avg_weight', 'check_date'])
            ->groupBy('batch_id')->map(fn ($p) => (float) $p->last()->avg_weight);

        $totaux = $vide;
        foreach ($bandes as $bande) {
            $ligne    = $aliment->get($bande->id);
            $biomasse = $bande->producedBiomassKg((float) ($pesees[$bande->id] ?? 0), (int) ($ligne->morts ?? 0));
            if ($biomasse === null) {
                continue;
            }

            $totaux['biomasse_kg']  += $biomasse;
            $totaux['aliment_kg']   += (float) ($ligne->kg ?? 0);
            $totaux['cout_aliment'] += (float) ($ligne->cout ?? 0);
        }

        $totaux['fcr'] = $totaux['biomasse_kg'] > 0 ? round($totaux['aliment_kg'] / $totaux['biomasse_kg'], 2) : null;

        return $totaux;
    }

    /**
     * Alias de compatibilité : `$batch->fcr` désigne LE même indice que
     * `fcr_corrected`. Il portait auparavant une seconde formule.
     */
    public function getFcrAttribute(): ?float
    {
        return $this->fcr_corrected;
    }

    /**
     * Densité d'occupation COURANTE au sol (sujets/m²), calculée sur l'effectif
     * vivant réel — contrairement à `planned_density` figée à la mise en place.
     * Diminue avec la mortalité/les ventes. 0 si la surface n'est pas connue.
     */
    public function getCurrentDensityAttribute(): float
    {
        $surface = (float) $this->allocated_surface;

        return $surface > 0 ? round($this->current_quantity / $surface, 1) : 0.0;
    }

    /**
     * Charge pondérale courante (kg/m²) = densité × poids moyen vif. Indicateur
     * de bien-être clé en finition (chair). 0 si surface ou poids inconnus.
     */
    public function getCurrentStockingWeightAttribute(): float
    {
        $surface = (float) $this->allocated_surface;
        if ($surface <= 0) {
            return 0.0;
        }

        $lastWeight = (float) ($this->dailyChecks()
            ->where('avg_weight', '>', 0)
            ->latest('check_date')
            ->value('avg_weight') ?? 0); // kg

        return $lastWeight > 0 ? round(($this->current_quantity * $lastWeight) / $surface, 1) : 0.0;
    }

    /**
     * Phase actuelle basée sur l'âge et le type.
     */
    /**
     * PHASE DE VIE de la bande — calée sur SA durée et SON âge de ponte.
     *
     * Elle se lisait sur des âges fixes de poulet pour toutes les espèces et
     * souches : un poulet local Cou Nu (112 j) affiché « Finition » au jour 30,
     * une dinde (140 j) au jour 29, une caille déjà en ponte (semaine 6)
     * affichée « Croissance ». Désormais :
     *   • chair : fractions de la durée de la bande (Batch::cycleDays), les
     *     mêmes que l'aliment présélectionné (FEED_GROWOUT_FRACTIONS) ;
     *   • ponte / reproducteurs AVICOLES : bornes rapportées à l'âge d'entrée
     *     en ponte de la souche (minLayingAgeDays) — 126 j pour la poule comme
     *     avant, 35 j pour la caille ; un reproducteur non avicole (bélier)
     *     n'a plus de « pré-ponte ».
     */
    public function getCurrentPhaseAttribute(): string
    {
        $ageDays = (int) $this->age;
        $type = strtolower($this->type ?? 'chair');

        return match (true) {
            $type === 'chair' => $this->getBroilerPhase($ageDays),
            in_array($type, ['ponte', 'repro', 'reproducteur'], true) && $this->tracksEggs() => $this->getLayerPhase($ageDays),
            $type === 'poussiniere' => $ageDays <= 42 ? 'Démarrage' : 'Croissance',
            // Les autres secteurs de CROISSANCE (embouche ovine, lapin, porc,
            // grossissement piscicole…) suivent la même règle que le poulet de
            // chair : des fractions de la durée du cycle. Ils affichaient tous
            // « Production », du premier au dernier jour.
            ($stade = $this->stadeDeCroissance()) !== null => $stade,
            default => 'Production',
        };
    }

    /**
     * Stade d'un secteur de croissance ; null hors secteur.
     *
     * L'avancement se compte depuis le DÉBUT DU CYCLE (debutDuCycle), comme la
     * date de fin : naissance pour la volaille et l'engraissement ovin, caprin,
     * porcin, lapin ; ARRIVÉE pour les bovins et les poissons. Compté en âge, un
     * taurillon de 18 mois s'affichait « Finition » le jour de son arrivée.
     */
    private function stadeDeCroissance(): ?string
    {
        $debut = $this->debutDuCycle();
        $ageDays = $debut ? max(1, (int) $debut->diffInDays(now()->startOfDay()) + 1) : 1;

        $fractions = self::FEED_GROWOUT_FRACTIONS[$this->feedSector()] ?? null;
        $cycle = $this->cycleDays();
        if ($fractions === null || $cycle <= 0) {
            return null;
        }

        $stades = count($fractions) === 2 ? ['Démarrage', 'Croissance'] : ['Démarrage', 'Croissance', 'Finition'];
        foreach ($fractions as $i => $fraction) {
            if ($ageDays <= $fraction * $cycle) {
                return $stades[$i];
            }
        }

        return end($stades);
    }

    /** Famille de l'espèce du lot (volaille, petit_ruminant, lagomorphe…) — servie au terrain. */
    public function speciesFamily(): ?string
    {
        // Un lot d'avant le multi-espèces n'a pas d'espèce : c'est du poulet
        // (même repli que ButcheryNomenclature et typeDeProductionDuSlug).
        return $this->species?->family ?? ($this->species_id ? null : 'volaille');
    }

    // ═══════════════════════════════════════════════
    // ALIMENTATION NATURELLE — brute (apportée) et pâturage (cherchée)
    // ═══════════════════════════════════════════════

    /**
     * Ce lot reçoit-il de l'alimentation brute (herbe coupée, fanes…) ?
     * Herbivores et porcs (RawFeeding::FAMILLES) : l'écran « Nourrir (brut) »
     * était proposé pour un bassin de tilapias ou une bande de poulets.
     */
    public function accepteAlimentationBrute(): bool
    {
        return in_array($this->speciesFamily(), \App\Models\RawFeeding::FAMILLES, true);
    }

    /** Ce lot sort-il au pâturage ? Ruminants seulement (GrazingSession::FAMILLES). */
    public function acceptePaturage(): bool
    {
        return in_array($this->speciesFamily(), \App\Models\GrazingSession::FAMILLES, true);
    }

    /**
     * L'ALIMENTATION NATURELLE DU LOT — ce que le concentré ne dit pas.
     *
     * L'indice de consommation ne compte que l'aliment du stock : un mouton
     * nourri à l'herbe et au pâturage paraissait « manger » très peu. Ce bilan
     * dit combien de jours le lot a été nourri naturellement, combien d'heures
     * il a pâturé, et ce que cela a coûté en main-d'œuvre — le vrai coût d'un
     * animal local. Servi à la fiche du lot (bureau) et au terrain.
     *
     * @return array{distributions:int, minutes_distribution:int, sorties:int, heures_paturage:float,
     *               jours_naturels:int, jours_suivis:int, part_jours:?float, manquants:int,
     *               cout_main_oeuvre:float, cout_par_tete:?float}
     */
    public function alimentationNaturelle(): array
    {
        $cumul = $this->precalcul['naturel'] ?? self::cumulsAlimentationNaturelle([$this->id])[$this->id];

        $debut = $this->arrival_date ? \Carbon\Carbon::parse($this->arrival_date) : null;
        $fin = in_array($this->status, [self::STATUS_ACTIF, self::STATUS_SOLDE], true) ? now() : ($this->updated_at ?? now());
        $joursSuivis = $debut ? max(1, (int) $debut->copy()->startOfDay()->diffInDays($fin->copy()->startOfDay()) + 1) : 0;

        $cout = $cumul['cout'];
        $tetes = (int) ($this->current_quantity ?: $this->initial_quantity);

        return [
            'distributions'        => $cumul['distributions'],
            'minutes_distribution' => $cumul['minutes'],
            'sorties'              => $cumul['sorties'],
            'heures_paturage'      => round($cumul['duree'] / 60, 1),
            'jours_naturels'       => $cumul['jours'],
            'jours_suivis'         => $joursSuivis,
            'part_jours'           => $joursSuivis > 0 ? round(min(100, $cumul['jours'] / $joursSuivis * 100), 1) : null,
            'manquants'            => $cumul['manquants'],
            'cout_main_oeuvre'     => round($cout, 0),
            'cout_par_tete'        => $tetes > 0 ? round($cout / $tetes, 0) : null,
        ];
    }

    /**
     * Cumuls d'alimentation naturelle de plusieurs lots, additionnés EN BASE :
     * un troupeau nourri deux fois par jour pendant un an fait sept cents
     * lignes, qu'il ne faut pas charger à chaque synchronisation.
     *
     * @param  array<int, int>  $lots
     * @return array<int, array{distributions:int, minutes:int, sorties:int, duree:int, manquants:int, cout:float, jours:int}>
     */
    public static function cumulsAlimentationNaturelle(array $lots): array
    {
        if ($lots === []) {
            return [];
        }

        $brut = \App\Models\RawFeeding::withoutGlobalScopes()->whereIn('batch_id', $lots)->groupBy('batch_id')
            ->selectRaw('batch_id, COUNT(*) AS n, SUM(minutes_spent) AS minutes, SUM(labor_cost_gnf) AS cout')
            ->get()->keyBy('batch_id');
        $dehors = \App\Models\GrazingSession::withoutGlobalScopes()->whereIn('batch_id', $lots)->groupBy('batch_id')
            ->selectRaw('batch_id, COUNT(*) AS n, SUM(duration_minutes) AS duree, SUM(heads_out - heads_back) AS non_rentrees, SUM(labor_cost_gnf) AS cout')
            ->get()->keyBy('batch_id');

        // Un jour compte UNE fois, qu'on ait apporté l'herbe, sorti le troupeau
        // ou les deux : UNION (sans ALL) dédoublonne le couple (lot, jour).
        $jours = \Illuminate\Support\Facades\DB::query()->fromSub(
            \Illuminate\Support\Facades\DB::table('raw_feedings')->whereIn('batch_id', $lots)->selectRaw('batch_id, DATE(fed_at) AS jour')
                ->union(\Illuminate\Support\Facades\DB::table('grazing_sessions')->whereIn('batch_id', $lots)->selectRaw('batch_id, DATE(left_at) AS jour')),
            'jours_naturels',
        )->groupBy('batch_id')->selectRaw('batch_id, COUNT(*) AS n')->pluck('n', 'batch_id');

        $cumuls = [];
        foreach ($lots as $id) {
            $cumuls[$id] = [
                'distributions' => (int) ($brut[$id]->n ?? 0),
                'minutes'       => (int) ($brut[$id]->minutes ?? 0),
                'sorties'       => (int) ($dehors[$id]->n ?? 0),
                'duree'         => (int) ($dehors[$id]->duree ?? 0),
                'manquants'     => (int) ($dehors[$id]->non_rentrees ?? 0),
                'cout'          => (float) ($brut[$id]->cout ?? 0) + (float) ($dehors[$id]->cout ?? 0),
                'jours'         => (int) ($jours[$id] ?? 0),
            ];
        }

        return $cumuls;
    }

    /**
     * Ce que le lot a mangé HORS STOCK un jour donné — pour le pointage : le
     * champ « consommation » ne compte que le concentré ; l'herbe apportée et
     * le pâturage du jour s'affichent à côté, au lieu d'un « 0 kg » qui se
     * lirait comme un jeûne.
     *
     * @return array{distributions: \Illuminate\Support\Collection, sorties: \Illuminate\Support\Collection}
     */
    public function alimentationNaturelleDuJour(mixed $jour = null): array
    {
        $date = \Carbon\Carbon::parse($jour ?? today())->toDateString();

        return [
            'distributions' => $this->rawFeedings()->whereDate('fed_at', $date)->get(),
            'sorties'       => $this->grazingSessions()->whereDate('left_at', $date)->with('plot:id,name')->get(),
        ];
    }

    /**
     * Valeurs calculées EN GROUPE pour une liste de lots (prechargerPourLeTerrain).
     * Vide hors synchronisation : chaque règle se calcule alors comme avant.
     *
     * @var array<string, mixed>
     */
    public array $precalcul = [];

    /**
     * Les attributs dérivés du terrain, calculés pour TOUS les lots d'un coup.
     *
     * Un lot actif redescend à chaque synchronisation de chaque téléphone ; ses
     * attributs dérivés coûtaient environ six requêtes PAR LOT. Le nombre de
     * requêtes ne dépend plus du nombre de lots. Les règles restent où elles
     * sont (cycleDays, total_mortality, minLayingAgeDays, alimentationNaturelle) :
     * seules leurs lectures sont groupées.
     */
    public static function prechargerPourLeTerrain(\Illuminate\Support\Collection $lots): void
    {
        if ($lots->isEmpty()) {
            return;
        }

        $pertes = DailyCheck::whereIn('batch_id', $lots->pluck('id'))
            ->groupBy('batch_id')
            ->selectRaw('batch_id, COALESCE(SUM(mortality), 0) + COALESCE(SUM(mortality_infirmary), 0) AS morts')
            ->pluck('morts', 'batch_id');

        $souches = $lots->pluck('model_name')->filter()->unique();
        $cycles = $souches->isEmpty() ? collect() : \App\Models\ProductionNorm::whereIn('model_name', $souches)
            ->whereNotNull('cycle_days')->orderByDesc('id')->get(['model_name', 'cycle_days'])
            // MySQL compare sans la casse, un tableau PHP non.
            ->mapWithKeys(fn ($n) => [mb_strtolower($n->model_name) => $n->cycle_days]);

        $naturels = self::cumulsAlimentationNaturelle(
            $lots->filter(fn (self $l) => $l->accepteAlimentationBrute() || $l->acceptePaturage())->pluck('id')->all(),
        );

        $agesDePonte = [];
        foreach ($lots as $lot) {
            $lot->precalcul = [
                'pertes_elevage' => (int) ($pertes[$lot->id] ?? 0),
                'cycle_souche'   => (int) ($cycles[mb_strtolower((string) $lot->model_name)] ?? 0),
                'naturel'        => $naturels[$lot->id] ?? null,
            ];
            if ($lot->tracksEggs()) {
                // Le seuil ne dépend que du type, de la souche et de l'espèce.
                $cle = implode('|', [$lot->type, $lot->model_name, $lot->species_id]);
                $lot->precalcul['age_ponte'] = $agesDePonte[$cle] ??= $lot->minLayingAgeDays();
            }
        }
    }

    /**
     * Les blocages sanitaires d'une LISTE de lots (vente, expédition, abattages
     * planifiés) : on ne lit que les lots qui ont une quarantaine ou un délai
     * déclaré, au lieu de deux requêtes pour chacun.
     */
    public static function prechargerBlocages(\Illuminate\Support\Collection $lots): void
    {
        $ids = $lots->pluck('id');
        $aExaminer = HealthIncident::whereIn('batch_id', $ids)->where('is_quarantined', true)
            ->where('status', '!=', HealthIncident::STATUS_RESOLVED)->distinct()->pluck('batch_id')
            ->merge(HealthCheck::whereIn('batch_id', $ids)->where('withdrawal_days', '>', 0)
                // Le plus long délai réglementaire tient en moins d'un an.
                ->where('intervention_date', '>=', now()->subYear())->distinct()->pluck('batch_id'))
            ->flip();

        foreach ($lots as $lot) {
            $lot->precalcul['blocage_sanitaire'] = $aExaminer->has($lot->id) ? $lot->blocageSanitaire() : null;
        }
    }

    /** Résumé servi au terrain (fiche du lot) — sans montant : le terrain ne voit pas l'argent. */
    public function alimentationNaturelleTerrain(): ?array
    {
        if (! $this->accepteAlimentationBrute() && ! $this->acceptePaturage()) {
            return null;
        }
        $bilan = $this->alimentationNaturelle();

        return array_intersect_key($bilan, array_flip([
            'distributions', 'sorties', 'heures_paturage', 'jours_naturels', 'jours_suivis', 'part_jours', 'manquants',
        ]));
    }

    // ═══════════════════════════════════════════════
    // ACCESSEURS — FINANCIER
    // ═══════════════════════════════════════════════

    /**
     * Registre de consommation aliment : UNE entrée par pointage avec
     * consommation > 0, chacune valorisée au coût unitaire résolu (coût figé à
     * la saisie en priorité, repli sur le CMP courant de l'article).
     *
     * Source UNIQUE partagée par feed_cogs ET le Journal des Flux de la fiche
     * lot : garantit que les lignes de consommation affichées correspondent
     * exactement aux pointages (une ligne par date) et que leur somme égale le
     * coût de revient total — fini la divergence entre l'historique des
     * pointages (1 ligne/date) et les mouvements de stock bruts (compensations
     * de correction comprises, qui doublaient visuellement la consommation).
     *
     * @return \Illuminate\Support\Collection<int, object{date: \Illuminate\Support\Carbon, feed_type: ?string, qty: float, unit_cost: float, amount: float}>
     */
    public function feedConsumptionLedger(): \Illuminate\Support\Collection
    {
        $checks = $this->dailyChecks()
            ->where('feed_consumed', '>', 0)
            ->orderByDesc('check_date')
            ->get(['id', 'check_date', 'feed_consumed', 'feed_unit_cost', 'feed_type']);

        if ($checks->isEmpty()) {
            return collect();
        }

        // Repli CMP courant, uniquement pour les types réellement sans coût figé.
        $missingTypes = $checks
            ->filter(fn ($c) => (float) ($c->feed_unit_cost ?? 0) <= 0)
            ->pluck('feed_type')->filter()->unique();

        $cmpByName = [];
        if ($missingTypes->isNotEmpty()) {
            $rows = \App\Models\Stock::where('category', \App\Models\Stock::CAT_CONSO)
                ->where(function ($q) use ($missingTypes) {
                    $q->whereIn('item_name', $missingTypes)
                      ->orWhereIn('feed_type', $missingTypes);
                })
                ->get(['item_name', 'feed_type', 'last_unit_price', 'unit_price']);

            foreach ($rows as $r) {
                $cmp = (float) ($r->last_unit_price ?? $r->unit_price ?? 0);
                if ($cmp <= 0) continue;
                if ($r->item_name) $cmpByName[trim($r->item_name)] = $cmp;
                if ($r->feed_type) $cmpByName[trim($r->feed_type)] = $cmp;
            }
        }

        return $checks->map(function ($c) use ($cmpByName) {
            $snapshot = (float) ($c->feed_unit_cost ?? 0);
            $unitCost = $snapshot > 0
                ? $snapshot
                : ($cmpByName[trim((string) $c->feed_type)] ?? 0);
            $qty = (float) $c->feed_consumed;

            return (object) [
                'date'      => $c->check_date,
                'feed_type' => $c->feed_type,
                'qty'       => $qty,
                'unit_cost' => $unitCost,
                'amount'    => $qty * $unitCost,
            ];
        });
    }

    /**
     * Coût de revient de l'aliment réellement CONSOMMÉ par le lot (COGS).
     *
     * Approche industrielle : la consommation journalière est valorisée au coût
     * moyen pondéré figé à la saisie (daily_checks.feed_unit_cost), que l'aliment
     * ait été acheté à l'extérieur ou produit à la provenderie. Le coût de revient
     * de la production interne est ainsi imputé au lot exactement comme un achat —
     * sans dépendre du moment où l'aliment a été acquis.
     *
     * Délègue au registre de consommation (feedConsumptionLedger) : le total
     * est par construction la somme des lignes affichées dans le Journal des
     * Flux de la fiche lot.
     */
    public function getFeedCogsAttribute(): float
    {
        return (float) $this->feedConsumptionLedger()->sum('amount');
    }

    /**
     * KILOS CONSOMMÉS QUE PERSONNE N'A SU VALORISER.
     *
     * `feedConsumptionLedger()` valorise chaque pointage au coût figé le jour de
     * la saisie, avec repli sur le CMP courant de l'article. Quand ni l'un ni
     * l'autre n'existe — type d'aliment renommé, article supprimé, données
     * antérieures au figeage — le coût unitaire vaut zéro, et ces kilos entrent
     * dans `feed_cogs` pour RIEN.
     *
     * Le lot a bien mangé ; sa marge s'en trouve flattée, en silence.
     *
     * On ne fabrique PAS de prix de repli : un chiffre inventé serait pire qu'un
     * chiffre absent, parce qu'il ne se voit pas. On expose la quantité non
     * valorisée pour que l'écran de clôture puisse la dire — au même titre que
     * l'aliment acheté mais jamais pointé, qu'il signale déjà.
     */
    public function unvaluedFeedKg(): float
    {
        return (float) $this->feedConsumptionLedger()
            ->filter(fn ($ligne) => (float) $ligne->unit_cost <= 0)
            ->sum('qty');
    }

    /**
     * Coût eau + énergie imputé à ce lot via le bâtiment qu'il occupe.
     *
     * Seuls les relevés taggés sur SON bâtiment comptent, sur sa période de
     * présence (arrival_date → closing_date ou aujourd'hui).
     *
     * ─── PARTAGÉ ENTRE LES LOTS QUI OCCUPENT LE BÂTIMENT ───
     *
     * Cette méthode sommait la facture ENTIÈRE. Deux bandes logées ensemble se
     * voyaient donc imputer chacune la totalité de l'eau et de l'énergie : une
     * facture de 300 000 en devenait 600 000 répartis. Depuis que la marge de
     * clôture s'appuie sur ce chiffre (#300), l'erreur se retrouve dans le
     * résultat de chaque bande.
     *
     * Chaque relevé est désormais partagé entre les lots PRÉSENTS CE JOUR-LÀ, au
     * prorata de leur effectif — la mesure d'occupation que le bâtiment utilise
     * déjà (`Building::currentOccupation()` somme des têtes). Un poulailler de
     * 5 000 sujets ne consomme pas comme un de 500.
     *
     * L'effectif retenu est `initial_quantity`, pas `current_quantity` : la
     * clôture met ce dernier à zéro, et un lot clos verrait alors sa part
     * s'effondrer rétroactivement — le chiffre changerait après coup.
     *
     * Un bâtiment n'abritant qu'une bande donne une part de 1 : le résultat est
     * alors exactement celui d'avant.
     */
    public function getUtilityCostAttribute(): float
    {
        if (! $this->building_id) return 0.0;

        $start = $this->arrival_date?->toDateString();
        $end   = $this->closing_date?->toDateString() ?? now()->toDateString();

        $releves = collect();

        foreach ([WaterReading::class, EnergyReading::class] as $modele) {
            $releves = $releves->concat(
                $modele::where('building_id', $this->building_id)
                    ->when($start, fn ($q) => $q->whereDate('reading_date', '>=', $start))
                    ->whereDate('reading_date', '<=', $end)
                    ->get(['reading_date', 'cost'])
                    ->all()
            );
        }

        if ($releves->isEmpty()) {
            return 0.0;
        }

        // Les colocataires possibles du bâtiment, chargés une fois.
        $voisins = static::withoutGlobalScopes()
            ->where('building_id', $this->building_id)
            ->get(['id', 'arrival_date', 'closing_date', 'initial_quantity']);

        $total = 0.0;

        foreach ($releves as $releve) {
            $jour = \Carbon\Carbon::parse($releve->reading_date)->startOfDay();

            $presents = $voisins->filter(function ($lot) use ($jour) {
                $arrivee = $lot->arrival_date ? Carbon::parse($lot->arrival_date)->startOfDay() : null;
                $sortie  = $lot->closing_date ? Carbon::parse($lot->closing_date)->startOfDay() : null;

                return ($arrivee === null || $arrivee->lte($jour))
                    && ($sortie === null || $sortie->gte($jour));
            });

            $effectifs = (float) $presents->sum(fn ($l) => max(0, (int) $l->initial_quantity));

            // Sans effectif déclaré nulle part, on partage en parts égales
            // plutôt que de tout imputer au premier venu.
            $part = $effectifs > 0
                ? max(0, (int) $this->initial_quantity) / $effectifs
                : ($presents->count() > 0 ? 1 / $presents->count() : 1.0);

            $total += (float) $releve->cost * $part;
        }

        return round($total, 2);
    }

    /**
     * Marge nette consolidée (revenus - coûts).
     *
     * Coût alimentaire : on retient la CONSOMMATION valorisée au coût de revient
     * (feed_cogs), et non plus la somme des achats (feedPurchases). C'est la
     * mesure industrielle correcte — l'aliment produit en interne est désormais
     * imputé au lot au même titre qu'un aliment acheté, et l'aliment acheté mais
     * non encore consommé reste un actif de stock plutôt qu'une charge du lot.
     * Les achats NON-aliment rattachés au lot (médicaments, matériel) restent
     * comptés au prix d'achat puisqu'ils ne transitent pas par la consommation.
     *
     * Limite connue : le revenu des œufs n'est PAS rattaché au lot. Les œufs
     * collectés alimentent un stock mutualisé (cf. EggProduction::getMapForStockSync)
     * puis sont vendus via le module Stock/Ventes sans batch_id (les lignes de
     * vente ne portent un lot que pour les animaux vifs, jamais pour 'oeufs').
     * La marge d'un lot de ponte reflète donc la vente de réforme (total_revenue),
     * le chiffre d'affaires des œufs étant suivi globalement au niveau ferme.
     */
    public function getNetMarginAttribute(): float
    {
        return $this->revenus - $this->operating_cost - (float) ($this->total_acquisition_cost ?? 0);
    }

    /**
     * RECETTES DU LOT — déclaration UNIQUE, lue par la fiche, les archives, la
     * clôture et la campagne :
     *   • la vente de réforme à la clôture (total_revenue : effectif restant ×
     *     prix de cession) ;
     *   • les VENTES en cours de cycle (animaux vifs, carcasses vendues du lot) ;
     *   • les sujets CÉDÉS à l'abattoir de la ferme, à leur coût de revient.
     *
     * La marge du lot ne comptait que la vente de réforme : un lot de moutons
     * vendus un à un pour la Tabaski clôturait « tous les coûts, aucune
     * recette ». La campagne, elle, ne comptait que les ventes — sans la
     * réforme, et avant remise. Trois recettes pour les mêmes lots.
     */
    public function getRevenusAttribute(): float
    {
        return (float) ($this->total_revenue ?? 0) + $this->ventes_du_lot + $this->cessions_abattoir;
    }

    /** Ventes adossées au lot, nettes de remise (PeriodRevenue::salesOfBatches). */
    public function getVentesDuLotAttribute(): float
    {
        return \App\Services\Accounting\PeriodRevenue::salesOfBatches([$this->id])[$this->id] ?? 0.0;
    }

    public function slaughterOrders(): HasMany
    {
        return $this->hasMany(SlaughterOrder::class);
    }

    /**
     * COÛT DE REVIENT PAR SUJET — acquisition + élevage (operating_cost :
     * aliment consommé, santé, achats, eau, énergie, dépenses, frais), réparti
     * sur les sujets élevés VIVANTS à ce jour : reçus moins morts (troupeau et
     * infirmerie). Les morts pèsent sur les survivants, comme en élevage.
     *
     * C'est le prix auquel le lot cède ses sujets à l'abattoir de la ferme : la
     * carcasse ne portait que le prix du poussin, quand celui-ci n'est qu'une
     * part de ce qu'a coûté l'animal. Null sans sujet vivant à répartir.
     */
    public function coutDeRevientParSujet(): ?float
    {
        $morts = (int) $this->dailyChecks()->sum('mortality') + (int) $this->dailyChecks()->sum('mortality_infirmary');
        $vivants = (int) $this->initial_quantity - $morts;
        if ($vivants <= 0) {
            return null;
        }

        $acquisition = (float) ($this->total_acquisition_cost ?: ((float) $this->buy_price_per_unit * (int) $this->initial_quantity));

        return round(($acquisition + $this->operating_cost) / $vivants, 2);
    }

    /**
     * CESSIONS À L'ABATTOIR — les sujets cédés à l'abattoir de la ferme, à leur
     * coût de revient (SlaughterOrder::material_cost, figé à l'abattage).
     *
     * Pour le lot, c'est un PRODUIT. Sans lui, un lot abattu en interne
     * clôturait « tous les coûts, aucune recette », pendant que la carcasse
     * portait ces mêmes coûts : les deux marges les comptaient deux fois. Cédé
     * au coût, le lot rend ses sujets sans gain ni perte, et la marge de la
     * filière se lit à l'abattoir, à la vente de la viande.
     */
    public function getCessionsAbattoirAttribute(): float
    {
        return (float) $this->slaughterOrders()
            ->where('status', 'termine')
            ->where(fn ($q) => $q->whereNull('service_type')->orWhere('service_type', '!=', 'facon'))
            ->whereNotNull('material_cost')
            ->sum('material_cost');
    }

    /**
     * COÛT D'EXPLOITATION DU LOT — déclaration UNIQUE, hors acquisition.
     *
     * Ce total était calculé DEUX fois, et les deux ne comptaient pas la même
     * chose. La marge du lot retenait la consommation d'aliment valorisée, les
     * achats non-aliment, les actes du registre PLUS le traitement des incidents
     * sanitaires, les dépenses directes validées, les coûts additionnels et les
     * charges d'eau/énergie. `Campaign::operating_cost` sommait, lui, les ACHATS
     * d'aliment (tous confondus), les seuls actes du registre, les coûts
     * additionnels et les charges — en laissant de côté :
     *
     *   • le traitement des INCIDENTS sanitaires, dont le commentaire de la
     *     marge dit qu'il « ferme la boucle financière incident → marge ». Une
     *     épidémie traitée à 2 000 000 amputait la marge du lot d'autant et le
     *     coût de la campagne de zéro — exactement le défaut que PeriodCharges a
     *     corrigé pour le résultat de la ferme ;
     *   • les DÉPENSES DIRECTES validées rattachées au lot ;
     *
     * et en imputant l'aliment ACHETÉ plutôt que CONSOMMÉ, ce que la marge avait
     * précisément cessé de faire (« l'aliment acheté mais non encore consommé
     * reste un actif de stock plutôt qu'une charge du lot »).
     *
     * Deux écrans annonçaient donc deux coûts pour les mêmes lots. On garde la
     * base de la marge — la seule qui soit défendable en gestion — et la
     * campagne la lit désormais au lieu de la recopier.
     *
     * L'acquisition reste DEHORS : la campagne la présente sur sa propre ligne
     * (`acquisition_cost`), et l'y inclure ici la compterait deux fois.
     */
    /**
     * PRODUITS DE SANTÉ ACHETÉS POUR LE LOT (médicaments, vaccins, vitamines) —
     * comptés à l'ACHAT, décision de l'exploitation. Une déclaration, lue par
     * la clôture et le rapport sanitaire ; la marge les compte avec les autres
     * achats non-aliment.
     */
    public function getHealthPurchasesCostAttribute(): float
    {
        return (float) $this->feedPurchases
            ->filter(fn ($p) => $p->isHealthProduct())
            ->sum('total_price');
    }

    public function getOperatingCostAttribute(): float
    {
        $feedCost = $this->feed_cogs;
        // Achats NON-aliment (produits de santé, hygiène, litière, matériel) :
        // comptés à l'ACHAT — décision de l'exploitation pour le médicament,
        // règle de toujours pour le reste. FeedPurchase::isFeed lit la nature.
        $nonFeedPurchases = (float) $this->feedPurchases
            ->reject(fn ($p) => $p->isFeed())
            ->sum('total_price');
        // Coût santé = actes du registre + traitement des INCIDENTS. Le
        // PRODUIT est compté à l'achat (ci-dessus) : le coût saisi sur l'acte
        // ou l'incident ne porte que ce qui ne passe pas par un achat
        // (honoraires, produit payé sur place) — cf. les formulaires.
        $healthCost = (float) $this->healthChecks()->sum('cost')
            + (float) $this->healthIncidents()->sum('treatment_cost');
        $additionalCosts = (float) ($this->additional_costs ?? 0);
        // Dépenses directes validées rattachées au lot (registre des dépenses).
        $directExpenses = (float) $this->expenses()->where('status', 'valide')->sum('amount');
        // Eau + énergie imputés au bâtiment sur la période du lot.
        $utilityCost = $this->utility_cost;
        // Main-d'œuvre IMPUTÉE (alimentation locale…) : analytique, pas une
        // sortie d'argent (BatchCostAllocation) — distincte de l'aliment acheté.
        $laborCost = $this->labor_cost;

        return $feedCost + $nonFeedPurchases + $healthCost + $additionalCosts + $directExpenses + $utilityCost + $laborCost;
    }

    /**
     * Quantité totale de fumier ramassé sur le lot (kg), tous pointages confondus.
     */
    public function getManureCollectedKgAttribute(): float
    {
        return (float) $this->dailyChecks()->sum('manure_collected_kg');
    }

    /**
     * Revenu estimé du fumier ramassé, au prix unitaire courant de l'article
     * « Fumier » (stock partagé, cf. SyncManureCollection).
     *
     * Informatif uniquement : non inclus dans net_margin, par cohérence avec
     * l'exclusion du chiffre d'affaires œufs (cf. getNetMarginAttribute) — le
     * fumier alimente lui aussi un stock mutualisé, vendu sans rattachement
     * au lot d'origine.
     */
    public function getEstimatedManureRevenueAttribute(): float
    {
        $kg = $this->manure_collected_kg;

        if ($kg <= 0) {
            return 0;
        }

        $fumier = Stock::where('item_name', SyncManureCollection::ITEM_NAME)
            ->where('category', SyncManureCollection::CATEGORY)
            ->first();

        $unitPrice = (float) ($fumier?->unit_price ?? $fumier?->last_unit_price ?? 0);

        return round($kg * $unitPrice, 2);
    }

    // ═══════════════════════════════════════════════
    // SCOPES (REQUÊTES RÉUTILISABLES)
    // ═══════════════════════════════════════════════

    /**
     * Lots actifs uniquement.
     */
    public function scopeActive($query)
    {
        return $query->where('status', self::STATUS_ACTIF);
    }

    /** Lots soldés : effectif à zéro, clôture définitive à prononcer. */
    public function scopeSolde($query)
    {
        return $query->where('status', self::STATUS_SOLDE);
    }

    /** Lots qui reçoivent encore des coûts : actifs ou soldés (cf. accepteImputation). */
    public function scopeImputable($query)
    {
        return $query->whereIn('status', [self::STATUS_ACTIF, self::STATUS_SOLDE]);
    }
    /**
     * Filtre uniquement les lots physiques (animaux vivants).
     *
     * Exclut les lots VIRTUELS de traçabilité (effectif initial nul) :
     * œufs externes en transit parqués dans le bâtiment virtuel « Zone
     * Fournisseurs Externes » (cf. StartIncubation), stocks d'œufs, etc.
     *
     * À utiliser systématiquement pour toute SÉLECTION (listes déroulantes),
     * tout COMPTAGE d'effectif et tout RAPPORT : un lot virtuel ne représente
     * aucun animal réel et ne doit jamais y figurer — au même titre qu'un
     * bâtiment virtuel (cf. Building::scopePhysical).
     */
    public function scopeLive($query)
    {
        // Un lot ANNULÉ (créé par erreur, sans flux réel) n'est pas non plus un
        // lot physique : décision de l'exploitation, il sort de toute sélection
        // et de tout rapport — l'équivalent d'une suppression logique.
        return $query->where('initial_quantity', '>', 0)
            ->where('status', '!=', self::STATUS_ANNULE);
    }

    /**
     * Pourquoi la viande de ce lot ne peut pas sortir aujourd'hui (quarantaine
     * sanitaire, délai d'attente médicamenteux) — ou null. Libellé court des
     * gardes de SlaughterService et ValidateSale, pour que les LISTES (vente,
     * abattage, terrain) grisent le lot au lieu de laisser le refus tomber
     * à la validation.
     */
    public function blocageSanitaire(): ?string
    {
        if (array_key_exists('blocage_sanitaire', $this->precalcul)) {
            return $this->precalcul['blocage_sanitaire'];
        }

        if ($this->activeQuarantine()) {
            return __('Lot :code en quarantaine sanitaire.', ['code' => $this->code]);
        }
        if ($attente = $this->activeWithdrawal()) {
            return __('Lot :code sous délai d’attente jusqu’au :date.', [
                'code' => $this->code, 'date' => $attente->withdrawal_until->format('d/m/Y'),
            ]);
        }

        return null;
    }

    /**
     * Périmètre terrain (SyncController) : tout lot d'animaux réels, quel que
     * soit son statut — un lot annulé doit encore descendre pour que le
     * téléphone l'apprenne ; les lots virtuels de traçabilité, jamais.
     */
    public function scopeReelsForSync($query)
    {
        return $query->where('initial_quantity', '>', 0);
    }

    /**
     * Lot virtuel de traçabilité (aucun animal réel : effectif initial nul).
     * Pendant logique de scopeLive() pour les collections déjà chargées.
     */
    public function isVirtual(): bool
    {
        return (int) $this->initial_quantity === 0;
    }

    /**
     * Filtre par type d'exploitation (slug du type de production rattaché).
     */
    public function scopeByType($query, string $type)
    {
        return $query->whereHas('productionType', fn ($q) => $q->where('slug', $type));
    }

    /**
     * Seuil de mortalité CUMULÉE (%) au-delà duquel un lot est « critique ».
     *
     * SOURCE DE VÉRITÉ UNIQUE, partagée par l'alerte (BatchObserver), le filtre
     * « surmortalité » de l'index, le scope critical() ET le tableau de bord —
     * pour que l'alerte se déclenche exactement au taux affiché et que le
     * réglage édité par l'admin pilote bien tous ces usages.
     *
     * Clé canonique : « elevage.cumulative_mortality_alert_pct » (libellée et
     * éditable dans Paramètres › Élevage). Repli sur l'ancienne clé
     * « elevage.mortality_alert » (compatibilité), puis 5 %.
     */
    /**
     * TAUX DE MORTALITÉ DU JOUR — une seule implémentation.
     *
     * Il en existait TROIS, toutes différentes :
     *   • DailyCheck (l'alerte à la saisie) : morts / (effectif + impact NET du
     *     pointage) — la seule qui reconstituait vraiment l'effectif du matin,
     *     puisqu'un pointage déplace aussi des sujets en quarantaine et en trie ;
     *   • DashboardController : morts / (effectif + morts) — ignore ces
     *     mouvements, donc surévalue le taux dès qu'il y a eu un tri ;
     *   • DashboardService (code mort) : morts / effectif COURANT — dénominateur
     *     déjà amputé des morts du jour, donc surévaluation systématique.
     *
     * Base = effectif du DÉBUT de journée : les mouvements du pointage ont déjà
     * été retirés de `current_quantity` par l'observer, on les rajoute.
     */
    public function dailyMortalityRate(DailyCheck $check): float
    {
        $base = max(1, (int) $this->current_quantity + $check->calculateNetImpact());

        return round((int) $check->mortality / $base * 100, 2);
    }

    /**
     * SEUIL D'ALERTE de mortalité quotidienne, selon l'âge et le type.
     *
     * Une mortalité de 0,8 %/jour est normale sur des poussins de chair à J3 et
     * alarmante sur des poulets en finition : un seuil unique se trompe donc dans
     * les deux sens. Cette courbe existait — écrite avec soin — dans
     * DashboardService, un service qu'AUCUN code n'appelait ; la seule alerte
     * réellement émise utilisait un seuil plat. La courbe est reprise ici et
     * exposée au paramétrage, valeur par valeur.
     *
     * Cascade : réglage de la phase → réglage général → 0,5 %.
     */
    public function dailyMortalityThreshold(): float
    {
        $flat = (float) setting('elevage.daily_mortality_alert_pct', 0.5);
        // Fin de croissance du chair : la borne de la phase de vie (fraction de la
        // durée de la bande), et non 28 j pour toutes les souches.
        $finCroissance = (int) floor(self::FEED_GROWOUT_FRACTIONS['Chair'][1] * max(1, $this->cycleDays()));
        $key = self::dailyMortalityPhaseKey($this->feedSector(), (int) ($this->age ?? 0), $finCroissance);

        // Valeur BRUTE : le cast numérique des réglages transforme une chaîne
        // vide en 0, ce qui ferait passer « pas de seuil pour cette phase » pour
        // « seuil à 0 % » — et déclencherait une alerte à la moindre mortalité.
        $phase = \App\Models\Setting::rawValue("elevage.{$key}");

        return ($phase === null || $phase === '') ? $flat : (float) $phase;
    }

    /**
     * Clef de réglage de la phase d'un lot pour le seuil de mortalité du jour.
     * Dérivée du SECTEUR d'aliment (cf. feedSector()) — la même notion de phase
     * que celle qui pilote déjà l'alimentation, et non un second découpage.
     */
    public static function dailyMortalityPhaseKey(string $sector, int $age, int $finCroissance = 28): string
    {
        return match (true) {
            // La première semaine reste fixe : sa mortalité tient à l'éclosion,
            // pas à la durée de la souche.
            $sector === 'Chair' && $age <= 7  => 'mortality_pct_chair_demarrage',
            $sector === 'Chair' && $age <= $finCroissance => 'mortality_pct_chair_croissance',
            $sector === 'Chair'               => 'mortality_pct_chair_finition',
            $sector === 'Ponte' && $age <= 42 => 'mortality_pct_ponte_poulette',
            $sector === 'Ponte'               => 'mortality_pct_ponte_production',
            default                           => 'mortality_pct_autres',
        };
    }

    public static function cumulativeMortalityThreshold(): float
    {
        // Le repli ne relit plus `elevage.mortality_alert` : ce doublon a été
        // supprimé le 9 août, sa valeur reportée sur la clef canonique. Le
        // relire donnait l'illusion d'un second réglage réglable.
        return (float) setting('elevage.cumulative_mortality_alert_pct', 5);
    }

    /**
     * Seuil d'ATTENTION de mortalité cumulée : la zone orange, sous le seuil
     * critique. Le facteur 60 % était recopié dans le contrôleur des rapports et
     * dans trois vues — l'une arrondissant le résultat, les autres non, si bien
     * que la légende d'un rapport pouvait annoncer une borne que le classement
     * des lots n'appliquait pas.
     */
    public static function cumulativeMortalityWarningThreshold(): float
    {
        return round(self::cumulativeMortalityThreshold() * 0.6, 1);
    }

    /**
     * Lots en surmortalité (requête SQL pure, pas d'accessor PHP).
     *
     * Correction B-01 : remplace le whereRaw('total_mortalite/...') inexistant.
     *
     * @param float|null $thresholdPercent Seuil de mortalité cumulée (%) ; par
     *                   défaut le seuil unifié cumulativeMortalityThreshold().
     */
    public function scopeCritical($query, ?float $thresholdPercent = null)
    {
        $thresholdPercent ??= self::cumulativeMortalityThreshold();

        // Multiplication par 100.0 AVANT la division : force l'arithmétique en
        // virgule flottante (SQLite ferait sinon une division ENTIÈRE → toujours
        // 0 quand morts < effectif, ne flaggant jamais un lot ; MySQL renvoie des
        // décimales mais on uniformise pour la cohérence et la testabilité).
        // Le seuil est INLINÉ (cast (float), aucune injection possible) plutôt que
        // lié : un paramètre lié est transmis en TEXTE à SQLite, qui compare alors
        // « 6.0 > '5' » avec une affinité de type où le numérique précède le texte
        // → toujours faux. L'inlining force une comparaison numérique sur MySQL ET
        // SQLite. COALESCE(qty_dead, 0) gère la colonne NULL (sinon « initial +
        // NULL = NULL » annulait tout le ratio → lot jamais détecté critique).
        // Les morts en INFIRMERIE comptent, comme dans mortality_rate : le lot
        // alerté (CumulativeMortalityAlert) et le lot filtré « critique » sont
        // le même lot.
        return $query->where('initial_quantity', '>', 0)
            ->whereRaw(
                '(COALESCE(qty_dead, 0) + COALESCE((
                        SELECT SUM(dc.mortality + COALESCE(dc.mortality_infirmary, 0))
                        FROM daily_checks dc
                        WHERE dc.batch_id = batches.id
                        AND dc.deleted_at IS NULL
                    ), 0)) * 100.0
                    / (initial_quantity + COALESCE(qty_dead, 0)) > ' . (float) $thresholdPercent
            );
    }

    /**
     * Lots archivés (terminés, clôturés, vendus, annulés).
     */
    public function scopeArchived($query)
    {
        return $query->whereIn('status', self::STATUS_ARCHIVED);
    }

    // ═══════════════════════════════════════════════
    // MÉTHODES PRIVÉES
    // ═══════════════════════════════════════════════

    private function getBroilerPhase(int $days): string
    {
        [$demarrage, $croissance] = self::FEED_GROWOUT_FRACTIONS['Chair'];
        $cycle = max(1, $this->cycleDays());

        if ($days <= $demarrage * $cycle) return 'Démarrage';
        if ($days <= $croissance * $cycle) return 'Croissance';

        return 'Finition';
    }

    /** Bornes d'un lot de ponte, rapportées à SON âge d'entrée en ponte. */
    private function getLayerPhase(int $days): string
    {
        $ponte = max(1, $this->minLayingAgeDays());   // 126 j poule, 35 j caille

        if ($days <= intdiv($ponte, 3)) return 'Démarrage';
        if ($days <= $ponte) return 'Croissance';
        if ($days <= $ponte + intdiv($ponte, 6)) return 'Pré-Ponte';
        if ($days <= $this->cycleDays()) return 'Ponte';

        return 'Réforme';
    }
}
