<?php
namespace Tests\Feature;

use App\Models\{OutboundMessage, OutboundMessageState};
use App\Services\Leads\{LeadAlert, ReceiveWebsiteLead};
use App\Services\Mail\MailTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\FakeMailTransport;
use Tests\TestCase;

/** Owner 2026-12-08: the CRM emails César a «Nueva cotización» alert for every website request. */
class LeadAlertTest extends TestCase
{
    use RefreshDatabase;
    private string $secret = 'fictional-lead-test-secret-0000000000000000';
    private FakeMailTransport $transport;

    protected function setUp(): void
    {
        parent::setUp(); $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-08 10:00:00', 'America/Chicago'));
        config(['waoo.sandbox_lead_intake' => true, 'waoo.lead_shared_secret' => $this->secret, 'waoo.sandbox_mail' => true,
            'waoo.mail_test_recipients' => ['personal@example.invalid'], 'waoo.lead_alert_recipients' => ['business@example.invalid'], 'app.url' => 'https://crm.example.invalid']);
        $this->transport = new FakeMailTransport(); $this->app->instance(MailTransport::class, $this->transport);
    }

    private function receive(array $over = [], ?string $key = null)
    {
        $body = json_encode([...['name' => 'María González', 'phone' => '+1 (346) 555-0199', 'email' => 'maria@example.invalid', 'event_date' => '2026-12-27',
            'start_time' => '15:30', 'zip' => '77493', 'event_type' => 'birthday', 'package' => 'Estrella', 'message' => 'Quiero al <Grinch>',
            'travel_estimate_text' => null, 'locale' => 'es', 'consent' => null, 'demand_flag' => 'filling',
            'submitted_at' => now()->subMinute()->toIso8601String(), 'page' => '/contact',
            'attribution' => ['channel' => 'google_ads', 'term' => 'grinch party']], ...$over]);
        $key ??= (string) Str::uuid(); $at = (string) now()->getTimestamp();
        return app(ReceiveWebsiteLead::class)->execute($body, $at, $key, 'sha256='.hash_hmac('sha256', $at."\n".$key."\n".$body, $this->secret));
    }

    public function test_each_website_request_sends_one_alert_to_the_owner(): void
    {
        $key = (string) Str::uuid();
        $lead = $this->receive([], $key);
        $this->receive([], $key); // website retry of the same request: no second alert
        $m = OutboundMessage::sole();
        $this->assertSame(LeadAlert::TEMPLATE, $m->template_key);
        $this->assertSame('business@example.invalid', $m->payload['recipient']); // never the personal test address
        $this->assertStringStartsWith('Nueva cotización — María González (12/27)', $m->payload['subject']);
        $this->assertStringContainsString('3:30 PM', $m->payload['text']);
        $this->assertStringContainsString('Anuncio de Google · buscó «grinch party»', $m->payload['text']);
        $this->assertStringContainsString('https://crm.example.invalid/admin/prospectos', $m->payload['text']);
        $this->assertStringContainsString('Quiero al &lt;Grinch&gt;', $m->payload['html']);
        $this->assertStringNotContainsString('<Grinch>', $m->payload['html']);

        $this->assertSame(1, LeadAlert::sweep());
        $this->assertSame([$m->id], $this->transport->sent);
        $this->assertSame('sent', OutboundMessageState::where('outbound_message_id', $m->id)->value('status'));
        $this->assertSame(0, LeadAlert::sweep());
        $this->assertSame('new', $lead->fresh()->status);
    }

    public function test_no_alert_without_the_business_inbox_and_never_blocks_the_lead(): void
    {
        config(['waoo.lead_alert_recipients' => []]);
        $this->receive();
        $this->assertDatabaseCount('leads', 1);
        $this->assertDatabaseCount('outbound_messages', 0);
        $this->assertFalse(\App\Services\Mail\MailGuard::allows('business@example.invalid', 'anniversary_main'));

        config(['waoo.lead_alert_recipients' => [], 'waoo.sandbox_mail' => false]);
        $this->app->instance(MailTransport::class, new \App\Services\Mail\DisabledMailTransport());
        $this->receive();
        $this->assertDatabaseCount('leads', 2);
        $this->assertDatabaseCount('outbound_messages', 0);
    }

    public function test_a_recent_website_retry_repairs_a_missing_alert_without_duplicating_the_lead(): void
    {
        $key = (string) Str::uuid();
        config(['waoo.lead_alert_recipients' => []]);
        $lead = $this->receive([], $key);
        $this->assertDatabaseCount('outbound_messages', 0);

        config(['waoo.lead_alert_recipients' => ['business@example.invalid']]);
        $this->assertSame($lead->id, $this->receive([], $key)->id);
        $this->receive([], $key);

        $this->assertDatabaseCount('leads', 1);
        $this->assertDatabaseCount('outbound_messages', 1);
    }

    public function test_alerts_older_than_a_day_are_not_sent_after_an_outage(): void
    {
        $this->receive();
        $this->travel(25)->hours();
        $this->assertSame(0, LeadAlert::sweep());
        $this->assertSame([], $this->transport->sent);
    }
}
