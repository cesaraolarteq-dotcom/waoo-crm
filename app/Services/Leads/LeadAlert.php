<?php
namespace App\Services\Leads;

use App\Models\{Lead, OutboundMessage, OutboundMessageState};
use App\Services\Mail\{CampaignOutbox, MailGuard};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Owner 2026-12-08: «Nueva cotización» alert to César for every website request. The website's own email reaches
 * sales@waooparty.com but Hostinger blocks its forward to Gmail as spam, so the CRM sends its own alert through the
 * same outbox as every other CRM email (Resend, allowlisted owner addresses only). Internal text: owner-only, Spanish.
 */
final class LeadAlert
{
    public const TEMPLATE = 'owner_new_lead';

    /** Owner addresses that receive the alert: WAOO_LEAD_ALERT_TO when set, otherwise every allowlisted owner/test address. */
    public static function recipients(): array
    {
        $set = (array) config('waoo.lead_alert_recipients', []);
        $list = $set !== [] ? $set : MailGuard::allowlist();
        return array_values(array_unique(array_filter(array_map(fn ($r) => mb_strtolower(trim((string) $r)), $list),
            fn ($r) => filter_var($r, FILTER_VALIDATE_EMAIL) !== false && MailGuard::allows($r, self::TEMPLATE))));
    }

    /** Plans the alert after the lead is saved. Never throws: a lead must never be lost because of an email. */
    public static function plan(Lead $lead): int
    {
        try {
            $lead->loadMissing('submission');
            $mail = self::render($lead);
            $n = 0;
            foreach (self::recipients() as $to) {
                if (! CampaignOutbox::canPlan($to, self::TEMPLATE)) continue;
                MailGuard::transaction(fn () => CampaignOutbox::plan(self::TEMPLATE, 'lead-alert|'.$lead->id.'|'.$to, $to, 'es', $mail));
                $n++;
            }
            return $n;
        } catch (\Throwable) {
            Log::warning('lead.alert_plan_failed', ['lead_id' => $lead->id]);
            return 0;
        }
    }

    /** Sends planned alerts (scheduler, every minute). Only alerts from the last day, so an old outage never floods the inbox. */
    public static function sweep(): int
    {
        $ids = OutboundMessage::where('template_key', self::TEMPLATE)->where('created_at', '>=', now()->subDay())
            ->whereIn('id', OutboundMessageState::where('status', 'scheduled')->select('outbound_message_id'))
            ->orderBy('id')->limit(20)->pluck('id');
        $outbox = app(CampaignOutbox::class);
        foreach ($ids as $id) $outbox->dispatch($id);
        return $ids->count();
    }

    /** @return array{subject:string,html:string,text:string} */
    public static function render(Lead $lead): array
    {
        $p = $lead->submission?->payload ?? [];
        $clean = fn ($v) => trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) $v));
        $date = '';
        try { $date = CarbonImmutable::parse((string) ($p['event_date'] ?? ''))->locale('es')->translatedFormat('l j \d\e F Y'); } catch (\Throwable) {}
        $time = '';
        if (filled($p['start_time'] ?? null)) { try { $time = CarbonImmutable::createFromFormat('H:i', $p['start_time'])->format('g:i A'); } catch (\Throwable) {} }
        $demand = ['filling' => 'ya hay fiestas ese día', 'full' => 'fecha de alta demanda'][$p['demand_flag'] ?? ''] ?? null;
        $rows = array_filter([
            'Nombre' => $clean($p['name'] ?? ''),
            'Teléfono' => $clean($p['phone'] ?? ''),
            'Correo' => $clean($p['email'] ?? ''),
            'Fecha' => $date !== '' ? $date.($demand ? ' ('.$demand.')' : '') : $clean($p['event_date'] ?? ''),
            'Hora' => $time,
            'Código postal' => $clean($p['zip'] ?? ''),
            'Tipo de evento' => ($p['event_type'] ?? '') === 'unspecified' ? '' : $clean($p['event_type'] ?? ''),
            'Paquete' => ($p['package'] ?? '') === 'unspecified' ? '' : $clean($p['package'] ?? ''),
            'Costo de transporte en la web' => $clean($p['travel_estimate_text'] ?? ''),
            'Idioma' => ($p['locale'] ?? '') === 'en' ? 'Inglés' : 'Español',
            'Llegó por' => LeadSource::label($p) ?? '',
        ], fn ($v) => $v !== '');
        $message = trim((string) ($p['message'] ?? ''));
        $url = rtrim((string) config('app.url'), '/').'/admin/prospectos';
        $name = $rows['Nombre'] ?? 'Cliente';
        $subject = mb_substr('Nueva cotización — '.$name.($date !== '' ? ' ('.CarbonImmutable::parse($p['event_date'])->format('n/j').')' : ''), 0, 120);

        $text = "Entró una nueva cotización desde la web:\n\n";
        foreach ($rows as $k => $v) $text .= $k.': '.$v."\n";
        $text .= "\nMensaje:\n".($message !== '' ? $message : '(ninguno)')."\n\nVer en el CRM: ".$url."\n";

        $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#1a1a2e;max-width:560px">'
            .'<p style="font-size:18px;font-weight:bold;margin:0 0 12px">Nueva cotización desde la web</p><table style="border-collapse:collapse">';
        foreach ($rows as $k => $v) {
            $cell = e($v);
            if ($k === 'Teléfono') $cell = '<a href="tel:'.e(preg_replace('/[^0-9+]/', '', $v)).'">'.$cell.'</a>';
            if ($k === 'Correo') $cell = '<a href="mailto:'.e($v).'">'.$cell.'</a>';
            $html .= '<tr><td style="padding:4px 12px 4px 0;color:#666;vertical-align:top">'.e($k).'</td><td style="padding:4px 0">'.$cell.'</td></tr>';
        }
        $html .= '</table><p style="margin:14px 0 4px;color:#666">Mensaje</p><p style="margin:0;white-space:pre-wrap">'.e($message !== '' ? $message : '(ninguno)').'</p>'
            .'<p style="margin:20px 0 0"><a href="'.e($url).'" style="background:#f5c518;color:#1a1a2e;padding:10px 16px;border-radius:8px;text-decoration:none;font-weight:bold">Ver en el CRM</a></p></div>';

        return ['subject' => $subject, 'html' => $html, 'text' => $text];
    }
}
