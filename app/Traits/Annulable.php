<?php

namespace App\Traits;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * UN DOCUMENT S'ANNULE, IL NE S'EFFACE PAS.
 *
 * La portée globale le retire de TOUS les totaux, listes et relations, sans
 * avoir à retoucher chaque écran. Il reste en base : consultable
 * (`avecAnnules()`), et reconnu par son uuid quand un téléphone renvoie une
 * vieille saisie — effacé, il aurait été recréé.
 */
trait Annulable
{
    public static function bootAnnulable(): void
    {
        static::addGlobalScope('non_annule', fn (Builder $q) => $q->whereNull($q->getModel()->qualifyColumn('annule_le')));
    }

    public function initializeAnnulable(): void
    {
        $this->mergeCasts(['annule_le' => 'datetime']);
    }

    public function scopeAvecAnnules(Builder $query): Builder
    {
        return $query->withoutGlobalScope('non_annule');
    }

    /** L'adresse d'un document annulé reste ouverte à la consultation. */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query, $value, $field)->withoutGlobalScope('non_annule');
    }

    public function annulePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'annule_par');
    }

    public function estAnnule(): bool
    {
        return $this->annule_le !== null;
    }

    /** Relit la ligne SOUS VERROU ; refuse une seconde annulation (double-clic). */
    public static function verrouillerPourAnnuler(int $id): static
    {
        $document = static::avecAnnules()->lockForUpdate()->findOrFail($id);

        if ($document->estAnnule()) {
            throw new \DomainException(__('Déjà annulé le :date.', ['date' => $document->annule_le->format('d/m/Y H:i')]));
        }

        return $document;
    }

    public function marquerAnnule(string $motif): void
    {
        $this->forceFill(['annule_le' => now(), 'annule_par' => Auth::id(), 'motif_annulation' => $motif])->save();

        activity('audit')->performedOn($this)->withProperties(['motif' => $motif])->log('annulation');
    }
}
