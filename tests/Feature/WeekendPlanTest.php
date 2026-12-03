<?php
namespace Tests\Feature;

use App\Models\{BookingEvidence, Character, Customer, Event, EventService, EventTeamPlan, PriceVersion, Resource, ResourceReservation, ServiceVariant, User};
use App\Services\Team\{AssignEventTeam, SuggestWeekendTeams, TeamSlots};
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner 2026-11-02: plan the weekend's teams at once; seats come from the package; someone on the team drives. */
class WeekendPlanTest extends TestCase
{
    use DatabaseMigrations;

    public function test_unknown_or_changed_route_evidence_never_releases_the_previous_team(): void
    {
        $a=$this->party('2026-11-07 14:00');$b=$this->party('2026-11-07 19:00');$id=Resource::where('code','CESAR')->value('id');
        $this->save($a,['people'=>[TeamSlots::for($a)['people'][0]['key']=>$id]]);$old=ResourceReservation::pluck('id')->all();
        foreach([false,true] as $changed){
            app()->instance('waoo.availability.drive',function(...$args)use($a,$changed){
                $this->assertSame(0,DB::transactionLevel());if($changed)$a->update(['address'=>'456 Example Ave']);return $changed?15:null;
            });
            try{$this->save($b,['people'=>[TeamSlots::for($b)['people'][0]['key']=>$id]]);$this->fail('Unknown or stale route evidence reached the commit.');}
            catch(\App\Exceptions\RecordWriteRejected $e){$this->assertSame(409,$e->status);}
            $this->assertSame($old,ResourceReservation::pluck('id')->all());$this->assertFalse(EventTeamPlan::where('event_id',$b->id)->exists());
        }
    }

    public function test_team_replay_neither_calls_the_route_provider_nor_replaces_reservations(): void
    {
        $e=$this->party('2026-11-07 14:00');$id=Resource::where('code','CESAR')->value('id');$key=(string)Str::uuid();
        $input=['expected_plan_version'=>0,'people'=>[TeamSlots::for($e)['people'][0]['key']=>$id],'costumes'=>[],'driver'=>null];
        $p=app(AssignEventTeam::class)->execute($this->owner,$e->id,$input,$key);$before=ResourceReservation::all()->toArray();
        app()->instance('waoo.availability.drive',fn(...$args)=>throw new \RuntimeException('A replay must not access the provider.'));
        $this->travel(3)->minutes();$again=app(AssignEventTeam::class)->execute($this->owner,$e->id,$input,$key);
        $this->assertSame($p->version,$again->version);$this->assertSame($before,ResourceReservation::all()->toArray());
    }

    public function test_one_costume_unit_cannot_cover_two_character_seats(): void
    {
        $e=$this->party('2026-11-07 14:00',elsa:true);$s=$e->services()->first();$recipe=$s->requirements_snapshot;
        foreach($recipe as &$r)if(in_array($r['kind'],['costume'],true)||($r['skill']??null)==='performer')$r['quantity']=2;
        unset($r);$s->update(['requirements_snapshot'=>$recipe]);$seats=TeamSlots::for($e)['costumes'];
        $unit=Resource::where('code','ELSA-1')->value('id');$a=Resource::where('code','NICOLE-HERNANDEZ')->value('id');$b=Resource::where('code','ANA-RODRIGUEZ')->value('id');
        try{$this->save($e,['people'=>[],'costumes'=>[$seats[0]['key']=>['unit_id'=>$unit,'wearer_id'=>$a],$seats[1]['key']=>['unit_id'=>$unit,'wearer_id'=>$b]]]);$this->fail('The same physical costume was used twice.');}
        catch(\App\Exceptions\RecordWriteRejected $x){$this->assertSame(422,$x->status);}
        $this->assertDatabaseCount('resource_reservations',0);
    }

    public function test_paired_wig_roles_are_not_duplicated_and_unpaired_roles_are_not_lost(): void
    {
        $e=$this->party('2026-11-07 14:00',elsa:true);$s=$e->services()->first();$recipe=$s->requirements_snapshot;
        foreach($recipe as &$r)if(($r['skill']??null)==='performer')$r['skill']='performer_wig';unset($r);
        $s->update(['requirements_snapshot'=>$recipe]);$this->assertCount(2,TeamSlots::for($e)['people']);
        foreach($recipe as &$r)if(($r['skill']??null)==='performer_wig')$r['quantity']=2;unset($r);
        $s->update(['requirements_snapshot'=>$recipe]);$this->assertCount(3,TeamSlots::for($e)['people']);
    }

    protected function tearDown(): void
    {
        // Disposable synthetic fixtures only; preserve the production rollback guard.
        if ($this->app && \Illuminate\Support\Facades\Schema::hasTable('event_team_plans')) \Illuminate\Support\Facades\DB::table('event_team_plans')->delete();
        parent::tearDown();
    }


    public function test_a_fixed_gap_cannot_authorize_a_long_drive_for_the_saved_team(): void
    {
        $a=$this->party('2026-11-07 14:00');$b=$this->party('2026-11-07 18:00');
        $staff=Resource::where('code','CESAR')->value('id');
        $this->save($a,['people'=>[TeamSlots::for($a)['people'][0]['key']=>$staff]]);
        app()->instance('waoo.availability.drive',function(...$args){$this->assertSame(0,DB::transactionLevel());return 60;});
        try{$this->save($b,['people'=>[TeamSlots::for($b)['people'][0]['key']=>$staff]]);$this->fail('Saved a team without enough time for the real drive plus30/setup/breakdown.');}
        catch(\App\Exceptions\RecordWriteRejected $x){$this->assertSame(409,$x->status);}
        $this->assertFalse(EventTeamPlan::where('event_id',$b->id)->exists());
        $this->assertSame(1,ResourceReservation::where('event_id',$a->id)->count());
    }

    public function test_a_party_on_another_day_needs_no_route_for_the_same_staff(): void
    {
        // Real provider answers null for past departures; last week's party must never block the next one.
        $a=$this->party('2026-11-07 14:00');$b=$this->party('2026-11-14 14:00');
        $staff=Resource::where('code','CESAR')->value('id');
        $this->save($a,['people'=>[TeamSlots::for($a)['people'][0]['key']=>$staff]]);
        app()->instance('waoo.availability.drive',fn(...$args)=>throw new \RuntimeException('No route is needed between different days.'));
        $this->save($b,['people'=>[TeamSlots::for($b)['people'][0]['key']=>$staff]]);
        $this->assertTrue(EventTeamPlan::where('event_id',$b->id)->exists());
    }

    public function test_a_proven_short_drive_uses_drive_plus_thirty_instead_of_a_fixed_sixty(): void
    {
        $a=$this->party('2026-11-07 14:00');$b=$this->party('2026-11-07 17:45');
        $staff=Resource::where('code','CESAR')->value('id');
        $this->save($a,['people'=>[TeamSlots::for($a)['people'][0]['key']=>$staff]]);
        app()->instance('waoo.availability.drive',function(...$args){$this->assertSame(0,DB::transactionLevel());return 15;});
        $this->save($b,['people'=>[TeamSlots::for($b)['people'][0]['key']=>$staff]]);
        $this->assertTrue(EventTeamPlan::where('event_id',$b->id)->exists());
    }

    private User $owner; private ServiceVariant $waoo; private PriceVersion $price; private Character $elsa; private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-03 10:00', 'America/Chicago')); // Tuesday: planning day
        // These fixtures share one venue; explicit route cases override this synthetic provider.
        app()->instance('waoo.availability.drive',fn(...$args)=>0);
        $this->owner = User::factory()->create(['role' => 'owner_admin', 'active' => true, 'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($this->owner);
        $this->elsa = Character::create(['name' => 'Elsa', 'active' => true]);
        $this->waoo = ServiceVariant::create(['name' => 'Waoo', 'status' => 'active', 'duration_minutes' => 120, 'requirements' => []]);
        $this->price = PriceVersion::create(['service_variant_id' => $this->waoo->id, 'amount_cents' => 80000, 'currency' => 'USD', 'created_by' => $this->owner->id]);
        foreach ([['César', ['entertainer', 'host', 'driver']], ['Maybeli', ['entertainer', 'host', 'driver']], ['Nicole Hernández', ['host', 'performer']], ['Ana Rodríguez', ['host', 'performer']], ['Luis Pérez', ['host']]] as [$name, $skills])
            Resource::create(['code' => Str::upper(Str::slug($name)), 'name' => $name, 'kind' => 'staff', 'status' => 'active', 'skills' => $skills]);
        $unit = Resource::create(['code' => 'ELSA-1', 'name' => 'Elsa 1', 'kind' => 'costume', 'status' => 'active', 'character_id' => $this->elsa->id, 'skills' => []]);
        foreach (Resource::where('kind', 'staff')->whereJsonContains('skills', 'performer')->pluck('id') as $id) DB::table('costume_compatibilities')->insert(['staff_id' => $id, 'costume_id' => $unit->id]);
    }

    private function party(string $local, bool $elsa = false): Event
    {
        $c = Customer::create(['name' => 'María González '.(++$this->n), 'locale' => 'es']);
        $s = CarbonImmutable::parse($local, 'America/Chicago')->utc();
        $e = Event::create(['customer_id' => $c->id, 'title' => 'Cumpleaños '.$this->n, 'starts_at' => $s, 'ends_at' => $s->addHours(2), 'timezone' => 'America/Chicago',
            'address' => '123 Oak Street', 'setup_minutes' => 30, 'breakdown_minutes' => 30, 'travel_fee_cents' => 0]);
        EventService::create(['event_id' => $e->id, 'service_variant_id' => $this->waoo->id, 'price_version_id' => $this->price->id, 'duration_minutes' => 120, 'operational_ready' => true,
            'requirements_snapshot' => [['kind' => 'staff', 'skill' => 'entertainer', 'quantity' => 1], ['kind' => 'staff', 'skill' => 'host', 'quantity' => 1],
                ...($elsa ? [['kind' => 'costume', 'character_id' => $this->elsa->id, 'quantity' => 1], ['kind' => 'staff', 'skill' => 'performer', 'quantity' => 1]] : [])]]);
        $e->status = 'capacity_reserved'; $e->save();
        BookingEvidence::create(['event_id' => $e->id, 'method' => 'external_zelle', 'reference' => 'Z-'.$e->id, 'amount_cents' => 40000, 'received_at' => now(), 'verified_by' => $this->owner->id,
            'staff_assignment_snapshot' => ['staff_mode' => 'later', 'assignments' => []]]);
        return $e->fresh();
    }

    private function save(Event $e, array $team, int $version = 0): EventTeamPlan
    {
        return app(AssignEventTeam::class)->execute($this->owner, $e->id, ['expected_plan_version' => $version, 'people' => $team['people'], 'costumes' => $team['costumes'] ?? [], 'driver' => $team['driver'] ?? null], (string) Str::uuid());
    }

    public function test_seats_come_from_the_package_and_driving_is_not_a_seat(): void
    {
        $need = TeamSlots::for($this->party('2026-11-07 14:00', elsa: true));
        $this->assertSame(['Animador/a 1', 'Recreador/a 1'], array_column($need['people'], 'label'));
        $this->assertSame(['Elsa'], array_column($need['costumes'], 'label'));
        $this->assertTrue($need['needs_driver']);
    }

    public function test_the_whole_weekend_is_suggested_together_and_nobody_is_in_two_places(): void
    {
        $a = $this->party('2026-11-07 14:00', elsa: true); $b = $this->party('2026-11-07 14:30');
        $s = app(SuggestWeekendTeams::class)->execute([$a, $b]);
        $people = [...array_values($s[$a->id]['people']), $s[$a->id]['costumes'] ? array_values($s[$a->id]['costumes'])[0]['wearer_id'] : null, ...array_values($s[$b->id]['people'])];
        $this->assertCount(5, array_filter($people));
        $this->assertSame(count(array_filter($people)), count(array_unique(array_filter($people))));
        $this->assertNull($s[$a->id]['costumes'][array_key_first($s[$a->id]['costumes'])]['unit_id']); // the owner picks costumes
        $this->assertNotNull($s[$a->id]['driver']); $this->assertNotNull($s[$b->id]['driver']);
    }

    public function test_save_reserves_the_team_picks_the_only_driver_and_refuses_a_double_booking(): void
    {
        $a = $this->party('2026-11-07 14:00'); $b = $this->party('2026-11-07 14:30');
        $cesar = Resource::where('code', 'CESAR')->value('id'); $nicole = Resource::where('code', 'NICOLE-HERNANDEZ')->value('id');
        $plan = $this->save($a, ['people' => [array_column(TeamSlots::for($a)['people'], 'key')[0] => $cesar, array_column(TeamSlots::for($a)['people'], 'key')[1] => $nicole]]);
        $this->assertSame($cesar, $plan->driver_resource_id); // the only driver on the team
        $this->assertSame(2, ResourceReservation::where('event_id', $a->id)->count());
        try { $this->save($b, ['people' => [array_column(TeamSlots::for($b)['people'], 'key')[0] => $cesar]]); $this->fail('César was booked twice at the same time.'); }
        catch (\App\Exceptions\RecordWriteRejected $x) { $this->assertStringContainsString('se cruzan', $x->getMessage()); }
        // Re-saving replaces only what the plan reserved, and a stale screen is refused.
        $maybeli = Resource::where('code', 'MAYBELI')->value('id');
        $this->save($a, ['people' => [array_column(TeamSlots::for($a)['people'], 'key')[0] => $maybeli, array_column(TeamSlots::for($a)['people'], 'key')[1] => $nicole]], 1);
        $this->assertEqualsCanonicalizing([$maybeli, $nicole], ResourceReservation::where('event_id', $a->id)->pluck('resource_id')->all());
        $this->expectException(\App\Exceptions\RecordWriteRejected::class);
        $this->save($a, ['people' => []], 1);
    }

    public function test_a_wrong_skill_or_a_costume_the_person_cannot_wear_is_refused_and_external_driver_is_allowed(): void
    {
        $a = $this->party('2026-11-08 11:00', elsa: true);
        $need = TeamSlots::for($a); $seat = $need['people'][0]['key']; $c = $need['costumes'][0]['key'];
        try { $this->save($a, ['people' => [$seat => Resource::where('code', 'NICOLE-HERNANDEZ')->value('id')]]); $this->fail('Wrong skill accepted.'); }
        catch (\App\Exceptions\RecordWriteRejected $x) { $this->assertStringContainsString('habilidad', $x->getMessage()); }
        $unit = Resource::where('code', 'ELSA-1')->value('id');
        try { $this->save($a, ['people' => [], 'costumes' => [$c => ['unit_id' => $unit, 'wearer_id' => Resource::where('code', 'CESAR')->value('id')]]]); $this->fail('Incompatible wearer accepted.'); }
        catch (\App\Exceptions\RecordWriteRejected $x) { $this->assertStringContainsString('no puede usar', $x->getMessage()); }
        $plan = $this->save($a, ['people' => [], 'costumes' => [$c => ['unit_id' => $unit, 'wearer_id' => Resource::where('code', 'ANA-RODRIGUEZ')->value('id')]], 'driver' => 'external']);
        $this->assertTrue($plan->external_driver); $this->assertNull($plan->driver_resource_id);
    }

    public function test_owner_screen_suggests_and_saves_the_weekend(): void
    {
        $a = $this->party('2026-11-07 14:00'); $this->party('2026-11-08 10:00');
        $page = Livewire::test(\App\Filament\Pages\WeekendPlan::class)->assertSee('Planear el fin de semana')->assertSee('Cumpleaños 1')->assertSee('Faltan');
        $page->call('suggest')->call('saveAll')->assertNotified('Equipo guardado');
        $this->assertSame(2, EventTeamPlan::count());
        Livewire::test(\App\Filament\Pages\WeekendPlan::class)->assertSee('Completo');
    }

    public function test_costumes_are_never_prefilled_or_suggested(): void
    {
        $e = $this->party('2026-11-07 14:00', elsa: true);
        $service = $e->services()->sole(); $recipe = $service->requirements_snapshot;
        $recipe[2]['outfit'] = 'Azul';
        $recipe[] = ['kind' => 'costume', 'character_id' => $this->elsa->id, 'outfit' => 'Rosa', 'quantity' => 1];
        $service->forceFill(['requirements_snapshot' => $recipe])->save();
        $rosa = Resource::where('code', 'ELSA-1')->firstOrFail(); $rosa->update(['name' => 'A Rosa', 'outfit' => 'Rosa']);
        $azul = Resource::create(['code' => 'ELSA-2', 'name' => 'Z Azul', 'kind' => 'costume', 'status' => 'active', 'character_id' => $this->elsa->id, 'outfit' => 'Azul']);
        foreach ([$rosa, $azul] as $unit) ResourceReservation::create(['event_id' => $e->id, 'resource_id' => $unit->id, 'starts_at' => $e->starts_at, 'ends_at' => $e->ends_at]);
        $seats = TeamSlots::for($e)['costumes'];
        // Owner 2026-12-01: the CRM never picks the costume by itself, not even the ones set aside at booking.
        Livewire::test(\App\Filament\Pages\WeekendPlan::class)
            ->assertSet('picks.'.$e->id.'.costumes.'.$seats[0]['key'].'.unit_id', null)
            ->assertSet('picks.'.$e->id.'.costumes.'.$seats[1]['key'].'.unit_id', null)
            ->call('suggest')->assertSet('picks.'.$e->id.'.costumes.'.$seats[0]['key'].'.unit_id', null);
        $this->assertDatabaseCount('event_team_plans', 0, null);
    }

    public function test_saving_the_team_cannot_replace_the_agreed_outfit_with_another_outfit(): void
    {
        $e = $this->party('2026-11-07 14:00', elsa: true);
        $service = $e->services()->sole(); $recipe = $service->requirements_snapshot; $recipe[2]['outfit'] = 'Azul';
        $service->forceFill(['requirements_snapshot' => $recipe])->save();
        $unit = Resource::where('code', 'ELSA-1')->firstOrFail(); $unit->update(['outfit' => 'Rosa']);
        $seat = TeamSlots::for($e)['costumes'][0]['key'];
        try {
            $this->save($e, ['people' => [], 'costumes' => [$seat => ['unit_id' => $unit->id]]]);
            $this->fail('The team plan replaced Azul with Rosa.');
        } catch (\App\Exceptions\RecordWriteRejected $x) { $this->assertSame(422, $x->status); }
        $this->assertDatabaseCount('event_team_plans', 0);
        $this->assertDatabaseCount('resource_reservations', 0);
    }

    public function test_each_person_sees_their_seat_in_their_staff_week(): void
    {
        $a = $this->party('2026-11-07 14:00', elsa: true);
        $need = TeamSlots::for($a); $ids = fn ($code) => Resource::where('code', $code)->value('id');
        $this->save($a, ['people' => [$need['people'][0]['key'] => $ids('CESAR'), $need['people'][1]['key'] => $ids('LUIS-PEREZ')],
            'costumes' => [$need['costumes'][0]['key'] => ['unit_id' => $ids('ELSA-1'), 'wearer_id' => $ids('ANA-RODRIGUEZ')]]]);
        $job = (new \ReflectionMethod(\App\Services\Staff\ReadStaffWeek::class, 'job'))->invoke(app(\App\Services\Staff\ReadStaffWeek::class), $a->fresh(), Resource::find($ids('ANA-RODRIGUEZ')), 'es', CarbonImmutable::now('America/Chicago'));
        $this->assertSame('Intérprete', $job['role']); $this->assertSame('Elsa', $job['character']);
        $this->assertEqualsCanonicalizing(['César', 'Luis'], array_column($job['team'], 'first_name'));
        $cesar = (new \ReflectionMethod(\App\Services\Staff\ReadStaffWeek::class, 'job'))->invoke(app(\App\Services\Staff\ReadStaffWeek::class), $a->fresh(), Resource::find($ids('CESAR')), 'es', CarbonImmutable::now('America/Chicago'));
        $this->assertSame('Animador/a', $cesar['role']); $this->assertTrue($cesar['is_driver']);
    }

    public function test_waoo_needs_someone_who_paints_in_any_seat_and_the_suggestion_finds_her(): void
    {
        // Owner 2026-11-04: «1 animador + 2 recreadoras», at least one of the three paints faces (any seat).
        $e = $this->party('2026-11-07 15:00');
        $svc = EventService::where('event_id', $e->id)->sole();
        $svc->forceFill(['requirements_snapshot' => [['kind' => 'staff', 'skill' => 'entertainer', 'quantity' => 1], ['kind' => 'staff', 'skill' => 'host', 'quantity' => 2],
            ['kind' => 'equipment', 'equipment_kind' => 'face_kit', 'quantity' => 1]]])->save();
        $this->assertSame(['face_painter'], TeamSlots::for($e->fresh())['team_skills']);
        // Nobody paints yet: the board says so after suggesting.
        $page = Livewire::test(\App\Filament\Pages\WeekendPlan::class)->call('suggest')->assertSee('Alguien que pinte caritas');
        // A recreadora who paints appears: the suggestion puts her in a recreadora seat.
        $painter = Resource::create(['code' => 'PINTA', 'name' => 'Sofía Herrera', 'kind' => 'staff', 'status' => 'active', 'skills' => ['host', 'face_painter']]);
        $team = app(SuggestWeekendTeams::class)->execute([$e->fresh()])[$e->id]['people'];
        $this->assertContains($painter->id, array_values($team));
        Livewire::test(\App\Filament\Pages\WeekendPlan::class)->call('suggest')->assertDontSee('Alguien que pinte caritas');
    }

    public function test_a_complete_team_cannot_be_saved_without_the_required_team_skill(): void
    {
        $e = $this->party('2026-11-07 15:00');
        $e->services()->sole()->forceFill(['requirements_snapshot' => [['kind' => 'staff', 'skill' => 'entertainer', 'quantity' => 1],
            ['kind' => 'staff', 'skill' => 'host', 'quantity' => 2], ['kind' => 'equipment', 'equipment_kind' => 'face_kit', 'quantity' => 1]]])->save();
        $seats = array_column(TeamSlots::for($e)['people'], 'key');
        $team = ['people' => array_combine($seats, array_map(fn ($code) => Resource::where('code', $code)->value('id'), ['CESAR', 'NICOLE-HERNANDEZ', 'LUIS-PEREZ']))];
        try { $this->save($e, $team); $this->fail('A complete crew was saved without anybody who can paint.'); }
        catch (\App\Exceptions\RecordWriteRejected $x) { $this->assertSame(422, $x->status); }
        $this->assertDatabaseCount('event_team_plans', 0); $this->assertDatabaseCount('resource_reservations', 0);
        Resource::where('code', 'CESAR')->firstOrFail()->update(['skills' => ['entertainer', 'host', 'driver', 'face_painter']]);
        $plan = $this->save($e, $team);
        $this->assertCount(3, $plan->slots);
    }

    public function test_partial_team_planning_still_allows_saving_progress_without_claiming_it_complete(): void
    {
        $e = $this->party('2026-11-07 15:00');
        $service = $e->services()->sole();
        $service->forceFill(['requirements_snapshot' => [...$service->requirements_snapshot,
            ['kind' => 'equipment', 'equipment_kind' => 'face_kit', 'quantity' => 1]]])->save();
        $seat = TeamSlots::for($e)['people'][0]['key'];
        $this->save($e, ['people' => [$seat => Resource::where('code', 'CESAR')->value('id')]]);
        $this->assertDatabaseCount('event_team_plans', 1);
        Livewire::test(\App\Filament\Pages\WeekendPlan::class)->assertSee('Alguien que pinte caritas');
    }

    public function test_the_driver_can_be_someone_free_outside_the_team_and_is_reserved(): void
    {
        // Owner 2026-12-01: Nicole is the default driver, but César drives the characters himself.
        $e = $this->party('2026-11-07 11:00', elsa: true);
        $need = TeamSlots::for($e); [$ent, $host] = array_column($need['people'], 'key'); $c = $need['costumes'][0]['key'];
        $cesar = Resource::where('code', 'CESAR')->value('id'); $maybeli = Resource::where('code', 'MAYBELI')->value('id');
        $team = ['people' => [$ent => $maybeli, $host => Resource::where('code', 'LUIS-PEREZ')->value('id')],
            'costumes' => [$c => ['unit_id' => Resource::where('code', 'ELSA-1')->value('id'), 'wearer_id' => Resource::where('code', 'NICOLE-HERNANDEZ')->value('id')]], 'driver' => $cesar];
        $plan = $this->save($e, $team);
        $this->assertSame($cesar, $plan->driver_resource_id);
        $this->assertTrue(ResourceReservation::where('event_id', $e->id)->where('resource_id', $cesar)->exists());
        // Someone on the team who does not usually drive can go on her own (owner picks her).
        $this->assertSame(Resource::where('code', 'NICOLE-HERNANDEZ')->value('id'), $this->save($e, [...$team, 'driver' => Resource::where('code', 'NICOLE-HERNANDEZ')->value('id')], 1)->driver_resource_id);
        Livewire::test(\App\Filament\Pages\WeekendPlan::class)->assertSee('no suele manejar');
        $team['driver'] = $cesar; $this->save($e, $team, 2);
        // Someone outside the team who does not drive is refused.
        try { $this->save($e, [...$team, 'driver' => Resource::where('code', 'ANA-RODRIGUEZ')->value('id')], 3); $this->fail('A non-driver was accepted.'); }
        catch (\App\Exceptions\RecordWriteRejected $x) { $this->assertStringContainsString('conductor', $x->getMessage()); }
        // The board offers drivers outside the team.
        Livewire::test(\App\Filament\Pages\WeekendPlan::class)->assertSee('(automático)', false)->assertSee('Conductor externo');
    }

    public function test_a_seat_can_be_left_empty_on_purpose_and_the_party_is_complete(): void
    {
        // Owner 2026-12-01: a Star character can go alone, without the recreadora.
        $e = $this->party('2026-11-07 11:00', elsa: true);
        $need = TeamSlots::for($e); [$ent, $host] = array_column($need['people'], 'key'); $c = $need['costumes'][0]['key'];
        $plan = $this->save($e, ['people' => [$ent => Resource::where('code', 'CESAR')->value('id'), $host => 'none'],
            'costumes' => [$c => ['unit_id' => Resource::where('code', 'ELSA-1')->value('id'), 'wearer_id' => Resource::where('code', 'ANA-RODRIGUEZ')->value('id')]]]);
        $this->assertTrue(collect($plan->slots)->firstWhere('key', $host)['skipped']);
        $this->assertSame('none', TeamSlots::current($e)['people'][$host]);
        $this->assertSame(3, ResourceReservation::where('event_id', $e->id)->count()); // César, Ana, Elsa costume
        Livewire::test(\App\Filament\Pages\WeekendPlan::class)->assertSee('Completo')->assertSee('Nadie (va sin recreador', false);
    }

    public function test_a_custom_party_can_turn_off_face_painting(): void
    {
        $e = $this->party('2026-11-07 15:00');
        $e->services()->sole()->forceFill(['requirements_snapshot' => [['kind' => 'staff', 'skill' => 'entertainer', 'quantity' => 1],
            ['kind' => 'staff', 'skill' => 'host', 'quantity' => 1], ['kind' => 'equipment', 'equipment_kind' => 'face_kit', 'quantity' => 1]]])->save();
        [$ent, $host] = array_column(TeamSlots::for($e)['people'], 'key');
        $this->save($e, ['people' => [$ent => Resource::where('code', 'CESAR')->value('id')]]);
        $page = Livewire::test(\App\Filament\Pages\WeekendPlan::class)->assertSee('Alguien que pinte caritas')->assertSee('Esta fiesta no lleva pintacaritas');
        $page->call('setNoFacePaint', $e->id, true)->assertDontSee('Alguien que pinte caritas')->assertSee('Sin pintacaritas');
        $this->assertSame([], TeamSlots::for($e->fresh())['team_skills']);
        // A full crew without a painter now saves.
        $this->save($e->fresh(), ['people' => [$ent => Resource::where('code', 'CESAR')->value('id'), $host => Resource::where('code', 'LUIS-PEREZ')->value('id')]], 1);
        $this->assertDatabaseHas('audit_entries', ['action' => 'event.face_paint_rule']);
    }

    public function test_anyone_on_the_team_can_wear_one_character_but_not_two(): void
    {
        // Owner 2026-12-01 (KPOP Waoo): the recreadoras are the ones in the character costumes.
        $e = $this->party('2026-11-07 11:00', elsa: true);
        $need = TeamSlots::for($e); [$ent, $host] = array_column($need['people'], 'key'); $c = $need['costumes'][0]['key'];
        $ana = Resource::where('code', 'ANA-RODRIGUEZ')->value('id');
        $plan = $this->save($e, ['people' => [$ent => Resource::where('code', 'CESAR')->value('id'), $host => $ana],
            'costumes' => [$c => ['unit_id' => Resource::where('code', 'ELSA-1')->value('id'), 'wearer_id' => $ana]]]);
        $this->assertSame(3, ResourceReservation::where('event_id', $e->id)->count()); // César, Ana once, the costume
        // Owner 2026-12-01: the animador can change and be the character too.
        $nicole = Resource::where('code', 'NICOLE-HERNANDEZ')->value('id');
        Resource::whereKey($nicole)->update(['skills' => ['entertainer', 'host', 'performer']]);
        $this->save($e, ['people' => [$ent => $nicole, $host => $ana], 'costumes' => [$c => ['unit_id' => Resource::where('code', 'ELSA-1')->value('id'), 'wearer_id' => $nicole]]], 1);
        // But nobody wears two costumes in the same party.
        $e2 = $this->party('2026-11-08 11:00', elsa: true);
        $e2->services()->sole()->forceFill(['requirements_snapshot' => [...$e2->services()->sole()->requirements_snapshot, ['kind' => 'costume', 'character_id' => $this->elsa->id, 'quantity' => 1], ['kind' => 'staff', 'skill' => 'performer', 'quantity' => 1]]])->save();
        $elsa2 = Resource::create(['code' => 'ELSA-2', 'name' => 'Elsa 2', 'kind' => 'costume', 'status' => 'active', 'character_id' => $this->elsa->id, 'skills' => []]);
        DB::table('costume_compatibilities')->insert(['staff_id' => $ana, 'costume_id' => $elsa2->id]);
        [$c1, $c2] = array_column(TeamSlots::for($e2->fresh())['costumes'], 'key');
        try { $this->save($e2->fresh(), ['people' => [], 'costumes' => [$c1 => ['unit_id' => Resource::where('code', 'ELSA-1')->value('id'), 'wearer_id' => $ana], $c2 => ['unit_id' => $elsa2->id, 'wearer_id' => $ana]]]); $this->fail('Two costumes on one person.'); }
        catch (\App\Exceptions\RecordWriteRejected $x) { $this->assertStringContainsString('otro personaje', $x->getMessage()); }
        $this->assertSame(1, $plan->version);
    }

    public function test_the_same_costume_is_offered_for_back_to_back_parties(): void
    {
        // Owner 2026-12-01: the same group takes the Rumi costume from the 3–5 pm party to the 7 pm one.
        $a = $this->party('2026-11-07 13:00', elsa: true); // 13:00–15:00, breakdown until 15:30
        $b = $this->party('2026-11-07 16:15', elsa: true); // setup from 15:45: 15 minutes later
        $unit = Resource::where('code', 'ELSA-1')->value('id');
        $cb = TeamSlots::for($b)['costumes'][0]['key'];
        $this->save($b, ['people' => [], 'costumes' => [$cb => ['unit_id' => $unit, 'wearer_id' => null]]]);
        $board = Livewire::test(\App\Filament\Pages\WeekendPlan::class)->instance()->board();
        $partyA = collect($board['days'])->flatMap(fn ($d) => $d['parties'])->firstWhere('id', $a->id);
        $this->assertArrayHasKey($unit, $partyA['costumes'][0]['units']);
    }

    public function test_the_owner_adds_and_removes_seats_for_a_custom_party(): void
    {
        // Owner 2026-12-01: corporate parties need as many people as the owner decides.
        $e = $this->party('2026-11-07 11:00');
        $page = Livewire::test(\App\Filament\Pages\WeekendPlan::class)->assertSee('Agregar persona')
            ->set("addSkill.{$e->id}", 'host')->call('addSeat', $e->id)->call('addSeat', $e->id)
            ->set("addSkill.{$e->id}", 'face_painter')->call('addSeat', $e->id);
        $need = TeamSlots::for($e->fresh());
        $this->assertSame(['Animador/a 1', 'Recreador/a 1', 'Recreador/a 2', 'Recreador/a 3', 'Pintacaritas 1'], array_column($need['people'], 'label'));
        $page->assertSee('Recreador/a 3')->assertSee('Quitar puesto');
        // The added seat is saved like any other.
        $seats = array_column($need['people'], 'key');
        $plan = $this->save($e->fresh(), ['people' => [$seats[0] => Resource::where('code', 'CESAR')->value('id'), $seats[3] => Resource::where('code', 'LUIS-PEREZ')->value('id')]]);
        $this->assertSame(Resource::where('code', 'LUIS-PEREZ')->value('id'), collect($plan->slots)->firstWhere('key', $seats[3])['resource_id']);
        // A seat with someone saved cannot be removed; an empty one can.
        Livewire::test(\App\Filament\Pages\WeekendPlan::class)->call('removeSeat', $e->id, $seats[3])->call('removeSeat', $e->id, $seats[4]);
        $this->assertCount(2, $e->fresh()->extra_team_seats);
    }

    public function test_a_wig_character_adds_only_its_costume_seat_not_another_recreadora(): void
    {
        // Owner 2026-12-01: Waoo with Elsa + Anna (wig) + Olaf (head) = 1 animador + 2 recreadoras + 3 character seats.
        $e = $this->party('2026-11-07 15:00', elsa: true);
        $e->services()->sole()->forceFill(['requirements_snapshot' => [['kind' => 'staff', 'skill' => 'entertainer', 'quantity' => 1], ['kind' => 'staff', 'skill' => 'host', 'quantity' => 2],
            ['kind' => 'costume', 'character_id' => $this->elsa->id, 'quantity' => 1], ['kind' => 'staff', 'skill' => 'performer', 'quantity' => 1], ['kind' => 'staff', 'skill' => 'host', 'quantity' => 1],
            ['kind' => 'costume', 'character_id' => $this->elsa->id, 'quantity' => 1], ['kind' => 'staff', 'skill' => 'performer', 'quantity' => 1]]])->save();
        $need = TeamSlots::for($e->fresh());
        $this->assertSame(['Animador/a 1', 'Recreador/a 1', 'Recreador/a 2'], array_column($need['people'], 'label'));
        $this->assertCount(2, $need['costumes']);
    }

    public function test_the_suggestion_learns_who_usually_wears_each_character(): void
    {
        // Ana wore Elsa in three past parties; Nicole never did. Both can wear it.
        $ana = Resource::where('code', 'ANA-RODRIGUEZ')->value('id');
        $this->elsa->forceFill(['costume_style' => 'wig'])->save();
        foreach (['2026-10-03', '2026-10-10', '2026-10-17'] as $day) {
            $old = $this->party($day.' 14:00', elsa: true);
            EventTeamPlan::create(['event_id' => $old->id, 'version' => 1, 'slots' => [], 'costumes' => [['key' => 'c1', 'character_id' => $this->elsa->id, 'unit_id' => null, 'wearer_id' => $ana]],
                'reservation_ids' => [], 'payload_sha256' => str_repeat('a', 64), 'assigned_by' => $this->owner->id]);
        }
        $e = $this->party('2026-11-07 14:00', elsa: true);
        $s = app(SuggestWeekendTeams::class)->execute([$e])[$e->id];
        $this->assertSame($ana, array_values($s['costumes'])[0]['wearer_id']);
        $this->assertStringContainsStringIgnoringCase('ha sido Elsa 3 veces', array_values(array_intersect_key($s['why'], $s['costumes']))[0]);
    }

    public function test_a_recreadora_wears_a_head_character_so_the_team_stays_small(): void
    {
        $this->elsa->forceFill(['costume_style' => 'head'])->save();
        $e = $this->party('2026-11-07 14:00', elsa: true); // animador + recreadora + Elsa
        $s = app(SuggestWeekendTeams::class)->execute([$e])[$e->id];
        [$ent, $host] = array_keys($s['people']);
        $this->assertSame($s['people'][$host], array_values($s['costumes'])[0]['wearer_id']);
        $this->assertCount(2, array_unique([...array_values($s['people']), array_values($s['costumes'])[0]['wearer_id']]));
        // And it saves once the owner picks the costume.
        $s['costumes'][array_key_first($s['costumes'])]['unit_id'] = Resource::where('code', 'ELSA-1')->value('id');
        $plan = $this->save($e, $s);
        $this->assertSame(3, ResourceReservation::where('event_id', $e->id)->count()); // two people + the costume
    }

    public function test_the_same_group_is_reused_for_a_later_party_that_day(): void
    {
        $a = $this->party('2026-11-07 10:00'); $b = $this->party('2026-11-07 15:00');
        $s = app(SuggestWeekendTeams::class)->execute([$a, $b]);
        $this->assertEqualsCanonicalizing(array_values($s[$a->id]['people']), array_values($s[$b->id]['people']));
        $this->assertStringContainsStringIgnoringCase('ya trabaja ese día', implode(' ', $s[$b->id]['why']));
        Livewire::test(\App\Filament\Pages\WeekendPlan::class)->call('suggest')->assertSee('a trabaja ese día');
    }

    public function test_a_costume_set_aside_at_booking_moves_to_the_party_where_the_owner_picks_it(): void
    {
        // Owner 2026-12-01: Rumi Golden was set aside for the Star party at 3:00; the owner needs it for the KPOP party at 3:00.
        $star = $this->party('2026-11-07 15:00', elsa: true); $kpop = $this->party('2026-11-07 15:00', elsa: true);
        $unit = Resource::where('code', 'ELSA-1')->value('id');
        $hold = ResourceReservation::create(['event_id' => $star->id, 'resource_id' => $unit, 'starts_at' => $star->starts_at, 'ends_at' => $star->ends_at]);
        $board = Livewire::test(\App\Filament\Pages\WeekendPlan::class)->instance()->board();
        $kpopCard = collect($board['days'])->flatMap(fn ($d) => $d['parties'])->firstWhere('id', $kpop->id);
        $this->assertStringContainsString('apartado para', $kpopCard['costumes'][0]['units'][$unit]);
        $c = TeamSlots::for($kpop)['costumes'][0]['key'];
        $this->save($kpop, ['people' => [], 'costumes' => [$c => ['unit_id' => $unit, 'wearer_id' => Resource::where('code', 'ANA-RODRIGUEZ')->value('id')]]]);
        $this->assertDatabaseMissing('resource_reservations', ['id' => $hold->id]);
        $this->assertDatabaseHas('resource_reservations', ['event_id' => $kpop->id, 'resource_id' => $unit]);
        $this->assertDatabaseHas('audit_entries', ['action' => 'event.costume_hold_moved']);
        // Now it is the KPOP party's saved choice: the Star party cannot take it back at the same time.
        $cs = TeamSlots::for($star)['costumes'][0]['key'];
        try { $this->save($star, ['people' => [], 'costumes' => [$cs => ['unit_id' => $unit, 'wearer_id' => null]]]); $this->fail('A chosen costume was taken by another party.'); }
        catch (\App\Exceptions\RecordWriteRejected $x) { $this->assertStringContainsString('ya está en otra fiesta', $x->getMessage()); }
    }

    public function test_after_saving_a_summary_shows_teams_and_costumes_to_take_out(): void
    {
        $e = $this->party('2026-11-07 14:00', elsa: true);
        $e->customer->forceFill(['phone' => '7135550142'])->save();
        $need = TeamSlots::for($e); [$ent, $host] = array_column($need['people'], 'key'); $c = $need['costumes'][0]['key'];
        $page = Livewire::test(\App\Filament\Pages\WeekendPlan::class)
            ->set("picks.{$e->id}.people.$ent", Resource::where('code', 'CESAR')->value('id'))
            ->set("picks.{$e->id}.people.$host", Resource::where('code', 'LUIS-PEREZ')->value('id'))
            ->set("picks.{$e->id}.costumes.$c.unit_id", Resource::where('code', 'ELSA-1')->value('id'))
            ->set("picks.{$e->id}.costumes.$c.wearer_id", Resource::where('code', 'ANA-RODRIGUEZ')->value('id'))
            ->call('saveAll');
        $page->assertSet('showSummary', true)->assertSee('Resumen del fin de semana')->assertSee('Trajes del día')->assertSee('Elsa 1')->assertSee('is-char', false)
            ->assertSee('Ana Rodríguez')->assertSee('Quién trabaja')->assertSee('Imprimir')->assertSee('1:30 p. m.')->assertSee('María González')
            ->assertSee('Maneja')->assertSee('(713) 555-0142')->assertSee('tel:+17135550142', false);
        $page->call('toggleSummary')->assertDontSee('Trajes del día')->assertSee('Ver resumen');
        // A4 print document (owner 2026-12-01).
        $friday = $page->get('friday');
        $this->get('/admin/planear-fin-de-semana/imprimir?viernes='.$friday)->assertOk()->assertSee('size: A4', false)->assertSee('Resumen del fin de semana')
            ->assertSee('Ana Rodríguez')->assertSee('Elsa 1')->assertSee('Quién trabaja')->assertSee('(713) 555-0142');
        $this->get('/admin/planear-fin-de-semana/imprimir?viernes=nope')->assertNotFound();
    }

    public function test_the_owner_sees_the_exact_clash_and_can_save_anyway(): void
    {
        // Owner 2026-12-01: «it can block, but it must tell me exactly what clashes and let me authorize it».
        $a = $this->party('2026-11-07 14:00'); $b = $this->party('2026-11-07 14:30');
        $cesar = Resource::where('code', 'CESAR')->value('id');
        [$ea] = array_column(TeamSlots::for($a)['people'], 'key'); [$eb] = array_column(TeamSlots::for($b)['people'], 'key');
        $this->save($a, ['people' => [$ea => $cesar]]);
        // César is busy but still choosable, with the reason (owner 2026-12-01).
        Livewire::test(\App\Filament\Pages\WeekendPlan::class)->assertSee('ocupado');
        $partyB = collect(Livewire::test(\App\Filament\Pages\WeekendPlan::class)->instance()->board()['days'])->flatMap(fn ($d) => $d['parties'])->firstWhere('id', $b->id);
        $this->assertStringContainsString('ocupado: «'.$a->title.'»', $partyB['seats'][0]['options'][$cesar]);
        $page = Livewire::test(\App\Filament\Pages\WeekendPlan::class)->set("picks.{$b->id}.people.$eb", $cesar)->call('saveAll');
        $page->assertSee('¿Seguir adelante o hacer cambios?')->assertSee('César ya tiene «'.$a->title.'»')->assertSee('(se cruzan)')->assertSee('Hacer cambios')->assertSet('showSummary', false);
        $page->call('saveOverride', $b->id)->assertDontSee('Choques:')->assertSet('clashes', [])->assertSet('asking', false);
        $this->assertTrue(ResourceReservation::where('event_id', $b->id)->where('resource_id', $cesar)->exists());
        $this->assertTrue(DB::table('audit_entries')->where('action', 'event.team_assigned')->where('subject_id', $b->id)->get()->contains(fn ($x) => (json_decode($x->after, true)['owner_override'] ?? false) === true));
    }

    /** Two parties at the same time, both with the same person, both authorized: saved for good and never asked again. */
    public function test_authorized_clashes_in_both_directions_stay_saved_and_are_not_asked_again(): void
    {
        $a = $this->party('2026-11-07 14:00'); $b = $this->party('2026-11-07 14:30'); $c = $this->party('2026-11-08 14:00');
        $cesar = Resource::where('code', 'CESAR')->value('id'); $luis = Resource::where('code', 'LUIS-PEREZ')->value('id');
        [$a1, $a2] = array_column(TeamSlots::for($a)['people'], 'key'); [$b1, $b2] = array_column(TeamSlots::for($b)['people'], 'key');
        [, $c2] = array_column(TeamSlots::for($c)['people'], 'key');
        $this->save($a, ['people' => [$a1 => $cesar]]);
        $this->save($b, ['people' => [$b2 => $luis]]);
        $page = Livewire::test(\App\Filament\Pages\WeekendPlan::class)
            ->set("picks.{$a->id}.people.$a2", $luis)->set("picks.{$b->id}.people.$b1", $cesar)->call('saveAll');
        $this->assertCount(2, $page->get('clashes'));
        // Authorizing one keeps what was chosen in the other, and still asks about it.
        $page->set("picks.{$c->id}.people.$c2", $luis)->call('saveOverride', $a->id)->assertSet('asking', true)
            ->assertSet("picks.{$b->id}.people.$b1", $cesar)->assertSet("picks.{$c->id}.people.$c2", $luis);
        $this->assertSame([$b->id], array_keys($page->get('clashes')));
        $page->call('saveOverrideAll')->assertSet('clashes', []);
        foreach ([$a, $b] as $e) foreach ([$cesar, $luis] as $id) $this->assertDatabaseHas('resource_reservations', ['event_id' => $e->id, 'resource_id' => $id]);
        $page->call('toggleSummary')->call('saveAll')->assertSet('clashes', [])->assertSet('showSummary', true);
        // Reopened later: still not asked, while a new change in one of them is.
        Livewire::test(\App\Filament\Pages\WeekendPlan::class)->call('saveAll')->assertSet('clashes', []);
        $this->assertSame(2, EventTeamPlan::where('event_id', $a->id)->value('version'));
    }

    public function test_moving_a_person_to_an_earlier_party_saves_without_any_clash(): void
    {
        $a = $this->party('2026-11-07 14:00'); $b = $this->party('2026-11-07 14:30'); $cesar = Resource::where('code', 'CESAR')->value('id');
        [$ka] = array_column(TeamSlots::for($a)['people'], 'key'); [$kb] = array_column(TeamSlots::for($b)['people'], 'key');
        $this->save($b, ['people' => [$kb => $cesar]]);
        Livewire::test(\App\Filament\Pages\WeekendPlan::class)->set("picks.{$a->id}.people.$ka", $cesar)->set("picks.{$b->id}.people.$kb", null)
            ->call('saveAll')->assertSet('clashes', []);
        $this->assertDatabaseHas('resource_reservations', ['event_id' => $a->id, 'resource_id' => $cesar]);
        $this->assertDatabaseMissing('resource_reservations', ['event_id' => $b->id, 'resource_id' => $cesar]);
    }

    public function test_every_planning_rule_is_listed_at_once_and_can_be_authorized(): void
    {
        $a = $this->party('2026-11-07 14:00', elsa: true); $b = $this->party('2026-11-07 14:30', elsa: true);
        $b->update(['address' => null]);
        $cesar = Resource::where('code', 'CESAR')->value('id'); $unit = Resource::where('code', 'ELSA-1')->value('id');
        $ca = TeamSlots::for($a)['costumes'][0]['key']; $cb = TeamSlots::for($b)['costumes'][0]['key']; [, $host] = array_column(TeamSlots::for($b)['people'], 'key');
        $this->save($a, ['people' => [], 'costumes' => [$ca => ['unit_id' => $unit, 'wearer_id' => null]]]);
        $page = Livewire::test(\App\Filament\Pages\WeekendPlan::class)->set("picks.{$b->id}.people.$host", $cesar)
            ->set("picks.{$b->id}.costumes.$cb", ['unit_id' => $unit, 'wearer_id' => $cesar])->call('saveAll');
        $this->assertTrue($page->get('clashes')[$b->id]['can']);
        $this->assertGreaterThanOrEqual(3, count($page->get('clashes')[$b->id]['issues']));
        $page->assertSee('ya está en otra fiesta')->assertSee('Completa dirección')->call('saveOverride', $b->id)->assertSet('clashes', []);
        foreach ([$unit, $cesar] as $id) $this->assertDatabaseHas('resource_reservations', ['event_id' => $b->id, 'resource_id' => $id]);
        $this->assertDatabaseHas('resource_reservations', ['event_id' => $a->id, 'resource_id' => $unit]);
        // A party that was never shown as a clash cannot be authorized blindly.
        $v = EventTeamPlan::where('event_id', $a->id)->value('version');
        $page->call('saveOverride', $a->id);
        $this->assertSame($v, EventTeamPlan::where('event_id', $a->id)->value('version'));
    }
}
