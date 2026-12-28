{{-- RÉCEPTION D'ALIMENT — magasin et provenderie (FeedPurchaseController::create).
     Même porte, mêmes règles que la fiche du lot et le téléphone
     (feed-purchases.store, FeedPurchase::refusDeReception). --}}
<x-app-layout>
    <x-slot name="header">
        <x-page-header :title="__('Réception d\'aliment')" :subtitle="__('Livraison imputée à un lot')" icon="fa-truck-ramp-box" accent="orange" :back="Gate::allows('logistique.L') ? route('stocks.index') : route('dashboard')" />
    </x-slot>

    <div class="py-8" x-data="{
        lot: @js((string) old('batch_id', '')), aliment: @js(old('feed_type', '')),
        aliments: @js($alimentsDuLot), unite: @js(old('unit', 'Sac')), quantite: @js(old('quantity', '')), total: @js(old('unit_price', '')),
        poids: @js($poidsSac),
        get choix() { return this.aliments[this.lot] ?? [] },
        get kg() { return this.unite === 'Sac' ? this.quantite * this.poids : Number(this.quantite) },
    }">
        <div class="max-w-xl mx-auto px-4">
            @if($lots->isEmpty())
                <p class="bg-white rounded-3xl p-8 text-sm font-bold text-slate-500">{{ __('Aucun lot ouvert aux coûts sur ce site.') }}</p>
            @else
            <form method="POST" action="{{ route('feed-purchases.store') }}" class="bg-white rounded-3xl p-6 md:p-8 shadow-sm border border-slate-100 space-y-4">
                @csrf
                @php $champ = 'w-full bg-slate-50 border-none rounded-2xl p-3 text-sm font-bold mt-1'; $etiquette = 'block text-[10px] font-black uppercase tracking-widest text-slate-500'; @endphp

                <label class="{{ $etiquette }}">{{ __('Date de livraison') }}
                    <input type="date" name="purchase_date" required max="{{ today()->toDateString() }}" value="{{ old('purchase_date', today()->toDateString()) }}" class="{{ $champ }}">
                </label>
                <label class="{{ $etiquette }}">{{ __('Lot destinataire') }}
                    <select name="batch_id" required x-model="lot" @change="aliment = ''" class="{{ $champ }}">
                        <option value="">{{ __('-- Sélectionner --') }}</option>
                        @foreach($lots as $l)<option value="{{ $l->id }}">{{ $l->code }}{{ $l->isSolde() ? ' · '.__('lot soldé') : '' }}</option>@endforeach
                    </select>
                </label>
                <label class="{{ $etiquette }}">{{ __('Aliment') }}
                    <select name="feed_type" required x-model="aliment" :disabled="! lot" class="{{ $champ }}">
                        <option value="">{{ __('-- Sélectionner --') }}</option>
                        <template x-for="a in choix" :key="a.valeur"><option :value="a.valeur" x-text="a.libelle" :selected="a.valeur === aliment"></option></template>
                    </select>
                </label>
                <label class="{{ $etiquette }}">{{ __('Fournisseur') }}
                    <select name="supplier" required class="{{ $champ }}">
                        <option value="">{{ __('-- Sélectionner --') }}</option>
                        @foreach($fournisseurs as $f)<option value="{{ $f }}" @selected(old('supplier') === $f)>{{ $f }}</option>@endforeach
                    </select>
                </label>
                <div class="grid grid-cols-2 gap-3">
                    <label class="{{ $etiquette }}">{{ __('Quantité') }}
                        <input type="number" name="quantity" required min="0.01" step="0.01" x-model="quantite" class="{{ $champ }}">
                    </label>
                    <label class="{{ $etiquette }}">{{ __('Unité') }}
                        <select name="unit" x-model="unite" class="{{ $champ }}"><option value="Sac">{{ __('Sac') }}</option><option value="KG">KG</option></select>
                    </label>
                </div>
                <p class="text-xs font-bold text-emerald-700" x-show="unite === 'Sac' && quantite > 0" x-cloak>= <span x-text="kg.toLocaleString('fr-FR')"></span> kg</p>
                <div class="grid grid-cols-2 gap-3">
                    <label class="{{ $etiquette }}">{{ __('Coût total') }} ({{ currency() }})
                        <input type="number" name="unit_price" required min="0" step="1" x-model="total" class="{{ $champ }}">
                    </label>
                    <label class="{{ $etiquette }}">{{ __('Règlement') }}
                        <select name="payment_mode" class="{{ $champ }}">
                            <option value="comptant">{{ __('Payé comptant (soldé)') }}</option>
                            <option value="credit" @selected(old('payment_mode') === 'credit')>{{ __('À crédit (dette fournisseur)') }}</option>
                        </select>
                    </label>
                </div>
                <button type="submit" class="w-full bg-slate-900 text-white rounded-2xl p-4 text-[11px] font-black uppercase tracking-widest border-none cursor-pointer hover:bg-orange-600">{{ __('Enregistrer la réception') }}</button>
            </form>
            @endif
        </div>
    </div>
</x-app-layout>
