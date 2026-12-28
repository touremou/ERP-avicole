<x-app-layout>
    <x-slot name="header">
        <x-page-header :title="__('Sources d\'Eau')" :subtitle="__('SEEG, forage, citernes — Configuration')" icon="fa-droplet" accent="cyan" />
    </x-slot>

    <div class="py-10">
        <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 italic font-bold text-left">

            <x-flash />

            {{-- LISTE DES SOURCES --}}
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-8">
                @foreach($sources as $source)
                <div @class(['p-6 rounded-[2.5rem] border shadow-sm',
                    'bg-red-50 border-red-200' => $source->is_low,
                    'bg-white border-slate-100' => !$source->is_low])>
                    <div class="flex justify-between items-start mb-4">
                        <div class="flex items-center gap-3">
                            <div @class(['w-10 h-10 rounded-xl flex items-center justify-center text-white',
                                'bg-blue-500' => $source->type === 'seeg',
                                'bg-emerald-500' => $source->type === 'forage',
                                'bg-cyan-500' => $source->type === 'citerne',
                                'bg-amber-500' => $source->type === 'camion'])>
                                <i class="fa-solid {{ $source->type === 'seeg' ? 'fa-faucet' : ($source->type === 'forage' ? 'fa-arrow-up-from-ground-water' : ($source->type === 'citerne' ? 'fa-droplet' : 'fa-truck-droplet')) }}"></i>
                            </div>
                            <div>
                                <p class="text-sm font-black text-slate-900 uppercase italic">{{ $source->name }}</p>
                                <p class="text-[8px] font-black text-slate-400 uppercase tracking-widest">{{ $source->type_label }} — {{ __(":count relevé(s)", ['count' => $source->readings_count]) }}</p>
                            </div>
                        </div>
                        
                        <div class="flex items-center gap-2">
                            <span @class(['text-[8px] font-black uppercase px-3 py-1 rounded-full',
                                'bg-emerald-50 text-emerald-600' => $source->quality_status === 'bon',
                                'bg-amber-50 text-amber-600' => $source->quality_status === 'acceptable',
                                'bg-red-50 text-red-600' => $source->quality_status === 'traitement_requis'])>
                                {{ str_replace('_', ' ', $source->quality_status) }}
                            </span>
                            
                            {{-- 💡 ACTIONS : MODIFIER / SUPPRIMER --}}
                            <div class="flex items-center gap-1 border-l border-slate-200/50 pl-2">
                                <a href="{{ route('utilities.water.sources.edit', $source->id) }}" class="w-6 h-6 rounded-lg bg-slate-100 text-slate-400 hover:bg-blue-500 hover:text-white flex items-center justify-center transition-all shadow-sm" title="{{ __('Modifier') }}">
                                    <i class="fa-solid fa-pen text-[9px]"></i>
                                </a>
                                <form method="POST" action="{{ route('utilities.water.sources.destroy', $source->id) }}" onsubmit="return confirm(@js(__("Êtes-vous sûr de vouloir supprimer définitivement cette source d'eau ?")));">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="w-6 h-6 rounded-lg bg-slate-100 text-slate-400 hover:bg-red-500 hover:text-white flex items-center justify-center transition-all shadow-sm border-none cursor-pointer" title="{{ __('Supprimer') }}">
                                        <i class="fa-solid fa-trash text-[9px]"></i>
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>

                    @if($source->type === 'citerne' && $source->capacity_liters)
                        @php $pct = $source->current_level_percent ?? 0; @endphp
                        <div class="w-full bg-slate-200 rounded-full h-4 overflow-hidden mb-2">
                            <div @class(['h-4 rounded-full transition-all', $pct < 30 ? 'bg-red-500' : ($pct < 50 ? 'bg-amber-500' : 'bg-cyan-500')]) style="width: {{ $pct }}%"></div>
                        </div>
                        <p class="text-[8px] text-slate-400">{{ number_format($source->current_level_liters ?? 0) }} / {{ number_format($source->capacity_liters) }} L ({{ round($pct) }}%)</p>

                        @php $sourceRefills = ($refills[$source->id] ?? collect()); @endphp
                        @if($sourceRefills->isNotEmpty())
                        <div x-data="{ openHistory: false }" class="mt-3">
                            <button @click="openHistory = !openHistory" type="button" class="w-full flex items-center justify-between px-3 py-2 bg-slate-50 hover:bg-slate-100 rounded-xl text-[8px] font-black uppercase tracking-widest text-slate-500 transition-all border-none cursor-pointer">
                                <span>📜 {{ __('Ravitaillements') }} ({{ $sourceRefills->count() }})</span>
                                <span x-text="openHistory ? '▲' : '▼'"></span>
                            </button>
                            <div x-show="openHistory" x-cloak x-transition class="mt-2 space-y-1">
                                @foreach($sourceRefills->take(10) as $r)
                                <div class="flex flex-wrap items-center justify-between px-3 py-1.5 bg-white rounded-lg border border-slate-100">
                                    <div class="flex items-center gap-2">
                                        <span class="text-[9px] font-black text-cyan-600">💧 +{{ number_format((float) $r->volume_added_liters, 0, ',', ' ') }} L</span>
                                        <span class="text-[8px] font-bold text-slate-400">{{ optional($r->reading_date)->translatedFormat('d M Y') }}</span>
                                    </div>
                                    @if((float) $r->cost > 0)
                                        <span class="text-[8px] font-black text-slate-500">{{ number_format((float) $r->cost, 0, ',', ' ') }}</span>
                                    @endif
                                    @if($r->estAnnule())
                                        <x-annule :document="$r" class="w-full" />
                                    @else
                                        <x-annuler :action="route('utilities.water.refills.annuler', $r)" droit="ressources.S" class="w-full" :consequence="__('L’eau et son coût sont retirés de la citerne.')" />
                                    @endif
                                </div>
                                @endforeach
                            </div>
                        </div>
                        @endif

                        @can('ressources.C')
                        <div x-data="{ openRefill: false }" class="mt-3">
                            <button @click="openRefill = true" type="button" class="w-full inline-flex items-center justify-center gap-2 px-4 py-2 bg-cyan-600 hover:bg-cyan-500 text-white rounded-xl text-[9px] font-black uppercase tracking-widest transition-all border-none cursor-pointer">
                                💧 {{ __('Ravitailler') }}
                            </button>

                            <div x-show="openRefill" x-cloak x-transition.opacity class="fixed inset-0 z-[999] flex items-center justify-center bg-slate-900/90 backdrop-blur-sm p-4 text-slate-800">
                                <div @click.away="openRefill = false" class="bg-white w-full max-w-sm rounded-[2.5rem] p-8 shadow-2xl relative text-left not-italic">
                                    <button @click="openRefill = false" type="button" class="absolute top-6 right-8 text-slate-300 hover:text-rose-500 border-none bg-transparent cursor-pointer text-xl leading-none">✕</button>
                                    <h3 class="text-sm font-black text-cyan-600 uppercase italic mb-1">💧 {{ __('Ravitaillement') }}</h3>
                                    <p class="text-[9px] font-bold text-slate-400 uppercase mb-5">{{ $source->name }} — {{ number_format($source->current_level_liters ?? 0) }} / {{ number_format($source->capacity_liters) }} L</p>
                                    <form method="POST" action="{{ route('utilities.water.sources.refill', $source->id) }}" class="space-y-3">
                                        @csrf
                                        <div>
                                            <label class="text-[8px] font-black text-slate-400 uppercase tracking-widest">{{ __('Volume ajouté (L)') }}</label>
                                            <input type="number" name="volume_added_liters" required min="1" step="0.1" placeholder="{{ __('Ex: 5000') }}" class="w-full bg-slate-50 border border-slate-100 rounded-xl p-3 text-[11px] font-black shadow-inner outline-none">
                                        </div>
                                        <div class="grid grid-cols-2 gap-3">
                                            <div>
                                                <label class="text-[8px] font-black text-slate-400 uppercase tracking-widest">{{ __('Date') }}</label>
                                                <input type="date" max="{{ today()->toDateString() }}" name="refill_date" required value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="w-full bg-slate-50 border border-slate-100 rounded-xl p-3 text-[10px] font-black shadow-inner outline-none">
                                            </div>
                                            <div>
                                                <label class="text-[8px] font-black text-slate-400 uppercase tracking-widest">{{ __('Coût') }}</label>
                                                <input type="number" name="cost" min="0" step="0.01" placeholder="{{ __('Optionnel') }}" class="w-full bg-slate-50 border border-slate-100 rounded-xl p-3 text-[10px] font-black shadow-inner outline-none">
                                            </div>
                                        </div>
                                        <div>
                                            <label class="text-[8px] font-black text-slate-400 uppercase tracking-widest">{{ __('Note') }}</label>
                                            <input type="text" name="notes" maxlength="500" placeholder="{{ __('Camion-citerne, fournisseur…') }}" class="w-full bg-slate-50 border border-slate-100 rounded-xl p-3 text-[10px] font-bold shadow-inner outline-none">
                                        </div>
                                        <button type="submit" class="w-full bg-cyan-600 hover:bg-cyan-500 text-white py-4 rounded-2xl font-black uppercase text-[10px] italic tracking-[0.15em] border-none cursor-pointer transition-all">
                                            {{ __('Enregistrer le ravitaillement') }}
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                        @endcan
                    @endif
                </div>
                @endforeach
            </div>

            {{-- FORMULAIRE SOURCE : Ajouter OU Modifier (selon $editing) --}}
            @php $editing = $editing ?? null; @endphp
            @if($editing ? auth()->user()->can('ressources.M') : auth()->user()->can('ressources.C'))
            <div class="bg-cyan-50 p-8 rounded-[3rem] border border-cyan-200 mb-6">
                <h3 class="text-[10px] font-black text-cyan-600 uppercase tracking-widest mb-6 flex items-center gap-2">
                    <i class="fa-solid fa-{{ $editing ? 'pen-to-square' : 'plus' }}"></i>
                    {{ $editing ? __('Modifier la source') : __("Ajouter une source d'eau") }}
                </h3>
                <form method="POST" action="{{ $editing ? route('utilities.water.sources.update', $editing->id) : route('utilities.water.sources.store') }}" class="space-y-4">
                    @csrf
                    @if($editing) @method('PUT') @endif
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div class="space-y-2">
                            <label class="text-[9px] font-black uppercase text-slate-400 tracking-widest ml-2">{{ __("Nom") }} *</label>
                            <input type="text" name="name" required value="{{ old('name', $editing->name ?? '') }}" placeholder="{{ __('Citerne Bât. A, Forage principal...') }}"
                                class="w-full bg-white border-none rounded-2xl p-4 text-sm font-black shadow-sm outline-none">
                        </div>
                        <div class="space-y-2">
                            <label class="text-[9px] font-black uppercase text-slate-400 tracking-widest ml-2">{{ __("Type") }} *</label>
                            <select name="type" required class="w-full bg-white border-none rounded-2xl p-4 text-xs font-black uppercase shadow-sm outline-none appearance-none">
                                @foreach(['seeg' => __('SEEG (Réseau)'), 'forage' => __('Forage'), 'citerne' => __('Citerne'), 'camion' => __('Camion-citerne')] as $val => $lbl)
                                    <option value="{{ $val }}" {{ old('type', $editing->type ?? 'citerne') === $val ? 'selected' : '' }}>{{ $lbl }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="space-y-2">
                            <label class="text-[9px] font-black uppercase text-slate-400 tracking-widest ml-2">{{ __("Capacité (litres)") }}</label>
                            <input type="number" name="capacity_liters" min="0" value="{{ old('capacity_liters', $editing->capacity_liters ?? '') }}" placeholder="{{ __('Ex: 10000') }}"
                                class="w-full bg-white border-none rounded-2xl p-4 text-sm font-black shadow-sm outline-none">
                        </div>
                    </div>
                    @if($editing)
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 items-center">
                        <div class="space-y-2">
                            <label class="text-[9px] font-black uppercase text-slate-400 tracking-widest ml-2">{{ __("Qualité") }}</label>
                            <select name="quality_status" class="w-full bg-white border-none rounded-2xl p-4 text-xs font-black uppercase shadow-sm outline-none appearance-none">
                                @foreach(['bon' => __('Bon'), 'acceptable' => __('Acceptable'), 'traitement_requis' => __('Traitement requis')] as $val => $lbl)
                                    <option value="{{ $val }}" {{ old('quality_status', $editing->quality_status) === $val ? 'selected' : '' }}>{{ $lbl }}</option>
                                @endforeach
                            </select>
                        </div>
                        <label class="flex items-center gap-3 cursor-pointer ml-2 mt-4">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" {{ old('is_active', $editing->is_active) ? 'checked' : '' }} class="rounded border-slate-200 text-cyan-500 focus:ring-cyan-400">
                            <span class="text-[9px] font-black uppercase text-slate-500 tracking-widest italic">{{ __("Source active") }}</span>
                        </label>
                    </div>
                    @endif
                    <label class="flex items-center gap-3 cursor-pointer ml-2">
                        <input type="hidden" name="is_default" value="0">
                        <input type="checkbox" name="is_default" value="1" {{ old('is_default', $editing->is_default ?? false) ? 'checked' : '' }} class="rounded border-slate-200 text-cyan-500 focus:ring-cyan-400">
                        <span class="text-[9px] font-black uppercase text-slate-500 tracking-widest italic">
                            {{ __("Source par défaut de la ferme") }}
                            <span class="text-slate-400 normal-case font-bold">— {{ __("utilisée pour les bâtiments sans citerne affectée") }}</span>
                        </span>
                    </label>
                    <div class="flex items-center gap-3">
                        <button type="submit" class="bg-cyan-500 text-white px-8 py-4 rounded-2xl font-black text-[10px] uppercase tracking-widest hover:bg-cyan-600 transition-all border-none cursor-pointer shadow-lg">
                            <i class="fa-solid fa-faucet-drip mr-2"></i> {{ $editing ? __('Mettre à jour') : __('Enregistrer') }}
                        </button>
                        @if($editing)
                        <a href="{{ route('utilities.water.sources') }}" class="text-[10px] font-black uppercase italic text-slate-400 hover:text-slate-700 no-underline">{{ __("Annuler") }}</a>
                        @endif
                    </div>
                </form>
            </div>
            @endif

            {{-- RELEVÉ EAU : ajout/qualité (la conso des lots est déjà déduite des pointages) --}}
            @can('ressources.C')
            @php $buildings = $buildings ?? collect(); @endphp
            <div class="bg-white p-8 rounded-[3rem] border border-slate-100 shadow-sm">
                <h3 class="text-[10px] font-black text-cyan-600 uppercase tracking-widest mb-1 flex items-center gap-2">
                    <i class="fa-solid fa-droplet"></i> {{ __("Nouveau relevé eau") }}
                </h3>
                <p class="text-[9px] font-bold text-slate-400 normal-case mb-4">{{ __("Appoint citerne, qualité, coût. La consommation des lots est déjà déduite des pointages journaliers.") }}</p>
                <form method="POST" action="{{ route('utilities.water.readings.store') }}" class="space-y-3" data-prefill-form="water">
                    @csrf
                    <div class="grid grid-cols-2 gap-3">
                        <select name="water_source_id" required data-prefill-source class="bg-white border border-slate-100 rounded-xl p-3 text-[10px] font-black uppercase shadow-sm outline-none">
                            <option value="">{{ __("Source...") }}</option>
                            @foreach($sources as $ws)
                                <option value="{{ $ws->id }}">{{ $ws->name }}</option>
                            @endforeach
                        </select>
                        <input type="date" max="{{ today()->toDateString() }}" name="reading_date" value="{{ now()->toDateString() }}" required class="bg-white border border-slate-100 rounded-xl p-3 text-[10px] font-black shadow-sm outline-none">
                    </div>
                    @if($buildings->count())
                    <select name="building_id" class="w-full bg-white border border-slate-100 rounded-xl p-3 text-[10px] font-black uppercase shadow-sm outline-none">
                        <option value="">{{ __("Bâtiment consommateur (optionnel)") }}</option>
                        @foreach($buildings as $b)
                            <option value="{{ $b->id }}">{{ $b->name }}</option>
                        @endforeach
                    </select>
                    @endif
                    <div class="grid grid-cols-2 gap-3">
                        <input type="number" name="volume_consumed_liters" step="0.1" min="0" required value="0" placeholder="{{ __('Conso (L)') }}" class="bg-white border border-slate-100 rounded-xl p-3 text-[10px] font-black shadow-sm outline-none">
                        <input type="number" name="volume_added_liters" step="0.1" min="0" placeholder="{{ __('Appoint citerne (L)') }}" class="bg-white border border-slate-100 rounded-xl p-3 text-[10px] font-black shadow-sm outline-none">
                    </div>
                    <div class="grid grid-cols-3 gap-3">
                        <input type="number" name="quality_ph" step="0.1" min="0" max="14" placeholder="{{ __('pH') }}" class="bg-white border border-slate-100 rounded-xl p-3 text-[10px] font-black shadow-sm outline-none">
                        <input type="number" name="chlorine_level" step="0.01" min="0" placeholder="{{ __('Chlore mg/L') }}" class="bg-white border border-slate-100 rounded-xl p-3 text-[10px] font-black shadow-sm outline-none">
                        <input type="number" name="cost" step="100" min="0" placeholder="{{ __('Coût') }} {{ currency() }}" class="bg-white border border-slate-100 rounded-xl p-3 text-[10px] font-black shadow-sm outline-none">
                    </div>
                    <button type="submit" class="w-full bg-cyan-500 text-white py-3 rounded-xl font-black text-[9px] uppercase tracking-widest hover:bg-cyan-600 transition-all border-none cursor-pointer">
                        <i class="fa-solid fa-check mr-1"></i> {{ __("Enregistrer le relevé") }}
                    </button>
                </form>
            </div>

            @include('utilities.partials.prefill-script', ['lastData' => ['water' => $lastWater ?? []]])
            @endcan
        </div>
    </div>
</x-app-layout>