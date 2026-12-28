<?php

use App\Models\Batch;
use App\Models\Client;
use App\Models\DailyCheck;
use App\Models\Employee;
use App\Models\FeedPurchase;
use App\Models\Payment;
use App\Models\ProductionType;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Species;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Models\WaterReading;
use App\Models\WaterSource;
use App\Support\ProfilsMetier;
use App\Support\SitesDuCompte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Helpers\AviSmartTestHelper;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, AviSmartTestHelper::class);

/*
 * UN DROIT NE VAUT QUE SI L'ÉCRAN S'EN SERT.
 *
 * Le magasinier avait le DROIT de réceptionner l'aliment ; son téléphone ne
 * recevait aucun lot et la fiche du lot lui était fermée. Un test vérifiait le
 * droit et passait. Ceux-ci font la saisie, avec le vrai profil, jusqu'au bout.
 */

beforeEach(function () {
    $this->travelTo(now()->setTime(18, 0));
    $this->setUpRbac();
    $this->setUpBaseData();
    ProfilsMetier::installer();
    $this->lot = Batch::factory()->create(['farm_id' => $this->farm->id, 'building_id' => $this->building->id,
        'status' => 'Actif', 'type' => 'chair', 'initial_quantity' => 100, 'current_quantity' => 100,
        'arrival_date' => today()->subDays(10)]);
    SitesDuCompte::rattacher($this->adminUser, [$this->farm->id]);
});

function compteAvecProfil(string $profil, int $ferme): User
{
    $compte = User::factory()->create(['role_id' => Role::where('name', $profil)->value('id')]);
    SitesDuCompte::rattacher($compte, [$ferme]);

    return $compte;
}

function telephoneDe(Tests\TestCase $test, User $compte): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($compte);
}

function pousserDepuisLeTelephone(Tests\TestCase $test, User $compte, string $type, array $payload): array
{
    telephoneDe($test, $compte);

    return $test->postJson('/api/v1/sync/push', ['operations' => [[
        'op_uuid' => (string) Str::uuid(), 'type' => $type, 'payload' => $payload + ['uuid' => (string) Str::uuid()],
    ]]])->assertOk()->json('results.0');
}

test('le magasinier et l’agent provenderie réceptionnent l’aliment, au téléphone et au bureau', function (string $profil) {
    $compte = compteAvecProfil($profil, $this->farm->id);

    // Au téléphone : le lot descend, avec ses aliments — et rien de son suivi.
    telephoneDe($this, $compte);
    $entite = $this->getJson('/api/v1/sync/pull')->assertOk()->json('entities.batches');
    $recu = collect($entite['upserts'])->firstWhere('id', $this->lot->id);
    expect($entite)->not->toHaveKey('forbidden')
        ->and($recu['feed_phases'])->toContain('Chair Démarrage')
        ->and($recu)->not->toHaveKeys(['mortality_rate', 'current_quantity', 'current_phase']);
    expect(pousserDepuisLeTelephone($this, $compte, 'feed_purchase.create', [
        'batch_id' => $recu['id'], 'purchase_date' => today()->toDateString(), 'feed_type' => $recu['feed_phases'][0],
        'quantity' => 2, 'unit' => 'Sac', 'unit_price' => 500000, 'supplier' => $this->provider->name, 'payment_mode' => 'comptant',
    ])['status'])->toBe('success');

    // Au bureau : l'écran s'ouvre, propose le lot, et l'enregistrement passe.
    app('auth')->forgetGuards();
    $this->actingAs($compte)->get(route('feed-purchases.create'))->assertOk()
        ->assertSee($this->lot->code)->assertSee($this->provider->name);
    $this->actingAs($compte)->from(route('feed-purchases.create'))->post(route('feed-purchases.store'), [
        'batch_id' => $this->lot->id, 'purchase_date' => today()->toDateString(), 'feed_type' => 'Chair Démarrage',
        'quantity' => 3, 'unit' => 'Sac', 'unit_price' => 750000, 'supplier' => $this->provider->name,
    ])->assertSessionHasNoErrors()->assertSessionMissing('error')->assertRedirect(route('feed-purchases.create'));

    expect(FeedPurchase::where('batch_id', $this->lot->id)->count())->toBe(2);
})->with(['profil-magasinier', 'profil-agent-provenderie']);

test('la réception reste fermée à qui n’a ni provenderie ni magasin', function () {
    $this->actingAs(compteAvecProfil('profil-veterinaire', $this->farm->id))->get(route('feed-purchases.create'))->assertStatus(302);
});

test('un client suspendu ou blacklisté peut payer ce qu’il doit, aux deux portes', function (string $statut) {
    $client = Client::create(['client_id' => 'CLI-S1', 'name' => 'Client', 'type' => 'particulier', 'category' => 'detaillant',
        'status' => $statut, 'farm_id' => $this->farm->id]);
    $vente = Sale::create(['farm_id' => $this->farm->id, 'client_id' => $client->id, 'user_id' => $this->adminUser->id,
        'reference' => 'BL-S1', 'sale_date' => today(), 'type' => 'bon_livraison', 'status' => 'valide', 'subtotal' => 50000,
        'tax_amount' => 0, 'total_amount' => 50000, 'paid_amount' => 0, 'payment_status' => 'impaye']);

    $this->actingAs($this->adminUser)->post(route('payments.store'), ['sale_id' => $vente->id, 'amount' => 20000,
        'payment_date' => today()->toDateString(), 'method' => 'especes'])->assertSessionHasNoErrors();
    expect(pousserDepuisLeTelephone($this, $this->adminUser, 'payment.create', ['sale_id' => $vente->id, 'amount' => 30000,
        'payment_date' => today()->toDateString(), 'method' => 'especes'])['status'])->toBe('success');

    expect((float) Payment::where('sale_id', $vente->id)->sum('amount'))->toBe(50000.0)
        ->and($vente->fresh()->payment_status)->toBe('solde')
        // …mais on ne lui vend toujours pas.
        ->and($client->creditRefusalReason(10000))->not->toBeNull();
})->with(['suspendu', 'blackliste']);

test('chacun ajoute une tâche à SA liste au bureau, sans pouvoir en affecter à autrui', function () {
    $agent = compteAvecProfil('profil-agent-terrain', $this->farm->id);
    $sansFiche = compteAvecProfil('profil-agent-terrain', $this->farm->id);
    $fiche = Employee::factory()->create(['farm_id' => $this->farm->id, 'user_id' => $agent->id, 'status' => 'Actif']);
    $collegue = Employee::factory()->create(['farm_id' => $this->farm->id, 'status' => 'Actif']);
    $tache = ['title' => 'Réparer l’abreuvoir', 'category' => array_key_first(App\Models\TaskTemplate::CATEGORIES),
        'scheduled_date' => today()->toDateString()];

    $this->actingAs($agent)->get(route('tasks.index'))->assertOk()->assertSee(route('tasks.store_personal'));
    $this->actingAs($agent)->post(route('tasks.store_personal'), $tache + ['employee_id' => $collegue->id])->assertSessionHasNoErrors();
    expect(TaskAssignment::sole())->employee_id->toBe($fiche->id)->is_pool->toBeFalsy();

    $this->actingAs($agent)->post(route('tasks.store'), $tache + ['employee_id' => $collegue->id, 'priority' => 'normale']);
    $this->actingAs($sansFiche)->post(route('tasks.store_personal'), $tache)->assertSessionHas('error');
    expect(TaskAssignment::count())->toBe(1);
});

test('un jour oublié se pointe encore, et un pointage sans aliment se corrige sans en inventer', function () {
    $jour = DailyCheck::create(['batch_id' => $this->lot->id, 'check_date' => today(), 'mortality' => 0, 'feed_consumed' => 0,
        'feed_type' => '', 'health_status' => 'Normal', 'user_id' => $this->adminUser->id]);

    $this->actingAs($this->adminUser)->get(route('daily-checks.create', ['batch_id' => $this->lot->id]))
        ->assertRedirect(route('daily-checks.edit', $jour))->assertSessionHas('info');
    $this->get(route('daily-checks.edit', $jour))->assertOk()
        ->assertSee('déjà pointé')                 // l'information s'affiche vraiment
        ->assertSee(__('— Aucun aliment —'));
    $hier = today()->subDay()->toDateString();
    $this->get(route('daily-checks.create', ['batch_id' => $this->lot->id, 'date' => $hier]))->assertOk()->assertSee('value="' . $hier . '"', false);
    $this->post(route('daily-checks.store'), ['batch_id' => $this->lot->id, 'check_date' => $hier, 'mortality' => 0,
        'feed_consumed' => 0, 'feed_type' => ''])->assertSessionHasNoErrors();

    $this->put(route('daily-checks.update', $jour), ['mortality' => 1, 'feed_consumed' => 0, 'feed_type' => ''])
        ->assertSessionHasNoErrors()->assertRedirect(route('batches.show', $this->lot->id));
    expect($jour->fresh())->mortality->toBe(1)->feed_type->toBe('');
});

test('le stade d’un bovin se compte depuis son arrivée, pas depuis sa naissance', function () {
    $vache = Species::where('slug', 'vache')->firstOrFail();
    $taurillon = Batch::factory()->create(['farm_id' => $this->farm->id, 'building_id' => $this->building->id, 'status' => 'Actif',
        'species_id' => $vache->id, 'type' => 'engraissement', 'arrival_date' => today(), 'birth_date' => today()->subMonths(18),
        'production_type_id' => ProductionType::where('species_id', $vache->id)->where('slug', 'engraissement')->value('id')])->fresh();
    expect($taurillon->current_phase)->toBe('Démarrage');

    $this->travel((int) ceil($taurillon->cycleDays() * 0.95))->days();
    expect($taurillon->fresh()->current_phase)->toBe('Finition');
});

test('un relevé d’eau d’avant la désactivation est reçu, un relevé d’après non', function () {
    $source = WaterSource::create(['name' => 'Puits', 'type' => 'forage', 'is_active' => true]);
    $this->travel(5)->days();
    $source->update(['is_active' => false]);
    $releve = fn (int $jours) => pousserDepuisLeTelephone($this, $this->adminUser, 'water_reading.create', ['water_source_id' => $source->id,
        'reading_date' => today()->subDays($jours)->toDateString(), 'volume_consumed_liters' => 100])['status'];
    $this->travel(2)->days();

    expect($releve(4))->toBe('success')->and($releve(0))->not->toBe('success')
        ->and(WaterReading::count())->toBe(1);
});
