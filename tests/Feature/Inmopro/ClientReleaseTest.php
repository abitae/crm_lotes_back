<?php

namespace Tests\Feature\Inmopro;

use App\Models\Inmopro\Advisor;
use App\Models\Inmopro\AdvisorApiToken;
use App\Models\Inmopro\AdvisorReminder;
use App\Models\Inmopro\City;
use App\Models\Inmopro\Client;
use App\Models\Inmopro\ClientCrmEvent;
use App\Models\Inmopro\ClientStatus;
use App\Models\Inmopro\ClientTag;
use App\Models\Inmopro\ClientType;
use App\Models\Inmopro\Lot;
use App\Models\Inmopro\LotPreReservation;
use App\Models\Inmopro\LotStatus;
use App\Models\Inmopro\Project;
use App\Models\Meta\MetaConnection;
use App\Models\Meta\MetaContactIdentity;
use App\Models\Meta\MetaConversation;
use App\Models\Meta\MetaMessage;
use App\Models\User;
use App\Services\Crm\AdvisorCrmCatalogService;
use App\Services\Inmopro\ClientCrmService;
use App\Services\Inmopro\ClientInteractionBackfill;
use Database\Seeders\Inmopro\AdvisorLevelSeeder;
use Database\Seeders\Inmopro\AdvisorSeeder;
use Database\Seeders\Inmopro\CitySeeder;
use Database\Seeders\Inmopro\ClientTypeSeeder;
use Database\Seeders\Inmopro\TeamSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClientReleaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(TeamSeeder::class);
        $this->seed(ClientTypeSeeder::class);
        $this->seed(AdvisorLevelSeeder::class);
        $this->seed(CitySeeder::class);
        $this->seed(AdvisorSeeder::class);
    }

    public function test_backfill_uses_latest_event_or_client_creation_date(): void
    {
        $advisor = $this->advisor();
        $withEvent = $this->makeClient($advisor, 'Con evento');
        $event = ClientCrmEvent::query()->create([
            'client_id' => $withEvent->id,
            'advisor_id' => $advisor->id,
            'source' => 'crm',
            'action' => 'client.opened',
            'label' => 'Abrió ficha del cliente',
        ]);
        $event->forceFill(['created_at' => now()->subDays(12), 'updated_at' => now()->subDays(12)])->save();

        $withoutEvent = $this->makeClient($advisor, 'Sin evento');
        Client::query()->whereIn('id', [$withEvent->id, $withoutEvent->id])->update(['last_interaction_at' => null]);

        ClientInteractionBackfill::run();

        $this->assertSame(
            $event->fresh()->created_at->toDateTimeString(),
            $withEvent->fresh()->last_interaction_at->toDateTimeString(),
        );
        $this->assertSame(
            $withoutEvent->created_at->toDateTimeString(),
            $withoutEvent->fresh()->last_interaction_at->toDateTimeString(),
        );
    }

    public function test_any_crm_event_refreshes_last_interaction_except_release(): void
    {
        $advisor = $this->advisor();
        $client = $this->makeClient($advisor, 'Telemetria', now()->subDays(40));
        $crm = app(ClientCrmService::class);

        $crm->logEvent($client, 'client.opened', ClientCrmService::SOURCE_CRM, $advisor);
        $this->assertTrue($client->fresh()->last_interaction_at->greaterThan(now()->subMinute()));

        $frozen = now()->subDays(40)->startOfSecond();
        Client::query()->whereKey($client->id)->update(['last_interaction_at' => $frozen]);
        $crm->logEvent($client->fresh(), 'client.released', ClientCrmService::SOURCE_INMOPRO, $advisor);

        $this->assertSame(
            $frozen->toDateTimeString(),
            $client->fresh()->last_interaction_at->toDateTimeString(),
        );
    }

    public function test_index_filters_clients_by_30_60_and_90_days_without_interaction(): void
    {
        $advisor = $this->advisor();
        $this->makeClient($advisor, 'Hace 29', now()->subDays(29));
        $this->makeClient($advisor, 'Hace 30', now()->subDays(30));
        $this->makeClient($advisor, 'Hace 59', now()->subDays(59));
        $this->makeClient($advisor, 'Hace 60', now()->subDays(60));
        $this->makeClient($advisor, 'Hace 90', now()->subDays(90));

        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('inmopro.client-releases.index', ['threshold' => 30]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inmopro/client-releases/index')
                ->has('clients.data', 4)
                ->where('clients.data.0.name', 'Hace 90')
                ->where('clients.data.3.name', 'Hace 30')
                ->where('releasableCount', 4));

        $this->actingAs($user)
            ->get(route('inmopro.client-releases.index', ['threshold' => 60]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('clients.data', 2)
                ->where('clients.data.0.name', 'Hace 90')
                ->where('clients.data.1.name', 'Hace 60'));

        $this->actingAs($user)
            ->get(route('inmopro.client-releases.index', ['threshold' => 90]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('clients.data', 1)
                ->where('clients.data.0.name', 'Hace 90'));
    }

    public function test_mass_release_keeps_history_and_skips_recent_or_committed_clients(): void
    {
        $advisor = $this->advisor();
        $crm = app(ClientCrmService::class);
        $old = $this->makeClient($advisor, 'Viejo', now()->subDays(45));
        $opened = $crm->logEvent($old, 'client.opened', ClientCrmService::SOURCE_CAZADOR, $advisor);
        $stale = now()->subDays(45)->startOfSecond();
        Client::query()->whereKey($old->id)->update(['last_interaction_at' => $stale]);

        $recent = $this->makeClient($advisor, 'Reciente', now()->subDays(10));
        $blocked = $this->makeClient($advisor, 'Con lote', now()->subDays(45));
        $this->attachReservedLot($blocked, $advisor);
        $reserved = $this->makeClient($advisor, 'Con prereserva', now()->subDays(45));
        $this->attachOpenPreReservation($reserved, $advisor);

        $reminder = AdvisorReminder::query()->create([
            'advisor_id' => $advisor->id,
            'client_id' => $old->id,
            'title' => 'Llamar',
            'notes' => 'pendiente',
            'remind_at' => now()->addDay(),
        ]);

        $user = User::factory()->create();
        $this->actingAs($user)
            ->post(route('inmopro.client-releases.store'), [
                'threshold' => 30,
                'client_ids' => [$old->id, $recent->id, $blocked->id, $reserved->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertNull($old->fresh()->advisor_id);
        $this->assertSame($advisor->id, $recent->fresh()->advisor_id);
        $this->assertSame($advisor->id, $blocked->fresh()->advisor_id);
        $this->assertSame($advisor->id, $reserved->fresh()->advisor_id);
        $this->assertDatabaseHas('client_crm_events', ['id' => $opened->id, 'action' => 'client.opened']);
        $this->assertDatabaseHas('client_crm_events', [
            'client_id' => $old->id,
            'action' => 'client.released',
        ]);
        $this->assertDatabaseHas('client_advisor_assignments', [
            'client_id' => $old->id,
            'from_advisor_id' => $advisor->id,
            'to_advisor_id' => null,
            'action' => 'released',
        ]);
        $this->assertNotNull($reminder->fresh()->completed_at);
        $this->assertStringContainsString('cliente liberado', (string) $reminder->fresh()->notes);
        $this->assertTrue($old->fresh()->last_interaction_at->equalTo($stale));

        $this->actingAs($user)
            ->get(route('inmopro.clients.show', $old))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('client.advisor_assignments.0.action', 'released'));
    }

    public function test_release_all_matching_requires_the_count_shown_on_screen(): void
    {
        $advisor = $this->advisor();
        $client = $this->makeClient($advisor, 'Filtrado', now()->subDays(40));
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('inmopro.client-releases.store'), [
                'threshold' => 30,
                'all_matching' => true,
                'expected_count' => 5,
            ])
            ->assertSessionHasErrors('expected_count');
        $this->assertSame($advisor->id, $client->fresh()->advisor_id);

        $this->actingAs($user)
            ->post(route('inmopro.client-releases.store'), [
                'threshold' => 30,
                'all_matching' => true,
                'expected_count' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertNull($client->fresh()->advisor_id);
    }

    public function test_a_new_event_between_the_list_and_the_release_skips_the_client(): void
    {
        $advisor = $this->advisor();
        $client = $this->makeClient($advisor, 'Se movio', now()->subDays(40));
        $user = User::factory()->create();

        app(ClientCrmService::class)->logEvent($client, 'whatsapp.message', ClientCrmService::SOURCE_CAZADOR, $advisor, meta: [
            'preview' => 'Hola',
        ]);

        $this->actingAs($user)
            ->post(route('inmopro.client-releases.store'), [
                'threshold' => 30,
                'client_ids' => [$client->id],
            ])
            ->assertRedirect();

        $this->assertSame($advisor->id, $client->fresh()->advisor_id);
    }

    public function test_advisor_can_claim_a_released_client_and_keeps_follow_up(): void
    {
        [$owner, $claimer] = $this->twoAdvisors();
        $catalog = app(AdvisorCrmCatalogService::class);
        $catalog->ensureDefaults($owner);
        $catalog->ensureDefaults($claimer);

        $status = ClientStatus::query()->where('advisor_id', $owner->id)->where('code', 'NEGOCIACION')->firstOrFail();
        $tag = ClientTag::query()->where('advisor_id', $owner->id)->where('code', 'CALIENTE')->firstOrFail();
        $client = $this->makeClient($owner, 'Para tomar', now()->subDays(50));
        $client->update(['client_status_id' => $status->id]);
        $client->tags()->sync([$tag->id]);

        $connection = MetaConnection::query()->create([
            'advisor_id' => $owner->id,
            'status' => MetaConnection::STATUS_ACTIVE,
        ]);
        $identity = MetaContactIdentity::query()->create([
            'meta_connection_id' => $connection->id,
            'advisor_id' => $owner->id,
            'channel' => 'whatsapp',
            'external_user_id' => '51999900001',
            'phone' => '999900001',
        ]);
        $conversation = MetaConversation::query()->create([
            'meta_connection_id' => $connection->id,
            'advisor_id' => $owner->id,
            'contact_identity_id' => $identity->id,
            'client_id' => $client->id,
            'channel' => 'whatsapp',
            'status' => MetaConversation::STATUS_OPEN,
        ]);
        $message = MetaMessage::query()->create([
            'conversation_id' => $conversation->id,
            'direction' => MetaMessage::DIRECTION_OUTBOUND,
            'body' => 'Hola',
            'external_id' => 'msg-release-1',
            'sent_by_advisor_id' => $owner->id,
        ]);

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('inmopro.client-releases.store'), [
            'threshold' => 30,
            'client_ids' => [$client->id],
        ])->assertRedirect();

        $this->assertSame($owner->id, $conversation->fresh()->advisor_id);

        $this->actingAs($claimer, 'advisor')
            ->get(route('crm.clients.pool'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('crm/clients/pool')
                ->where('clients.data.0.name', 'Para tomar'));

        $this->actingAs($claimer, 'advisor')
            ->post(route('crm.clients.claim', $client))
            ->assertRedirect(route('crm.clients.show', $client));

        $claimed = $client->fresh(['status', 'tags']);
        $this->assertSame($claimer->id, $claimed->advisor_id);
        $this->assertSame('NEGOCIACION', $claimed->status?->code);
        $this->assertSame($claimer->id, $claimed->status?->advisor_id);
        $this->assertSame(['CALIENTE'], $claimed->tags->pluck('code')->all());
        $this->assertSame($claimer->id, $claimed->tags->first()?->advisor_id);
        $this->assertSame($claimer->id, $conversation->fresh()->advisor_id);
        $this->assertDatabaseHas('meta_messages', ['id' => $message->id, 'body' => 'Hola']);
        $this->assertDatabaseHas('client_advisor_assignments', [
            'client_id' => $client->id,
            'action' => 'claimed',
            'to_advisor_id' => $claimer->id,
            'source' => 'crm',
        ]);
        $this->assertTrue($claimed->last_interaction_at->greaterThan(now()->subMinute()));

        $other = Advisor::query()->where('is_active', true)->whereKeyNot($claimer->id)->whereKeyNot($owner->id)->firstOrFail();
        $this->actingAs($other, 'advisor')
            ->post(route('crm.clients.claim', $client))
            ->assertSessionHasErrors('client');
        $this->assertSame($claimer->id, $client->fresh()->advisor_id);
    }

    public function test_cazador_can_list_and_claim_the_pool(): void
    {
        [$owner, $claimer] = $this->twoAdvisors();
        $client = $this->makeClient($owner, 'Bolsa cazador', now()->subDays(35));
        $kept = $this->makeClient($claimer, 'Sigue asignado', now());
        $buyer = $this->makeClient($owner, 'Comprador', now()->subDays(35), 'COMPRADOR_FINAL');

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('inmopro.client-releases.store'), [
            'threshold' => 30,
            'all_matching' => true,
            'expected_count' => 2,
        ])->assertRedirect();

        $this->assertNull($client->fresh()->advisor_id);
        $this->assertNull($buyer->fresh()->advisor_id);
        $this->assertSame($claimer->id, $kept->fresh()->advisor_id);

        $token = AdvisorApiToken::issueFor($claimer);
        $this->withToken($token['plain_text_token'])
            ->getJson(route('api.v1.cazador.clients.pool'))
            ->assertOk()
            ->assertJsonFragment(['name' => 'Bolsa cazador'])
            ->assertJsonMissing(['name' => 'Sigue asignado'])
            ->assertJsonMissing(['name' => 'Comprador']);

        $this->withToken($token['plain_text_token'])
            ->postJson(route('api.v1.cazador.clients.claim', $client))
            ->assertOk()
            ->assertJsonPath('data.advisor_id', $claimer->id);

        $this->withToken($token['plain_text_token'])
            ->postJson(route('api.v1.cazador.clients.claim', $buyer))
            ->assertStatus(422);

        $second = AdvisorApiToken::issueFor($owner);
        $this->withToken($second['plain_text_token'])
            ->postJson(route('api.v1.cazador.clients.claim', $client))
            ->assertStatus(422);
    }

    public function test_admin_reassign_and_client_form_record_the_new_owner(): void
    {
        [$owner, $target] = $this->twoAdvisors();
        app(AdvisorCrmCatalogService::class)->ensureDefaults($owner);
        app(AdvisorCrmCatalogService::class)->ensureDefaults($target);
        $pooled = $this->makeClient($owner, 'En bolsa admin', now()->subDays(40));
        $edited = $this->makeClient($owner, 'Editado', now()->subDays(5));
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('inmopro.client-releases.store'), [
            'threshold' => 30,
            'client_ids' => [$pooled->id],
        ])->assertRedirect();

        $this->actingAs($user)
            ->post(route('inmopro.client-releases.reassign', $pooled), [
                'advisor_id' => $target->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame($target->id, $pooled->fresh()->advisor_id);
        $this->assertDatabaseHas('client_advisor_assignments', [
            'client_id' => $pooled->id,
            'action' => 'reassigned',
            'to_advisor_id' => $target->id,
            'source' => 'inmopro',
        ]);

        $this->actingAs($user)
            ->put(route('inmopro.clients.update', $edited), [
                'name' => $edited->name,
                'dni' => $edited->dni,
                'phone' => $edited->phone,
                'email' => $edited->email,
                'client_type_id' => $edited->client_type_id,
                'advisor_id' => $target->id,
                'city_id' => $edited->city_id,
            ])
            ->assertRedirect();

        $this->assertSame($target->id, $edited->fresh()->advisor_id);
        $this->assertDatabaseHas('client_advisor_assignments', [
            'client_id' => $edited->id,
            'from_advisor_id' => $owner->id,
            'to_advisor_id' => $target->id,
            'action' => 'reassigned',
        ]);
    }

    private function advisor(): Advisor
    {
        return Advisor::query()->where('is_active', true)->orderBy('id')->firstOrFail();
    }

    /**
     * @return array{0: Advisor, 1: Advisor}
     */
    private function twoAdvisors(): array
    {
        $advisors = Advisor::query()->where('is_active', true)->orderBy('id')->limit(2)->get();
        $this->assertCount(2, $advisors);

        return [$advisors[0], $advisors[1]];
    }

    private function makeClient(Advisor $advisor, string $name, mixed $lastInteraction = null, string $type = 'PROPIO'): Client
    {
        return Client::query()->create([
            'name' => $name,
            'dni' => (string) random_int(10000000, 99999999),
            'phone' => '9'.random_int(10000000, 99999999),
            'client_type_id' => ClientType::query()->where('code', $type)->value('id'),
            'advisor_id' => $advisor->id,
            'city_id' => City::query()->value('id'),
            'last_interaction_at' => $lastInteraction ?? now()->subDays(40),
        ]);
    }

    private function attachReservedLot(Client $client, Advisor $advisor): void
    {
        $project = Project::query()->create([
            'name' => 'Proyecto '.$client->id,
            'location' => 'Lima',
            'total_lots' => 1,
            'blocks' => ['A'],
        ]);
        $status = LotStatus::query()->firstOrCreate(
            ['code' => LotStatus::CODE_RESERVADO],
            ['name' => 'Reservado', 'color' => '#000000', 'sort_order' => 3],
        );
        Lot::query()->create([
            'project_id' => $project->id,
            'block' => 'A',
            'number' => (string) $client->id,
            'area' => 100,
            'price' => 1000,
            'lot_status_id' => $status->id,
            'client_id' => $client->id,
            'advisor_id' => $advisor->id,
        ]);
    }

    private function attachOpenPreReservation(Client $client, Advisor $advisor): void
    {
        $project = Project::query()->create([
            'name' => 'Preventa '.$client->id,
            'location' => 'Lima',
            'total_lots' => 1,
            'blocks' => ['A'],
        ]);
        $status = LotStatus::query()->firstOrCreate(
            ['code' => LotStatus::CODE_LIBRE],
            ['name' => 'Libre', 'color' => '#16a34a', 'sort_order' => 1],
        );
        $lot = Lot::query()->create([
            'project_id' => $project->id,
            'block' => 'A',
            'number' => 'P'.$client->id,
            'area' => 100,
            'price' => 1000,
            'lot_status_id' => $status->id,
            'client_id' => $client->id,
            'advisor_id' => $advisor->id,
        ]);
        LotPreReservation::query()->create([
            'lot_id' => $lot->id,
            'client_id' => $client->id,
            'advisor_id' => $advisor->id,
            'status' => 'PENDIENTE',
            'expires_at' => now()->addDay(),
            'voucher_path' => 'vouchers/test.pdf',
            'amount' => 100,
        ]);
    }
}
