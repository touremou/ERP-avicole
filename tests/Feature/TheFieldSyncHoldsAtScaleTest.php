<?php

use App\Models\Batch;
use App\Models\DailyCheck;
use App\Models\GrazingSession;
use App\Models\ProductionType;
use App\Models\RawFeeding;
use App\Models\Role;
use App\Models\SlaughterOrder;
use App\Models\Species;
use App\Models\User;
use App\Support\ProfilsMetier;
use App\Support\SitesDuCompte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Helpers\AviSmartTestHelper;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, AviSmartTestHelper::class);

/*
 * LA SYNCHRONISATION À L'ÉCHELLE : rien de perdu, et un coût qui ne suit pas
 * le nombre de lots.
 */

beforeEach(function () {
    $this->travelTo(now()->setTime(18, 0));
    $this->setUpRbac();
    $this->setUpBaseData();
    SitesDuCompte::rattacher($this->adminUser, [$this->farm->id]);
    Sanctum::actingAs($this->adminUser);
    $this->mouton = Species::where('slug', 'mouton')->firstOrFail();
});

function troupeaux(Tests\TestCase $test, int $n, int $ferme, int $batiment, int $auteur): void
{
    $type = ProductionType::where('species_id', $test->mouton->id)->where('slug', 'engraissement')->value('id');
    foreach (range(1, $n) as $i) {
        $lot = Batch::factory()->create(['farm_id' => $ferme, 'building_id' => $batiment, 'status' => 'Actif',
            'species_id' => $test->mouton->id, 'production_type_id' => $type, 'qty_dead' => 1,
            'initial_quantity' => 50, 'current_quantity' => 50, 'arrival_date' => today()->subDays(20 + $i)]);
        DailyCheck::create(['batch_id' => $lot->id, 'check_date' => today()->subDay(), 'mortality' => $i % 3,
            'mortality_infirmary' => 1, 'feed_consumed' => 0, 'feed_type' => '', 'health_status' => 'Normal', 'user_id' => $auteur]);
        // Le même jour apporté ET pâturé : un seul jour naturel.
        RawFeeding::create(['farm_id' => $ferme, 'batch_id' => $lot->id, 'fed_at' => today()->subDays(2)->setTime(7, 0),
            'resource' => 'Herbe', 'minutes_spent' => 30 + $i]);
        GrazingSession::create(['farm_id' => $ferme, 'batch_id' => $lot->id, 'left_at' => today()->subDays(2)->setTime(8, 0),
            'returned_at' => today()->subDays(2)->setTime(12, 0), 'duration_minutes' => 240, 'mode' => 'autonomie',
            'heads_out' => 50, 'heads_back' => 50 - ($i % 2)]);
        SlaughterOrder::create(['order_number' => "AB-{$lot->id}", 'batch_id' => $lot->id, 'planned_date' => today(),
            'planned_quantity' => 1, 'status' => 'planifie', 'requested_by' => $auteur]);
        Batch::factory()->create(['farm_id' => $ferme, 'building_id' => $batiment, 'status' => 'Actif', 'type' => 'ponte',
            'arrival_date' => today()->subDays(150)]);
    }
}

function requetesDuPull(Tests\TestCase $test): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $test->getJson('/api/v1/sync/pull')->assertOk();
    $n = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $n;
}

test('le nombre de requêtes ne suit pas le nombre de lots ni d’ordres', function () {
    troupeaux($this, 3, $this->farm->id, $this->building->id, $this->adminUser->id);
    $peu = requetesDuPull($this);
    troupeaux($this, 12, $this->farm->id, $this->building->id, $this->adminUser->id);

    expect(requetesDuPull($this) - $peu)->toBeLessThanOrEqual(2);
});

test('le calcul groupé donne exactement les valeurs du calcul lot par lot', function () {
    troupeaux($this, 4, $this->farm->id, $this->building->id, $this->adminUser->id);

    foreach ($this->getJson('/api/v1/sync/pull')->assertOk()->json('entities.batches.upserts') as $servi) {
        $lot = Batch::findOrFail($servi['id']);
        expect((float) $servi['mortality_rate'])->toBe((float) $lot->mortality_rate)
            ->and($servi['current_phase'])->toBe($lot->current_phase)
            ->and($servi['can_collect_eggs'])->toBe($lot->canCollectEggs())
            ->and($servi['alimentation_naturelle_terrain'])->toEqual($lot->alimentationNaturelleTerrain());
    }
    $mouton = Batch::where('species_id', $this->mouton->id)->firstOrFail();
    expect($mouton->alimentationNaturelle())->toMatchArray(['jours_naturels' => 1, 'sorties' => 1, 'distributions' => 1, 'manquants' => 1]);
});

test('ce qui s’enregistre pendant une synchronisation arrive à la suivante', function () {
    $curseur = $this->getJson('/api/v1/sync/pull')->assertOk()->json('server_time');

    // Daté juste AVANT le curseur (transaction longue, même seconde) mais lu trop tard.
    $lot = Batch::factory()->create(['farm_id' => $this->farm->id, 'building_id' => $this->building->id, 'status' => 'Terminé']);
    DB::table('batches')->where('id', $lot->id)->update(['updated_at' => now()->subSeconds(5)]);

    $ids = collect($this->getJson('/api/v1/sync/pull?since=' . urlencode($curseur))->json('entities.batches.upserts'))->pluck('id');
    expect($ids)->toContain($lot->id);
});

test('un droit accordé change l’empreinte : le téléphone recharge tout', function () {
    ProfilsMetier::installer();
    $compte = User::factory()->create(['role_id' => Role::where('name', 'profil-vendeur')->value('id')]);
    SitesDuCompte::rattacher($compte, [$this->farm->id]);
    $empreinte = function () use ($compte) {
        app('auth')->forgetGuards();
        Sanctum::actingAs($compte->fresh());

        return $this->getJson('/api/v1/sync/pull')->assertOk()->json('perimetre');
    };

    $avant = $empreinte();
    expect($empreinte())->toBe($avant);

    $compte->update(['role_id' => Role::where('name', 'profil-gerant')->value('id')]);
    Illuminate\Support\Facades\Cache::flush();
    expect($empreinte())->not->toBe($avant);
});
