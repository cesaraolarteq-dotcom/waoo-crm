<?php

namespace App\Filament\Pages;

use App\Exceptions\RecordWriteRejected;
use App\Filament\Support\{FinanceGate, Labels};
use App\Models\Lead;
use App\Services\Leads\{ReadLeads, UpdateLead};
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\{Select, Textarea};
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\{Locked, Url};

// LEAD-01 "Prospectos": requests from the website form, read through Codex's ReadLeads (owner only). Website text is
// untrusted and always escaped. Duplicate hints are hints, never merges. Converting opens Reserva rápida prefilled;
// the lead becomes "booked" only when that booking really saves.
class Leads extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;
    protected static string|\UnitEnum|null $navigationGroup = 'Vender';
    protected static ?string $navigationLabel = 'Prospectos';
    protected static ?int $navigationSort = 1;
    protected static ?string $slug = 'prospectos';
    protected static ?string $title = 'Prospectos de la web';
    protected string $view = 'filament.pages.leads';

    /** Website form event types (as sent) → [CRM event_type, Spanish label]. */
    public const EVENT_TYPES = ['Birthday' => ['birthday', 'Cumpleaños'], 'Baby Shower' => ['baby_shower', 'Baby shower'], 'Gender Reveal' => ['gender_reveal', 'Gender reveal'],
        'Corporate Event' => ['corporate', 'Corporativo'], 'Family Celebration' => ['other', 'Celebración familiar'], 'School Event' => ['other', 'Evento escolar'], 'Other' => ['other', 'Otro']];

    public const STATUS = ['new' => 'Nuevo', 'contacted' => 'Contactado', 'quoted' => 'Cotizado', 'booked' => 'Reservado', 'lost' => 'Perdido'];

    #[Url]
    public string $status = 'new';

    /** Page of the current filter (50 per page, the service's bound). Changing the filter goes back to page 1. */
    #[Url(as: 'pagina')]
    public int $leadPage = 1;

    public ?int $lastPage = null;

    public array $pageInfo = [];

    public function updatedStatus(): void
    {
        $this->leadPage = 1;
    }

    public function goToPage(int $page): void
    {
        $this->leadPage = max(1, min($page, $this->lastPage ?? $page));
    }

    /** The lead open in the "Actualizar" modal, as shown when it opened; a save sends this version only. */
    #[Locked]
    public ?int $editingLeadId = null;

    #[Locked]
    public ?int $editingLeadVersion = null;

    public static function canAccess(): bool
    {
        return parent::canAccess() && FinanceGate::enabled() && (bool) config('waoo.sandbox_lead_intake', false) && class_exists(ReadLeads::class);
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) return null;
        $n = Lead::where('status', 'new')->count();

        return $n ? (string) $n : null;
    }

    /** Owner 2026-11-26: «Sin terminar» — forms left halfway (name + phone), to follow up by WhatsApp. */
    public function drafts(): array
    {
        return \App\Services\Leads\ReceiveLeadDraft::open();
    }

    public function dismissDraft(int $id): void
    {
        \Illuminate\Support\Facades\DB::table('lead_drafts')->where('id', $id)->whereNull('dismissed_at')->update(['dismissed_at' => now(), 'updated_at' => now()]);
        Notification::make()->title('Listo, ya no aparece aquí.')->success()->send();
    }

    public function rows(): array
    {
        $page = app(ReadLeads::class)->index(Filament::auth()->user(), [...(array_key_exists($this->status, self::STATUS) ? ['status' => $this->status] : []),
            'per_page' => 50, 'page' => max(1, $this->leadPage)]);
        $this->lastPage = $page->lastPage();
        $this->pageInfo = ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem()];

        $reasons = \App\Models\LeadLossReason::whereIn('lead_id', collect($page->items())->pluck('id'))->pluck('reason', 'lead_id');

        return collect($page->items())->map(function ($l) use ($reasons) {
            $p = $l['submission']['payload'] ?? [];

            return (object) ['id' => $l['id'], 'status' => $l['status'], 'lost_reason' => $l['status'] === 'lost' ? ($reasons[$l['id']] ?? null) : null, 'version' => $l['version'], 'note' => $l['owner_note'] ?? null, 'event_id' => $l['booked_event_id'] ?? null,
                'name' => $p['name'] ?? '', 'phone' => $p['phone'] ?? '', 'email' => $p['email'] ?? '', 'date' => $p['event_date'] ?? null, 'time' => $p['start_time'] ?? null,
                'zip' => $p['zip'] ?? '', 'package' => in_array($p['package'] ?? '', ['', 'unspecified'], true) ? 'Sin elegir' : $p['package'],
                'type' => self::EVENT_TYPES[$p['event_type'] ?? ''][1] ?? (in_array($p['event_type'] ?? '', ['', 'unspecified'], true) ? 'Sin elegir' : $p['event_type']), 'message' => $p['message'] ?? null,
                'travel' => $p['travel_estimate_text'] ?? null, 'demand' => $p['demand_flag'] ?? 'unknown', 'locale' => $p['locale'] ?? 'es',
                'received' => isset($l['submission']['received_at']) ? Labels::when(\Carbon\CarbonImmutable::parse($l['submission']['received_at'])) : '',
                'hints' => $l['duplicate_hints'] ?? [], 'source' => \App\Services\Leads\LeadSource::label($p)];
        })->all();
    }

    /** Owner 2026-11-17: this month's website requests and bookings by where they came from (Google Ads, Google, Instagram…). */
    public function sourceSummary(): array
    {
        $start = \Carbon\CarbonImmutable::now('America/Chicago')->startOfMonth();
        $rows = \App\Services\Leads\LeadSource::summary($start, $start->addMonth());

        return collect($rows)->map(fn ($n, $c) => ['label' => \App\Services\Leads\LeadSource::LABELS[$c] ?? 'Sin dato (antes del 17 nov)', ...$n])->values()->all();
    }

    public function counts(): array
    {
        return Lead::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all();
    }

    /** Owner 2026-11-03: one tap after writing to a new lead (WhatsApp, call), instead of opening "Actualizar". */
    public function contactedAction(): Action
    {
        return Action::make('contacted')->label('Ya lo contacté')->icon('heroicon-o-check')->color('gray')->size('sm')
            ->action(function (array $arguments) {
                $lead = Lead::find((int) ($arguments['id'] ?? 0));
                if (! $lead || $lead->status !== 'new') return;
                try {
                    app(UpdateLead::class)->execute(Filament::auth()->user(), $lead->id, ['expected_version' => (int) $lead->version, 'status' => 'contacted']);
                } catch (ValidationException|RecordWriteRejected $e) {
                    Notification::make()->danger()->title('No se guardó')->body($e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage())->persistent()->send();

                    return;
                }
                Notification::make()->success()->title('Marcado como contactado')->body('Lo encuentras en «Contactados».')->send();
            });
    }

    /** Owner 2026-12-08: the client booked apart from this lead (Reserva rápida, quote, HoneyBook): pick that booking. */
    public function bookedAction(): Action
    {
        return Action::make('booked')->label('Ya reservó')->icon('heroicon-o-calendar-days')->color('gray')->size('sm')
            ->mountUsing(function (array $arguments, $schema) {
                $lead = Lead::findOrFail((int) ($arguments['id'] ?? 0));
                $this->editingLeadId = $lead->id;
                $this->editingLeadVersion = $lead->version;
                $schema->fill(['event_id' => array_key_first(\App\Services\Leads\LinkLeadBooking::choices($lead))]);
            })
            ->modalHeading('¿Con cuál reserva contrató?')
            ->modalDescription('El prospecto queda «Reservado» y conectado a esa reserva. No se crea otra reserva.')
            ->schema([
                Select::make('event_id')->label('Reserva')->native(false)->searchable()->required()
                    ->options(fn () => $this->editingLeadId ? \App\Services\Leads\LinkLeadBooking::choices(Lead::findOrFail($this->editingLeadId)) : [])
                    ->helperText('Primero salen las reservas con el mismo teléfono o correo. Si no está, búscala por nombre.'),
            ])
            ->modalSubmitActionLabel('Marcar como reservado')
            ->action(function (array $data, Action $action) {
                try {
                    app(\App\Services\Leads\LinkLeadBooking::class)->execute(Filament::auth()->user(), (int) $this->editingLeadId, (int) $data['event_id'], (int) $this->editingLeadVersion);
                } catch (RecordWriteRejected $e) {
                    Notification::make()->danger()->title('No se guardó')->body($e->getMessage())->persistent()->send();
                    $action->halt();
                }
                Notification::make()->success()->title('Marcado como reservado')->body('Lo encuentras en «Reservados».')->send();
            });
    }

    public function updateAction(): Action
    {
        return Action::make('update')->label('Actualizar')->icon('heroicon-o-pencil-square')->color('gray')->size('sm')
            ->mountUsing(function (array $arguments, $schema) {
                $lead = Lead::findOrFail((int) ($arguments['id'] ?? 0));
                $this->editingLeadId = $lead->id;
                $this->editingLeadVersion = $lead->version;
                $schema->fill(['status' => $lead->status === 'booked' ? null : $lead->status, 'owner_note' => $lead->owner_note,
                    'lost_reason' => \App\Models\LeadLossReason::where('lead_id', $lead->id)->value('reason')]);
            })
            ->modalHeading('Actualizar prospecto')
            ->schema([
                Select::make('status')->label('Estado')->native(false)->options(array_diff_key(self::STATUS, ['booked' => 1]))->live()
                    ->disabled(fn () => Lead::find($this->editingLeadId)?->status === 'booked')
                    ->helperText('“Reservado” se pone solo al guardar la reserva, o con «Ya reservó».'),
                // Owner 2026-10-28: a lost lead says why, so Reportes can show what Waoo is losing.
                Select::make('lost_reason')->label('¿Por qué se perdió?')->native(false)->options(\App\Models\LeadLossReason::LABELS)
                    ->visible(fn ($get) => $get('status') === 'lost')->required(fn ($get) => $get('status') === 'lost'),
                Textarea::make('owner_note')->label('Nota (solo la ves tú)')->maxLength(2000)->rows(3),
            ])
            ->modalSubmitActionLabel('Guardar')
            ->action(function (array $data, Action $action) {
                $lead = Lead::find($this->editingLeadId);
                $input = ['expected_version' => (int) $this->editingLeadVersion, 'owner_note' => filled($data['owner_note'] ?? null) ? trim($data['owner_note']) : null];
                if ($lead && $lead->status !== 'booked' && filled($data['status'] ?? null)) $input['status'] = $data['status'];
                try {
                    app(UpdateLead::class)->execute(Filament::auth()->user(), (int) $this->editingLeadId, $input);
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title('No se guardó')->body(collect($e->errors())->flatten()->first())->persistent()->send();
                    $action->halt();
                } catch (RecordWriteRejected $e) {
                    Notification::make()->danger()->title('No se guardó')->body($e->getMessage())->persistent()->send();
                    $action->halt();
                }
                if (isset($input['status'])) \App\Models\LeadLossReason::sync((int) $this->editingLeadId, $input['status'], $data['lost_reason'] ?? null, Filament::auth()->id());
                Notification::make()->success()->title('Prospecto actualizado')->send();
            });
    }
}
