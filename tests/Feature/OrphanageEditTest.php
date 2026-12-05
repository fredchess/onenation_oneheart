<?php

namespace Tests\Feature;

use App\Enums\UserRoleEnum;
use App\Filament\Resources\OrphanageResource\Pages\CreateOrphanage;
use App\Filament\Resources\OrphanageResource\Pages\EditOrphanage;
use App\Models\City;
use App\Models\Orphanage;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\Engine;
use Livewire\Livewire;
use Mockery;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrphanageEditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private City $city;

    protected function setUp(): void
    {
        parent::setUp();

        // La migration 2024_10_15_235115_create_permission_tables.php a un `return;` historique :
        // on crée les tables Spatie en mémoire pour SQLite si absentes.
        if (! Schema::hasTable('roles')) {
            Schema::create('permissions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name');
                $table->string('guard_name');
                $table->timestamps();
            });
            Schema::create('roles', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name');
                $table->string('guard_name');
                $table->timestamps();
            });
            Schema::create('model_has_permissions', function (Blueprint $table) {
                $table->unsignedBigInteger('permission_id');
                $table->string('model_type');
                $table->unsignedBigInteger('model_id');
            });
            Schema::create('model_has_roles', function (Blueprint $table) {
                $table->unsignedBigInteger('role_id');
                $table->string('model_type');
                $table->unsignedBigInteger('model_id');
            });
            Schema::create('role_has_permissions', function (Blueprint $table) {
                $table->unsignedBigInteger('permission_id');
                $table->unsignedBigInteger('role_id');
            });
        }

        Role::firstOrCreate(['name' => UserRoleEnum::ADMIN->value]);
        Role::firstOrCreate(['name' => UserRoleEnum::RESPONSABLE->value]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRoleEnum::ADMIN->value);

        $this->city = City::create(['name' => 'Yaoundé']);
    }

    public function test_admin_can_save_spaced_and_copy_pasted_mobile_money_numbers(): void
    {
        $this->actingAs($this->admin);

        $orphanage = Orphanage::create([
            'name' => "Orphelinat d'Israel",
            'city_id' => $this->city->id,
            'data_identity' => ['name' => "Orphelinat d'Israel"],
            'data_financial_infos' => ['om_momo' => '6 94 25 93 94'],
        ]);

        Livewire::test(EditOrphanage::class, ['record' => $orphanage->getRouteKey()])
            ->set('data.data_financial_infos.payout_operator', 'CM_OM')
            ->call('save')
            ->assertHasNoFormErrors();

        $orphanage->refresh();
        $this->assertSame('694259394', $orphanage->data_financial_infos['om_momo']);
        $this->assertSame('CM_OM', $orphanage->data_financial_infos['payout_operator']);

        // Copier-coller avec espace initial et espaces insécables (WhatsApp/Contacts)
        Livewire::test(EditOrphanage::class, ['record' => $orphanage->getRouteKey()])
            ->set('data.data_financial_infos.om_momo', " 699\u{00A0}00\u{00A0}99\u{00A0}00 ")
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('699009900', $orphanage->fresh()->data_financial_infos['om_momo']);

        // Format (+237)
        Livewire::test(EditOrphanage::class, ['record' => $orphanage->getRouteKey()])
            ->set('data.data_financial_infos.om_momo', '(+237) 677 12 34 56')
            ->call('save')
            ->assertHasNoFormErrors();

        $orphanage->refresh();
        $this->assertSame('677123456', $orphanage->data_financial_infos['om_momo']);
        $this->assertSame('CM_MOMO', $orphanage->data_financial_infos['payout_operator']);
    }

    public function test_empty_operator_string_does_not_trigger_unknown_operator_error_on_phone(): void
    {
        $this->actingAs($this->admin);

        $orphanage = Orphanage::create([
            'name' => "Orphelinat d'Israel",
            'city_id' => $this->city->id,
            'data_identity' => ['name' => "Orphelinat d'Israel"],
            'data_financial_infos' => ['om_momo' => '6 94 25 93 94'],
        ]);

        $component = Livewire::test(EditOrphanage::class, ['record' => $orphanage->getRouteKey()])
            ->set('data.data_financial_infos.payout_operator', '')
            ->call('save');

        $errors = $component->instance()->getErrorBag()->toArray();

        $this->assertArrayNotHasKey('data.data_financial_infos.om_momo', $errors);
        $this->assertArrayHasKey('data.data_financial_infos.payout_operator', $errors);
    }

    public function test_editing_identity_name_and_responsable_updates_orphanage_columns(): void
    {
        $this->actingAs($this->admin);

        $resp1 = User::factory()->create();
        $resp1->assignRole(UserRoleEnum::RESPONSABLE->value);
        $resp2 = User::factory()->create();
        $resp2->assignRole(UserRoleEnum::RESPONSABLE->value);

        $orphanage = Orphanage::create([
            'name' => 'Ancien Nom',
            'city_id' => $this->city->id,
            'responsable_id' => $resp1->id,
            'data_identity' => ['name' => 'Ancien Nom'],
        ]);

        Livewire::test(EditOrphanage::class, ['record' => $orphanage->getRouteKey()])
            ->set('data.data_identity.name', 'Nouveau Nom')
            ->set('data.responsable_id', $resp2->id)
            ->call('save')
            ->assertHasNoFormErrors();

        $orphanage->refresh();
        $this->assertSame('Nouveau Nom', $orphanage->name);
        $this->assertSame('Nouveau Nom', $orphanage->data_identity['name']);
        $this->assertSame($resp2->id, $orphanage->responsable_id);
    }

    public function test_admin_can_create_orphanage_with_name_and_slug(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateOrphanage::class)
            ->set('data.data_identity.name', 'Centre Espoir Yaoundé')
            ->set('data.city_id', $this->city->id)
            ->call('create')
            ->assertHasNoFormErrors();

        $orphanage = Orphanage::where('name', 'Centre Espoir Yaoundé')->first();
        $this->assertNotNull($orphanage);
        $this->assertSame('centre-espoir-yaounde', $orphanage->slug);
    }

    public function test_responsable_can_edit_orphanage_without_losing_legacy_financial_infos(): void
    {
        $responsable = User::factory()->create();
        $responsable->assignRole(UserRoleEnum::RESPONSABLE->value);

        $orphanage = Orphanage::create([
            'name' => 'Orphelinat Legacy',
            'city_id' => $this->city->id,
            'responsable_id' => $responsable->id,
            'data_identity' => ['name' => 'Orphelinat Legacy'],
            'data_financial_infos' => ['om_momo' => '+237 696 643 356 / +237 663 375 404'],
        ]);

        $this->actingAs($responsable);

        Livewire::test(EditOrphanage::class, ['record' => $orphanage->getRouteKey()])
            ->set('data.data_identity.mini_description', 'Mise à jour description')
            ->call('save')
            ->assertHasNoFormErrors();

        $orphanage->refresh();
        $this->assertSame('Mise à jour description', $orphanage->data_identity['mini_description']);
        $this->assertSame('+237 696 643 356 / +237 663 375 404', $orphanage->data_financial_infos['om_momo']);
    }

    public function test_saving_orphanage_succeeds_even_if_search_index_throws(): void
    {
        $failingEngine = Mockery::mock(Engine::class);
        $failingEngine->shouldReceive('update')->andThrow(new \RuntimeException('Forbidden - invalid API key'));
        $failingEngine->shouldReceive('delete')->andThrow(new \RuntimeException('Forbidden - invalid API key'));

        app(EngineManager::class)->extend('failing', fn () => $failingEngine);
        config()->set('scout.driver', 'failing');

        Log::shouldReceive('warning')
            ->once()
            ->with('Typesense index sync failed on save.', Mockery::type('array'));
        Log::shouldReceive('warning')
            ->once()
            ->with('Typesense index sync failed on delete.', Mockery::type('array'));

        $orphanage = Orphanage::create([
            'name' => 'Orphelinat Résilient',
            'status' => 1,
            'city_id' => $this->city->id,
            'data_identity' => ['name' => 'Orphelinat Résilient'],
        ]);

        $this->assertDatabaseHas('orphanages', ['id' => $orphanage->id, 'name' => 'Orphelinat Résilient']);

        $orphanage->delete();
        $this->assertDatabaseMissing('orphanages', ['id' => $orphanage->id]);
    }

    public function test_debug_test_route_is_removed(): void
    {
        $this->get('/test')->assertNotFound();
    }
}
