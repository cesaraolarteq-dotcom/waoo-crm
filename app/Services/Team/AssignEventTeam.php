<?php
namespace App\Services\Team;

use App\Exceptions\RecordWriteRejected;
use App\Models\{Character, Event, EventTeamPlan, JointCapacityHold, Resource, ResourceReservation, User};
use App\Services\Audit;
use App\Services\Availability\{AdmitEventCapacity, JointCapacityHolds};
use App\Services\Finance\MutationKey;
use App\Services\MatchEventResources;
use App\Services\Records\{RecordActor, RecordInput};
use App\Support\CostumeWearers;
use Illuminate\Support\Facades\DB;

/**
 * Saves who works one party (owner, the week of the party). Every seat must be a person with that skill who is free at that
 * time (blocks, other parties, travel gap); a costume seat needs a free unit of that character and a person allowed to wear
 * it. Someone on the team drives, or the owner marks an external driver. Re-saving replaces only what this plan reserved.
 */
final class AssignEventTeam
{
    public function execute(User $actor, int $eventId, array $input, string $key): EventTeamPlan
    {
        $actor = RecordActor::authorize($actor);
        $d = RecordInput::validate($input, ['expected_plan_version' => 'required|integer|min:0', 'people' => 'present|array|max:50', 'people.*' => ['nullable', 'regex:/^(\d+|none)$/'],
            'costumes' => 'present|array|max:50', 'costumes.*.unit_id' => 'nullable|integer', 'costumes.*.wearer_id' => 'nullable|integer', 'driver' => 'nullable', 'override' => 'sometimes|boolean']);
        $scope = "owner:{$actor->id}:event:{$eventId}:team"; $hash = MutationKey::hash($d);
        // Owner 2026-12-01: the CRM warns precisely, but the owner may authorize a staff clash (busy person, tight drive). Audited.
        $override = (bool) ($d['override'] ?? false); unset($d['override']);
        // Owner 2026-12-01: a seat can be left empty on purpose («Nadie»), e.g. a Star character who goes without a helper.
        $skipped = array_keys(array_filter($d['people'], fn ($v) => $v === 'none'));
        foreach ($skipped as $k) $d['people'][$k] = null;
        if ($saved = MutationKey::find($scope,$key,$hash)) return EventTeamPlan::findOrFail($saved->result_id);
        $selectedIds=collect($d['people'])->filter()->merge(collect($d['costumes'])->pluck('unit_id')->filter())
            ->merge(collect($d['costumes'])->pluck('wearer_id')->filter())->map(fn($id)=>(int)$id)->unique()->sort()->values()->all();
        $hint=Event::findOrFail($eventId);
        RecordWriteRejected::unless($hint->status==='capacity_reserved' && $hint->ends_at->isFuture(),409,'Solo se arma el equipo de fiestas confirmadas que no han pasado.');
        $noPlace=!($selectedIds===[] || (filled($hint->address) && $hint->setup_minutes!==null && $hint->breakdown_minutes!==null));
        $transfers=app(\App\Services\Changes\RescheduleTransfers::class);
        // An authorized save does not depend on the route provider.
        $proof=$override||$noPlace?null:$transfers->prepare($hint,\Carbon\CarbonImmutable::instance($hint->starts_at)->utc(),$selectedIds);
        return DB::transaction(function () use ($actor, $eventId, $d, $scope, $hash, $key, $transfers, $proof, $selectedIds, $skipped, $override, $noPlace) {
            \App\Services\Scheduling\DailyCapacity::lock();
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail();RecordActor::authorize($actor);
            $event = Event::whereKey($eventId)->lockForUpdate()->firstOrFail();
            if ($saved = MutationKey::find($scope, $key, $hash, true)) return EventTeamPlan::findOrFail($saved->result_id);
            RecordWriteRejected::unless($event->status === 'capacity_reserved' && $event->ends_at->isFuture(), 409, 'Solo se arma el equipo de fiestas confirmadas que no han pasado.');
            $plan = EventTeamPlan::where('event_id', $eventId)->lockForUpdate()->first();
            RecordWriteRejected::unless(($plan?->version ?? 0) === (int) $d['expected_plan_version'], 409, 'Alguien cambió este equipo. Recarga la página.');
            // Owner 2026-12-03: every planning rule is a warning. All of them are listed at once; the owner decides (override).
            $issues = []; $status = null;
            $warn = function (bool $ok, int $code, string $message) use (&$issues, &$status) {
                if ($ok) return;
                $status ??= $code; if (! in_array($message, $issues, true)) $issues[] = $message;
            };
            $warn(! $noPlace, 409, 'Completa dirección, montaje y desmontaje antes de asignar el equipo.');
            $need = TeamSlots::for($event);
            $people = collect($need['people'])->keyBy('key'); $costumeSeats = collect($need['costumes'])->keyBy('key');
            RecordWriteRejected::unless(array_diff($skipped, $people->keys()->all()) === [] && array_diff(array_keys($d['people']), $people->keys()->all()) === [] && array_diff(array_keys($d['costumes']), $costumeSeats->keys()->all()) === [], 422, 'El paquete cambió. Recarga la página.');
            $ids = collect($d['people'])->filter()->merge(collect($d['costumes'])->pluck('unit_id')->filter())->merge(collect($d['costumes'])->pluck('wearer_id')->filter())
                ->merge(is_numeric($d['driver'] ?? null) ? [(int) $d['driver']] : [])->map(fn ($i) => (int) $i)->unique()->sort()->values();
            $joint = JointCapacityHold::where('event_id', $eventId)->where('state', 'committed')->lockForUpdate()->first();
            $jointHolds = app(JointCapacityHolds::class);
            $held = $joint ? $jointHolds->verify($joint, $event, false) : null;
            if ($joint) AdmitEventCapacity::lockDays($event->starts_at, $event->ends_at);
            $lockedIds = $ids->merge(array_column($held['rows'] ?? [], 'resource_id'))->unique()->sort()->values();
            $characterIds = Resource::whereIn('id', $lockedIds)->where('kind', 'costume')->pluck('character_id')->filter()->unique()->sort()->values();
            $characters = Character::whereIn('id', $characterIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $units = Resource::whereIn('id', $lockedIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            RecordWriteRejected::unless($units->count() === $lockedIds->count(), 422, 'Una persona o traje ya no existe.');
            // Current reads after the unit locks: other parties' reservations of these people/costumes.
            ResourceReservation::whereIn('resource_id', $lockedIds)->orderBy('id')->lockForUpdate()->get();
            $jointCurrent = (bool) $joint;
            if ($joint) {
                // A changed or blocked unit leaves the paid hold's rows untouched; the owner may still save the team beside it.
                try { $jointHolds->verify($joint, $event); }
                catch (RecordWriteRejected $x) { $jointCurrent = false; $warn(false, $x->status, $x->getMessage()); }
            }
            $own = collect($plan?->reservation_ids ?? []);
            $team = []; $hosts = []; $wearers = []; $filled = 0;
            foreach ($d['people'] as $seat => $id) {
                if (! $id) continue; $p = $units[(int) $id];
                RecordWriteRejected::unless($p->kind === 'staff', 422, $p->name.' no es una persona del staff.');
                $warn(in_array($people[$seat]['skill'], $p->skills ?? [], true), 422, $p->name.' no tiene la habilidad para '.$people[$seat]['label'].'.');
                $warn(TeamSlots::free($p, $event, [], 0, true), 409, $p->name.' ya tiene '.TeamSlots::clash($p, $event).'.');
                $warn(! in_array($p->id, $team, true), 422, $p->name.' está en dos puestos de la misma fiesta.');
                if (! in_array($p->id, $team, true)) $team[] = $p->id;
                $filled++;
                if ($people[$seat]['skill'] === 'host') $hosts[] = $p->id;
            }
            $costumeMoves = [];
            $compat = DB::table('costume_compatibilities')->whereIn('costume_id',$units->where('kind','costume')->keys())->sharedLock()->get(); $costumes = []; $selectedCostumes=[];
            foreach ($d['costumes'] as $seat => $c) {
                $unit = ($c['unit_id'] ?? null) ? $units[(int) $c['unit_id']] : null; $wearer = ($c['wearer_id'] ?? null) ? $units[(int) $c['wearer_id']] : null;
                $s = $costumeSeats[$seat];
                if ($unit) {
                    RecordWriteRejected::unless($unit->kind === 'costume', 422, $unit->name.' no es un traje.');
                    $warn(!in_array($unit->id,$selectedCostumes,true),422,'Una misma unidad de traje no puede cubrir dos puestos.');
                    $selectedCostumes[]=$unit->id;
                    $warn($characters->has((int) $unit->character_id) && \App\Services\CostumeOutfits::fits($s, $unit, $characters, []), 422, 'Ese traje no es de '.$s['label'].'.');
                    $moves = TeamSlots::costumeHolds($unit, $event, true);
                    $warn($moves !== null, 409, 'El traje '.$unit->name.' ya está en otra fiesta a esa hora: '.TeamSlots::clash($unit, $event, 0).'.');
                    foreach ($moves ?? [] as $m) $costumeMoves[] = $m;
                }
                if ($wearer) {
                    RecordWriteRejected::unless($wearer->kind === 'staff', 422, $wearer->name.' no es una persona del staff.');
                    $warn($unit !== null, 422, 'Elige primero el traje de '.$s['label'].'.');
                    if ($unit) $warn(CostumeWearers::allows($unit, $wearer, $characters->get((int) $unit->character_id), $compat), 422, $wearer->name.' no puede usar el traje '.$unit->name.'.');
                    $warn(TeamSlots::free($wearer, $event, [], 0, true), 409, $wearer->name.' ya tiene '.TeamSlots::clash($wearer, $event).'.');
                    // Owner 2026-12-01: a recreadora can be the one who wears the character (one costume each).
                    // Owner 2026-12-01: anyone on the team (the animador too) can change and do a character — one costume each.
                    $warn(! in_array($wearer->id, $wearers, true), 422, $wearer->name.' ya hace otro personaje en esta fiesta.');
                    $wearers[] = $wearer->id; $filled++;
                    if (! in_array($wearer->id, $team, true)) $team[] = $wearer->id;
                }
                $costumes[] = ['key' => $seat, 'character_id' => $s['character_id'], 'unit_id' => $unit?->id, 'wearer_id' => $wearer?->id];
            }
            // Partial planning remains possible. A full roster cannot silently omit a package-wide capability.
            if ($filled === count($need['people']) - count($skipped) + count($need['costumes'])) {
                $missing = \App\Support\CrewSkills::missing($need['team_skills'] ?? [], $units->whereIn('id', $team));
                $warn($missing === [], 422, 'Falta: '.collect($missing)->map(fn ($s) => \App\Filament\Support\Labels::label(\App\Filament\Support\Labels::SKILL, $s))->implode(', ').'.');
            }
            $external = ($d['driver'] ?? null) === 'external';
            $driver = is_numeric($d['driver'] ?? null) ? $units[(int) $d['driver']] : null;
            // Owner 2026-12-01: the driver can be someone outside the team (e.g. the owner drives the characters); they must drive and be free.
            if ($driver) {
                // Owner 2026-12-01: someone on the team who goes alone (e.g. Tanya) may drive herself there without being a usual driver.
                RecordWriteRejected::unless($driver->kind === 'staff', 422, $driver->name.' no es una persona del staff.');
                $warn(MatchEventResources::driver($driver) || in_array($driver->id, $team, true), 422, $driver->name.' no está marcado como conductor.');
                if (! in_array($driver->id, $team, true)) $warn(TeamSlots::free($driver, $event, [], 0, true), 409, $driver->name.' ya tiene '.TeamSlots::clash($driver, $event).'.');
            }
            if (! $driver && ! $external) {
                $drivers = collect($team)->filter(fn ($id) => MatchEventResources::driver($units[$id]))->values();
                if ($drivers->count() === 1) $driver = $units[$drivers->first()]; // only one driver on the team: it is that person
            }
            $jointRows = collect($held['rows'] ?? [])->keyBy('resource_id');
            if ($joint) {
                $complete = $filled === count($need['people']) - count($skipped) + count($need['costumes'])
                    && count($selectedCostumes) === count($need['costumes']) && (! $need['needs_driver'] || $driver);
                $heldCostumes = $jointRows->where('kind', 'costume')->keys()->all();
                $warn(($complete && array_diff($heldCostumes, $selectedCostumes) === [])
                    || array_diff($ids->all(), $jointRows->keys()->all()) === [], 409,
                    'Completa el equipo y conserva los trajes apartados para cambiar a otra persona.');
            }
            // Replace what this plan reserved before; keep units reserved by the booking itself (e.g. costumes held at confirmation).
            if ($proof !== null) {
                try { $transfers->assertFits($event, \Carbon\CarbonImmutable::instance($event->starts_at)->utc(), $proof, $selectedIds); }
                catch (RecordWriteRejected $x) { foreach ($x->issues ?: [$x->getMessage()] as $m) $warn(false, $x->status, $m); }
            }
            if ($issues !== [] && ! $override) throw new RecordWriteRejected($status, implode("\n", $issues), $issues);
            ResourceReservation::whereIn('id', $own)->where('event_id', $event->id)->delete();
            // Owner 2026-12-01: a costume another party only had set aside at booking moves here (that party picks another one).
            foreach ($costumeMoves as $m) {
                Audit::recordFor($actor, 'event.costume_hold_moved', $m->event, ['resource_id' => $m->resource_id, 'event_id' => $m->event_id], ['to_event_id' => $event->id]);
                $m->delete();
            }
            $created = [];
            foreach (array_unique([...$team, ...($driver ? [$driver->id] : []), ...array_filter(array_column($costumes, 'unit_id'))]) as $id) {
                if (ResourceReservation::where('event_id', $event->id)->where('resource_id', $id)->exists()) continue;
                $created[] = ResourceReservation::create(['event_id' => $event->id, 'resource_id' => $id, 'starts_at' => $event->starts_at, 'ends_at' => $event->ends_at])->id;
            }
            // Someone blocked by hand cannot be written into the paid hold's evidence; their reservation lives in this plan instead.
            $blocked = $joint && \App\Models\ResourceBlock::whereIn('resource_id', $team)->whereNull('released_at')
                ->where('starts_at', '<', TeamSlots::window($event)[1])->where('ends_at', '>', TeamSlots::window($event)[0])->exists();
            if ($joint && $complete && $jointCurrent && ! $blocked) {
                foreach ($jointRows->where('kind', 'staff') as $id => $row) {
                    if (! $row['owned'] || in_array($id, $team, true)) continue;
                    ResourceReservation::whereKey($row['reservation_id'])->where('event_id', $eventId)->delete();
                    $jointRows->forget($id);
                }
                foreach (ResourceReservation::where('event_id', $eventId)->whereIn('resource_id', $team)->orderBy('resource_id')->get() as $reservation) {
                    $id = $reservation->resource_id;
                    if ($jointRows->has($id)) continue;
                    $jointRows->put($id, ['resource_id' => $id, 'resource_version' => $units[$id]->version, 'kind' => 'staff',
                        'reservation_id' => $reservation->id, 'owned' => in_array($reservation->id, $created, true)]);
                }
                $created = array_values(array_diff($created, $jointRows->pluck('reservation_id')->all()));
                $rows = $jointRows->sortKeys()->values()->all();
                if ($rows !== $held['rows']) {
                    JointCapacityHolds::append($joint, [...$held, 'rows' => $rows, 'reason' => 'staff_replanned']);
                    $jointHolds->verify($joint, $event);
                }
            }
            $slots = $people->map(fn ($s) => [...$s, 'resource_id' => isset($d['people'][$s['key']]) && $d['people'][$s['key']] ? (int) $d['people'][$s['key']] : null,
                ...(in_array($s['key'], $skipped, true) ? ['skipped' => true] : [])])->values()->all();
            $payload = ['event_id' => $event->id, 'slots' => $slots, 'costumes' => $costumes, 'driver' => $driver?->id, 'external' => $external];
            $before = $plan?->only(['slots', 'costumes', 'driver_resource_id', 'external_driver']) ?? [];
            $values = ['version' => ($plan?->version ?? 0) + 1, 'slots' => $slots, 'costumes' => $costumes, 'driver_resource_id' => $driver?->id, 'external_driver' => $external,
                'reservation_ids' => $created, 'payload_sha256' => MutationKey::hash($payload), 'assigned_by' => $actor->id];
            $plan = $plan ? tap($plan)->update($values) : EventTeamPlan::create(['event_id' => $event->id, ...$values]);
            Audit::recordFor($actor, 'event.team_assigned', $event, $before, ['plan_version' => $plan->version, 'people' => $team, 'driver' => $driver?->id, 'external_driver' => $external, 'owner_override' => $override, 'authorized_issues' => $issues]);
            MutationKey::store($scope, $key, $hash, 'event_team_plan', $plan->id);
            return $plan;
        }, 3);
    }
}
