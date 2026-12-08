<?php
namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Tests\TestCase;

/** Owner 2026-11-26: the automatic HoneyBook → CRM sync door. */
class HoneyBookSyncTest extends TestCase
{
    use DatabaseMigrations;

    private string $secret = 'synthetic-sync-secret-0123456789abcdef';

    private function send(?string $token, string $body)
    {
        return $this->call('POST', '/sync/honeybook', [], [], [], array_filter(['CONTENT_TYPE' => 'text/csv', 'HTTP_AUTHORIZATION' => $token ? 'Bearer '.$token : null]), $body);
    }

    public function test_the_door_is_closed_when_off_and_refuses_a_wrong_secret(): void
    {
        $csv = implode(',', \App\Services\Imports\HoneyBookFutureSource::HEADERS)."\n";
        $this->send($this->secret, $csv)->assertNotFound();
        config(['waoo.honeybook_sync_enabled' => true, 'waoo.honeybook_sync_token_sha256' => hash('sha256', $this->secret)]);
        $this->send(null, $csv)->assertUnauthorized();
        $this->send('wrong-secret-wrong-secret-wrong-secret', $csv)->assertUnauthorized();
        \App\Models\User::factory()->create(['id' => 1, 'role' => 'owner_admin', 'active' => true, 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $this->send($this->secret, $csv)->assertOk()->assertJsonPath('status', 'ok');
        $this->send($this->secret, $csv."incomplete,row\n")->assertUnprocessable();
        $this->send($this->secret, str_repeat('x', 1_048_577))->assertStatus(413);
        $this->assertDatabaseCount('honeybook_sync_runs', 1);
    }

    public function test_a_new_party_without_address_waits_for_review(): void
    {
        config(['waoo.honeybook_sync_enabled' => true, 'waoo.honeybook_sync_token_sha256' => hash('sha256', $this->secret)]);
        \App\Models\User::factory()->create(['id' => 1, 'role' => 'owner_admin', 'active' => true, 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $h = \App\Services\Imports\HoneyBookFutureSource::HEADERS;
        $row = array_fill_keys($h, '');
        $row = [...$row, 'honeybook_project_id' => 'hb-fixture-1', 'project_name' => 'Waoo Package 12/13 Lucía Hernández', 'status' => 'confirmed', 'client_first_name' => 'Lucía', 'client_last_name' => 'Hernández',
            'client_email' => 'lucia@example.test', 'event_date' => now('America/Chicago')->addDays(20)->toDateString(), 'start_time' => '13:00', 'end_time' => '15:00',
            'services' => 'Waoo Package', 'package_total' => '950.00', 'travel_fee' => '0.00', 'discount' => '0.00', 'total' => '950.00', 'amount_paid' => '0.00', 'balance' => '950.00', 'contract_signed' => 'no'];
        $csv = implode(',', $h)."\n".implode(',', array_map(fn ($k) => '"'.str_replace('"', '""', $row[$k]).'"', $h))."\n";
        $this->send($this->secret, $csv)->assertOk()->assertJsonPath('status', 'review')->assertJsonPath('counts.review', 1);
        $this->assertDatabaseCount('events', 0);
        $paid = [...$row, 'amount_paid' => '475.00', 'balance' => '475.00', 'contract_signed' => 'yes'];
        $csv = implode(',', $h)."\n".implode(',', array_map(fn ($k) => '"'.str_replace('"', '""', $paid[$k]).'"', $h))."\n";
        // Owner 2026-11-26: a paid new party is imported automatically, but without an address it still waits for review.
        $this->send($this->secret, $csv)->assertOk()->assertJsonPath('status', 'review')->assertJsonPath('counts.review', 1);
        $this->assertDatabaseCount('events', 0);
    }

    public function test_a_same_day_time_change_moves_the_party_and_its_reservations(): void
    {
        // Owner 2026-12-01: Elsa/Anna/Olaf moved 4:00–7:00 → 3:30–6:30 in HoneyBook; the 12-hour sync applies it.
        $owner = \App\Models\User::factory()->create(['role' => 'owner_admin', 'active' => true]); $this->actingAs($owner);
        $c = \App\Models\Customer::create(['name' => 'Jennifer López', 'locale' => 'en']);
        $s = \Carbon\CarbonImmutable::parse('2030-12-07 16:00', 'America/Chicago')->utc();
        $e = \App\Models\Event::create(['customer_id' => $c->id, 'title' => 'Waoo Elsa', 'starts_at' => $s, 'ends_at' => $s->addHours(3), 'timezone' => 'America/Chicago', 'address' => '1 Main St', 'setup_minutes' => 15, 'breakdown_minutes' => 15, 'travel_fee_cents' => 0]);
        $e->status = 'capacity_reserved'; $e->save();
        $e->refresh();
        $originalVersion = $e->version;
        $staleEvent = clone $e;
        $unit = \App\Models\Resource::create(['code' => 'X1', 'name' => 'Ana', 'kind' => 'staff', 'status' => 'active', 'skills' => ['host']]);
        \App\Models\ResourceReservation::create(['event_id' => $e->id, 'resource_id' => $unit->id, 'starts_at' => $e->starts_at, 'ends_at' => $e->ends_at]);
        $sync = app(\App\Services\Imports\HoneyBookSync::class);
        $apply = (new \ReflectionClass($sync))->getMethod('applyTime');
        $this->assertTrue($apply->invoke($sync, $e, ['start_time' => '15:30', 'end_time' => '18:30'], 'Waoo Elsa'));
        $e->refresh();
        $this->assertSame($originalVersion + 1, $e->version);
        $this->assertSame('15:30', $e->starts_at->setTimezone('America/Chicago')->format('H:i'));
        $this->assertSame('18:30', $e->ends_at->setTimezone('America/Chicago')->format('H:i'));
        $this->assertTrue(\App\Models\ResourceReservation::where('event_id', $e->id)->first()->starts_at->equalTo($e->starts_at));
        $this->assertDatabaseHas('audit_entries', ['action' => 'event.honeybook_time_synced']);
        $this->assertTrue($apply->invoke($sync, $e, ['start_time' => '15:30', 'end_time' => '18:30'], 'Waoo Elsa')); // next sync: already applied
        $this->assertFalse($apply->invoke($sync, $staleEvent, ['start_time' => '14:30', 'end_time' => '17:30'], 'Waoo Elsa'));
        $this->assertSame($originalVersion + 1, $e->fresh()->version);
        $this->assertDatabaseCount('audit_entries', 1);
        $this->assertFalse($apply->invoke($sync, $e, ['start_time' => '18:30', 'end_time' => '15:30'], 'Waoo Elsa')); // nonsense stays for review
        $set = (new \ReflectionClass($sync))->getMethod('characterSet');
        $this->assertSame($set->invoke($sync, 'Elsa, Anna, Olaf'), $set->invoke($sync, 'Olaf & Elsa y Ana'));
    }
}
