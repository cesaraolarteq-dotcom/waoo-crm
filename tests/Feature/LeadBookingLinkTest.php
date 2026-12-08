<?php
namespace Tests\Feature;

use App\Filament\Pages\Leads;
use App\Models\{Customer, Event, Lead, LeadLossReason, User};
use App\Services\Leads\{LinkLeadBooking, ReceiveWebsiteLead};
use App\Exceptions\RecordWriteRejected;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner 2026-12-08: a lead becomes «Reservado» when the client booked apart from it — by itself (same phone/email) or with «Ya reservó». */
class LeadBookingLinkTest extends TestCase
{
    use RefreshDatabase;
    private string $secret = 'fictional-lead-test-secret-0000000000000000';
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp(); $this->travelTo(CarbonImmutable::parse('2026-12-08 10:00:00', 'America/Chicago'));
        config(['waoo.sandbox_finance' => true, 'waoo.sandbox_lead_intake' => true, 'waoo.lead_shared_secret' => $this->secret]);
        $this->owner = User::factory()->create(['role' => 'owner_admin', 'active' => true, 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($this->owner); Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function lead(string $name, string $phone, string $email, string $date): Lead
    {
        $body = json_encode(['name' => $name, 'phone' => $phone, 'email' => $email, 'event_date' => $date, 'start_time' => null, 'zip' => '77493',
            'event_type' => 'birthday', 'package' => 'Estrella', 'message' => null, 'travel_estimate_text' => null, 'locale' => 'es', 'consent' => null,
            'demand_flag' => 'unknown', 'submitted_at' => now()->subMinute()->toIso8601String(), 'page' => '/contact']);
        $key = (string) Str::uuid(); $at = (string) now()->getTimestamp();
        return app(ReceiveWebsiteLead::class)->execute($body, $at, $key, 'sha256='.hash_hmac('sha256', $at."\n".$key."\n".$body, $this->secret));
    }

    private function booking(string $name, ?string $phone, ?string $email, string $start, string $status = 'capacity_reserved'): Event
    {
        $c = Customer::create(['name' => $name, 'phone' => $phone, 'email' => $email, 'locale' => 'es']);
        $e = new Event(['customer_id' => $c->id, 'title' => 'Fiesta', 'starts_at' => $start, 'ends_at' => CarbonImmutable::parse($start)->addHours(2)]);
        $e->forceFill(['customer_id' => $c->id, 'status' => $status, 'starts_at' => $start, 'ends_at' => CarbonImmutable::parse($start)->addHours(2)])->save();
        return $e;
    }

    public function test_a_booking_with_the_same_phone_or_email_marks_the_lead_booked_by_itself(): void
    {
        $byPhone = $this->lead('María González', '+1 (346) 555-0199', 'maria@example.invalid', '2026-12-20');
        $byEmail = $this->lead('Laura Pérez', '713-555-0100', 'Laura@Example.invalid', '2026-12-27');
        $draftOnly = $this->lead('Ana Torres', '281-555-0111', 'ana@example.invalid', '2026-12-19');
        $nobody = $this->lead('Sofía Ramírez', '832-555-0122', 'sofia@example.invalid', '2026-12-13');
        $this->travel(2)->hours();
        $this->booking('Maria Gonzalez', '3465550199', null, '2026-12-21 02:00:00');
        $far = $this->booking('Laura P', null, 'laura@example.invalid', '2027-03-01 21:00:00');
        $near = Event::create(['customer_id' => $far->customer_id, 'title' => 'Fiesta', 'starts_at' => '2026-12-27 21:00:00', 'ends_at' => '2026-12-27 23:00:00']);
        $near->forceFill(['status' => 'capacity_reserved'])->save();
        $this->booking('Ana Torres', '281-555-0111', null, '2026-12-19 21:00:00', 'draft'); // a quote, not a booking
        $this->booking('Otra Persona', '999-555-0000', 'otra@example.invalid', '2026-12-13 21:00:00');

        $this->assertSame(2, LinkLeadBooking::sweep());
        $this->assertSame(['booked', 2], [$byPhone->fresh()->status, $byPhone->fresh()->version]);
        $this->assertSame($near->id, $byEmail->fresh()->booked_event_id); // the only booking on the requested local date
        $this->assertSame('new', $draftOnly->fresh()->status);
        $this->assertSame('new', $nobody->fresh()->status);
        $this->assertSame(0, LinkLeadBooking::sweep());
        $this->assertDatabaseHas('audit_entries', ['action' => 'lead.booked', 'subject_id' => $byPhone->id]);
    }

    public function test_different_dates_and_multiple_bookings_on_the_requested_date_require_manual_linking(): void
    {
        $otherDate = $this->lead('María González', '346-555-0199', 'maria@example.invalid', '2026-12-20');
        $ambiguous = $this->lead('Laura Pérez', '713-555-0100', 'laura@example.invalid', '2026-12-27');
        $this->travel(2)->hours();
        $this->booking('María González', '346-555-0199', null, '2026-12-21 21:00:00');
        $this->booking('Laura Pérez', '713-555-0100', null, '2026-12-27 19:00:00');
        $this->booking('Laura Pérez', null, 'laura@example.invalid', '2026-12-27 22:00:00');

        $this->assertSame(0, LinkLeadBooking::sweep());
        $this->assertNull($otherDate->fresh()->booked_event_id);
        $this->assertNull($ambiguous->fresh()->booked_event_id);
        $this->assertCount(3, LinkLeadBooking::choices($ambiguous->fresh()));
    }

    public function test_a_booking_made_before_the_lead_or_a_lead_marked_lost_is_not_linked_automatically(): void
    {
        $this->booking('Cliente Antigua', '346-555-0199', null, '2026-11-01 21:00:00'); // last year's party, booked before this request
        $this->travel(1)->days();
        $lead = $this->lead('Cliente Antigua', '346-555-0199', 'antigua@example.invalid', '2026-12-20');
        $lost = $this->lead('Pedro Ruiz', '346-555-0222', 'pedro@example.invalid', '2026-12-20');
        $lost->forceFill(['status' => 'lost'])->save();
        $this->travel(1)->hours();
        $this->booking('Pedro Ruiz', '346-555-0222', null, '2026-12-20 21:00:00');
        $this->assertSame(0, LinkLeadBooking::sweep());
        $this->assertSame('new', $lead->fresh()->status);
        $this->assertSame('lost', $lost->fresh()->status);
    }

    public function test_owner_marks_ya_reservo_with_a_booking_under_another_phone(): void
    {
        $lead = $this->lead('Rafaela Gómez', '346-555-0300', 'rafaela@example.invalid', '2026-12-26');
        $lead->forceFill(['status' => 'lost'])->save(); LeadLossReason::sync($lead->id, 'lost', array_key_first(LeadLossReason::LABELS), $this->owner->id);
        $other = $this->booking('Rafaela G (esposo)', '713-555-0999', null, '2026-12-26 21:00:00');
        $draft = $this->booking('Rafaela borrador', '713-555-0888', null, '2026-12-26 21:00:00', 'draft');
        $choices = LinkLeadBooking::choices($lead->fresh());
        $this->assertArrayHasKey($other->id, $choices);
        $this->assertArrayNotHasKey($draft->id, $choices);

        Livewire::test(Leads::class, ['status' => 'lost'])->assertSee('Ya reservó')->callAction('booked', ['event_id' => $other->id], ['id' => $lead->id])->assertHasNoActionErrors();
        $this->assertSame(['booked', $other->id], [$lead->fresh()->status, $lead->fresh()->booked_event_id]);
        $this->assertDatabaseCount('lead_loss_reasons', 0);
        $this->assertSame(1, Event::where('status', 'capacity_reserved')->count()); // no second booking was created

        $this->expectException(RecordWriteRejected::class);
        app(LinkLeadBooking::class)->execute($this->owner, $lead->id, $other->id, $lead->fresh()->version);
    }

    public function test_a_draft_cannot_be_chosen_as_the_booking(): void
    {
        $lead = $this->lead('Lucía Vargas', '346-555-0400', 'lucia@example.invalid', '2026-12-26');
        $draft = $this->booking('Lucía Vargas', '346-555-0400', null, '2026-12-26 21:00:00', 'draft');
        $this->expectException(RecordWriteRejected::class);
        app(LinkLeadBooking::class)->execute($this->owner, $lead->id, $draft->id, 1);
    }
}
