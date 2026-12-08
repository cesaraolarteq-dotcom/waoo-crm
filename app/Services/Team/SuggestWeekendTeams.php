<?php
namespace App\Services\Team;

use App\Models\{Character, Event, EventTeamPlan, Resource, StaffAvailability};
use App\Services\MatchEventResources;
use App\Support\CostumeWearers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Sugerir todo" (owner 2026-12-01: it must use the staff efficiently and learn who usually does each role and character).
 *
 * Parties are planned in time order, every seat scored for every free person:
 * - availability: who said «puedo» first; who said «no puedo» is never suggested;
 * - experience learned from saved teams of past parties (role and character, recent ones count more);
 * - efficiency: someone already working that day (earlier party) is reused, the same group keeps a costume from party to party,
 *   and a recreadora wears a head or KPOP character of her own party instead of one more person (a wig princess is someone extra);
 * - scarcity: a person who is one of the few able to cover a later seat is kept for it;
 * - every party gets someone who drives, and the Waoo team gets someone who paints faces.
 * Read only: the owner reviews, changes and saves. Each pick says why («Por qué»).
 */
final class SuggestWeekendTeams
{
    private Collection $staff;
    private Collection $characters;
    private $compat;
    /** @var array<int, list<array{0:CarbonImmutable,1:CarbonImmutable}>> */
    private array $busy = [];
    /** @var array<int, array<string, list<int>>> person => date => event ids worked in this suggestion */
    private array $day = [];
    /** @var array{role: array<int, array<string,float>>, character: array<int, array<int,float>>} */
    private array $history = ['role' => [], 'character' => []];
    private array $freeCache = []; private array $saysCache = []; private array $countCache = [];

    /** @param list<Event> $events @return array<int, array{people:array<string,int|string>, costumes:array<string,array{unit_id:?int,wearer_id:?int}>, driver:int|string|null, why:array<string,string>}> */
    public function execute(array $events): array
    {
        usort($events, fn ($a, $b) => $a->starts_at <=> $b->starts_at);
        $this->staff = Resource::where('kind', 'staff')->where('status', 'active')->orderBy('id')->get()->keyBy('id');
        $units = Resource::where('kind', 'costume')->where('status', 'active')->orderBy('id')->get();
        $this->compat = DB::table('costume_compatibilities')->get();
        $this->characters = Character::all()->keyBy('id');
        $this->busy = []; $this->day = []; $this->freeCache = []; $this->saysCache = []; $this->countCache = [];
        $this->history = $this->learn($events);
        $seats = $this->seats($events, $units);
        $out = [];
        foreach ($events as $e) $out[$e->id] = ['people' => [], 'costumes' => [], 'why' => []];
        // Owner 2026-12-01: the owner picks costumes by hand; a unit is only used here to know who can wear that character.
        foreach ($seats as $s) if ($s['costume'] ?? null) $out[$s['event']->id]['costumes'][$s['key']] = ['unit_id' => null, 'wearer_id' => null];

        foreach ($events as $e) {
            $mine = array_values(array_filter($seats, fn ($s) => $s['event']->id === $e->id));
            $later = array_values(array_filter($seats, fn ($s) => $s['event']->starts_at > $e->starts_at || $s['event']->id === $e->id));
            // Fewest possible people first, so the hard seats (wig characters, DJ, painter) are not left empty.
            usort($mine, fn ($a, $b) => [$this->eligibleCount($a), $a['order']] <=> [$this->eligibleCount($b), $b['order']]);
            $team = [];
            // People seats first, then costumes (a costume may go to a recreadora already chosen for this party).
            foreach ([false, true] as $costumePass) {
                foreach ($mine as $s) {
                    if ((bool) ($s['costume'] ?? false) !== $costumePass || ($s['costume'] && ! $s['unit'])) continue;
                    [$pick, $why] = $this->best($s, $team, $mine, $later, $out[$e->id]);
                    if (! $pick) continue;
                    if ($s['costume']) $out[$e->id]['costumes'][$s['key']]['wearer_id'] = $pick->id; else $out[$e->id]['people'][$s['key']] = $pick->id;
                    $out[$e->id]['why'][$s['key']] = $why;
                    if (! in_array($pick->id, $team, true)) { $team[] = $pick->id; $this->take($pick, $e); }
                }
            }
            $this->coverTeamSkill($e, $out[$e->id], $team);
            $out[$e->id]['driver'] = $this->driver($e, $out[$e->id], $team);
        }
        return $out;
    }

    /** What the CRM already knows: who did each role and character in saved teams of past parties (last 12 months, recent counts more). */
    private function learn(array $events): array
    {
        $now = CarbonImmutable::now();
        $ids = collect($events)->pluck('id');
        $role = []; $character = [];
        $starts = Event::where('status', 'capacity_reserved')->where('starts_at', '>=', $now->subYear()->utc())->where('starts_at', '<', $now->utc())->whereNotIn('id', $ids)->pluck('starts_at', 'id');
        $plans = EventTeamPlan::query()->whereIn('event_id', $starts->keys())->get();
        foreach ($plans as $plan) {
            $age = max(0, CarbonImmutable::parse($starts[$plan->event_id])->diffInDays($now));
            $w = $age <= 90 ? 1.0 : 0.5;
            foreach ($plan->slots ?? [] as $s) if ($s['resource_id'] ?? null) $role[(int) $s['resource_id']][$s['skill']] = ($role[(int) $s['resource_id']][$s['skill']] ?? 0) + $w;
            foreach ($plan->costumes ?? [] as $c) if ($c['wearer_id'] ?? null) {
                $character[(int) $c['wearer_id']][(int) $c['character_id']] = ($character[(int) $c['wearer_id']][(int) $c['character_id']] ?? 0) + $w;
                $role[(int) $c['wearer_id']]['performer'] = ($role[(int) $c['wearer_id']]['performer'] ?? 0) + $w;
            }
        }
        return ['role' => $role, 'character' => $character];
    }

    /** Every seat of the weekend, with its costume unit chosen (the same unit follows the same character from party to party). */
    private function seats(array $events, Collection $units): array
    {
        $out = []; $order = 0; $unitBusy = [];
        $rank = ['entertainer' => 0, 'dj' => 1, 'face_painter' => 2, 'host' => 3];
        foreach ($events as $e) {
            $need = TeamSlots::for($e);
            foreach ($need['people'] as $p) $out[] = ['event' => $e, 'key' => $p['key'], 'skill' => $p['skill'], 'label' => $p['label'], 'costume' => false, 'order' => $order++ + ($rank[$p['skill']] ?? 5)];
            foreach ($need['costumes'] as $c) {
                $fits = $units->filter(fn ($u) => (int) $u->character_id === $c['character_id'] && ($c['outfit'] === null || $u->outfit === null || $u->outfit === $c['outfit'])
                    && TeamSlots::costumeHolds($u, $e) !== null);
                // Prefer a unit that is already travelling this weekend (fewer costumes out), then the first.
                $unit = $fits->sortBy(fn ($u) => [isset($unitBusy[$u->id]) ? 0 : 1, $u->id])->first();
                if ($unit) $unitBusy[$unit->id][] = TeamSlots::window($e);
                $character = $this->characters[$c['character_id']] ?? null;
                $out[] = ['event' => $e, 'key' => $c['key'], 'skill' => 'performer', 'label' => $c['label'], 'costume' => true, 'unit' => $unit, 'character' => $character,
                    'doubles' => $this->recreadoraCanWear($character), 'order' => $order++];
            }
        }
        return $out;
    }

    /** Owner 2026-12-01: a head character or a KPOP Demon Hunters one is usually worn by a recreadora of the party; a wig princess is one more person. */
    private function recreadoraCanWear(?Character $c): bool
    {
        if (! $c) return false;
        if (preg_match('/k-?\s?pop|demon hunters/i', (string) $c->group.' '.$c->name)) return true;
        return $c->costume_style === 'head';
    }

    private function says(Resource $p, Event $e): ?string
    {
        $k = $p->id.'@'.$e->starts_at->setTimezone('America/Chicago')->toDateString();
        return array_key_exists($k, $this->saysCache) ? $this->saysCache[$k] : $this->saysCache[$k] = StaffAvailability::for($p->id, $e->starts_at);
    }

    /** Free for this party: saved bookings/blocks (read once) plus what this suggestion already gave them (travel gap kept). */
    private function free(Resource $p, Event $e): bool
    {
        $k = $p->id.'@'.$e->id;
        if (! ($this->freeCache[$k] ??= TeamSlots::free($p, $e))) return false;
        [$from, $to] = TeamSlots::window($e); $gap = TeamSlots::GAP_MINUTES;
        foreach ($this->busy[$p->id] ?? [] as [$bf, $bt]) if ($bf->lessThan($to->addMinutes($gap)) && $bt->greaterThan($from->subMinutes($gap))) return false;
        return true;
    }

    private function fits(array $s, Resource $p): bool
    {
        if ($this->says($p, $s['event']) === 'no') return false;
        if ($s['costume']) return $s['unit'] && CostumeWearers::allows($s['unit'], $p, $s['character'], $this->compat);
        return in_array($s['skill'], $p->skills ?? [], true);
    }

    private function eligibleCount(array $s): int
    {
        return $this->countCache[$s['event']->id.'|'.$s['key']] ??= $this->staff->filter(fn ($p) => $this->fits($s, $p) && $this->free($p, $s['event']))->count();
    }

    /** @return array{0:?Resource,1:string} */
    private function best(array $s, array $team, array $mine, array $later, array $plan): array
    {
        $e = $s['event']; $date = $e->starts_at->setTimezone('America/Chicago')->toDateString();
        $wearing = array_column($plan['costumes'], 'wearer_id');
        $hosts = collect($mine)->filter(fn ($x) => ! $x['costume'] && $x['skill'] === 'host')->map(fn ($x) => $plan['people'][$x['key']] ?? null)->filter()->all();
        $best = null; $bestScore = -INF; $bestWhy = [];
        foreach ($this->staff as $p) {
            if (! $this->fits($s, $p)) continue;
            $inParty = in_array($p->id, $team, true);
            if ($s['costume']) {
                // A recreadora of this party may wear a head/KPOP character (one costume each); nobody else already in the party.
                if ($inParty && ! ($s['doubles'] && in_array($p->id, $hosts, true) && ! in_array($p->id, $wearing, true))) continue;
            } elseif ($inParty) continue;
            if (! $inParty && ! $this->free($p, $e)) continue;
            $score = 0.0; $why = [];
            $answer = $this->says($p, $e);
            if ($answer === 'yes') { $score += 40; $why[] = 'dijo que puede'; }
            $roleSkill = $s['costume'] ? 'performer' : $s['skill'];
            $roleTimes = $this->history['role'][$p->id][$roleSkill] ?? 0;
            if ($roleTimes > 0) { $score += min(18, 3 * $roleTimes); $why[] = 'lo ha hecho '.$this->times($roleTimes); }
            if ($s['costume']) {
                $charTimes = $this->history['character'][$p->id][$s['character']?->id ?? 0] ?? 0;
                if ($charTimes > 0) { $score += min(30, 6 * $charTimes); $why[] = 'ha sido '.$s['label'].' '.$this->times($charTimes); }
                if ($inParty) { $score += 35; $why[] = 'ya va de recreadora (una persona menos)'; }
            }
            if (! $inParty && ! empty($this->day[$p->id][$date])) { $score += 25; $why[] = 'ya trabaja ese día (mismo grupo)'; }
            // Recreadoras who can also wear this party's head/KPOP characters let the team stay small.
            if (! $s['costume'] && $s['skill'] === 'host') {
                foreach ($mine as $x) if ($x['costume'] && $x['doubles'] && $x['unit'] && CostumeWearers::allows($x['unit'], $p, $x['character'], $this->compat)) { $score += 12; $why[] = 'también puede ser '.$x['label']; break; }
            }
            if (! $inParty && MatchEventResources::driver($p) && ! $this->teamHasDriver($team)) $score += 6;
            // Keep the few people who can cover a later seat for it.
            foreach ($later as $x) {
                if ($x === $s || ($x['event']->id === $e->id && ! $x['costume'] && $x['key'] === $s['key'])) continue;
                if (! $this->fits($x, $p)) continue;
                $n = $this->eligibleCount($x);
                if ($n <= 2 && ! $this->overlapsNothing($x, $e)) $score -= $n === 1 ? 30 : 12;
            }
            $score -= 0.001 * $p->id; // stable tie-break
            if ($score > $bestScore) { $best = $p; $bestScore = $score; $bestWhy = $why; }
        }
        return [$best, $best ? ($bestWhy ? ucfirst(implode(' · ', array_slice($bestWhy, 0, 3))) : 'Libre y con la habilidad') : ''];
    }

    /** A later seat at a time this person could still reach after this party does not compete for them. */
    private function overlapsNothing(array $x, Event $e): bool
    {
        if ($x['event']->id === $e->id) return false;
        [$f1, $t1] = TeamSlots::window($e); [$f2, $t2] = TeamSlots::window($x['event']);
        return $f2->greaterThanOrEqualTo($t1->addMinutes(TeamSlots::GAP_MINUTES)) || $t2->addMinutes(TeamSlots::GAP_MINUTES)->lessThanOrEqualTo($f1);
    }

    private function teamHasDriver(array $team): bool
    {
        foreach ($team as $id) if (MatchEventResources::driver($this->staff[$id])) return true;
        return false;
    }

    private function take(Resource $p, Event $e): void
    {
        $this->busy[$p->id][] = TeamSlots::window($e); $this->countCache = [];
        $this->day[$p->id][$e->starts_at->setTimezone('America/Chicago')->toDateString()][] = $e->id;
    }

    private function times(float $n): string
    {
        $n = (int) round($n);
        return $n <= 1 ? '1 vez' : $n.' veces';
    }

    /** Owner 2026-11-04: the Waoo team needs someone who paints; swap one recreadora for a free one who also paints. */
    private function coverTeamSkill(Event $e, array &$plan, array &$team): void
    {
        foreach (TeamSlots::teamSkills($e) as $skill) {
            if (collect($team)->contains(fn ($id) => in_array($skill, $this->staff[$id]->skills ?? [], true))) continue;
            $seats = collect(TeamSlots::for($e)['people'])->keyBy('key');
            $wearing = array_column($plan['costumes'], 'wearer_id');
            foreach ($plan['people'] as $key => $current) {
                $seatSkill = $seats[$key]['skill'] ?? null;
                if (in_array($current, $wearing, true)) continue; // she is also a character: keep her
                $pick = $this->staff->first(fn ($p) => ! in_array($p->id, $team, true) && in_array($seatSkill, $p->skills ?? [], true) && in_array($skill, $p->skills ?? [], true)
                    && $this->free($p, $e) && $this->says($p, $e) !== 'no');
                if (! $pick) continue;
                $plan['people'][$key] = $pick->id; $plan['why'][$key] = 'Pinta caritas (el paquete lo necesita)';
                $team = array_values(array_diff($team, [$current])); $team[] = $pick->id;
                $this->take($pick, $e); // the replaced person stays marked busy: conservative, never double-books
                break;
            }
        }
    }

    /** Someone on the team who drives; if nobody does, a free driver is swapped into a recreadora seat. */
    private function driver(Event $e, array &$plan, array &$team): int|string|null
    {
        $drivers = collect($team)->filter(fn ($id) => MatchEventResources::driver($this->staff[$id]))->values();
        if ($drivers->isNotEmpty()) {
            // Prefer whoever already drives that day (one car does the route).
            $date = $e->starts_at->setTimezone('America/Chicago')->toDateString();
            return $drivers->sortBy(fn ($id) => count($this->day[$id][$date] ?? []) > 1 ? 0 : 1)->first();
        }
        if ($team === []) return null;
        $seats = collect(TeamSlots::for($e)['people'])->keyBy('key');
        $wearing = array_column($plan['costumes'], 'wearer_id');
        foreach ($plan['people'] as $key => $current) {
            if (in_array($current, $wearing, true)) continue;
            $skill = $seats[$key]['skill'] ?? null;
            $pick = $this->staff->first(fn ($p) => ! in_array($p->id, $team, true) && MatchEventResources::driver($p) && in_array($skill, $p->skills ?? [], true)
                && $this->free($p, $e) && $this->says($p, $e) !== 'no'
                && collect(TeamSlots::teamSkills($e))->every(fn ($k) => collect($team)->reject(fn ($id) => $id === $current)->push($p->id)->contains(fn ($id) => in_array($k, $this->staff[$id]->skills ?? [], true))));
            if (! $pick) continue;
            $plan['people'][$key] = $pick->id; $plan['why'][$key] = 'Maneja (nadie más del equipo maneja)';
            $team = array_values(array_diff($team, [$current])); $team[] = $pick->id;
            $this->take($pick, $e);
            return $pick->id;
        }
        return null;
    }
}
