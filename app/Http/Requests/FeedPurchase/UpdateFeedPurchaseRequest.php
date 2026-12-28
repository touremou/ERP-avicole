<?php

namespace App\Http\Requests\FeedPurchase;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateFeedPurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('M');
    }

    public function rules(): array
    {
        return [
            'feed_type'     => 'required|string|max:255',
            'quantity'      => 'required|numeric|min:0.001',
            'unit_price'    => 'required|numeric|min:0', // Montant total payé
            'supplier'      => 'nullable|string|max:255',
            'purchase_date' => 'required|date|before_or_equal:today',
            'metadata'      => 'nullable|array',
        ];
    }

    /**
     * Les listes de la réception valent aussi pour sa correction
     * (FeedPurchase::refusDeReception). Une valeur INCHANGÉE passe : un achat
     * ancien, saisi en texte libre, reste corrigeable.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $achat = $this->route('feed_purchase');
            if ($validator->errors()->isNotEmpty() || ! $achat instanceof \App\Models\FeedPurchase) {
                return;
            }
            $donnees = ['metadata' => $achat->metadata, 'category' => $achat->metadata['category'] ?? null] + $this->all();
            foreach (\App\Models\FeedPurchase::refusDeReception($achat->batch, $donnees) as $champ => $motif) {
                if (trim((string) $this->input($champ)) !== trim((string) $achat->{$champ})) {
                    $validator->errors()->add($champ, $motif);
                }
            }
        });
    }
}