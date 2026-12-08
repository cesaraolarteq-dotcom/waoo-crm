{{-- Owner 2026-12-01: searchable staff picker (minimal). Props: $model (wire path), $options (id => label), $placeholder, $extra (value => label, shown last), $label (aria). --}}
@php
    $items = collect($options)->map(function ($text, $id) {
        $busy = null;
        if (str_contains($text, ' · ocupado: ')) [$text, $busy] = explode(' · ocupado: ', $text, 2);
        $state = $busy !== null ? 'busy' : (str_ends_with($text, ' · puede') ? 'yes' : (str_ends_with($text, ' · dijo que no') ? 'no' : 'none'));
        $name = preg_replace('/ · (puede|dijo que no)$/u', '', $text);
        $parts = preg_split('/\s+/u', trim($name));
        $initials = mb_strtoupper(mb_substr($parts[0] ?? '', 0, 1).mb_substr($parts[1] ?? '', 0, 1));
        return ['v' => (string) $id, 'n' => $name, 'i' => $initials, 's' => $state, 'd' => $busy];
    })->values()->all();
    foreach (($extra ?? []) as $v => $t) $items[] = ['v' => (string) $v, 'n' => $t, 'i' => '', 's' => 'extra'];
@endphp
<div class="wsp" wire:key="wsp-{{ $model }}" :class="{ 'is-open': open }" x-data="{
        open: false, q: '', hi: 0, value: $wire.entangle(@js($model)).live,
        items: @js($items), placeholder: @js($placeholder ?? '— Elegir —'),
        get list() { const q = this.q.trim().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); return q === '' ? this.items : this.items.filter(o => o.n.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').includes(q)); },
        get current() { return this.items.find(o => o.v === String(this.value ?? '')) },
        toggle() { this.open = ! this.open; if (this.open) { this.q = ''; this.hi = 0; this.$nextTick(() => this.$refs.q.focus()); } },
        pick(o) { this.value = o ? o.v : null; this.open = false; this.$refs.btn.focus(); },
        get visible() { return (this.q === '' ? [null] : []).concat(this.list) },
        move(d) { const n = this.visible.length || 1; this.hi = (this.hi + d + n) % n; this.$nextTick(() => this.$refs.panel.querySelector('[data-hi]')?.scrollIntoView({ block: 'nearest' })); },
        enter() { if (this.visible.length) this.pick(this.visible[this.hi] ?? null) }
    }" @click.outside="open = false" @keydown.escape.prevent.stop="open = false; $refs.btn.focus()">
    <button type="button" x-ref="btn" class="wsp-btn" :class="{ 'is-open': open, 'is-empty': ! current }" @click="toggle()" @keydown.arrow-down.prevent="if (! open) toggle()"
        aria-haspopup="listbox" :aria-expanded="open" aria-label="{{ $label ?? 'Elegir persona' }}">
        <template x-if="current"><span class="wsp-sel"><span class="wsp-av" :class="'s-' + current.s" x-text="current.i || '–'"></span><span class="wsp-name" x-text="current.n"></span></span></template>
        <template x-if="! current"><span class="wsp-ph" x-text="placeholder"></span></template>
        <svg class="wsp-chev" viewBox="0 0 20 20" aria-hidden="true"><path d="M5 7.5l5 5 5-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
    </button>
    <div class="wsp-panel" x-show="open" x-transition.opacity.scale.origin.top.duration.120ms x-ref="panel" x-cloak role="listbox">
        <div class="wsp-search">
            <svg viewBox="0 0 20 20" aria-hidden="true"><circle cx="9" cy="9" r="5.5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M13.2 13.2L17 17" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
            <input x-ref="q" x-model="q" type="text" placeholder="Buscar…" autocomplete="off" @input="hi = 0"
                @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)" @keydown.enter.prevent="enter()">
        </div>
        <ul class="wsp-list">
            <li x-show="q === ''" class="wsp-opt wsp-clear" :data-hi="hi === 0 ? '' : null" :class="{ 'is-hi': hi === 0 }" @click="pick(null)" @mouseenter="hi = 0" x-text="placeholder"></li>
            <template x-for="(o, k) in list" :key="o.v">
                <li class="wsp-opt" role="option" :aria-selected="current && current.v === o.v" :data-hi="hi === k + (q === '' ? 1 : 0) ? '' : null"
                    :class="{ 'is-hi': hi === k + (q === '' ? 1 : 0), 'is-on': current && current.v === o.v, 'is-extra': o.s === 'extra' }"
                    @click="pick(o)" @mouseenter="hi = k + (q === '' ? 1 : 0)">
                    <span class="wsp-av" :class="'s-' + o.s" x-text="o.i || '–'"></span>
                    <span class="wsp-name"><span x-text="o.n"></span><small class="wsp-detail" x-show="o.d" x-text="o.d"></small></span>
                    <span class="wsp-tag" x-show="o.s === 'yes'">puede</span>
                    <span class="wsp-tag busy" x-show="o.s === 'busy'">ocupado</span>
                    <span class="wsp-tag no" x-show="o.s === 'no'">dijo que no</span>
                </li>
            </template>
            <li x-show="list.length === 0" class="wsp-none">Nadie con ese nombre</li>
        </ul>
    </div>
</div>
