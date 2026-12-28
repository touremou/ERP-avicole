{{-- Mention d'un document annulé : quand, par qui, pourquoi. --}}
@props(['document'])
@if($document->annule_le)
<p {{ $attributes->merge(['class' => 'text-[10px] font-black text-rose-600 m-0']) }}>
    <i class="fa-solid fa-ban mr-1"></i>{{ __('Annulé le :date par :nom — :motif', [
        'date' => $document->annule_le->format('d/m/Y H:i'), 'nom' => $document->annulePar?->name ?? '—', 'motif' => $document->motif_annulation,
    ]) }}
</p>
@endif
