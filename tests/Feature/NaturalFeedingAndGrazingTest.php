<?php

use App\Actions\Dispatch\CreateDispatch;
use App\Models\Batch;
use App\Models\BatchCostAllocation;
use App\Models\Building;
use App\Models\CropRecipe;
use App\Models\CropRecipeItem;
use App\Models\Employee;
use App\Models\GrazingSession;
use App\Models\HealthCheck;
use App\Models\ProductionType;
use App\Models\RawFeeding;
use App\Models\Role;
use App\Models\SlaughterByproduct;
use App\Models\SlaughterOrder;
use App\Models\Species;
use App\Models\User;
use App\Services\SlaughterService;
use App\Support\ProfilsMetier;
use App\Support\SitesDuCompte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Helpers\AviSmartTestHelper;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, AviSmartTestHelper::class);

/*
 * ALIMENTATION NATURELLE ET PÂTURAGE — ET LES LISTES QUI SUIVENT L'ESPÈCE.
 *
 * Demande de l'exploitation :
 *   • « Nourrir (brut) » réservé aux herbivores, et saisissable au bureau ;
 *   • tracer les ruminants laissés dehors « pour qu'ils mangent en autonomie » ;
 *   • en tenir compte dans le suivi quotidien et les indicateurs ;
 *   • sous-produits, gammes de carcasse, expédition sur pied et recettes de
 *     transformation cohérents avec l'espèce / la culture, au bureau comme au terrain.
 */

beforeEach(function () {
    // Les sorties de ces tests vont de 8 h à 16 h 30 : on se place le soir.
    // Sans cela, ils échouaient lancés le matin (retour « dans le futur »).
    $this->travelTo(now()->setTime(18, 0));
    $this->setUpRbac();
    $this->setUpBaseData();
    ProfilsMetier::installer();

    $ferme = (int) \App\Models\Farm::where('code', 'FT-001')->value('id');
    $this->mouton = Species::where('slug', 'mouton')->firstOrFail();
    $engraissement = ProductionType::where('species_id', $this->mouton->id)->where('slug', 'engraissement')->firstOrFail();
    $bergerie = Building::factory()->create(['farm_id' => $ferme, 'name' => 'Bergerie', 'type' => 'mixte', 'capacity' => 200]);
    $this->moutons = Batch::factory()->create(['farm_id' => $ferme, 'building_id' => $bergerie->id, 'status' => 'Actif',
        'species_id' => $this->mouton->id, 'production_type_id' => $engraissement->id,
        'initial_quantity' => 20, 'current_quantity' => 20, 'arrival_date' => now()->subDays(9)->toDateString()]);
    $this->poulets = Batch::factory()->create(['farm_id' => $ferme, 'building_id' => $this->building->id, 'status' => 'Actif',
        'species_id' => Species::where('slug', 'poulet')->value('id'), 'type' => 'chair']);

    // Un berger avec une fiche : 2 000 GNF de l'heure.
    $this->berger = User::factory()->create(['role_id' => Role::where('name', 'profil-agent-terrain')->value('id')]);
    SitesDuCompte::rattacher($this->berger, [$ferme]);
    Employee::factory()->create(['farm_id' => $ferme, 'user_id' => $this->berger->id, 'status' => 'Actif',
        'first_name' => 'Alpha', 'last_name' => 'Barry', 'hourly_cost_gnf' => 2000]);
    SitesDuCompte::rattacher($this->adminUser, [$ferme]);
});

function operationDuBerger(Tests\TestCase $test, string $type, array $payload): array
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($test->berger);

    return $test->postJson('/api/v1/sync/push', ['operations' => [[
        'op_uuid' => (string) Str::uuid(), 'type' => $type, 'payload' => ['uuid' => (string) Str::uuid()] + $payload,
    ]]])->assertOk()->json('results.0');
}

function sortieDuJour(array $champs = []): array
{
    return array_merge([
        'left_at' => today()->setTime(8, 0)->toIso8601String(), 'returned_at' => today()->setTime(14, 0)->toIso8601String(),
        'mode' => 'autonomie', 'heads_out' => 20, 'heads_back' => 20, 'zone' => 'Jachère nord',
    ], $champs);
}

// ── 1. ALIMENTATION BRUTE : HERBIVORES SEULEMENT ────────────────────────

test('on ne nourrit pas des poulets au brut — ni au terrain ni au bureau', function () {
    $herbe = ['fed_at' => now()->subHour()->toIso8601String(), 'resource' => 'Herbe locale', 'minutes_spent' => 30];

    expect(operationDuBerger($this, 'raw_feeding.create', $herbe + ['batch_id' => $this->poulets->id])['status'])->not->toBe('success')
        ->and(operationDuBerger($this, 'raw_feeding.create', $herbe + ['batch_id' => $this->moutons->id])['status'])->toBe('success');

    $this->actingAs($this->adminUser)->post(route('batches.raw_feedings.store', $this->poulets), [
        'fed_at' => now()->subHour()->format('Y-m-d H:i'), 'resource' => 'Herbe locale', 'minutes_spent' => 30,
    ])->assertSessionHasErrors('batch_id');
    $this->actingAs($this->adminUser)->post(route('batches.raw_feedings.store', $this->moutons), [
        'fed_at' => now()->subHour()->format('Y-m-d H:i'), 'resource' => 'Fanes de maïs', 'minutes_spent' => 20,
    ])->assertSessionHasNoErrors();

    expect(RawFeeding::where('batch_id', $this->moutons->id)->count())->toBe(2)
        ->and(RawFeeding::where('batch_id', $this->poulets->id)->count())->toBe(0);
});

test('les porcs reçoivent l’alimentation brute (restes de cuisine), mais ne sortent pas au pâturage', function () {
    $porc = Species::where('slug', 'porc')->firstOrFail();
    $porcs = Batch::factory()->create(['farm_id' => $this->moutons->farm_id, 'building_id' => $this->moutons->building_id,
        'status' => 'Actif', 'species_id' => $porc->id, 'initial_quantity' => 10, 'current_quantity' => 10,
        // Le type de production porte l'espèce (sinon la fabrique retombe sur le poulet).
        'production_type_id' => ProductionType::where('species_id', $porc->id)->value('id')]);
    $porcs = $porcs->fresh();

    expect($porcs->accepteAlimentationBrute())->toBeTrue()->and($porcs->acceptePaturage())->toBeFalse();
    expect(operationDuBerger($this, 'raw_feeding.create', ['batch_id' => $porcs->id, 'resource' => 'Restes de cuisine',
        'fed_at' => now()->subHour()->toIso8601String(), 'minutes_spent' => 15])['status'])->toBe('success');
});

// ── 2. PÂTURAGE ─────────────────────────────────────────────────────────

test('une sortie en autonomie impute le temps de sortir et ramener ; gardée, toute la sortie', function () {
    expect(operationDuBerger($this, 'grazing.create', sortieDuJour() + ['batch_id' => $this->moutons->id])['status'])->toBe('success');
    $autonomie = GrazingSession::latest('id')->first();
    expect($autonomie->duration_minutes)->toBe(360)
        ->and($autonomie->herder_minutes)->toBe(30)
        ->and((float) $autonomie->labor_cost_gnf)->toEqualWithDelta(1000, 0.01);

    expect(operationDuBerger($this, 'grazing.create', sortieDuJour(['mode' => 'garde',
        // La veille : le même troupeau ne sort pas deux fois à la même heure.
        'left_at' => today()->subDay()->setTime(8, 0)->toIso8601String(),
        'returned_at' => today()->subDay()->setTime(14, 0)->toIso8601String()]) + ['batch_id' => $this->moutons->id])['status'])->toBe('success');
    $gardee = GrazingSession::latest('id')->first();
    expect($gardee->herder_minutes)->toBe(360)
        ->and((float) $gardee->labor_cost_gnf)->toEqualWithDelta(12000, 0.01)
        ->and((float) BatchCostAllocation::where('batch_id', $this->moutons->id)->sum('amount'))->toEqualWithDelta(13000, 0.01);
});

test('une tête manquante au retour est signalée, sans mortalité présumée ; les incohérences sont refusées', function () {
    operationDuBerger($this, 'grazing.create', sortieDuJour(['heads_back' => 18]) + ['batch_id' => $this->moutons->id]);
    expect(GrazingSession::first()->manquants)->toBe(2)
        ->and((int) $this->moutons->fresh()->current_quantity)->toBe(20)
        ->and($this->moutons->fresh()->alimentationNaturelle()['manquants'])->toBe(2);

    foreach ([
        sortieDuJour(['heads_back' => 21]),                                     // plus de rentrées que de sorties
        sortieDuJour(['returned_at' => today()->setTime(7, 0)->toIso8601String()]), // retour avant le départ
        sortieDuJour(['heads_out' => 25, 'heads_back' => 25]),                  // plus que l'effectif
    ] as $incoherente) {
        expect(operationDuBerger($this, 'grazing.create', $incoherente + ['batch_id' => $this->moutons->id])['status'])->not->toBe('success');
    }
    expect(operationDuBerger($this, 'grazing.create', sortieDuJour() + ['batch_id' => $this->poulets->id])['status'])->not->toBe('success')
        ->and(GrazingSession::count())->toBe(1);
});

test('le bureau note une sortie au pâturage avec la même règle', function () {
    $this->actingAs($this->adminUser)->post(route('batches.grazings.store', $this->moutons), [
        'grazed_on' => today()->toDateString(), 'left_time' => '09:00', 'returned_time' => '16:30',
        'mode' => 'garde', 'heads_out' => 20, 'heads_back' => 20, 'zone' => 'Bord du marigot',
    ])->assertSessionHasNoErrors();

    expect(GrazingSession::first())->duration_minutes->toBe(450)->zone->toBe('Bord du marigot');
});

// ── 3. SUIVI QUOTIDIEN ET INDICATEURS ───────────────────────────────────

test('le bilan d’alimentation naturelle compte les jours, les heures et le coût — sans montant au terrain', function () {
    operationDuBerger($this, 'grazing.create', sortieDuJour() + ['batch_id' => $this->moutons->id]);
    operationDuBerger($this, 'raw_feeding.create', ['batch_id' => $this->moutons->id, 'resource' => 'Herbe locale',
        'fed_at' => now()->subDay()->toIso8601String(), 'minutes_spent' => 60]);

    $bilan = $this->moutons->fresh()->alimentationNaturelle();
    expect($bilan)->toMatchArray(['sorties' => 1, 'distributions' => 1, 'jours_naturels' => 2, 'jours_suivis' => 10,
        'heures_paturage' => 6.0, 'cout_main_oeuvre' => 3000.0]);

    app('auth')->forgetGuards();
    Sanctum::actingAs($this->adminUser);
    $lot = collect($this->getJson('/api/v1/sync/pull')->assertOk()->json('entities.batches.upserts'))
        ->firstWhere('id', $this->moutons->id);
    expect($lot['accepte_paturage'])->toBeTrue()
        ->and($lot['alimentation_naturelle_terrain'])->toHaveKey('heures_paturage')
        ->and($lot['alimentation_naturelle_terrain'])->not->toHaveKey('cout_main_oeuvre');

    $volaille = collect($this->getJson('/api/v1/sync/pull')->json('entities.batches.upserts'))->firstWhere('id', $this->poulets->id);
    expect($volaille['accepte_alimentation_brute'])->toBeFalse()->and($volaille['alimentation_naturelle_terrain'])->toBeNull();
});

test('le pointage du bureau montre ce que le lot a mangé hors stock aujourd’hui', function () {
    operationDuBerger($this, 'grazing.create', sortieDuJour() + ['batch_id' => $this->moutons->id]);

    $this->actingAs($this->adminUser)->get(route('daily-checks.create', ['batch_id' => $this->moutons->id]))
        ->assertOk()->assertSee('Jachère nord')->assertSee('20/20');
    $this->actingAs($this->adminUser)->get(route('batches.show', $this->moutons))
        ->assertOk()->assertSee('Sorties au pâturage');
});

// ── 4. ABATTOIR, EXPÉDITION, TRANSFORMATION ─────────────────────────────

test('pas de plumes ni de PAC pour un ovin ; ses peaux se collectent', function () {
    $ordre = SlaughterOrder::create(['order_number' => SlaughterOrder::generateNumber(), 'batch_id' => $this->moutons->id,
        'planned_date' => today()->toDateString(), 'planned_quantity' => 5, 'status' => 'planifie',
        'requested_by' => $this->adminUser->id]);

    expect($ordre->byproductTypes())->toContain('peaux')->not->toContain('plumes')
        ->and(collect($ordre->presentations())->pluck('code')->all())->toBe(['brut'])
        ->and(SlaughterByproduct::refusPourLOrdre('plumes', $ordre->id))->not->toBeNull()
        ->and(SlaughterByproduct::refusPourLOrdre('peaux', $ordre->id))->toBeNull();

    expect(fn () => app(SlaughterService::class)->executeSlaughter($ordre, [
        'actual_quantity' => 5, 'total_live_weight_kg' => 150, 'total_carcass_weight_kg' => 70,
        'presentation' => 'pac', 'execution_date' => today()->toDateString(),
    ]))->toThrow(Exception::class, 'ne s’applique pas');
});

test('une expédition sur pied est refusée pendant le délai d’attente, comme la vente', function () {
    HealthCheck::create(['batch_id' => $this->moutons->id, 'type' => 'Traitement', 'product_name' => 'Ivermectine',
        'intervention_date' => today()->toDateString(), 'withdrawal_days' => 21, 'mode_administration' => 'Injection']);

    $this->actingAs($this->adminUser);
    expect(fn () => (new CreateDispatch())->execute([
        'driver_name' => 'Camara', 'dispatch_date' => today()->toDateString(), 'destination' => 'Marché',
        'items' => [['product_type' => 'animal_vif', 'product_name' => 'Mouton vif', 'batch_id' => $this->moutons->id,
            'quantity' => 2, 'unit' => 'tete']],
    ]))->toThrow(Exception::class, 'délai d’attente');
    expect((int) $this->moutons->fresh()->current_quantity)->toBe(20);
});

test('une recette ne se propose que pour la culture qu’elle transforme', function () {
    $gari = CropRecipe::create(['name' => 'Gari', 'output_product' => 'Gari', 'transformation_type' => 'sechage', 'is_active' => true]);
    CropRecipeItem::create(['crop_recipe_id' => $gari->id, 'input_product' => 'Manioc frais', 'quantity' => 100, 'unit' => 'kg']);
    $huile = CropRecipe::create(['name' => 'Huile rouge', 'output_product' => 'Huile rouge', 'transformation_type' => 'pressage', 'is_active' => true]);
    CropRecipeItem::create(['crop_recipe_id' => $huile->id, 'input_product' => 'Régimes de palme', 'quantity' => 100, 'unit' => 'kg']);
    $libre = CropRecipe::create(['name' => 'Séchage générique', 'output_product' => 'Produit séché', 'transformation_type' => 'sechage', 'is_active' => true]);

    expect($gari->convientA('Manioc'))->toBeTrue()
        ->and($gari->convientA('Maïs'))->toBeFalse()
        ->and($huile->convientA('Palmier à huile'))->toBeTrue()
        ->and($libre->convientA('Maïs'))->toBeTrue();
});

// ── 5. FIABILITÉ : dates, doublons, taux de l'ouvrier, correction ────────

test('une sortie d’avant la vente du troupeau est reçue ; hors de la vie du lot, refusée', function () {
    // Lundi 20 têtes dehors, mardi 15 vendues, le téléphone synchronise mercredi.
    $this->moutons->update(['current_quantity' => 5]);
    $avantHier = ['left_at' => today()->subDays(2)->setTime(8, 0)->toIso8601String(), 'returned_at' => today()->subDays(2)->setTime(12, 0)->toIso8601String()];
    expect(operationDuBerger($this, 'grazing.create', sortieDuJour($avantHier) + ['batch_id' => $this->moutons->id])['status'])->toBe('success');

    $avantArrivee = ['left_at' => today()->subDays(30)->setTime(8, 0)->toIso8601String(), 'returned_at' => today()->subDays(30)->setTime(12, 0)->toIso8601String()];
    expect(operationDuBerger($this, 'grazing.create', sortieDuJour($avantArrivee) + ['batch_id' => $this->moutons->id])['status'])->not->toBe('success')
        ->and(operationDuBerger($this, 'raw_feeding.create', ['batch_id' => $this->moutons->id, 'resource' => 'Herbe', 'minutes_spent' => 10,
            'fed_at' => today()->subDays(30)->toIso8601String()])['status'])->not->toBe('success')
        ->and(GrazingSession::count())->toBe(1);
});

test('le même troupeau n’est pas compté deux fois dehors, sauf sorti en deux groupes', function () {
    $sortir = fn (array $c) => operationDuBerger($this, 'grazing.create', sortieDuJour($c) + ['batch_id' => $this->moutons->id])['status'];

    expect($sortir(['heads_out' => 12, 'heads_back' => 12]))->toBe('success')
        ->and($sortir(['heads_out' => 8, 'heads_back' => 8]))->toBe('success')      // second groupe
        ->and($sortir(['heads_out' => 8, 'heads_back' => 8]))->not->toBe('success'); // 28 têtes sur 20
});

test('au bureau : le temps est au taux de l’ouvrier, pas de celui qui recopie ; un double clic ne compte qu’une fois', function () {
    $berger = $this->berger->employee;
    $formulaire = ['uuid' => (string) Str::uuid(), 'employee_id' => $berger->id, 'grazed_on' => today()->toDateString(),
        'left_time' => '08:00', 'returned_time' => '10:00', 'mode' => 'garde', 'heads_out' => 20, 'heads_back' => 20];

    foreach ([1, 2] as $clic) {
        $this->actingAs($this->adminUser)->post(route('batches.grazings.store', $this->moutons), $formulaire)->assertSessionHasNoErrors();
    }
    expect(GrazingSession::sole())->employee_id->toBe($berger->id)
        ->and((float) GrazingSession::sole()->labor_cost_gnf)->toEqualWithDelta(4000, 0.01)   // 2 h × 2 000
        ->and(BatchCostAllocation::sole()->label)->toContain('Alpha Barry');

    // Une sortie dont le retour n'a pas eu lieu (il est 18 h) ne s'enregistre pas.
    $this->post(route('batches.grazings.store', $this->moutons), ['uuid' => (string) Str::uuid(), 'left_time' => '11:00', 'returned_time' => '20:00'] + $formulaire)
        ->assertSessionHasErrors('returned_at');
});

test('une saisie erronée se retire avec son coût — tant que le lot n’est pas clôturé', function () {
    operationDuBerger($this, 'raw_feeding.create', ['batch_id' => $this->moutons->id, 'resource' => 'Herbe', 'minutes_spent' => 720,
        'fed_at' => now()->subHour()->toIso8601String()]);
    operationDuBerger($this, 'grazing.create', sortieDuJour() + ['batch_id' => $this->moutons->id]);
    expect((float) $this->moutons->labor_cost)->toEqualWithDelta(25000, 0.01);

    app('auth')->forgetGuards();
    $this->actingAs($this->adminUser)->delete(route('batches.raw_feedings.destroy', [$this->moutons, RawFeeding::sole()]))->assertSessionHas('success');
    expect(RawFeeding::count())->toBe(0)->and((float) $this->moutons->fresh()->labor_cost)->toEqualWithDelta(1000, 0.01);

    $this->delete(route('batches.grazings.destroy', [$this->poulets, GrazingSession::sole()]))->assertNotFound();
    $this->moutons->update(['status' => 'Terminé']);
    $this->delete(route('batches.grazings.destroy', [$this->moutons, GrazingSession::sole()]))->assertSessionHasErrors('batch_id');
    expect(GrazingSession::count())->toBe(1);
});

test('l’avertissement de têtes manquantes s’affiche à l’écran', function () {
    $this->actingAs($this->adminUser)->followingRedirects()->from(route('batches.show', $this->moutons))
        ->post(route('batches.grazings.store', $this->moutons), ['grazed_on' => today()->toDateString(), 'left_time' => '08:00',
            'returned_time' => '12:00', 'mode' => 'garde', 'heads_out' => 20, 'heads_back' => 18])
        ->assertOk()->assertSee('2 tête(s) manquante(s) au retour — l’élevage est prévenu');
});
