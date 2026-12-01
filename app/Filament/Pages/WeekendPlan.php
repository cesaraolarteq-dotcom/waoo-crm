<?php

namespace App\Filament\Pages;

use App\Exceptions\RecordWriteRejected;
use App\Filament\Support\Labels;
use App\Models\{Event, Resource};
use App\Services\MatchEventResources;
use App\Services\Team\{AssignEventTeam, SuggestWeekendTeams, TeamSlots};
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

// Owner 2026-11-02: plan the whole weekend's teams at once (Tue–Wed), seats from each package, "Sugerir todo", one save.
// 2026-11-03: the whole week, what each person answered on Monday, who confirmed, and "Reemplazar" for who can't.
class WeekendPlan extends Page
{
    protected static ?string $slug = 'planear-fin-de-semana';
    protected static ?string $title = 'Planear el fin de semana';
    protected static bool $shouldRegisterNavigation = false; // reached through the Agenda tabs
    protected string $view = 'filament.pages.weekend-plan';

    /** Friday (Houston) of the weekend on screen. */
    public string $friday = '';
    /** event_id => ['people' => [seat => id|null], 'costumes' => [seat => ['unit_id','wearer_id']], 'driver' => id|'external'|null] */
    public array $picks = [];
    #[Locked] public array $versions = [];
    #[Locked] public array $keys = [];

    public function mount(): void
    {
        $now = CarbonImmutable::now('America/Chicago');
        // From a party's "Equipo" tab: open the weekend of that party.
        if ($party = Event::find((int) request()->query('fiesta'))) $now = CarbonImmutable::instance($party->starts_at)->setTimezone('America/Chicago');
        $this->friday = ($now->isFriday() || $now->isWeekend() ? $now->startOfWeek(CarbonImmutable::MONDAY)->addDays(4) : $now->next(CarbonImmutable::FRIDAY))->toDateString();
        $this->load();
    }

    public function shiftWeek(int $weeks): void
    {
        $this->friday = CarbonImmutable::parse($this->friday)->addWeeks($weeks)->toDateString();
        $this->load();
    }

    /** @return \Illuminate\Support\Collection<int, Event> confirmed parties Mon–Sun of the Houston week on screen */
    public function events()
    {
        // Owner 2026-11-03: the whole week (Mon–Sun) so a party on a weekday is planned here too; past ones drop off.
        $from = CarbonImmutable::parse($this->friday, 'America/Chicago')->subDays(4)->startOfDay();
        // Calculate both boundaries locally: a Houston week may span 167 or 169 elapsed hours at a DST transition.
        return Event::where('status', 'capacity_reserved')->where('starts_at', '>=', $from->utc())->where('starts_at', '<', $from->addWeek()->utc())
            ->where('ends_at', '>', now())->orderBy('starts_at')->with('services')->get();
    }

    private function load(): void
    {
        $this->picks = []; $this->versions = []; $this->keys = []; $this->why = [];
        foreach ($this->events() as $e) {
            $c = TeamSlots::current($e);
            $need = TeamSlots::for($e);
            // Audit 2026-11-04: with no team saved yet, a costume already reserved for this party (at confirm) fills its seat.
            $reserved = Resource::where('kind', 'costume')->whereIn('id', \App\Models\ResourceReservation::where('event_id', $e->id)->pluck('resource_id'))->orderBy('name')->get();
            $taken = collect($c['costumes'])->pluck('unit_id')->filter()->map(fn ($id) => (int) $id)->all();
            $reserved = $reserved->whereNotIn('id', $taken)->values();
            $missing = array_values(array_filter($need['costumes'], fn ($s) => empty($c['costumes'][$s['key']]['unit_id'])));
            $characters = \App\Models\Character::whereIn('id', array_column($missing, 'character_id'))->get()->keyBy('id');
            // Match all missing seats together: a generic seat must not take the only unit of a specific wardrobe.
            $assignment = app(\App\Services\MatchEventResources::class)->partial($missing, $reserved->all(),
                fn ($slot, $unit) => \App\Services\CostumeOutfits::fits($slot, $unit, $characters, []));
            $defaults = [];
            foreach ($assignment as $unitIndex => $slotIndex) $defaults[$missing[$slotIndex]['key']] = $reserved[$unitIndex]->id;
            $this->picks[$e->id] = ['people' => collect($need['people'])->mapWithKeys(fn ($s) => [$s['key'] => $c['people'][$s['key']] ?? null])->all(),
                'costumes' => collect($need['costumes'])->mapWithKeys(function ($s) use ($c, $defaults) {
                    // Owner 2026-12-01: the CRM never picks a costume by itself; only a saved choice is shown.
                    $unit = $c['costumes'][$s['key']]['unit_id'] ?? null;
                    return [$s['key'] => ['unit_id' => $unit, 'wearer_id' => $c['costumes'][$s['key']]['wearer_id'] ?? null]];
                })->all(),
                'driver' => $c['driver']];
            $this->versions[$e->id] = $c['version'];
            $this->keys[$e->id] = (string) Str::uuid();
        }
    }

    public function suggest(): void
    {
        $s = app(SuggestWeekendTeams::class)->execute($this->events()->all());
        foreach ($s as $id => $team) {
            if (! isset($this->picks[$id])) continue;
            foreach ($team['people'] as $seat => $person) if (array_key_exists($seat, $this->picks[$id]['people']) && $this->picks[$id]['people'][$seat] !== 'none') $this->picks[$id]['people'][$seat] = $person;
            foreach ($team['costumes'] as $seat => $c) if (array_key_exists($seat, $this->picks[$id]['costumes'])) $this->picks[$id]['costumes'][$seat] = $c;
            $this->picks[$id]['driver'] = $team['driver'] ?? null;
            $this->why[$id] = $team['why'] ?? [];
        }
        Notification::make()->success()->title('Sugerencia lista')->body('Revisa y cambia lo que quieras. Nada se guarda hasta que toques «Guardar».')->send();
    }

    /** Owner 2026-12-01: party id => the precise clash the CRM found when saving; the owner may authorize it. */
    #[Locked] public array $clashes = [];

    public function saveOverride(int $eventId): void { $this->saveAll($eventId); }

    public function saveAll(?int $overrideEventId = null): void
    {
        $ok = 0; $errors = []; $failed = []; $this->clashes = [];
        foreach ($this->events() as $e) {
            if (! isset($this->picks[$e->id])) continue;
            if ($overrideEventId !== null && $e->id !== $overrideEventId) continue;
            try {
                $pk = $this->picks[$e->id];
                // The chosen driver may be on the team or not (owner 2026-12-01); the service checks they drive and are free.
                $driver = $pk['driver'] ?: null;
                app(AssignEventTeam::class)->execute(Filament::auth()->user(), $e->id, ['expected_plan_version' => $this->versions[$e->id] ?? 0,
                    'people' => $pk['people'], 'costumes' => $pk['costumes'], 'driver' => $driver, ...($overrideEventId === $e->id ? ['override' => true] : [])], $this->keys[$e->id]);
                $ok++;
            } catch (RecordWriteRejected|ValidationException|AuthorizationException $x) {
                $msg = $x instanceof ValidationException ? collect($x->errors())->flatten()->first() : $x->getMessage();
                $errors[] = $e->title.': '.$msg; $failed[$e->id] = true;
                // Staff clashes (busy person, tight drive) can be authorized by the owner; other problems must be fixed.
                if ($x instanceof RecordWriteRejected && preg_match('/ ya tiene |^No cabe el traslado/u', $msg)) $this->clashes[$e->id] = $msg;
            }
        }
        // A party that did not save keeps what the owner chose (so «Guardar de todas formas» saves exactly that).
        $keep = array_intersect_key($this->picks, $failed);
        $this->load();
        foreach ($keep as $id => $pick) if (isset($this->picks[$id])) $this->picks[$id] = $pick;
        if ($errors) Notification::make()->warning()->title($ok.' guardadas · '.count($errors).' con problema')->body(implode("\n", $errors))->persistent()->send();
        else Notification::make()->success()->title('Equipo guardado')->body($ok.' fiestas. Cada persona ya lo ve en su enlace del staff.')->send();
        if ($ok && ! $errors) $this->showSummary = true; // owner 2026-12-01: after saving, show how everything ended up (a clash stays on the board)
    }

    /** Audit 2026-11-04: an empty week offers a jump to the next week with a confirmed party. */
    public function nextWeekWithParties(): ?array
    {
        $from = CarbonImmutable::parse($this->friday, 'America/Chicago')->subDays(4)->startOfDay()->addDays(7);
        $e = Event::where('status', 'capacity_reserved')->where('starts_at', '>=', $from->utc())->orderBy('starts_at')->first();
        if (! $e) return null;
        $local = CarbonImmutable::instance($e->starts_at)->setTimezone('America/Chicago');

        return ['weeks' => (int) floor($from->diffInDays($local->startOfDay()) / 7) + 1, 'label' => $local->locale('es')->translatedFormat('D j M')];
    }

    /** Seats the owner can add by hand (owner 2026-12-01: corporate parties are almost always custom). */
    public const ADDABLE = ['host' => 'Recreador/a', 'entertainer' => 'Animador/a', 'face_painter' => 'Pintacaritas', 'performer' => 'Personaje / intérprete', 'dj' => 'DJ'];

    public array $addSkill = [];

    public bool $showSummary = false;

    public function toggleSummary(): void { $this->showSummary = ! $this->showSummary; }

    /**
     * Owner 2026-12-01: «Resumen del fin de semana» from what is SAVED (not the unsaved picks): per day the parties with their
     * team, characters (costume + who wears it) and driver; who works that day; and the costumes to take out, in time order.
     */
    public function summary(): array
    {
        // Owner 2026-12-01 (v2): one clear card per party — time, arrival, client, package, address; the team by PERSON
        // (all they do: role, character + costume, drives); what is missing. Per day: each costume's route and who works.
        $days = []; $tz = 'America/Chicago';
        $names = Resource::whereIn('kind', ['staff', 'costume'])->pluck('name', 'id');
        $t = fn ($x) => CarbonImmutable::instance($x)->setTimezone($tz)->locale('es')->translatedFormat('g:i a');
        $initials = function (string $n) { $p = preg_split('/\s+/u', trim($n)); return mb_strtoupper(mb_substr($p[0] ?? '', 0, 1).mb_substr($p[1] ?? '', 0, 1)); };
        foreach ($this->events() as $e) {
            $plan = \App\Models\EventTeamPlan::where('event_id', $e->id)->first();
            $start = $e->starts_at->setTimezone($tz); $key = $start->toDateString();
            $days[$key]['label'] ??= ucfirst($start->locale('es')->translatedFormat('l j \d\e F'));
            $days[$key]['short'] ??= ucfirst($start->locale('es')->translatedFormat('D j'));
            $people = []; $missing = []; $costumes = [];
            $add = function (?int $id, string $role, ?string $unit = null, bool $character = false) use (&$people, $names, $initials) {
                if (! $id) return; $n = $names[$id] ?? '—';
                $people[$id] ??= ['name' => $n, 'initials' => $initials($n), 'roles' => [], 'drives' => false];
                $people[$id]['roles'][] = ['label' => $role, 'unit' => $unit, 'character' => $character];
            };
            foreach ($plan?->slots ?? [] as $slot) {
                if ($slot['skipped'] ?? false) continue;
                $label = preg_replace('/\s*\d+$/', '', (string) ($slot['label'] ?? 'Puesto'));
                if ($slot['resource_id'] ?? null) $add((int) $slot['resource_id'], $label); else $missing[] = $label;
            }
            foreach ($plan?->costumes ?? [] as $c) {
                $character = \App\Models\Character::whereKey($c['character_id'] ?? 0)->value('name') ?? 'Personaje';
                $unit = ($c['unit_id'] ?? null) ? ($names[$c['unit_id']] ?? null) : null;
                $who = ($c['wearer_id'] ?? null) ? (int) $c['wearer_id'] : null;
                $add($who, $character, $unit, true);
                $costumes[] = ['character' => $character, 'unit' => $unit, 'who' => $who ? ($names[$who] ?? '—') : null];
                if (! $unit) $missing[] = 'traje de '.$character;
                if (! $who) $missing[] = 'quién hace '.$character;
                if ($unit) $days[$key]['units'][$unit][] = ['time' => $t($e->starts_at), 'who' => $who ? ($names[$who] ?? '—') : 'sin asignar', 'client' => $e->customer?->name ?? $e->title, 'sort' => $start->timestamp];
            }
            $driver = null;
            if ($plan?->external_driver) $driver = 'Conductor externo';
            elseif ($id = $plan?->driver_resource_id) { if (isset($people[$id])) $people[$id]['drives'] = true; else { $add((int) $id, 'Conductor'); $people[$id]['drives'] = true; } $driver = $names[$id] ?? null; }
            elseif ($plan) $missing[] = 'conductor';
            foreach ($people as $pp) $days[$key]['staff'][$pp['name']][] = $t($e->starts_at);
            $address = (string) (\App\Support\ClientAddress::forEvent($e)[0] ?? '');
            $chars = $e->services->flatMap(fn ($sv) => $sv->characters->map(fn ($c) => ($c->quantity > 1 ? $c->quantity.' × ' : '').$c->character_name_snapshot.(filled($c->outfit) ? ' ('.$c->outfit.')' : '')))->implode(', ');
            $days[$key]['parties'][] = [
                'start' => $t($e->starts_at), 'start_hm' => $start->format('g:i'), 'start_ap' => $start->format('a') === 'am' ? 'a. m.' : 'p. m.', 'end' => $t($e->ends_at),
                'arrive' => $e->setup_minutes !== null ? $t($e->starts_at->subMinutes((int) $e->setup_minutes)) : null,
                'client' => $e->customer?->name ?? $e->title, 'title' => $e->title,
                'phone' => ($ph = preg_replace('/\D/', '', (string) $e->customer?->phone)) !== '' ? (strlen($ph) === 10 ? '('.substr($ph, 0, 3).') '.substr($ph, 3, 3).'-'.substr($ph, 6) : (string) $e->customer?->phone) : null,
                'tel' => ($ph ?? '') !== '' ? 'tel:+'.(strlen($ph) === 10 ? '1'.$ph : $ph) : null,
                'package' => $e->services->map(fn ($sv) => \App\Models\ServiceVariant::whereKey($sv->service_variant_id)->value('name'))->filter()->implode(' + '),
                'characters' => $chars, 'address' => $address,
                'maps' => $address !== '' ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($address) : null,
                'people' => array_values($people), 'driver' => $driver,
                'missing' => $plan ? array_values(array_unique($missing)) : ['todavía no se guardó el equipo'],
                'url' => \App\Filament\Resources\Events\EventResource::getUrl('view', ['record' => $e])];
        }
        ksort($days);
        foreach ($days as &$d) {
            $d['units'] = collect($d['units'] ?? [])->map(fn ($stops, $unit) => ['unit' => $unit, 'stops' => collect($stops)->sortBy('sort')->values()->all()])
                ->sortBy(fn ($u) => $u['stops'][0]['sort'])->values()->all();
            $d['staff'] = collect($d['staff'] ?? [])->map(fn ($times, $who) => ['who' => $who, 'count' => count($times), 'first' => $times[0]])->sortBy('first')->values()->all();
            $d['ready'] = collect($d['parties'])->every(fn ($p) => $p['missing'] === []);
        }
        unset($d);
        return array_values($days);
    }

    /** Owner 2026-12-01: who works the whole weekend — per person the days (first start, parties that day) and the total. */
    public function weekendStaff(array $days): array
    {
        $out = [];
        foreach ($days as $d) foreach ($d['staff'] as $w) {
            $out[$w['who']]['who'] = $w['who'];
            $out[$w['who']]['days'][] = ['day' => $d['short'], 'first' => $w['first'], 'count' => $w['count']];
            $out[$w['who']]['total'] = ($out[$w['who']]['total'] ?? 0) + $w['count'];
        }
        return collect($out)->sortBy([['total', 'desc'], ['who', 'asc']])->values()->all();
    }

    /** «Por qué» of the last suggestion, per party and seat (owner 2026-12-01). */
    #[Locked] public array $why = [];

    public function addSeat(int $eventId): void
    {
        $e = $this->events()->firstWhere('id', $eventId);
        $skill = $this->addSkill[$eventId] ?? 'host';
        if (! $e || ! isset(self::ADDABLE[$skill])) return;
        $seats = (array) ($e->extra_team_seats ?? []);
        if (count($seats) >= 20) { Notification::make()->warning()->title('Máximo 20 personas agregadas')->send(); return; }
        $id = Str::lower(Str::random(8)); $seats[] = ['id' => $id, 'skill' => $skill];
        $e->forceFill(['extra_team_seats' => $seats])->save();
        \App\Services\Audit::recordFor(Filament::auth()->user(), 'event.team_seat_added', $e, [], ['skill' => $skill]);
        $this->picks[$eventId]['people']['x'.$id] = null;
    }

    public function removeSeat(int $eventId, string $key): void
    {
        $e = $this->events()->firstWhere('id', $eventId);
        if (! $e) return;
        $seats = collect((array) ($e->extra_team_seats ?? []));
        if (! $seats->contains(fn ($x) => 'x'.$x['id'] === $key)) return;
        if (! empty(TeamSlots::current($e)['people'][$key])) { Notification::make()->warning()->title('Primero quita a la persona de ese puesto y toca «Guardar»')->send(); return; }
        $e->forceFill(['extra_team_seats' => $seats->reject(fn ($x) => 'x'.$x['id'] === $key)->values()->all() ?: null])->save();
        \App\Services\Audit::recordFor(Filament::auth()->user(), 'event.team_seat_removed', $e, [], ['seat' => $key]);
        unset($this->picks[$eventId]['people'][$key]);
    }

    /** Owner 2026-12-01: a custom party may not include face painting even if it was built on the Waoo package. */
    public function setNoFacePaint(int $eventId, bool $off): void
    {
        $e = $this->events()->firstWhere('id', $eventId);
        if (! $e || (bool) $e->no_face_paint === $off) return;
        $before = ['no_face_paint' => (bool) $e->no_face_paint];
        $e->forceFill(['no_face_paint' => $off])->save();
        \App\Services\Audit::recordFor(Filament::auth()->user(), 'event.face_paint_rule', $e, $before, ['no_face_paint' => $off]);
        Notification::make()->success()->title($off ? 'Esta fiesta no lleva pintacaritas' : 'Esta fiesta vuelve a pedir pintacaritas')->send();
    }

    /** "Reemplazar": the best free person for that seat who is not already on the team (said yes first). The owner still saves. */
    public function replace(int $eventId, string $seat, bool $costume = false): void
    {
        $e = $this->events()->firstWhere('id', $eventId);
        if (! $e || ! isset($this->picks[$eventId])) return;
        $p = $this->picks[$eventId];
        $current = (int) ($costume ? ($p['costumes'][$seat]['wearer_id'] ?? 0) : ($p['people'][$seat] ?? 0));
        $team = array_map('intval', array_filter([...array_values($p['people']), ...array_column($p['costumes'], 'wearer_id')], fn ($v) => $v && $v !== 'none'));
        $skill = $costume ? 'performer' : (collect(TeamSlots::for($e)['people'])->firstWhere('key', $seat)['skill'] ?? null);
        if (! $skill) return;
        $unit = $costume && ($p['costumes'][$seat]['unit_id'] ?? null) ? Resource::find($p['costumes'][$seat]['unit_id']) : null;
        $compat = \Illuminate\Support\Facades\DB::table('costume_compatibilities')->get();
        $pick = Resource::where('kind', 'staff')->where('status', 'active')->orderBy('name')->get()
            ->filter(fn ($r) => $r->id !== $current && ! in_array($r->id, $team, true) && in_array($skill, $r->skills ?? [], true) && TeamSlots::free($r, $e)
                && \App\Models\StaffAvailability::for($r->id, $e->starts_at) !== 'no'
                && (! $unit || \App\Support\CostumeWearers::allows($unit, $r, \App\Models\Character::find($unit->character_id), $compat)))
            ->sortBy(fn ($r) => [\App\Models\StaffAvailability::for($r->id, $e->starts_at) === 'yes' ? 0 : 1, $r->name])->first();
        if (! $pick) { Notification::make()->warning()->title('No hay a quién poner')->body('Nadie más con esa habilidad está libre ese día.')->send(); return; }
        if ($costume) $this->picks[$eventId]['costumes'][$seat]['wearer_id'] = $pick->id; else $this->picks[$eventId]['people'][$seat] = $pick->id;
        if ((int) ($p['driver'] ?? 0) === $current) $this->picks[$eventId]['driver'] = null;
        Notification::make()->success()->title('Propuesto: '.$pick->name)->body('Toca «Guardar» para confirmarlo. Le aparece en su enlace.')->send();
    }

    /** View model: day groups → parties → seats with only the people who fit that seat and are free then. */
    public function board(): array
    {
        $staff = Resource::where('kind', 'staff')->where('status', 'active')->orderBy('name')->get();
        $avail = \App\Models\StaffAvailability::whereDate('week_start', CarbonImmutable::parse($this->friday)->subDays(4)->toDateString())->get()->keyBy('resource_id');
        $answerOf = fn (int $id, Event $e) => $avail[$id]->days[\App\Models\StaffAvailability::dayKey($e->starts_at->setTimezone('America/Chicago'))] ?? null;
        // Who said yes first, then no answer, then who said no (still choosable: the owner decides).
        $baseLabel = fn (Resource $r, Event $e) => $r->name.match ($answerOf($r->id, $e)) { 'yes' => ' · puede', 'no' => ' · dijo que no', default => '' };
        $rank = fn (Resource $r, Event $e) => match ($answerOf($r->id, $e)) { 'yes' => 0, 'no' => 2, default => 1 };
        $costumes = Resource::where('kind', 'costume')->where('status', 'active')->orderBy('name')->get();
        $days = [];
        foreach ($this->events() as $e) {
            $need = TeamSlots::for($e); $p = $this->picks[$e->id] ?? ['people' => [], 'costumes' => [], 'driver' => null];
            $free = $staff->filter(fn ($s) => TeamSlots::free($s, $e))->values();
            // Owner 2026-12-01: everyone is choosable; whoever is busy shows last with the reason (saving then asks to authorize).
            $busy = $staff->reject(fn ($s) => $free->contains('id', $s->id))->mapWithKeys(fn ($r) => [$r->id => TeamSlots::clash($r, $e)])->all();
            $sorted = $staff->sortBy(fn ($r) => [isset($busy[$r->id]) ? 3 : $rank($r, $e), $r->name])->values();
            $label = fn (Resource $r, Event $e) => isset($busy[$r->id]) ? $r->name.' · ocupado: '.$busy[$r->id] : $baseLabel($r, $e);
            $answers = \App\Models\StaffJobAnswer::where('event_id', $e->id)->get()->filter(fn ($a) => $a->event_starts_at->equalTo($e->starts_at))->keyBy('resource_id');
            $status = fn ($id) => $id && $id !== 'none' ? (['yes' => ['ok', 'Confirmó'], 'no' => ['bad', 'No puede'.(($n = $answers[(int) $id]->note ?? null) ? ': '.$n : '')]][$answers[(int) $id]->answer ?? ''] ?? ['wait', 'Sin confirmar']) : null;
            $seats = collect($need['people'])->map(fn ($s) => [...$s, 'options' => $sorted->filter(fn ($r) => in_array($s['skill'], $r->skills ?? [], true))->mapWithKeys(fn ($r) => [$r->id => $label($r, $e)])->all(),
                'status' => $status($p['people'][$s['key']] ?? null)])->all();
            // Owner 2026-12-01: a costume travels with its team from one party to the next; only an overlap blocks it (saving checks the same).
            $cos = collect($need['costumes'])->map(fn ($s) => [...$s, 'units' => $costumes->filter(fn ($u) => (int) $u->character_id === $s['character_id'])->mapWithKeys(function ($u) use ($e) {
                    $holds = TeamSlots::costumeHolds($u, $e);
                    if ($holds === null) return [];
                    $by = collect($holds)->map(fn ($r) => $r->event?->title)->filter()->implode(', ');
                    return [$u->id => $u->name.($by !== '' ? ' · apartado para '.Str::limit($by, 40) : '')];
                })->all(),
                'wearers' => $sorted->filter(fn ($r) => in_array('performer', $r->skills ?? [], true))->mapWithKeys(fn ($r) => [$r->id => $label($r, $e)])->all(),
                'status' => $status($p['costumes'][$s['key']]['wearer_id'] ?? null)])->all();
            $team = array_filter([...array_values($p['people']), ...array_column($p['costumes'], 'wearer_id')], fn ($v) => $v && $v !== 'none');
            $drivers = $staff->whereIn('id', $team)->filter(fn ($r) => MatchEventResources::driver($r))->pluck('name', 'id')->all();
            // Owner 2026-12-01: anyone free who drives can be picked, even if not on the team (the team's driver stays the default).
            $otherDrivers = $free->whereNotIn('id', $team)->filter(fn ($r) => MatchEventResources::driver($r))->pluck('name', 'id')->all();
            // Owner 2026-12-01: someone on the team who does not usually drive can still go on their own (only when the owner picks it).
            $teamNonDrivers = $staff->whereIn('id', $team)->reject(fn ($r) => MatchEventResources::driver($r))->pluck('name', 'id')->all();
            $paintGap = in_array('face_painter', $need['team_skills'] ?? [], true) && $team !== [] && ! $staff->whereIn('id', $team)->contains(fn ($r) => in_array('face_painter', $r->skills ?? [], true));
            // Says what is missing, not just how many ("Recreador/a 1, Kuromi").
            $labels = collect($need['people'])->keyBy('key')->map(fn ($s) => $s['label'])->all() + collect($need['costumes'])->keyBy('key')->map(fn ($s) => $s['label'])->all();
            $gaps = [...array_map(fn ($k) => $labels[$k] ?? $k, array_keys(array_filter($p['people'], fn ($v) => ! $v))),
                ...array_map(fn ($k) => $labels[$k] ?? $k, array_keys(array_filter($p['costumes'], fn ($c) => ! $c['wearer_id'] || ! $c['unit_id']))),
                ...(($p['driver'] ?? null) || count($drivers) === 1 || $team === [] ? [] : ['Conductor']),
                // Owner 2026-11-04: Waoo — one of the team paints faces (any seat, the animador included).
                ...($paintGap ? ['Alguien que pinte caritas'] : [])];
            $missing = count($gaps);
            $local = $e->starts_at->setTimezone('America/Chicago');
            $days[$local->toDateString()]['label'] ??= ucfirst($local->locale('es')->translatedFormat('l j \d\e F'));
            $days[$local->toDateString()]['avail'] ??= ['yes' => $staff->filter(fn ($r) => $answerOf($r->id, $e) === 'yes')->count(),
                'no' => $staff->filter(fn ($r) => $answerOf($r->id, $e) === 'no')->count(), 'none' => $staff->filter(fn ($r) => $answerOf($r->id, $e) === null)->count()];
            $days[$local->toDateString()]['parties'][] = ['id' => $e->id, 'title' => $e->title, 'time' => $local->locale('es')->translatedFormat('g:i a').' – '.$e->ends_at->setTimezone('America/Chicago')->locale('es')->translatedFormat('g:i a'),
                'place' => Str::limit((string) (\App\Support\ClientAddress::forEvent($e)[0] ?? ''), 48), 'packages' => $e->services->map(fn ($s) => \App\Models\ServiceVariant::whereKey($s->service_variant_id)->value('name'))->filter()->implode(' + '),
                'seats' => $seats, 'costumes' => $cos, 'drivers' => $drivers, 'other_drivers' => $otherDrivers, 'team_non_drivers' => $teamNonDrivers, 'paint_gap' => $paintGap, 'no_face_paint' => (bool) $e->no_face_paint, 'auto_driver' => count($drivers) === 1 ? reset($drivers) : null, 'missing' => $missing, 'gaps' => $gaps, 'team_empty' => $team === [],
                'url' => \App\Filament\Resources\Events\EventResource::getUrl('view', ['record' => $e])];
        }
        ksort($days);
        $f = CarbonImmutable::parse($this->friday);
        return ['days' => array_values($days), 'range' => $f->subDays(4)->locale('es')->translatedFormat('j M').' – '.$f->addDays(2)->locale('es')->translatedFormat('j M'),
            'count' => array_sum(array_map(fn ($d) => count($d['parties']), $days))];
    }
}
