<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class SaeServiceIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['minutes.imported_services' => true]);
    }

    public function test_imported_services_supply_authoritative_data_and_share_a_persistent_policy_balance(): void
    {
        $first = $this->source('SAE-001');
        $second = $this->source('SAE-002');
        $this->import([$first, $second]);

        $user = User::factory()->create(['role' => 'consultant', 'is_active' => true]);
        $this->actingAs($user)->getJson('/api/servicios')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'SAE-001')
            ->assertJsonPath('data.0.client', 'Cliente de prueba')
            ->assertJsonPath('data.0.available', 6);

        $sessionId = $this->postJson('/api/servicios/SAE-001/iniciar')->assertCreated()->json('data.id');
        $this->postJson('/api/servicios/SAE-001/finalizar')->assertOk();

        $payload = [
            'sessionId' => $sessionId,
            'sourceService' => 'SAE-001',
            'used' => 1.25,
            'id' => 'FOLIO-MANUAL',
            'client' => 'Nombre alterado',
            'availableBefore' => 999,
            'work' => 'Se revisó la atención en campo.',
            'agreements' => 'Confirmar el seguimiento con el cliente.',
            'pending' => 'Entregar el resultado de la revisión.',
        ];
        $created = $this->postJson('/api/minutas', $payload)
            ->assertCreated()
            ->assertJsonPath('data.client', 'Cliente de prueba')
            ->assertJsonPath('data.available', 4.75)
            ->assertJsonPath('data.work', $payload['work'])
            ->assertJsonPath('data.agreements', $payload['agreements'])
            ->assertJsonPath('data.pending', $payload['pending'])
            ->assertJsonPath('data.adviser', $user->name);
        $this->assertStringStartsWith('INF-SAE-', $created->json('data.id'));

        $this->postJson('/api/minutas', $payload)->assertUnprocessable();
        $this->postJson('/api/servicios/SAE-001/iniciar')->assertNotFound();
        $this->import([$first, $second]);

        $this->getJson('/api/servicios')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'SAE-002')
            ->assertJsonPath('data.0.available', 4.75);

        $secondSession = $this->postJson('/api/servicios/SAE-002/iniciar')->assertCreated()->json('data.id');
        $this->postJson('/api/servicios/SAE-002/finalizar')->assertOk();
        $this->postJson('/api/minutas', [
            'sessionId' => $secondSession,
            'sourceService' => 'SAE-002',
            'used' => 5,
        ])->assertUnprocessable()->assertJsonValidationErrors('used');
        $this->assertDatabaseCount('minutes', 1);
    }

    public function test_another_consultant_cannot_use_the_imported_services_timer(): void
    {
        $this->import([$this->source('SAE-003')]);

        $owner = User::factory()->create(['role' => 'consultant', 'is_active' => true]);
        $this->actingAs($owner)->postJson('/api/servicios/SAE-003/iniciar')->assertCreated();

        $other = User::factory()->create(['role' => 'consultant', 'is_active' => true]);
        $this->actingAs($other)->getJson('/api/servicios')->assertJsonCount(0, 'data');
        $this->postJson('/api/servicios/SAE-003/finalizar')->assertForbidden();
        $this->postJson('/api/servicios/NO-IMPORTADO/iniciar')->assertNotFound();
    }

    public function test_service_catalog_paginates_and_filters_by_document_client_or_policy(): void
    {
        $rows = [];
        for ($number = 1; $number <= 26; $number++) {
            $rows[] = $this->source(sprintf('SAE-%03d', $number));
        }
        $rows[25]['client_name'] = 'Otro cliente';
        $this->import($rows);

        $this->actingAs(User::factory()->create(['role' => 'consultant', 'is_active' => true]));

        $this->getJson('/api/servicios')->assertOk()
            ->assertJsonCount(25, 'data')
            ->assertJsonPath('pagination.total', 26)
            ->assertJsonPath('pagination.lastPage', 2);
        $this->getJson('/api/servicios?page=2')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'SAE-026');
        $this->getJson('/api/servicios?q=sae-026')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson('/api/servicios?q=Otro')->assertOk()->assertJsonPath('data.0.id', 'SAE-026');
        $this->getJson('/api/servicios?q=POL-001')->assertOk()->assertJsonPath('pagination.total', 26);
        $this->getJson('/api/servicios?q=sin-coincidencias')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/servicios?page=0')->assertUnprocessable()->assertJsonValidationErrors('page');
    }

    public function test_the_snapshot_upload_requires_admin_and_reports_only_counts(): void
    {
        $send = fn () => $this->post('/api/servicios/importar', [
            'file' => UploadedFile::fake()->createWithContent(
                'servicios.json',
                json_encode([$this->source('SAE-004')], JSON_THROW_ON_ERROR),
            ),
        ], ['Accept' => 'application/json']);

        $this->actingAs(User::factory()->create(['role' => 'consultant', 'is_active' => true]));
        $send()->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'administrator', 'is_active' => true]));
        $send()->assertOk()->assertJsonPath('data.services', 1)->assertJsonPath('data.policies', 1);
        $this->assertDatabaseCount('sae_services', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sae.services_imported']);
    }

    public function test_the_connector_requires_a_configured_bearer_token_and_retries_without_duplicate_rows(): void
    {
        $token = str_repeat('s', 48);
        $send = function (?string $bearer = null) {
            $headers = ['Accept' => 'application/json'];

            if ($bearer !== null) {
                $headers['Authorization'] = "Bearer {$bearer}";
            }

            return $this->post('/api/integracion/sae', [
                'file' => UploadedFile::fake()->createWithContent(
                    'servicios.json',
                    json_encode([$this->source('SAE-005')], JSON_THROW_ON_ERROR),
                ),
            ], $headers);
        };

        config(['services.sae_sync.token' => 'inseguro']);
        $send('inseguro')->assertServiceUnavailable();

        config(['services.sae_sync.token' => $token]);
        $send()->assertUnauthorized();
        $send(str_repeat('x', 48))->assertUnauthorized();
        $this->assertDatabaseCount('sae_services', 0);

        $send($token)->assertOk()->assertJsonPath('data.services', 1)->assertJsonPath('data.policies', 1);
        $send($token)->assertOk();

        $this->assertDatabaseCount('sae_services', 1);
        $this->assertDatabaseCount('sae_policies', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sae.connector_synced', 'user_id' => null]);
    }

    private function import(array $rows): void
    {
        $path = tempnam(sys_get_temp_dir(), 'sae-test-');

        try {
            file_put_contents($path, json_encode($rows, JSON_THROW_ON_ERROR));
            $this->artisan('sae:import', ['file' => $path])->assertSuccessful();
        } finally {
            unlink($path);
        }
    }

    private function source(string $id): array
    {
        return [
            'source_service' => $id,
            'source_folio' => $id,
            'client_code' => 'PRUEBA-001',
            'client_name' => 'Cliente de prueba',
            'policy_number' => 'POL-001',
            'policy_date' => '2026-11-01',
            'contracted_hours' => 10,
            'available_hours' => 6,
            'recipient_email' => 'contacto@example.test',
            'service_status' => 'Pendiente',
        ];
    }
}
