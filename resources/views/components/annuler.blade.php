{{-- Bouton d'annulation : droit S, motif obligatoire (AnnulationController). --}}
@props(['action', 'droit', 'label' => null, 'consequence' => null])
@can($droit)
<details {{ $attributes->merge(['class' => 'text-left print:hidden']) }}>
    <summary class="cursor-pointer text-[9px] font-black uppercase tracking-widest text-rose-600 hover:text-rose-800">{{ $label ?? __('Annuler') }}</summary>
    <form method="POST" action="{{ $action }}" class="mt-2 p-3 bg-rose-50 rounded-xl flex flex-col gap-2 min-w-[14rem]">
        @csrf
        @if($consequence)<p class="text-[10px] text-rose-700 m-0">{{ $consequence }}</p>@endif
        <input type="text" name="motif_annulation" required minlength="3" maxlength="500" aria-label="{{ __('Motif') }}" placeholder="{{ __('Motif') }}"
               class="w-full text-xs p-2 bg-white border border-rose-200 rounded-lg">
        <button type="submit" class="text-[9px] font-black uppercase text-white bg-rose-600 px-3 py-2 rounded-lg border-none cursor-pointer">{{ __("Confirmer l'annulation") }}</button>
    </form>
</details>
@endcan
