<?php

namespace App\Http\Requests\Health;

use App\Rules\AfterBatchArrival;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateHealthCheckRequest extends FormRequest
{
    /**
     * Détermine si l'utilisateur a le droit de modifier une intervention.
     */
    public function authorize(): bool
    {
        return Gate::allows('elevage.M'); // M = Modification
    }

    /**
     * Règles de validation pour la mise à jour.
     */
    public function rules(): array
    {
        return [
            'batch_id'            => ['required', \App\Support\Ferme::existe('batches')],
            // Corriger la date d'une intervention ancienne reste possible ;
            // la reporter dans le FUTUR ne l'est pas, pas plus qu'à la saisie
            // (une intervention future n'a pas eu lieu : c'est un rappel du
            // plan de prophylaxie). Jamais avant l'arrivée du lot non plus.
            'intervention_date'   => ['required', 'date', 'before_or_equal:today', new AfterBatchArrival],
            'type'                => ['required', 'in:Vaccin,Traitement,Vitamine,Désinfection'],
            'product_name'        => ['required', 'string', 'max:255'],
            'batch_number'        => ['nullable', 'string', 'max:100'],
            // Garde-fou sanitaire : pas de produit périmé au jour d'intervention.
            'expiry_date'         => ['nullable', 'date', 'after_or_equal:intervention_date'],
            // Liste FERMÉE, la même au bureau et au terrain (SuiviParEspece::MODES).
            'mode_administration' => ['required', \Illuminate\Validation\Rule::in(\App\Support\SuiviParEspece::MODES)],
            // Corrigeable : 30 jours tapés pour 3 bloquaient l'abattage et la
            // vente sans autre recours que de supprimer le soin.
            'withdrawal_days'     => ['nullable', 'integer', 'min:0', 'max:365'],
            'cost'                => ['nullable', 'numeric', 'min:0'],
            'veterinary_name'     => ['nullable', 'string', 'max:255'],
            'observations'        => ['nullable', 'string'],
        ];
    }

    /** Lot clôturé : son bilan compte ce soin, il ne bouge plus. */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $soin = $this->route('health');
            $lots = [$soin instanceof \App\Models\HealthCheck ? $soin->batch : null, \App\Models\Batch::find($this->input('batch_id'))];
            foreach (array_filter($lots) as $lot) {
                if ($motif = $lot->motifRefusImputation()) {
                    $validator->errors()->add('batch_id', $motif);
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'expiry_date.after_or_equal' => "Produit périmé : la date de péremption est antérieure à la date d'intervention. "
                . "L'administration d'un produit expiré est interdite.",
        ];
    }
}