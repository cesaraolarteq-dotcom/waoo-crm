{{-- Owner 2026-12-01 (v2): «Resumen del fin de semana» — one card per party, team by person; per day costume routes and staff. Printable. --}}
<div class="ws2">
    <div class="ws2-head">
        <div><h2>Resumen del fin de semana</h2><p>{{ $range }} · lo que está guardado</p></div>
        <a class="wcal-btn" href="{{ $printUrl }}" target="_blank" rel="noopener">Imprimir (A4)</a>
    </div>
    @if ($crew)
        <section class="ws2-crew">
            <h3>Quién trabaja este fin de semana <span>{{ count($crew) }} personas</span></h3>
            <div class="ws2-crew-grid">
                @foreach ($crew as $w)
                    <div class="ws2-crew-row"><b>{{ $w['who'] }}</b>
                        <div class="ws2-crew-days">@foreach ($w['days'] as $x)<span>{{ $x['day'] }} · {{ $x['first'] }}@if ($x['count'] > 1) <em>×{{ $x['count'] }}</em>@endif</span>@endforeach</div>
                        <strong>{{ $w['total'] }} {{ $w['total'] === 1 ? 'fiesta' : 'fiestas' }}</strong></div>
                @endforeach
            </div>
        </section>
    @endif
    @forelse ($days as $d)
        <section class="ws2-day">
            <header class="ws2-dayhead">
                <h3>{{ $d['label'] }}</h3>
                <span>{{ count($d['parties']) }} {{ count($d['parties']) === 1 ? 'fiesta' : 'fiestas' }} · {{ count($d['staff']) }} {{ count($d['staff']) === 1 ? 'persona' : 'personas' }} · {{ count($d['units']) }} {{ count($d['units']) === 1 ? 'traje' : 'trajes' }}</span>
                @if ($d['ready'])<span class="ws2-ok">Todo listo</span>@endif
            </header>
            <div class="ws2-cols">
                <div class="ws2-parties">
                    @foreach ($d['parties'] as $p)
                        <article @class(['ws2-card', 'has-missing' => $p['missing']])>
                            <div class="ws2-time">
                                <b>{{ $p['start_hm'] }}<i>{{ $p['start_ap'] }}</i></b><span>a {{ $p['end'] }}</span>
                                @if ($p['arrive'])<em>Llegar<br>{{ $p['arrive'] }}</em>@endif
                            </div>
                            <div class="ws2-body">
                                <a class="ws2-client" href="{{ $p['url'] }}">{{ $p['client'] }}</a>
                                <div class="ws2-pkg">{{ $p['package'] ?: $p['title'] }}@if ($p['characters']) · {{ $p['characters'] }}@endif</div>
                                <div class="ws2-contact">
                                    @if ($p['phone'])<a class="ws2-addr" href="{{ $p['tel'] }}">{{ $p['phone'] }}</a>@endif
                                    @if ($p['address'])<a class="ws2-addr" href="{{ $p['maps'] }}" target="_blank" rel="noopener">{{ $p['address'] }}</a>@endif
                                </div>
                                <ul class="ws2-team">
                                    @foreach ($p['people'] as $m)
                                        <li><span class="ws2-av">{{ $m['initials'] }}</span>
                                            <div><b>{{ $m['name'] }}</b>
                                                <div class="ws2-roles">@foreach ($m['roles'] as $r)<span @class(['ws2-role', 'is-char' => $r['character']])>{{ $r['label'] }}@if ($r['unit'])<small>{{ $r['unit'] }}</small>@endif</span>@endforeach</div></div>
                                            @if ($m['drives'])<span class="ws2-drive" title="Maneja">Maneja</span>@endif
                                        </li>
                                    @endforeach
                                    @if ($p['driver'] === 'Conductor externo')<li><span class="ws2-av">–</span><div><b>Conductor externo</b></div><span class="ws2-drive">Maneja</span></li>@endif
                                </ul>
                                @if ($p['missing'])<div class="ws2-missing">Falta: {{ implode(', ', $p['missing']) }}</div>@endif
                            </div>
                        </article>
                    @endforeach
                </div>
                <aside class="ws2-side">
                    <div class="ws2-box">
                        <h4>Trajes del día</h4>
                        @forelse ($d['units'] as $u)
                            <label class="ws2-unit"><input type="checkbox">
                                <div><b>{{ $u['unit'] }}</b>
                                    <ol>@foreach ($u['stops'] as $s)<li><span>{{ $s['time'] }}</span>{{ $s['who'] }} <small>· {{ $s['client'] }}</small></li>@endforeach</ol>
                                </div>
                            </label>
                        @empty
                            <p class="ws2-muted">Ningún traje elegido.</p>
                        @endforelse
                    </div>
                </aside>
            </div>
        </section>
    @empty
        <p class="wtp-empty">No hay fiestas esta semana.</p>
    @endforelse
</div>
