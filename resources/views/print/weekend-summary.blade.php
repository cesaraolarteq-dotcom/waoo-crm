<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Resumen del fin de semana · {{ $range }}</title>
<style>
/* Owner 2026-12-01: A4 print document. Light, compact, nothing split across pages. */
@page { size: A4; margin: 12mm 12mm 14mm; @bottom-right { content: "Página " counter(page) " de " counter(pages); font: 8pt system-ui, sans-serif; color: #888; } }
* { box-sizing: border-box; }
html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
body { margin: 0; font: 9.5pt/1.35 "Helvetica Neue", Helvetica, Arial, sans-serif; color: #111; background: #e9eaf0; }
.sheet { width: 210mm; min-height: 297mm; margin: 12px auto; background: #fff; padding: 12mm; box-shadow: 0 2px 12px rgba(0,0,0,.12); }
.bar { display: flex; justify-content: space-between; align-items: center; width: 210mm; margin: 12px auto 0; font: 13px system-ui; }
.bar button { font: 600 13px system-ui; padding: 8px 16px; border-radius: 8px; border: 0; background: #0E1B52; color: #fff; cursor: pointer; }
header.doc { display: flex; justify-content: space-between; align-items: flex-end; border-bottom: 2pt solid #0E1B52; padding-bottom: 6pt; margin-bottom: 10pt; }
header.doc h1 { font-size: 16pt; margin: 0; color: #0E1B52; letter-spacing: -.01em; }
header.doc .meta { text-align: right; font-size: 8.5pt; color: #555; }
h2.day { font-size: 12pt; margin: 14pt 0 6pt; color: #0E1B52; display: flex; gap: 8pt; align-items: baseline; break-after: avoid; }
h2.day small { font-size: 8.5pt; font-weight: 400; color: #666; }
h3.sec { font-size: 8pt; text-transform: uppercase; letter-spacing: .08em; color: #666; margin: 10pt 0 4pt; break-after: avoid; }
table { width: 100%; border-collapse: collapse; }
.crew td { padding: 2.5pt 4pt; border-bottom: .5pt solid #ddd; vertical-align: top; }
.crew td.n { font-weight: 700; width: 34%; } .crew td.t { text-align: right; width: 12%; color: #444; white-space: nowrap; }
.party { border: .75pt solid #bbb; border-radius: 5pt; margin: 0 0 7pt; break-inside: avoid; page-break-inside: avoid; display: grid; grid-template-columns: 24mm 1fr; overflow: hidden; }
.party.miss { border-color: #c0392b; }
.when { background: #f2f3f8; padding: 5pt 6pt; border-right: .75pt solid #ddd; }
.when b { display: block; font-size: 13pt; color: #0E1B52; white-space: nowrap; }
.when span { display: block; font-size: 8pt; color: #555; }
.when em { display: block; margin-top: 4pt; font-style: normal; font-weight: 700; font-size: 8pt; color: #0E1B52; white-space: nowrap; }
.what { padding: 5pt 7pt; }
.what .c { font-weight: 700; font-size: 10.5pt; }
.what .p { color: #444; font-size: 8.5pt; }
.what .a { font-size: 8.5pt; margin-top: 1pt; }
.team { margin-top: 4pt; width: 100%; }
.team td { padding: 1.5pt 4pt 1.5pt 0; border-top: .5pt solid #eee; vertical-align: top; font-size: 9pt; }
.team td.n { font-weight: 700; width: 32%; white-space: nowrap; }
.team .drive { font-size: 7.5pt; font-weight: 700; border: .5pt solid #0B6B8A; color: #0B6B8A; border-radius: 6pt; padding: 0 4pt; margin-left: 3pt; }
.team .ch { font-weight: 700; }
.missing { margin-top: 4pt; color: #c0392b; font-weight: 700; font-size: 8.5pt; }
.units td { padding: 2.5pt 4pt; border-bottom: .5pt solid #ddd; vertical-align: top; font-size: 9pt; }
.units td.box { width: 5mm; } .units td.box span { display: inline-block; width: 3.2mm; height: 3.2mm; border: .75pt solid #333; border-radius: 1pt; }
.units td.u { font-weight: 700; width: 38%; }
.day-block { break-before: page; } .day-block:first-of-type { break-before: auto; }
@media print { body { background: #fff; } .sheet { width: auto; min-height: 0; margin: 0; padding: 0; box-shadow: none; } .bar { display: none; } }
</style>
</head>
<body>
<div class="bar"><span>Vista previa en tamaño A4 · cada día empieza en hoja nueva</span><button onclick="window.print()">Imprimir</button></div>
<main class="sheet">
    <header class="doc">
        <div><h1>Resumen del fin de semana</h1><div style="font-size:9pt;color:#444">Waoo Party · {{ $range }}</div></div>
        <div class="meta">Impreso {{ $printed }}<br>{{ collect($days)->sum(fn ($d) => count($d['parties'])) }} fiestas · {{ count($crew) }} personas</div>
    </header>

    @if ($crew)
        <h3 class="sec">Quién trabaja</h3>
        <table class="crew">
            @foreach ($crew as $w)
                <tr><td class="n">{{ $w['who'] }}</td><td>@foreach ($w['days'] as $x){{ $x['day'] }} · {{ $x['first'] }}@if ($x['count'] > 1) (×{{ $x['count'] }})@endif @if (! $loop->last) &nbsp;|&nbsp; @endif @endforeach</td><td class="t">{{ $w['total'] }} {{ $w['total'] === 1 ? 'fiesta' : 'fiestas' }}</td></tr>
            @endforeach
        </table>
    @endif

    @foreach ($days as $d)
        <section class="day-block">
            <h2 class="day">{{ $d['label'] }} <small>{{ count($d['parties']) }} {{ count($d['parties']) === 1 ? 'fiesta' : 'fiestas' }} · {{ count($d['staff']) }} {{ count($d['staff']) === 1 ? 'persona' : 'personas' }}@if ($d['ready']) · todo listo @endif</small></h2>
            @foreach ($d['parties'] as $p)
                <div @class(['party', 'miss' => $p['missing']])>
                    <div class="when"><b>{{ $p['start'] }}</b><span>a {{ $p['end'] }}</span>@if ($p['arrive'])<em>Llegar {{ $p['arrive'] }}</em>@endif</div>
                    <div class="what">
                        <div class="c">{{ $p['client'] }}</div>
                        <div class="p">{{ $p['package'] ?: $p['title'] }}@if ($p['characters']) · {{ $p['characters'] }}@endif</div>
                        <div class="a">@if ($p['phone'])<b>{{ $p['phone'] }}</b>@if ($p['address']) &nbsp;·&nbsp; @endif @endif{{ $p['address'] }}</div>
                        @if ($p['people'] || $p['driver'] === 'Conductor externo')
                            <table class="team">
                                @foreach ($p['people'] as $m)
                                    <tr><td class="n">{{ $m['name'] }}@if ($m['drives'])<span class="drive">maneja</span>@endif</td>
                                        <td>@foreach ($m['roles'] as $r)@if ($r['character'])<span class="ch">{{ $r['label'] }}</span>@if ($r['unit']) ({{ $r['unit'] }})@endif @else{{ $r['label'] }}@endif @if (! $loop->last) · @endif @endforeach</td></tr>
                                @endforeach
                                @if ($p['driver'] === 'Conductor externo')<tr><td class="n">Conductor externo<span class="drive">maneja</span></td><td></td></tr>@endif
                            </table>
                        @endif
                        @if ($p['missing'])<div class="missing">Falta: {{ implode(', ', $p['missing']) }}</div>@endif
                    </div>
                </div>
            @endforeach
            @if ($d['units'])
                <h3 class="sec">Trajes del día</h3>
                <table class="units">
                    @foreach ($d['units'] as $u)
                        <tr><td class="box"><span></span></td><td class="u">{{ $u['unit'] }}</td>
                            <td>@foreach ($u['stops'] as $s){{ $s['time'] }} {{ $s['who'] }} ({{ $s['client'] }})@if (! $loop->last) → @endif @endforeach</td></tr>
                    @endforeach
                </table>
            @endif
        </section>
    @endforeach
</main>
</body>
</html>
