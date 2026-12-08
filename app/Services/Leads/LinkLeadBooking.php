<?php
namespace App\Services\Leads;

use App\Exceptions\RecordWriteRejected;
use App\Models\{Event, Lead, User};
use App\Services\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Log};

/**
 * Owner 2026-12-08: a website lead becomes «Reservado» when the client really booked, even when the booking was made
 * apart from the lead (Reserva rápida, a quote, HoneyBook). Two ways: automatically when exactly one confirmed booking on the requested date has a customer
 * has the same phone or email as an open lead, and by hand with «Ya reservó» (pick the booking). Never creates a booking.
 */
final class LinkLeadBooking
{
    /** Same meaning as Reportes: a confirmed or completed event is a booking. */
    public const CONFIRMED = ['capacity_reserved', 'completed'];
    public const OPEN = ['new', 'contacted', 'quoted'];
    /** Leads older than this are left alone by the automatic match (the owner can still link them by hand). */
    private const AUTO_DAYS = 120;

    /** Links one lead to one confirmed booking chosen by the owner. Also allowed for a lead marked «Perdido». */
    public function execute(User $actor, int $leadId, int $eventId, int $expectedVersion): Lead
    {
        $actor = LeadAccess::owner($actor);
        return DB::transaction(function () use ($actor, $leadId, $eventId, $expectedVersion) {
            $lead = Lead::whereKey($leadId)->lockForUpdate()->firstOrFail();
            RecordWriteRejected::unless($lead->version === $expectedVersion, 409, 'El prospecto cambió. Recarga antes de guardar.');
            RecordWriteRejected::unless($lead->booked_event_id === null && in_array($lead->status, [...self::OPEN, 'lost'], true), 409, 'Este prospecto ya está reservado.');
            $event = Event::whereKey($eventId)->first();
            RecordWriteRejected::unless($event && in_array($event->status, self::CONFIRMED, true), 422, 'Elige una reserva confirmada.');
            return self::link($lead, $event, $actor, 'owner');
        }, 3);
    }

    /** Scheduler (every 5 min) and the one-time catch-up: links open leads whose phone or email matches a confirmed booking made after the lead. */
    public static function sweep(): int
    {
        $n = 0;
        $leads = Lead::with('submission')->whereIn('status', self::OPEN)->whereNull('booked_event_id')
            ->where('created_at', '>=', now()->subDays(self::AUTO_DAYS))->orderBy('id')->get();
        foreach ($leads as $lead) {
            try {
                $date = $lead->submission?->payload['event_date'] ?? null;
                if (! $date) continue;

                $matches = self::matches($lead)->filter(fn (Event $event) =>
                    $event->starts_at?->setTimezone($event->timezone ?: 'America/Chicago')->toDateString() === $date
                );
                if ($matches->count() !== 1) continue;

                $candidate = $matches->first();
                $linked = DB::transaction(function () use ($lead, $candidate): bool {
                    $fresh = Lead::whereKey($lead->id)->lockForUpdate()->first();
                    if (! $fresh || $fresh->booked_event_id !== null || ! in_array($fresh->status, self::OPEN, true)) return false;

                    $event = Event::whereKey($candidate->id)->lockForUpdate()->first();
                    if (! $event || ! in_array($event->status, self::CONFIRMED, true)
                        || $event->customer_id !== $candidate->customer_id
                        || ! $event->starts_at?->equalTo($candidate->starts_at)
                        || $event->timezone !== $candidate->timezone) return false;

                    self::link($fresh, $event, null, 'phone_or_email');
                    return true;
                }, 3);
                $n += (int) $linked;
            } catch (\Throwable $e) {
                Log::warning('lead.auto_link_failed', ['lead_id' => $lead->id]);
            }
        }
        return $n;
    }

    /**
     * Confirmed bookings whose customer has this lead's phone or email, created from one hour before the lead on, closest to
     * the date the client asked for first. Used for the automatic link and to list the best choices first in «Ya reservó».
     */
    public static function matches(Lead $lead): Collection
    {
        $ids = self::customerIds($lead);
        if ($ids === []) return collect();
        $wanted = null;
        try { $wanted = CarbonImmutable::parse((string) ($lead->submission?->payload['event_date'] ?? '')); } catch (\Throwable) {}
        return Event::with('customer')->whereIn('customer_id', $ids)->whereIn('status', self::CONFIRMED)
            ->where('created_at', '>=', $lead->created_at->subHour())->get()
            ->sortBy(fn (Event $e) => [$wanted && $e->starts_at ? abs($e->starts_at->diffInDays($wanted)) : 9999, $e->id])->values();
    }

    /** Choices for «Ya reservó»: matching bookings first, then every other confirmed booking from the lead's time on. */
    public static function choices(Lead $lead): array
    {
        $lead->loadMissing('submission');
        $first = self::matches($lead);
        $rest = Event::with('customer')->whereIn('status', self::CONFIRMED)->whereNotIn('id', $first->pluck('id'))
            ->where('starts_at', '>=', $lead->created_at->subDays(7))->orderBy('starts_at')->limit(300)->get();
        $label = fn (Event $e, bool $match) => trim(($e->customer?->name ?? 'Cliente').' — '
            .($e->starts_at ? $e->starts_at->setTimezone($e->timezone ?: 'America/Chicago')->locale('es')->translatedFormat('D j M Y') : 'sin fecha'))
            .($match ? ' (mismo teléfono o correo)' : '');
        $out = [];
        foreach ($first as $e) $out[$e->id] = $label($e, true);
        foreach ($rest as $e) $out[$e->id] = $label($e, false);
        return $out;
    }

    private static function link(Lead $lead, Event $event, ?User $actor, string $how): Lead
    {
        $before = $lead->only(['status', 'version', 'booked_event_id']);
        $lead->forceFill(['status' => 'booked', 'booked_event_id' => $event->id, 'version' => $lead->version + 1])->save();
        \App\Models\LeadLossReason::where('lead_id', $lead->id)->delete();
        $after = [...$lead->only(['status', 'version', 'booked_event_id']), 'linked_by' => $how];
        $actor ? Audit::recordFor($actor, 'lead.booked', $lead, $before, $after) : Audit::recordSystem('lead.booked', $lead, $before, $after);
        return $lead;
    }

    /** @return list<int> */
    private static function customerIds(Lead $lead): array
    {
        $p = $lead->submission?->payload ?? [];
        $email = mb_strtolower(trim((string) ($p['email'] ?? '')));
        $phone = self::phone($p['phone'] ?? null);
        if ($email === '' && $phone === null) return [];
        $ids = [];
        foreach (DB::table('customers')->select(['id', 'email', 'phone'])->cursor() as $c) {
            if (($email !== '' && mb_strtolower(trim((string) $c->email)) === $email) || ($phone !== null && self::phone($c->phone) === $phone)) $ids[] = (int) $c->id;
        }
        return $ids;
    }

    private static function phone(?string $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);
        if (strlen($digits) === 11 && str_starts_with($digits, '1')) $digits = substr($digits, 1);
        return strlen($digits) >= 7 ? $digits : null;
    }
}
