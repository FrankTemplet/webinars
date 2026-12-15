<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Client;
use App\Models\Webinar;
use App\Services\ZoomService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * La API de escritura de webinars: quién puede escribir, y que una llave
 * nunca alcanza los webinars de otro cliente.
 */
class WebinarWriteApiTest extends TestCase
{
    use RefreshDatabase;

    private Client $own;

    private Client $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->own = Client::create(['name' => 'Cliente A', 'slug' => 'cliente-a']);
        $this->other = Client::create(['name' => 'Cliente B', 'slug' => 'cliente-b']);
    }

    private function key(?Client $client, bool $write): string
    {
        return ApiKey::generate('test', $client?->id, $write)[1];
    }

    private function webinar(Client $client, array $attributes = []): Webinar
    {
        return Webinar::create($attributes + [
            'client_id' => $client->id,
            'title' => 'Webinar',
            'slug' => 'webinar-'.uniqid(),
            'form_schema' => Webinar::DEFAULT_FORM_SCHEMA,
        ]);
    }

    private function api(string $key)
    {
        return $this->withHeaders(['X-Api-Key' => $key, 'Accept' => 'application/json']);
    }

    public function test_a_read_only_key_cannot_write(): void
    {
        $this->api($this->key($this->own, false))
            ->postJson('/api/v1/webinars', ['title' => 'Nuevo'])
            ->assertForbidden();

        $this->assertSame(0, Webinar::count());
    }

    public function test_a_write_key_must_be_tied_to_a_client(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ApiKey::generate('test', null, true);
    }

    public function test_a_write_key_whose_client_was_deleted_loses_write(): void
    {
        $key = $this->key($this->own, true);
        ApiKey::query()->update(['client_id' => null]);

        $this->api($key)->postJson('/api/v1/webinars', ['title' => 'Nuevo'])->assertForbidden();
    }

    public function test_a_webinar_is_created_for_the_key_client_whatever_the_body_says(): void
    {
        $response = $this->api($this->key($this->own, true))
            ->postJson('/api/v1/webinars', ['title' => 'Ciberseguridad 2027', 'client_id' => $this->other->id])
            ->assertCreated();

        $webinar = Webinar::withoutGlobalScopes()->findOrFail($response->json('data.id'));
        $this->assertSame($this->own->id, $webinar->client_id);
        $this->assertSame('ciberseguridad-2027', $webinar->slug);
        $this->assertSame(Webinar::DEFAULT_FORM_SCHEMA, $webinar->form_schema);
    }

    public function test_another_client_webinar_cannot_be_read_or_edited(): void
    {
        $foreign = $this->webinar($this->other, ['title' => 'Ajeno']);
        $key = $this->key($this->own, true);

        $this->api($key)->getJson("/api/v1/webinars/{$foreign->id}")->assertNotFound();
        $this->api($key)->patchJson("/api/v1/webinars/{$foreign->id}", ['title' => 'Cambiado'])->assertNotFound();
        $this->api($key)->postJson("/api/v1/webinars/{$foreign->id}/images/hero_image", [])->assertNotFound();
        $this->api($key)->getJson("/api/v1/webinars?client={$this->other->slug}")->assertForbidden();

        $this->assertSame('Ajeno', $foreign->fresh()->title);
    }

    public function test_a_write_naming_another_client_is_refused(): void
    {
        $this->api($this->key($this->own, true))
            ->postJson("/api/v1/webinars?client={$this->other->slug}", ['title' => 'Nuevo'])
            ->assertForbidden();

        $this->api($this->key($this->own, true))
            ->postJson("/api/v1/webinars?client={$this->own->slug}", ['title' => 'Nuevo'])
            ->assertCreated();

        $this->assertSame(1, Webinar::withoutGlobalScopes()->count());
    }

    public function test_the_list_only_has_the_key_client_webinars(): void
    {
        $mine = $this->webinar($this->own);
        $this->webinar($this->other);

        $ids = collect($this->api($this->key($this->own, false))->getJson('/api/v1/webinars')->assertOk()->json('data'))->pluck('id');

        $this->assertEquals([$mine->id], $ids->all());
    }

    public function test_a_tracking_token_is_never_returned_and_kept_when_not_sent(): void
    {
        $key = $this->key($this->own, true);
        $id = $this->api($key)->postJson('/api/v1/webinars', [
            'title' => 'Con pixel',
            'tracking_scripts' => [['platform' => 'facebook', 'pixel_id' => '358 413 517', 'access_token' => ' secreto ']],
        ])->assertCreated()->json('data.id');

        $read = $this->api($key)->getJson("/api/v1/webinars/{$id}")->assertOk();
        $this->assertStringNotContainsString('secreto', $read->getContent());
        $this->assertTrue($read->json('data.tracking_scripts.0.has_access_token'));

        $this->api($key)->patchJson("/api/v1/webinars/{$id}", [
            'tracking_scripts' => [['platform' => 'facebook', 'pixel_id' => '358413517', 'enabled' => false]],
        ])->assertOk();

        $script = Webinar::withoutGlobalScopes()->findOrFail($id)->tracking_scripts[0];
        $this->assertSame('358413517', $script['pixel_id']);
        $this->assertSame('secreto', $script['access_token']);
        $this->assertFalse($script['enabled']);
    }

    public function test_the_form_rules_of_the_editor_apply(): void
    {
        $key = $this->key($this->own, true);

        $this->api($key)->postJson('/api/v1/webinars', [
            'title' => 'Radio corto',
            'form_schema' => [['type' => 'radio', 'label' => 'Uno', 'name' => 'uno', 'options' => ['Sí']]],
        ])->assertUnprocessable()->assertJsonValidationErrors('form_schema.0.options');

        $this->api($key)->postJson('/api/v1/webinars', [
            'title' => 'Gráfica sin campo',
            'chartable_fields' => ['no_existe'],
        ])->assertUnprocessable()->assertJsonValidationErrors('chartable_fields.0');

        $this->api($key)->postJson('/api/v1/webinars', [
            'title' => 'Gracias sin imagen',
            'thank_you_enabled' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('thank_you_image');
    }

    public function test_a_slug_is_unique_within_the_client_only(): void
    {
        $this->webinar($this->own, ['slug' => 'repetido']);
        $this->webinar($this->other, ['slug' => 'otro']);
        $key = $this->key($this->own, true);

        $this->api($key)->postJson('/api/v1/webinars', ['title' => 'A', 'slug' => 'repetido'])
            ->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->api($key)->postJson('/api/v1/webinars', ['title' => 'B', 'slug' => 'otro'])->assertCreated();
    }

    public function test_a_zoom_id_fills_the_date_and_the_fields_zoom_needs(): void
    {
        $this->mock(ZoomService::class, function ($mock) {
            $mock->shouldReceive('findWebinar')->with('81234567890')->andReturn(['start_time' => '2027-02-03T15:00:00Z', 'timezone' => 'UTC']);
            $mock->shouldReceive('startDate')->andReturnUsing(fn ($w) => \Carbon\Carbon::parse($w['start_time']));
            $mock->shouldNotReceive('listWebinars');
        });

        $id = $this->api($this->key($this->own, true))->postJson('/api/v1/webinars', [
            'title' => 'Con Zoom',
            'zoom_webinar_id' => '81234567890',
            'form_schema' => [['type' => 'text', 'label' => 'Empresa', 'name' => 'company']],
        ])->assertCreated()->json('data.id');

        $webinar = Webinar::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame('2027-02-03', $webinar->event_date->toDateString());
        $this->assertEqualsCanonicalizing(['company', 'email', 'first_name', 'last_name'], array_column($webinar->form_schema, 'name'));
    }

    public function test_an_image_is_uploaded_and_removed(): void
    {
        Storage::fake('public');
        $webinar = $this->webinar($this->own);
        $key = $this->key($this->own, true);

        $this->api($key)->post("/api/v1/webinars/{$webinar->id}/images/hero_image", [
            'file' => UploadedFile::fake()->image('hero.jpg', 1200, 600),
        ])->assertOk()->assertJsonPath('data.hero_image_url', fn ($url) => str_contains($url, 'webinars/heroes/'));

        Storage::disk('public')->assertExists($webinar->fresh()->hero_image);

        $this->api($key)->deleteJson("/api/v1/webinars/{$webinar->id}/images/hero_image")->assertOk();
        $this->assertNull($webinar->fresh()->hero_image);

        $this->api($key)->post("/api/v1/webinars/{$webinar->id}/images/custom_css", [])->assertNotFound();
    }
}
