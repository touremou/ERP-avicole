<?php

namespace App\Actions\Batch;

use App\Models\Batch;
use App\Models\GrazingSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ENREGISTRER UNE SORTIE AU PÂTURAGE — et imputer le temps du berger au lot.
 *
 * Seule porte d'écriture : terrain (SyncService `grazing.create`) et bureau
 * (BatchNaturalFeedingController) — la même règle des deux côtés.
 *
 *   • ruminants seulement (GrazingSession::FAMILLES), lot ouvert aux coûts ;
 *   • retour après le départ, au plus 16 h dehors ;
 *   • têtes sorties ≤ effectif mis en place, rentrées ≤ sorties, pas de
 *     chevauchement au-delà de l'effectif ;
 *   • temps du berger : toute la sortie s'il garde, sinon le temps de sortir
 *     et de ramener les bêtes (saisi, 30 min par défaut) ;
 *   • coût = temps du berger × son coût horaire, FIGÉ, imputé au lot.
 *
 * Une tête manquante au retour n'est PAS une mortalité présumée : on alerte
 * l'élevage, qui la retrouve ou la déclare (pointage, incident). Idempotent
 * par uuid.
 */
final class RecordGrazing
{
    /** Temps du berger par défaut en autonomie : sortir puis ramener les bêtes. */
    public const MINUTES_AUTONOMIE_PAR_DEFAUT = 30;

    /**
     * @param  array{uuid?: string, batch_id: int, left_at: string, returned_at: string, mode: string,
     *               heads_out: int, heads_back: int, herder_minutes?: ?int, employee_id?: ?int, plot_id?: ?int,
     *               zone?: ?string, notes?: ?string}  $data
     */
    public function execute(array $data, User $auteur): GrazingSession
    {
        if (! empty($data['uuid']) && $deja = GrazingSession::where('uuid', $data['uuid'])->first()) {
            return $deja;
        }

        $sortie = DB::transaction(fn () => $this->enregistrer($data, $auteur));

        if ($sortie->manquants > 0) {
            rescue(fn () => app(\App\Services\NotificationHub::class)->alertGrazingMissing($sortie));
        }

        return $sortie;
    }

    private function enregistrer(array $data, User $auteur): GrazingSession
    {
        // Lot verrouillé : deux envois simultanés de la même sortie passaient
        // tous deux le contrôle de chevauchement plus bas.
        $lot = Batch::with('species')->lockForUpdate()->findOrFail($data['batch_id']);
        $depart = Carbon::parse($data['left_at']);
        $retour = Carbon::parse($data['returned_at']);
        $duree = (int) $depart->diffInMinutes($retour, false);
        $sorties = (int) $data['heads_out'];
        $rentrees = (int) $data['heads_back'];

        // Vie du lot (Batch::refusDeSaisie) : date ni future ni d'avant
        // l'arrivée ; lot encore ouvert aux coûts. Pas « lot actif » : la sortie
        // de lundi, synchronisée mercredi après la vente du troupeau, a eu lieu.
        $erreurs = $lot->refusDeSaisie($depart, 'left_at', lotOuvert: false);
        if (! $lot->acceptePaturage()) {
            $erreurs['batch_id'] = __('Le pâturage est réservé aux ruminants.');
        }
        if ($retour->gt(now()->addMinutes(15))) {
            $erreurs['returned_at'] = __('Le retour n’a pas encore eu lieu : notez la sortie une fois les bêtes rentrées.');
        }
        if ($duree <= 0) {
            $erreurs['returned_at'] = __('L’heure de retour doit suivre l’heure de départ.');
        } elseif ($duree > 16 * 60) {
            $erreurs['returned_at'] = __('Une sortie dure au plus 16 heures.');
        }
        // Borne = effectif MIS EN PLACE : l'effectif du moment a pu baisser
        // entre la sortie et la synchronisation (vente, mortalité). Les écrans
        // proposent, eux, l'effectif courant.
        $borne = max((int) $lot->initial_quantity, (int) $lot->current_quantity);
        if ($sorties < 1 || $sorties > $borne) {
            $erreurs['heads_out'] = __('Têtes sorties : entre 1 et l’effectif du lot (:n).', ['n' => $borne]);
        }
        if ($rentrees > $sorties) {
            $erreurs['heads_back'] = __('Plus de têtes rentrées que de têtes sorties.');
        }
        if (! in_array($data['mode'], array_keys(GrazingSession::MODES), true)) {
            $erreurs['mode'] = __('Mode de sortie inconnu.');
        }
        // Le même troupeau n'est pas à deux endroits : deux sorties qui se
        // chevauchent sont un doublon (deux téléphones, double envoi) et
        // compteraient le berger deux fois. Un lot sorti en deux groupes tient :
        // le total des têtes dehors reste sous l'effectif.
        if ($erreurs === []) {
            $dehors = (int) GrazingSession::where('batch_id', $lot->id)
                ->where('left_at', '<', $retour)->where('returned_at', '>', $depart)->sum('heads_out');
            if ($dehors + $sorties > $borne) {
                $erreurs['left_at'] = __('Une autre sortie de ce lot couvre déjà cet horaire (:n têtes dehors).', ['n' => $dehors]);
            }
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        $berger = $data['mode'] === GrazingSession::MODE_GARDE
            ? $duree
            : (int) ($data['herder_minutes'] ?? self::MINUTES_AUTONOMIE_PAR_DEFAUT);
        $berger = min($berger, $duree);

        $employe = ImputerMainDOeuvre::ouvrier($auteur, $data['employee_id'] ?? null);
        $taux = $employe?->coutHoraire() ?? 0.0;
        $cout = round($berger / 60 * $taux, 2);

        $sortie = GrazingSession::create([
            'uuid'             => $data['uuid'] ?? null,
            'farm_id'          => $lot->farm_id,
            'batch_id'         => $lot->id,
            'user_id'          => $auteur->id,
            'employee_id'      => $employe?->id,
            'plot_id'          => $data['plot_id'] ?? null,
            'zone'             => filled($data['zone'] ?? null) ? trim($data['zone']) : null,
            'left_at'          => $depart,
            'returned_at'      => $retour,
            'duration_minutes' => $duree,
            'mode'             => $data['mode'],
            'heads_out'        => $sorties,
            'heads_back'       => $rentrees,
            'herder_minutes'   => $berger,
            'hourly_cost_gnf'  => $taux,
            'labor_cost_gnf'   => $cout,
            'notes'            => $data['notes'] ?? null,
        ]);

        ImputerMainDOeuvre::imputer($lot, $sortie, "Pâturage ({$sortie->lieu})", $depart, $employe, $auteur);

        return $sortie;
    }
}
