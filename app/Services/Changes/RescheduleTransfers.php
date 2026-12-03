<?php
namespace App\Services\Changes;

use App\Services\Availability\WebsiteCapacity;
use App\Exceptions\RecordWriteRejected;
use App\Models\{Event, ResourceBlock, ResourceReservation};
use App\Services\Finance\MutationKey;
use App\Services\Routing\DriveMinutes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Private, short-lived route proof. All provider I/O precedes the admission transaction. */
final class RescheduleTransfers
{
    public function prepare(Event $event, CarbonImmutable $start, ?array $resourceIds = null): array
    {
        RecordWriteRejected::unless(DB::transactionLevel() === 0, 409, 'Revisa el traslado antes de cambiar la fecha.');
        $snapshot = $this->snapshot($event, $start, false, $resourceIds);
        $routes = new DriveMinutes(3, 2.0);
        $proof = ['snapshot' => MutationKey::hash($snapshot), 'read_at' => now()->timestamp, 'routes' => [], 'warnings' => []];
        foreach ($this->edges($snapshot) as $key => [$from, $to, $resourceId]) {
            $routeKey = $from['id'].':'.$to['id'];
            if (array_key_exists($routeKey, $proof['routes'])) continue;
            $minutes = null;
            if ($from['breakdown'] !== null && $to['setup'] !== null && filled($from['address']) && filled($to['address'])) {
                $departure = CarbonImmutable::parse($from['end'])->addMinutes($from['breakdown']);
                $minutes = app()->bound('waoo.availability.drive')
                    ? app('waoo.availability.drive')($from['zip'], $to['zip'], $departure, $from['address'], $to['address'])
                    : $routes->betweenAddresses($from['address'], $to['address'], $departure);
            }
            $proof['routes'][$routeKey] = is_int($minutes) && $minutes >= 0 && $minutes <= 1440 ? $minutes : null;
            $warning = $this->warning($from, $to, $proof['routes'][$routeKey]);
            if ($warning !== null) $proof['warnings'][] = $warning;
        }
        return $proof;
    }

    private function warning(array $from, array $to, ?int $minutes): ?string
    {
        if (blank($from['address']) || blank($to['address'])) return 'Falta dirección, no se puede calcular el manejo';
        if ($minutes === null || $from['breakdown'] === null || $to['setup'] === null) return 'Traslado pendiente de revisión';
        $arrival = CarbonImmutable::parse($from['end'])->addMinutes($from['breakdown'] + $minutes);
        return $arrival->addMinutes(WebsiteCapacity::GAP_MINUTES + $to['setup'])->greaterThan(CarbonImmutable::parse($to['start']))
            ? 'No da tiempo de llegar' : null;
    }

    public function warnings(Event $event): array
    {
        if ($event->starts_at === null || $event->ends_at === null || $event->ends_at->isPast()) return [];
        try {
            return array_values(array_unique($this->prepare($event, CarbonImmutable::instance($event->starts_at))['warnings']));
        } catch (RecordWriteRejected) {
            return ['Traslado pendiente de revisión'];
        }
    }

    /** Caller holds the global admission mutex, event, and all its reserved resource rows. */
    public function assertFits(Event $event, CarbonImmutable $start, array $proof, ?array $resourceIds = null): void
    {
        RecordWriteRejected::unless(DB::transactionLevel() > 0, 409, 'No se pudo revisar la agenda.');
        $snapshot = $this->snapshot($event, $start, true, $resourceIds);
        RecordWriteRejected::unless(now()->timestamp >= $proof['read_at'] && now()->timestamp - $proof['read_at'] <= 120
            && hash_equals($proof['snapshot'], MutationKey::hash($snapshot)), 409, 'La agenda cambió mientras se revisaba el traslado. Vuelve a intentarlo.');
        $problems = $this->problems($snapshot, $proof);
        if ($problems !== []) throw new RecordWriteRejected(409, $problems[0], $problems);
    }

    /** @return list<string> every transfer problem, one line each */
    private function problems(array $snapshot, array $proof): array
    {
        $out = [];
        foreach ($this->edges($snapshot) as $key => [$from, $to, $resourceId]) {
            $minutes = $proof['routes'][$from['id'].':'.$to['id']] ?? null;
            if (blank($from['address']) || blank($to['address'])) { $out[] = 'Falta dirección, no se puede calcular el manejo'; continue; }
            if (! is_int($minutes) || $from['breakdown'] === null || $to['setup'] === null) { $out[] = 'No se pudo comprobar el traslado del recurso apartado. Revisa dirección, montaje y desmontaje.'; continue; }
            $departure = CarbonImmutable::parse($from['end'])->addMinutes($from['breakdown']);
            $arrival = $departure->addMinutes($minutes);
            if ($arrival->addMinutes(WebsiteCapacity::GAP_MINUTES + $to['setup'])->greaterThan(CarbonImmutable::parse($to['start']))) { $out[] = self::tightRoute($resourceId, $from, $to, $departure, (int) $minutes); continue; }
            if ($arrival->greaterThan($departure) && ResourceBlock::where('resource_id', $resourceId)->whereNull('released_at')
                ->where('starts_at', '<', $arrival)->where('ends_at', '>', $departure)->lockForUpdate()->exists()) $out[] = 'Un bloqueo del recurso impide el traslado entre fiestas.';
        }

        return array_values(array_unique($out));
    }

    private function snapshot(Event $event, CarbonImmutable $start, bool $lock, ?array $resourceIds = null): array
    {
        $ownQuery = ResourceReservation::where('event_id', $event->id)->orderBy('resource_id');
        $own = $resourceIds === null ? ($lock ? $ownQuery->lockForUpdate() : $ownQuery)->get()
            : collect($resourceIds)->map(fn($id)=>(int)$id)->unique()->sort()->values()->map(fn($id)=>(object)[
                'id'=>0,'resource_id'=>$id,'starts_at'=>$event->starts_at,'ends_at'=>$event->ends_at]);
        RecordWriteRejected::unless($own->count() <= 256, 409, 'La agenda requiere revisión por volumen.');
        $query = ResourceReservation::whereIn('resource_id', $own->pluck('resource_id'))->where('event_id', '!=', $event->id)
            ->with(['event' => fn ($q) => $lock ? $q->sharedLock() : $q])->orderBy('id')->limit(10001);
        $neighbors = ($lock ? $query->lockForUpdate() : $query)->get();
        RecordWriteRejected::unless($neighbors->count() <= 10000, 409, 'La agenda requiere revisión por volumen.');
        $candidate = $this->eventData($event);
        $candidate['start'] = $start->toIso8601String();
        $candidate['end'] = $start->addSeconds($event->starts_at->diffInSeconds($event->ends_at))->toIso8601String();
        return ['original' => $this->eventData($event), 'candidate' => $candidate,
            'own' => $own->map(fn ($r) => [$r->id, $r->resource_id, $r->starts_at->toIso8601String(), $r->ends_at->toIso8601String()])->all(),
            'neighbors' => $neighbors->map(fn ($r) => ['id' => $r->id, 'resource' => $r->resource_id,
                'start' => $r->starts_at->toIso8601String(), 'end' => $r->ends_at->toIso8601String(), 'event' => $this->eventData($r->event)])->all()];
    }

    private function eventData(Event $event): array
    {
        return ['id' => $event->id, 'version' => $event->version, 'status' => $event->status,
            'start' => $event->starts_at->toIso8601String(), 'end' => $event->ends_at->toIso8601String(),
            'setup' => $event->setup_minutes, 'breakdown' => $event->breakdown_minutes, 'address' => $event->address, 'zip' => $event->postal_code];
    }

    private function sameDay(array $a, array $b): bool
    {
        [$first, $second] = $a['end'] <= $b['start'] ? [$a, $b] : [$b, $a];
        return \App\Services\Scheduling\SameDayTransfer::needed(CarbonImmutable::parse($first['end']), CarbonImmutable::parse($second['start']));
    }

    /** Owner 2026-12-01: who, from which party to which, and by how much it does not fit. */
    private static function tightRoute(int $resourceId, array $from, array $to, CarbonImmutable $departure, int $minutes): string
    {
        $tz = 'America/Chicago'; $f = fn ($t) => CarbonImmutable::parse($t)->setTimezone($tz)->locale('es')->translatedFormat('g:i a');
        $who = \App\Models\Resource::whereKey($resourceId)->value('name') ?? 'Alguien';
        $a = \App\Models\Event::whereKey($from['id'])->value('title') ?? 'la fiesta anterior'; $b = \App\Models\Event::whereKey($to['id'])->value('title') ?? 'la siguiente';
        $ready = $departure->addMinutes($minutes + WebsiteCapacity::GAP_MINUTES + (int) $to['setup']);
        return "No cabe el traslado de {$who}: sale de «{$a}» a las ".$f($departure)." (con desmontaje), maneja {$minutes} min, +".WebsiteCapacity::GAP_MINUTES
            ." min y montaje {$to['setup']} min → estaría lista a las ".$f($ready).", pero «{$b}» empieza a las ".$f($to['start']).'.';
    }

    private function edges(array $snapshot): array
    {
        $candidate = $snapshot['candidate']; $edges = [];
        foreach ($snapshot['own'] as [, $resourceId]) {
            $before = null; $after = null;
            foreach ($snapshot['neighbors'] as $row) {
                if ($row['resource'] !== $resourceId) continue;
                $other = $row['event'];
                if ($other['status'] === 'cancelled') continue;
                // Only parties on the same working day need a route: 12 h covers any drive in the service area (70 mi max)
                // plus 30 min and setup. Without this, last week's party became a "previous stop" whose route can't be
                // looked up (departure in the past), and every staff member who had worked before was refused.
                if (! $this->sameDay($other, $candidate)) continue;
                if ($other['end'] <= $candidate['start'] && ($before === null || $other['end'] > $before['end'])) $before = $other;
                if ($other['start'] >= $candidate['end'] && ($after === null || $other['start'] < $after['start'])) $after = $other;
            }
            foreach ([[$before, $candidate], [$candidate, $after]] as [$from, $to]) {
                if ($from === null || $to === null) continue;
                // Include the unit so every resource's blocks are checked, even when its route is shared by the crew.
                $edges[$resourceId.':'.$from['id'].':'.$to['id']] = [$from, $to, $resourceId];
            }
        }
        return $edges;
    }
}
