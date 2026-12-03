<?php
namespace App\Services\Team;

use App\Filament\Support\Labels;
use App\Models\{Character, Event, EventTeamPlan, Resource, ResourceBlock, ResourceReservation};
use Carbon\CarbonImmutable;

/**
 * Owner 2026-11-02: the roles a party needs come from its package (e.g. Waoo = 1 animador + 2 recreadores + Elsa), and the
 * team is chosen the week of the party. Driving is not a separate seat: someone on the team drives (or an external driver).
 */
final class TeamSlots
{
    /** Gap kept between two parties for the same person or costume when the drive is unknown (same as the website rule). */
    public const GAP_MINUTES = 60;

    /** @return array{people:list<array{key:string,label:string,skill:string}>, costumes:list<array{key:string,label:string,character_id:int,outfit:?string}>, needs_driver:bool} */
    public static function for(Event $event): array
    {
        $people = []; $costumes = []; $driver = false; $count = [];
        foreach ($event->services()->orderBy('id')->get() as $service) {
            $paired=collect($service->requirements_snapshot ?? [])->where('kind','costume')->sum('quantity');
            $snap = array_values((array) $service->requirements_snapshot);
            foreach ($snap as $r => $req) {
                // Owner 2026-12-01: the team is the package's (1 animador + 2 recreadoras). A character adds only its costume seat:
                // a wig character is one extra person who only wears it; a head or KPOP character can be a recreadora. The catalog's
                // per-character «host» line (costume, performer, host) is not one more recreadora on the board.
                if ($req['kind'] === 'staff' && ($req['skill'] ?? null) === 'host' && $r >= 2
                    && ($snap[$r - 1]['kind'] ?? null) === 'staff' && in_array($snap[$r - 1]['skill'] ?? null, ['performer', 'performer_wig'], true)
                    && ($snap[$r - 2]['kind'] ?? null) === 'costume') continue;
                for ($i = 0; $i < (int) ($req['quantity'] ?? 0); $i++) {
                    $key = $service->id.'-'.$r.'-'.$i;
                    if ($req['kind'] === 'staff' && ($req['skill'] ?? null) === 'driver') { $driver = true; continue; }
                    if ($req['kind'] === 'staff' && in_array($req['skill'] ?? null,['performer','performer_wig'],true) && $paired>0) { $paired--;continue; } // exactly one wearer per costume seat
                    if ($req['kind'] === 'staff') {
                        $skill = (string) ($req['skill'] ?? 'host');
                        $n = $count[$skill] = ($count[$skill] ?? 0) + 1;
                        $people[] = ['key' => 's'.$key, 'label' => (Labels::SKILL[$skill] ?? $skill).' '.$n, 'skill' => $skill];
                    } elseif ($req['kind'] === 'costume') {
                        $name = Character::whereKey($req['character_id'])->value('name') ?? 'Personaje';
                        $costumes[] = ['key' => 'c'.$key, 'label' => $name.(isset($req['outfit']) ? ' ('.$req['outfit'].')' : ''), 'character_id' => (int) $req['character_id'], 'outfit' => $req['outfit'] ?? null];
                    }
                }
            }
        }
        // Owner 2026-12-01: seats the owner added by hand (corporate / custom parties).
        foreach ((array) ($event->extra_team_seats ?? []) as $x) {
            $skill = (string) ($x['skill'] ?? 'host');
            $n = $count[$skill] = ($count[$skill] ?? 0) + 1;
            $people[] = ['key' => 'x'.$x['id'], 'label' => (Labels::SKILL[$skill] ?? $skill).' '.$n, 'skill' => $skill, 'added' => true];
        }
        return ['people' => $people, 'costumes' => $costumes, 'needs_driver' => $driver || $people !== [] || $costumes !== [], 'team_skills' => self::teamSkills($event)];
    }

    /**
     * Owner 2026-11-04: in the Waoo «1 animador + 2 recreadoras», at least one of the three paints faces — it is not a seat of its own.
     * A service that brings the face-paint kit without a face-painter seat needs someone on the team with that skill.
     */
    public static function teamSkills(Event $event): array
    {
        // Owner 2026-12-01: a custom party marked «no lleva pintacaritas» needs nobody who paints faces.
        if ($event->no_face_paint) return [];

        return \App\Support\CrewSkills::required($event->services()->get()->flatMap(fn ($s) => $s->requirements_snapshot ?? [])->all());
    }

    /** Busy window of a party (setup to breakdown). */
    public static function window(Event $e): array
    {
        return [CarbonImmutable::instance($e->starts_at)->subMinutes((int) $e->setup_minutes), CarbonImmutable::instance($e->ends_at)->addMinutes((int) $e->breakdown_minutes)];
    }

    /** Whether a person or costume is free for this party (blocks and other parties, keeping the travel gap). */
    public static function free(Resource $unit, Event $event, array $alsoBusy = [], int $gapMinutes = self::GAP_MINUTES, bool $currentRead = false): bool
    {
        if ($unit->status !== 'active') return false;
        [$from, $to] = self::window($event);
        $blocks=ResourceBlock::where('resource_id', $unit->id)->whereNull('released_at')->where('starts_at', '<', $to)->where('ends_at', '>', $from);
        if (($currentRead?$blocks->lockForUpdate():$blocks)->exists()) return false;
        $gap = max(0,$gapMinutes); // zero only when the caller separately verifies a real route proof before committing
        $bookings=ResourceReservation::where('resource_id', $unit->id)->where('event_id', '!=', $event->id)
            ->with(['event'=>fn($q)=>$currentRead?$q->sharedLock():$q]);
        foreach (($currentRead?$bookings->lockForUpdate():$bookings)->get() as $r) {
            $o = $r->event; if (!$o) return false;if ($o->status === 'cancelled') continue;
            [$of, $ot] = self::window($o);
            if ($of->lessThan($to->addMinutes($gap)) && $ot->greaterThan($from->subMinutes($gap))) return false;
        }
        foreach ($alsoBusy as [$bf, $bt]) if ($bf->lessThan($to->addMinutes($gap)) && $bt->greaterThan($from->subMinutes($gap))) return false;
        return true;
    }

    /**
     * Owner 2026-12-01: a costume set aside automatically when a party was booked is not binding — the owner chooses costumes in
     * the weekend plan and may take it for another party at the same time. A costume is really taken only by a block, by another
     * party's saved team (or that party's committed website hold). Returns the transferable booking holds, or null when taken.
     * @return list<ResourceReservation>|null
     */
    public static function costumeHolds(Resource $unit, Event $event, bool $currentRead = false): ?array
    {
        if ($unit->kind !== 'costume' || $unit->status !== 'active') return null;
        [$from, $to] = self::window($event);
        $blocks = ResourceBlock::where('resource_id', $unit->id)->whereNull('released_at')->where('starts_at', '<', $to)->where('ends_at', '>', $from);
        if (($currentRead ? $blocks->lockForUpdate() : $blocks)->exists()) return null;
        $q = ResourceReservation::where('resource_id', $unit->id)->where('event_id', '!=', $event->id)->with('event');
        $transferable = [];
        foreach (($currentRead ? $q->lockForUpdate() : $q)->get() as $r) {
            $o = $r->event; if (! $o) return null; if ($o->status === 'cancelled') continue;
            [$of, $ot] = self::window($o);
            if (! ($of->lessThan($to) && $ot->greaterThan($from))) continue;
            $plan = EventTeamPlan::where('event_id', $o->id)->first();
            $chosen = in_array($r->id, $plan?->reservation_ids ?? [], true) || collect($plan?->costumes ?? [])->contains(fn ($c) => (int) ($c['unit_id'] ?? 0) === $unit->id);
            $joint = \App\Models\JointCapacityHold::where('event_id', $o->id)->where('state', 'committed')->exists();
            if ($chosen || $joint) return null;
            $transferable[] = $r;
        }
        return $transferable;
    }

    /** Owner 2026-12-01: say exactly what a person clashes with («Fiesta X 3:00–5:00 p. m.» or a block). */
    public static function clash(Resource $unit, Event $event, int $gap = self::GAP_MINUTES): string
    {
        [$from, $to] = self::window($event); $tz = 'America/Chicago';
        if ($unit->status !== 'active') return 'el estado inactivo';
        $b = ResourceBlock::where('resource_id', $unit->id)->whereNull('released_at')->where('starts_at', '<', $to)->where('ends_at', '>', $from)->first();
        if ($b) return 'un bloqueo '.CarbonImmutable::instance($b->starts_at)->setTimezone($tz)->locale('es')->translatedFormat('D j g:i a').' – '.CarbonImmutable::instance($b->ends_at)->setTimezone($tz)->locale('es')->translatedFormat('g:i a');
        foreach (ResourceReservation::where('resource_id', $unit->id)->where('event_id', '!=', $event->id)->with('event')->get() as $r) {
            $o = $r->event; if (! $o || $o->status === 'cancelled') continue;
            [$of, $ot] = self::window($o);
            if ($of->lessThan($to->addMinutes($gap)) && $ot->greaterThan($from->subMinutes($gap)))
                return '«'.$o->title.'» '.$o->starts_at->setTimezone($tz)->locale('es')->translatedFormat('g:i a').' – '.$o->ends_at->setTimezone($tz)->locale('es')->translatedFormat('g:i a')
                    .($of->lessThan($to) && $ot->greaterThan($from) ? ' (se cruzan)' : ' (menos de '.$gap.' min entre una y otra)');
        }
        return 'otra fiesta o un bloqueo a esa hora';
    }

    /** The current plan of a party, or an empty one. */
    public static function current(Event $e): array
    {
        $p = EventTeamPlan::where('event_id', $e->id)->first();
        return ['people' => collect($p?->slots ?? [])->mapWithKeys(fn ($s) => [$s['key'] => ($s['skipped'] ?? false) ? 'none' : ($s['resource_id'] ?? null)])->all(), 'costumes' => collect($p?->costumes ?? [])->keyBy('key')->all(),
            'driver' => $p?->external_driver ? 'external' : $p?->driver_resource_id, 'version' => $p?->version ?? 0];
    }
}
