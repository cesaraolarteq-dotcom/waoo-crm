@php
    $isDrafts = $status === 'drafts';
    $rows = $isDrafts ? [] : $this->rows();
    $drafts = $this->drafts();
    $counts = $this->counts();
    $demand = ['full' => 'Fecha casi llena', 'filling' => 'Fecha muy pedida'];
    $types = \App\Filament\Pages\Leads::STATUS;
    $sources = $this->sourceSummary();
@endphp
<x-filament-panels::page>
    <div class="wmoney">
        <div class="wmoney-states" role="tablist" aria-label="Filtrar por estado">
            @foreach (['new' => 'Nuevos', 'contacted' => 'Contactados', 'quoted' => 'Cotizados', 'booked' => 'Reservados', 'lost' => 'Perdidos', 'all' => 'Todos', 'drafts' => 'Sin terminar'] as $k => $label)
                <button type="button" role="tab" aria-selected="{{ $status === $k ? 'true' : 'false' }}" wire:click="$set('status', '{{ $k }}')" class="wlead-tab {{ $status === $k ? 'on' : '' }}">
                    {{ $label }}@if ($k === 'drafts' && count($drafts)) <b>{{ count($drafts) }}</b>@elseif ($k !== 'all' && $k !== 'drafts' && ($counts[$k] ?? 0)) <b>{{ $counts[$k] }}</b>@endif
                </button>
            @endforeach
        </div>
        @if ($sources)
            <p class="wmoney-p wlead-sources"><b>Este mes llegaron por:</b>
                @foreach ($sources as $s)
                    <span>{{ $s['label'] }} {{ $s['leads'] }}{{ $s['booked'] ? ' ('.$s['booked'].' '.($s['booked'] === 1 ? 'reservó' : 'reservaron').')' : '' }}{{ $loop->last ? '' : ' ·' }}</span>
                @endforeach
            </p>
        @endif
        @if ($isDrafts)
            {{-- Owner 2026-11-26: people who typed name + phone in the quote form and left without sending it. --}}
            <p class="wmoney-p">Escribieron su nombre y teléfono en el formulario y se fueron sin enviarlo. Escríbeles una vez por WhatsApp. Si después envían la solicitud completa, desaparecen de aquí solos. Se borran a los 60 días.</p>
            @forelse ($drafts as $d)
                @php $f = $d->fields; $pkg = $f['package'] ?? null; $ch = $f['attribution']['channel'] ?? null; @endphp
                <x-filament::section>
                    <div class="wlead">
                        <div class="wlead-head">
                            <div><b class="wlead-name">{{ $d->name }}</b> <span class="wlead-st st-new">Sin terminar</span></div>
                            <small>{{ \Carbon\Carbon::parse($d->updated_at)->timezone('America/Chicago')->locale('es')->diffForHumans() }}</small>
                        </div>
                        <p class="wmoney-p">
                            ({{ substr($d->phone_digits, 0, 3) }}) {{ substr($d->phone_digits, 3, 3) }}-{{ substr($d->phone_digits, 6) }}@if ($d->email) · {{ $d->email }}@endif
                            @if (! empty($f['event_date'])) · fiesta {{ \Carbon\Carbon::parse($f['event_date'])->locale('es')->translatedFormat('j M Y') }}@endif
                            @if (! empty($f['zip'])) · ZIP {{ $f['zip'] }}@endif
                            @if ($pkg) · {{ $pkg }}@endif
                            · {{ ($f['locale'] ?? 'en') === 'es' ? 'Español' : 'Inglés' }}
                            @if ($ch) · llegó por {{ \App\Services\Leads\LeadSource::LABELS[$ch] ?? $ch }}@endif
                        </p>
                        <div class="wmoney-actions">
                            <a class="wcal-btn on" href="https://wa.me/1{{ $d->phone_digits }}" target="_blank" rel="noopener">Escribir por WhatsApp</a>
                            <button type="button" class="wcal-btn" wire:click="dismissDraft({{ $d->id }})">Ya lo atendí</button>
                        </div>
                    </div>
                </x-filament::section>
            @empty
                <x-filament::section><p class="wmoney-p">No hay solicitudes sin terminar.</p></x-filament::section>
            @endforelse
        @else
        @forelse ($rows as $r)
            <x-filament::section>
                <div class="wlead">
                    <div class="wlead-head">
                        <div><b class="wlead-name">{{ $r->name }}</b> <span class="wlead-st st-{{ $r->status }}">{{ $types[$r->status] ?? $r->status }}{{ $r->lost_reason ? ' · '.(\App\Models\LeadLossReason::LABELS[$r->lost_reason] ?? '') : '' }}</span>
                            @if (isset($demand[$r->demand]))<span class="wlead-st st-hot">{{ $demand[$r->demand] }}</span>@endif</div>
                        <small>Llegó {{ $r->received }}</small>
                    </div>
                    <dl class="wlead-dl">
                        <div><dt>Fecha</dt><dd>{{ $r->date ? \Carbon\CarbonImmutable::parse($r->date)->locale('es')->translatedFormat('D j M Y') : '—' }}{{ $r->time ? ' · '.$r->time : '' }}</dd></div>
                        <div><dt>ZIP</dt><dd>{{ $r->zip }}</dd></div>
                        <div><dt>Paquete (web)</dt><dd>{{ $r->package ?: '—' }}</dd></div>
                        <div><dt>Tipo</dt><dd>{{ $r->type ?: '—' }}</dd></div>
                        <div><dt>Contacto</dt><dd>{{ $r->phone }} · {{ $r->email }}</dd></div>
                        @if ($r->source)<div><dt>Llegó por</dt><dd>{{ $r->source }}</dd></div>@endif
                        @if ($r->travel)<div><dt>Transporte que vio</dt><dd>{{ $r->travel }} <small>(solo informativo)</small></dd></div>@endif
                    </dl>
                    @if ($r->message)<p class="wlead-msg">“{{ $r->message }}”</p>@endif
                    @if ($r->hints)<p class="wmoney-warn">Puede ser un cliente registrado: @foreach ($r->hints as $h){{ $h['name'] }} (mismo {{ implode(' y ', array_map(fn ($m) => $m === 'email' ? 'correo' : 'teléfono', $h['matched_by'])) }})@if (! $loop->last), @endif @endforeach. Revísalo al convertir.</p>@endif
                    @if ($r->note)<p class="wmoney-p"><b>Nota:</b> {{ $r->note }}</p>@endif
                    <div class="wlead-actions">
                        @if ($r->status === 'booked' && $r->event_id)
                            <a class="wcal-btn" href="{{ \App\Filament\Resources\Events\EventResource::getUrl('view', ['record' => $r->event_id]) }}">Ver la reserva</a>
                        @elseif (in_array($r->status, ['new', 'contacted', 'quoted'], true))
                            <a class="wcal-btn on" href="{{ \App\Filament\Pages\QuickBooking::getUrl(['lead' => $r->id]) }}">Convertir en reserva rápida</a>
                            @if (\App\Filament\Support\QuoteForm::enabled() && \App\Filament\Resources\Events\EventResource::canCreate())
                                <a class="wcal-btn" href="{{ \App\Filament\Resources\Events\EventResource::getUrl('create', ['lead' => $r->id]) }}">Crear cotización</a>
                            @endif
                        @endif
                        @if (in_array($r->status, ['new', 'contacted', 'quoted', 'lost'], true) && ! $r->event_id){{ ($this->bookedAction)(['id' => $r->id]) }}@endif
                        @if ($r->status === 'new'){{ ($this->contactedAction)(['id' => $r->id]) }}@endif
                        {{ ($this->updateAction)(['id' => $r->id]) }}
                    </div>
                </div>
            </x-filament::section>
        @empty
            <x-filament::section><p class="wmoney-p">No hay prospectos en este estado. Aquí llegan las solicitudes de cotización de la página web; los de WhatsApp se reservan directo con «Reserva rápida».</p></x-filament::section>
        @endforelse
        @endif
        @if (! $isDrafts && ($this->pageInfo['last'] ?? 1) > 1)
            <nav class="wlead-pages" aria-label="Páginas de prospectos">
                <button type="button" class="wcal-btn" wire:click="goToPage({{ $this->pageInfo['current'] - 1 }})" @disabled($this->pageInfo['current'] <= 1)>← Anteriores</button>
                <span>{{ $this->pageInfo['from'] }}–{{ $this->pageInfo['to'] }} de {{ $this->pageInfo['total'] }} · página {{ $this->pageInfo['current'] }} de {{ $this->pageInfo['last'] }}</span>
                <button type="button" class="wcal-btn" wire:click="goToPage({{ $this->pageInfo['current'] + 1 }})" @disabled($this->pageInfo['current'] >= $this->pageInfo['last'])>Siguientes →</button>
            </nav>
        @endif
    </div>
</x-filament-panels::page>
