<x-filament-panels::page>
    @php($b = $this->board())
    <div class="wtp-head">
        <div class="wtp-week">
            <button type="button" class="wcal-btn" wire:click="shiftWeek(-1)" aria-label="Fin de semana anterior">←</button>
            <b>{{ $b['range'] }}</b> <span class="wtp-muted">· {{ $b['count'] }} {{ $b['count'] === 1 ? 'fiesta' : 'fiestas' }}</span>
            <button type="button" class="wcal-btn" wire:click="shiftWeek(1)" aria-label="Fin de semana siguiente">→</button>
        </div>
        @if ($b['count'])
            <div class="wtp-actions">
                <button type="button" class="wcal-btn" wire:click="toggleSummary">{{ $showSummary ? 'Volver a armar' : 'Ver resumen' }}</button>
                <button type="button" class="wcal-btn" wire:click="suggest" wire:loading.attr="disabled">Sugerir todo</button>
                <button type="button" class="wcal-btn on" wire:click="saveAll" wire:loading.attr="disabled">Guardar</button>
            </div>
        @endif
    </div>

    @if ($showSummary)
        @php($sumDays = $this->summary())
        @include('filament.pages.partials.weekend-summary', ['days' => $sumDays, 'crew' => $this->weekendStaff($sumDays), 'range' => $b['range'], 'printUrl' => url('/admin/planear-fin-de-semana/imprimir?viernes='.$friday)])
    @else
    @forelse ($b['days'] as $day)
        <h3 class="wtp-day">{{ $day['label'] }} <span class="wtp-avail">Staff: <b>{{ $day['avail']['yes'] }}</b> pueden · {{ $day['avail']['no'] }} no · {{ $day['avail']['none'] }} sin responder</span></h3>
        <div class="wtp-grid">
            @foreach ($day['parties'] as $p)
                <section class="wtp-card" wire:key="party-{{ $p['id'] }}">
                    <header>
                        <div><a href="{{ $p['url'] }}" class="wtp-title">{{ $p['title'] }}</a>
                            <div class="wtp-muted">{{ $p['time'] }}@if ($p['packages'] !== '' && ! str_contains($p['title'], $p['packages'])) · {{ $p['packages'] }}@endif @if ($p['place'] === '')· <span class="wtp-warn">Falta la dirección</span>@endif</div>
                            @if ($p['gaps'])<div class="wtp-missing">Falta: {{ implode(', ', $p['gaps']) }}</div>@endif
                            @if ($p['paint_gap'])<button type="button" class="wtp-rep" wire:click="setNoFacePaint({{ $p['id'] }}, true)">Esta fiesta no lleva pintacaritas</button>@endif
                            @if ($p['no_face_paint'])<div class="wtp-note">Sin pintacaritas · <button type="button" class="wtp-rep" wire:click="setNoFacePaint({{ $p['id'] }}, false)">Deshacer</button></div>@endif</div>
                        <span @class(['wtp-chip', 'ok' => $p['missing'] === 0])>{{ $p['missing'] === 0 ? 'Completo' : 'Faltan '.$p['missing'] }}</span>
                    </header>
                    @if ($clash = $clashes[$p['id']] ?? null)
                        <div class="wtp-clash" role="alert"><b>No se ha guardado. {{ $clash['can'] ? 'Choques:' : 'Problema:' }}</b>
                            <ul>@foreach ($clash['issues'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
                            @if ($clash['can'])<div class="wtp-clash-actions"><button type="button" class="wcal-btn on" wire:click="saveOverride({{ $p['id'] }})" wire:loading.attr="disabled">Seguir adelante</button></div>@endif</div>
                    @endif
                    @foreach ($p['seats'] as $s)
                        <div class="wtp-seat"><span>{{ $s['label'] }}</span>
                            @include('filament.pages.partials.staff-picker', ['model' => "picks.{$p['id']}.people.{$s['key']}", 'options' => $s['options'], 'label' => $s['label'],
                                'extra' => ['none' => 'Nadie (va sin '.mb_strtolower(preg_replace('/\s*\d+$/', '', $s['label'])).')']])
                            @if ($s['status'])<span class="wtp-ans {{ $s['status'][0] }}">{{ $s['status'][1] }}@if ($s['status'][0] === 'bad') <button type="button" class="wtp-rep" wire:click="replace({{ $p['id'] }}, '{{ $s['key'] }}')">Reemplazar</button>@endif</span>@endif
                            @if (($w = $why[$p['id']][$s['key']] ?? null) && ($picks[$p['id']]['people'][$s['key']] ?? null))<span class="wtp-why">{{ $w }}</span>@endif
                            @if ($s['added'] ?? false)<button type="button" class="wtp-rep" wire:click="removeSeat({{ $p['id'] }}, '{{ $s['key'] }}')">Quitar puesto</button>@endif
                        </div>
                    @endforeach
                    @foreach ($p['costumes'] as $c)
                        <div class="wtp-seat wtp-costume"><span>{{ $c['label'] }}</span>
                            <select wire:model.live="picks.{{ $p['id'] }}.costumes.{{ $c['key'] }}.unit_id" aria-label="Traje de {{ $c['label'] }}">
                                <option value="">Traje…</option>
                                @foreach ($c['units'] as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                            </select>
                            @include('filament.pages.partials.staff-picker', ['model' => "picks.{$p['id']}.costumes.{$c['key']}.wearer_id", 'options' => $c['wearers'], 'placeholder' => 'Quién lo usa…', 'label' => 'Quién usa '.$c['label']])
                            @if (($w = $why[$p['id']][$c['key']] ?? null) && ($picks[$p['id']]['costumes'][$c['key']]['wearer_id'] ?? null))<span class="wtp-why">{{ $w }}</span>@endif
                            @if ($c['status'])<span class="wtp-ans {{ $c['status'][0] }}">{{ $c['status'][1] }}@if ($c['status'][0] === 'bad') <button type="button" class="wtp-rep" wire:click="replace({{ $p['id'] }}, '{{ $c['key'] }}', true)">Reemplazar</button>@endif</span>@endif
                        </div>
                    @endforeach
                    <div class="wtp-seat wtp-add"><span>Agregar persona</span>
                        <select wire:model="addSkill.{{ $p['id'] }}">@foreach (\App\Filament\Pages\WeekendPlan::ADDABLE as $k => $name)<option value="{{ $k }}">{{ $name }}</option>@endforeach</select>
                        <button type="button" class="wtp-rep" wire:click="addSeat({{ $p['id'] }})">+ Agregar</button>
                    </div>
                    <label class="wtp-seat wtp-driver"><span>Conductor</span>
                        <select wire:model.live="picks.{{ $p['id'] }}.driver">
                            <option value="">{{ $p['auto_driver'] ? $p['auto_driver'].' (automático)' : ($p['drivers'] ? '— Elegir —' : ($p['team_empty'] ? 'Se elige al armar el equipo' : 'Nadie del equipo maneja')) }}</option>
                            @foreach ($p['drivers'] as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                            @if ($p['team_non_drivers'])<optgroup label="Del equipo · no suele manejar">@foreach ($p['team_non_drivers'] as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</optgroup>@endif
                            @if ($p['other_drivers'])<optgroup label="Fuera del equipo">@foreach ($p['other_drivers'] as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</optgroup>@endif
                            <option value="external">Conductor externo</option>
                        </select>
                    </label>
                </section>
            @endforeach
        </div>
    @empty
        <div class="wtp-empty">No hay fiestas confirmadas esta semana.@if ($next = $this->nextWeekWithParties()) <button type="button" class="wcal-btn" wire:click="shiftWeek({{ $next['weeks'] }})">Ir a la próxima: {{ $next['label'] }}</button>@endif</div>
    @endforelse
    @endif
    @if ($asking && $clashes)
        @php($can = collect($clashes)->where('can', true)->count())
        <div class="wtp-ask" role="dialog" aria-modal="true" aria-labelledby="wtp-ask-t" x-data x-init="$nextTick(() => $refs.edit.focus())" @keydown.escape.window="$wire.keepEditing()">
            <div class="wtp-ask-box">
                <h3 id="wtp-ask-t">{{ $can ? '¿Seguir adelante o hacer cambios?' : 'Hay algo por corregir' }}</h3>
                <p class="wtp-muted">{{ count($clashes) === 1 ? 'Esta fiesta todavía no se ha guardado:' : 'Estas '.count($clashes).' fiestas todavía no se han guardado:' }}</p>
                <div class="wtp-ask-list">
                    @foreach ($clashes as $id => $c)
                        <section wire:key="ask-{{ $id }}"><b>{{ $c['title'] }}</b>
                            <ul>@foreach ($c['issues'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
                            @if ($c['can'] && count($clashes) > 1)<button type="button" class="wtp-rep" wire:click="saveOverride({{ $id }})" wire:loading.attr="disabled">Seguir adelante solo con esta</button>@endif
                        </section>
                    @endforeach
                </div>
                <div class="wtp-ask-foot">
                    <button type="button" class="wcal-btn" x-ref="edit" wire:click="keepEditing">Hacer cambios</button>
                    @if ($can)<button type="button" class="wcal-btn on" wire:click="saveOverrideAll" wire:loading.attr="disabled">{{ $can > 1 ? 'Seguir adelante con todas' : 'Seguir adelante' }}</button>@endif
                </div>
            </div>
        </div>
    @endif
</x-filament-panels::page>
