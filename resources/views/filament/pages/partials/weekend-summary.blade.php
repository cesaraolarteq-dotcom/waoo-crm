{{-- Owner 2026-12-01: «Resumen del fin de semana» from the saved teams; printable. --}}
<div class="wsum">
    <div class="wsum-head">
        <div><h2>Resumen del fin de semana</h2><p class="wtp-muted">{{ $range }} · lo que está guardado</p></div>
        <button type="button" class="wcal-btn" onclick="window.print()">Imprimir</button>
    </div>
    @forelse ($days as $d)
        <section class="wsum-day">
            <h3>{{ $d['label'] }} <span class="wtp-muted">· {{ count($d['parties']) }} {{ count($d['parties']) === 1 ? 'fiesta' : 'fiestas' }} · {{ count($d['people']) }} personas</span></h3>
            <div class="wsum-cols">
                <div class="wsum-parties">
                    @foreach ($d['parties'] as $p)
                        <article class="wsum-party">
                            <header><b>{{ $p['time'] }}</b> · {{ $p['title'] }}</header>
                            @if ($p['place'] !== '')<div class="wtp-muted">{{ $p['place'] }}</div>@endif
                            <ul>
                                @foreach ($p['team'] as $t)<li><span>{{ $t['role'] }}</span>{{ $t['who'] }}</li>@endforeach
                                @foreach ($p['chars'] as $c)<li><span>{{ $c['character'] }}</span>{{ $c['who'] ?? '—' }}@if ($c['unit']) <em>· {{ $c['unit'] }}</em>@endif</li>@endforeach
                                <li><span>Conductor</span>{{ $p['driver'] ?? '—' }}</li>
                            </ul>
                            @if ($p['missing'])<div class="wsum-warn">Falta: {{ implode(', ', $p['missing']) }}</div>@endif
                        </article>
                    @endforeach
                </div>
                <aside>
                    <div class="wsum-box">
                        <h4>Trajes para sacar</h4>
                        @forelse ($d['costumes'] as $c)
                            <div class="wsum-row"><input type="checkbox" aria-label="Listo {{ $c['unit'] }}"><div><b>{{ $c['unit'] }}</b><div class="wtp-muted">{{ $c['time'] }} · {{ $c['party'] }}@if ($c['who']) · {{ $c['who'] }}@endif</div></div></div>
                        @empty
                            <p class="wtp-muted">Ningún traje elegido todavía.</p>
                        @endforelse
                    </div>
                    <div class="wsum-box">
                        <h4>Quién trabaja</h4>
                        @foreach ($d['people'] as $w)
                            <div class="wsum-row"><div><b>{{ $w['who'] }}</b> <span class="wtp-muted">· {{ $w['count'] }} {{ $w['count'] === 1 ? 'fiesta' : 'fiestas' }} · desde {{ $w['first'] }}</span></div></div>
                        @endforeach
                    </div>
                </aside>
            </div>
        </section>
    @empty
        <p class="wtp-empty">No hay fiestas esta semana.</p>
    @endforelse
</div>
