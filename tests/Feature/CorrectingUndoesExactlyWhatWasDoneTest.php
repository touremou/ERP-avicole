<?php

use App\Actions\Batch\ReopenBatch;
use App\Actions\EggProduction\GradeEggProduction;
use App\Actions\EggProduction\UngradeEggProduction;
use App\Actions\FeedPurchase\CreateFeedPurchase;
use App\Actions\Sale\CancelSale;
use App\Actions\Sale\ProcessSaleReturn;
use App\Models\Batch;
use App\Models\Building;
use App\Models\ChickDispatch;
use App\Models\Client;
use App\Models\CropCycle;
use App\Models\CropInput;
use App\Models\CropProtocolCompletion;
use App\Models\CropTransformation;
use App\Models\DailyCheck;
use App\Models\EggProduction;
use App\Models\Employee;
use App\Models\EmployeeLeave;
use App\Models\EnergySource;
use App\Models\Expense;
use App\Models\FeedPurchase;
use App\Models\FuelPurchase;
use App\Models\Harvest;
use App\Models\HealthCheck;
use App\Models\HealthIncident;
use App\Models\Incubation;
use App\Models\Payment;
use App\Models\Plot;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SlaughterOrder;
use App\Models\Stock;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\TreasuryAccount;
use App\Services\StockIntegrationService;
use App\Support\SitesDuCompte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Helpers\AviSmartTestHelper;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, AviSmartTestHelper::class);

/*
 * CORRIGER, ANNULER, ROUVRIR : DÉFAIRE EXACTEMENT CE QUI AVAIT ÉTÉ FAIT.
 *
 * Audit : les règles étaient tenues à la création et oubliées aux autres verbes.
 * Annuler un achat de 10 sacs ne retirait que 10 kg des 500 entrés ; corriger sa
 * date divisait son montant par dix ; clore un congé déjà fini le rallongeait.
 * Chaque test part d'une saisie réelle, la corrige, et compte.
 */

beforeEach(function () {
    $this->setUpRbac();
    $this->setUpBaseData();
    SitesDuCompte::rattacher($this->adminUser, [$this->farm->id]);
    $this->actingAs($this->adminUser);
    $this->lot = Batch::factory()->create(['farm_id' => $this->farm->id, 'building_id' => $this->building->id, 'status' => 'Actif',
        'type' => 'chair', 'initial_quantity' => 100, 'current_quantity' => 100, 'arrival_date' => today()->subDays(20)]);
});

/** 10 sacs de 50 kg à 3 000 000, réglés comptant. */
function dixSacs(int $lot, string $fournisseur, array $champs = []): FeedPurchase
{
    return app(CreateFeedPurchase::class)->execute(array_merge(['batch_id' => $lot, 'purchase_date' => today()->subDays(5)->toDateString(),
        'feed_type' => 'Chair Démarrage', 'quantity' => 10, 'unit' => 'Sac', 'unit_price' => 3_000_000, 'supplier' => $fournisseur], $champs));
}

function kilos(string $article = 'Chair Démarrage'): float
{
    return (float) Stock::where('item_name', $article)->value('current_quantity');
}

// ── ACHAT D'ALIMENT ─────────────────────────────────────────────────────

test('annuler un achat retire ses kilos, sa facture et sa sortie de caisse', function () {
    $caisse = TreasuryAccount::create(['farm_id' => $this->farm->id, 'name' => 'Caisse', 'type' => 'caisse', 'opening_balance' => 0, 'current_balance' => 5_000_000, 'is_active' => true]);
    $achat = dixSacs($this->lot->id, $this->provider->name, ['treasury_account_id' => $caisse->id]);
    expect(kilos())->toBe(500.0)->and((float) $caisse->fresh()->current_balance)->toBe(2_000_000.0);

    $this->delete(route('feed-purchases.destroy', $achat))->assertSessionHasNoErrors()->assertSessionHas('success');

    expect(kilos())->toBe(0.0)
        ->and((float) $caisse->fresh()->current_balance)->toBe(5_000_000.0)
        ->and(SupplierPayment::count())->toBe(0)
        ->and(SupplierInvoice::sole()->status)->toBe('annule');
});

test('on n’annule pas un achat déjà mangé, ni un achat réglé plus tard au fournisseur', function () {
    $achat = dixSacs($this->lot->id, $this->provider->name);
    StockIntegrationService::syncMovement('Chair Démarrage', 'conso', 300, 'out', 'Pointage', 'KG');
    $this->delete(route('feed-purchases.destroy', $achat))->assertSessionHasErrors('quantity');
    expect(kilos())->toBe(200.0)->and(FeedPurchase::count())->toBe(1)->and(SupplierInvoice::sole()->status)->toBe('valide');

    $credit = dixSacs($this->lot->id, $this->provider->name, ['feed_type' => 'Chair Finition', 'payment_mode' => 'credit']);
    SupplierPayment::create(['supplier_invoice_id' => SupplierInvoice::where('feed_purchase_id', $credit->id)->value('id'),
        'amount' => 3_000_000, 'payment_date' => today(), 'method' => 'virement', 'notes' => 'Virement du mois', 'paid_by' => $this->adminUser->id]);
    $this->delete(route('feed-purchases.destroy', $credit))->assertSessionHasErrors('supplier');
    expect(kilos('Chair Finition'))->toBe(500.0);
});

test('corriger la seule date d’un achat ne change ni son montant, ni le stock, ni la dette', function () {
    $achat = dixSacs($this->lot->id, $this->provider->name);
    $page = $this->get(route('feed-purchases.edit', $achat))->assertOk()->getContent();
    preg_match('/totalPrice: ([\d.]+)/', $page, $m);
    expect((float) $m[1])->toBe(3_000_000.0);          // le TOTAL, pas le prix du sac

    $this->put(route('feed-purchases.update', $achat), ['feed_type' => 'Chair Démarrage', 'quantity' => 10, 'unit_price' => $m[1],
        'supplier' => $this->provider->name, 'purchase_date' => today()->subDays(3)->toDateString()])->assertSessionHasNoErrors();
    expect((float) $achat->fresh()->total_price)->toBe(3_000_000.0)->and(kilos())->toBe(500.0)
        ->and((float) SupplierInvoice::sole()->total_amount)->toBe(3_000_000.0);
});

test('corriger quantité et prix : le stock suit en kilos, le coût moyen suit le prix', function () {
    $achat = dixSacs($this->lot->id, $this->provider->name);   // 500 kg à 6 000
    $this->put(route('feed-purchases.update', $achat), ['feed_type' => 'Chair Démarrage', 'quantity' => 12, 'unit_price' => 4_800_000,
        'supplier' => $this->provider->name, 'purchase_date' => today()->toDateString()])->assertSessionHasNoErrors();

    expect(kilos())->toBe(600.0)
        ->and((float) Stock::where('item_name', 'Chair Démarrage')->value('last_unit_price'))->toEqualWithDelta(8000, 0.5);

    // Un aliment d'un autre secteur ou un fournisseur inconnu : refusés, comme à la réception.
    $this->put(route('feed-purchases.update', $achat), ['feed_type' => 'Ponte 1 (Pic de ponte)', 'quantity' => 12, 'unit_price' => 4_800_000,
        'supplier' => 'Inconnu SARL', 'purchase_date' => today()->toDateString()])->assertSessionHasErrors(['feed_type', 'supplier']);
});

test('le poids du sac est celui de l’achat, même si la ferme change son réglage ensuite', function () {
    $achat = dixSacs($this->lot->id, $this->provider->name);
    App\Models\Setting::set('general.feed_bag_weight', 25);
    $this->delete(route('feed-purchases.destroy', $achat->fresh()))->assertSessionHasNoErrors();
    expect(kilos())->toBe(0.0);
});

test('des copeaux annulés sortent de leur propre catégorie', function () {
    $achat = dixSacs($this->lot->id, $this->provider->name, ['feed_type' => 'COPEAUX', 'category' => 'litieres', 'quantity' => 8]);
    expect(kilos('COPEAUX'))->toBe(8.0);
    $this->delete(route('feed-purchases.destroy', $achat))->assertSessionHasNoErrors();
    expect(kilos('COPEAUX'))->toBe(0.0);
});

test('la facture d’un achat d’aliment ne s’annule pas seule', function () {
    dixSacs($this->lot->id, $this->provider->name, ['payment_mode' => 'credit']);
    $this->put(route('purchases.cancel', SupplierInvoice::sole()));
    expect(SupplierInvoice::sole()->status)->toBe('valide');
});

// ── VENTES ──────────────────────────────────────────────────────────────

function venteDeSujets(Batch $lot, int $client, int $auteur, int $n, string $statut = 'valide'): Sale
{
    $vente = Sale::create(['farm_id' => $lot->farm_id, 'client_id' => $client, 'user_id' => $auteur, 'reference' => 'BL-' . uniqid(),
        'sale_date' => today(), 'type' => 'bon_livraison', 'status' => $statut, 'subtotal' => $n * 1000, 'tax_amount' => 0,
        'total_amount' => $n * 1000, 'paid_amount' => 0, 'payment_status' => 'impaye']);
    SaleItem::create(['sale_id' => $vente->id, 'product_type' => 'animal_vif', 'product_name' => 'Poulet', 'batch_id' => $lot->id,
        'quantity' => $n, 'unit' => 'tete', 'unit_price' => 1000, 'total' => $n * 1000]);

    return $vente;
}

function acheteur(int $ferme): Client
{
    return Client::create(['client_id' => 'CLI-' . uniqid(), 'name' => 'Acheteur', 'type' => 'particulier', 'category' => 'detaillant', 'status' => 'actif', 'farm_id' => $ferme]);
}

test('annuler une vente ne ressuscite pas des sujets dans un lot clôturé', function () {
    $client = acheteur($this->farm->id);
    $vente = venteDeSujets($this->lot, $client->id, $this->adminUser->id, 30);
    $this->lot->update(['current_quantity' => 70]);

    app(CancelSale::class)->execute(venteDeSujets($this->lot, $client->id, $this->adminUser->id, 5));
    expect((int) $this->lot->fresh()->current_quantity)->toBe(75);

    $this->lot->update(['status' => 'Terminé', 'current_quantity' => 0]);
    expect(fn () => app(CancelSale::class)->execute($vente))->toThrow(Exception::class, 'clôturé')
        ->and(fn () => app(ProcessSaleReturn::class)->execute($vente->fresh(), [$vente->items()->value('id') => 5]))->toThrow(Exception::class, 'clôturé');
    expect((int) $this->lot->fresh()->current_quantity)->toBe(0)->and($vente->fresh()->status)->toBe('valide');
});

test('le remboursement sort du compte qui a encaissé ; une vente remboursée peut s’annuler', function () {
    $comptes = collect(['Caisse A', 'Caisse B'])->map(fn ($n) => TreasuryAccount::create(['farm_id' => $this->farm->id, 'name' => $n,
        'type' => 'caisse', 'opening_balance' => 0, 'current_balance' => 0, 'is_active' => true]));
    $vente = venteDeSujets($this->lot, acheteur($this->farm->id)->id, $this->adminUser->id, 10);
    Payment::create(['sale_id' => $vente->id, 'amount' => 10_000, 'payment_date' => today(), 'method' => 'especes',
        'treasury_account_id' => $comptes[1]->id, 'received_by' => $this->adminUser->id]);
    expect(fn () => app(CancelSale::class)->execute($vente->fresh()))->toThrow(Exception::class, 'remboursement');

    app(ProcessSaleReturn::class)->execute($vente->fresh(), [$vente->items()->value('id') => 10]);

    expect((float) $comptes[0]->fresh()->current_balance)->toBe(0.0)->and((float) $comptes[1]->fresh()->current_balance)->toBe(0.0)
        ->and(app(CancelSale::class)->execute($vente->fresh())->status)->toBe('annule');
});

test('une vente de poussins annulée les rend au couvoir', function () {
    $vente = venteDeSujets($this->lot, acheteur($this->farm->id)->id, $this->adminUser->id, 1, 'brouillon');
    $incubation = new Incubation(['farm_id' => $this->farm->id, 'hatched_chicks' => 500]);
    $incubation->forceFill(['code_incubation' => 'INC-T', 'batch_id' => $this->lot->id, 'eggs_count' => 600, 'status' => 'clos',
        'start_date' => today()->subDays(21), 'hatch_date_expected' => today(),
        'incubator_id' => App\Models\Incubator::create(['farm_id' => $this->farm->id, 'name' => 'C1', 'capacity' => 1000, 'status' => 'Disponible'])->id])->save();
    ChickDispatch::create(['farm_id' => $this->farm->id, 'incubation_id' => $incubation->id, 'destination_type' => 'vente', 'quantity' => 200,
        'sale_id' => $vente->id, 'dispatched_by' => $this->adminUser->id, 'dispatch_date' => today()]);
    expect($incubation->poussinsRestants())->toBe(300);

    app(CancelSale::class)->execute($vente);
    expect($incubation->fresh()->poussinsRestants())->toBe(500);
});

test('on n’expédie pas sur une vente encore en brouillon', function () {
    $vente = venteDeSujets($this->lot, acheteur($this->farm->id)->id, $this->adminUser->id, 10, 'brouillon');
    $this->post(route('dispatches.store'), ['driver_name' => 'Camara', 'dispatch_date' => today()->toDateString(), 'destination' => 'Madina', 'sale_id' => $vente->id,
        'items' => [['product_type' => 'animal_vif', 'product_name' => 'Poulet', 'batch_id' => $this->lot->id, 'quantity' => 10, 'unit' => 'tete']]])
        ->assertSessionHasErrors('sale_id');
    expect((int) $this->lot->fresh()->current_quantity)->toBe(100);
});

// ── LOTS ────────────────────────────────────────────────────────────────

test('la fiche d’un lot en quarantaine ne le déménage pas', function () {
    HealthIncident::create(['farm_id' => $this->farm->id, 'batch_id' => $this->lot->id, 'building_id' => $this->building->id, 'user_id' => $this->adminUser->id, 'symptoms' => 'Toux',
        'status' => HealthIncident::STATUS_PENDING, 'is_quarantined' => true, 'quarantine_started_at' => now(), 'incident_date' => today(), 'mortality_count' => 0]);
    $autre = Building::factory()->create(['farm_id' => $this->farm->id, 'type' => 'chair', 'capacity' => 5000]);
    expect(fn () => app(App\Actions\Batch\UpdateBatch::class)->execute($this->lot, ['building_id' => $autre->id]))
        ->toThrow(Illuminate\Validation\ValidationException::class);
    expect($this->lot->fresh()->building_id)->toBe($this->building->id);
});

test('un lot clôturé garde son bilan ; ses notes restent modifiables', function () {
    $this->lot->update(['status' => 'Terminé', 'buy_price_per_unit' => 5000]);
    $modifier = fn (array $c) => app(App\Actions\Batch\UpdateBatch::class)->execute($this->lot->fresh(), $c);

    expect(fn () => $modifier(['buy_price_per_unit' => 9000]))->toThrow(Illuminate\Validation\ValidationException::class);
    $modifier(['buy_price_per_unit' => 5000, 'observations' => 'Lot de référence']);
    expect($this->lot->fresh())->observations->toBe('Lot de référence')->and((float) $this->lot->fresh()->buy_price_per_unit)->toBe(5000.0);
});

test('un lot n’arrive pas après ses propres pointages', function () {
    DailyCheck::create(['batch_id' => $this->lot->id, 'check_date' => today()->subDays(15), 'mortality' => 0, 'feed_consumed' => 0, 'feed_type' => '', 'health_status' => 'Normal', 'user_id' => $this->adminUser->id]);
    $modifier = fn (int $jours) => app(App\Actions\Batch\UpdateBatch::class)->execute($this->lot->fresh(), ['arrival_date' => today()->subDays($jours)->toDateString()]);
    expect(fn () => $modifier(10))->toThrow(Illuminate\Validation\ValidationException::class)
        ->and($modifier(16)->arrival_date->toDateString())->toBe(today()->subDays(16)->toDateString());
});

test('seul un lot clôturé se rouvre, et seulement s’il a la place', function () {
    $rouvrir = fn () => app(ReopenBatch::class)->execute($this->lot->fresh());
    $this->lot->update(['current_quantity' => 0]);
    expect($this->lot->fresh()->status)->toBe('Soldé')->and($rouvrir)->toThrow(DomainException::class, 'pas clôturé');

    $this->building->update(['capacity' => 120]);
    $this->lot->update(['status' => 'Terminé']);
    $voisin = Batch::factory()->create(['farm_id' => $this->farm->id, 'building_id' => $this->building->id, 'status' => 'Actif', 'initial_quantity' => 80, 'current_quantity' => 80]);
    expect($rouvrir)->toThrow(DomainException::class, 'Réouverture impossible');
    $voisin->update(['building_id' => Building::factory()->create(['farm_id' => $this->farm->id])->id]);
    expect($rouvrir()->status)->toBe('Actif');
});

test('annuler un lot créé par erreur libère le bâtiment ; un lot qui a pâturé n’est plus une erreur', function () {
    $this->building->markOccupied();
    app(App\Actions\Batch\UpdateBatch::class)->execute($this->lot, ['status' => 'Annulé']);
    expect($this->building->fresh()->status)->toBe(Building::STATUS_DISPONIBLE);

    $autre = Batch::factory()->create(['farm_id' => $this->farm->id, 'building_id' => $this->building->id, 'status' => 'Actif']);
    App\Models\RawFeeding::create(['farm_id' => $this->farm->id, 'batch_id' => $autre->id, 'fed_at' => now(), 'resource' => 'Herbe', 'minutes_spent' => 5]);
    expect($autre->peutEtreAnnule())->toBeFalse();
});

// ── CULTURES ────────────────────────────────────────────────────────────

function cycleDeMais(int $ferme, array $champs = []): CropCycle
{
    $parcelle = Plot::create(['farm_id' => $ferme, 'code' => 'P' . uniqid(), 'name' => 'Parcelle', 'area_ha' => 1, 'status' => 'disponible']);

    return CropCycle::create(array_merge(['farm_id' => $ferme, 'plot_id' => $parcelle->id, 'code' => 'C' . uniqid(), 'crop_name' => 'Maïs',
        'planting_date' => today()->subDays(100), 'area_used_ha' => 1, 'status' => 'en_cours'], $champs));
}

test('une récolte vendue corrigée en « stockée » entre au stock au lieu de disparaître', function () {
    $cycle = cycleDeMais($this->farm->id);
    $recolte = app(App\Actions\Crop\RecordHarvest::class)->execute($cycle, ['harvest_date' => today()->toDateString(), 'quantity' => 500, 'unit' => 'kg', 'unit_price' => 3000]);
    expect(Stock::where('category', Stock::CAT_RECOLTES)->count())->toBe(0);

    $this->put(route('crop-cycles.harvests.update', [$cycle, $recolte]), ['harvest_date' => today()->toDateString(), 'quantity' => 500, 'unit' => 'kg', 'destination' => Harvest::DEST_STOCKAGE])
        ->assertSessionHasNoErrors()->assertSessionMissing('error');
    expect(kilos('Maïs'))->toBe(500.0)->and((float) $cycle->fresh()->total_revenue)->toBe(0.0);
});

test('une récolte transformée ne se modifie ni ne se supprime plus ; son coût suit la correction de la transformation', function () {
    $cycle = cycleDeMais($this->farm->id);
    $recolte = app(App\Actions\Crop\RecordHarvest::class)->execute($cycle, ['harvest_date' => today()->toDateString(), 'quantity' => 200, 'unit' => 'kg']);
    $t = CropTransformation::create(['farm_id' => $this->farm->id, 'batch_number' => 'TR-1', 'crop_cycle_id' => $cycle->id, 'harvest_id' => $recolte->id, 'input_product' => 'Maïs',
        'output_product' => 'Farine', 'transformation_type' => array_key_first(CropTransformation::TYPES), 'input_quantity' => 200, 'input_unit' => 'kg', 'output_quantity' => 100,
        'output_unit' => 'kg', 'production_date' => today(), 'input_cost' => 400_000, 'production_cost' => 0, 'output_unit_cost' => 4000, 'yield_percent' => 50, 'status' => 'termine']);

    $this->put(route('crop-cycles.harvests.update', [$cycle, $recolte]), ['harvest_date' => today()->toDateString(), 'quantity' => 50, 'unit' => 'kg'])->assertSessionHas('error');
    $this->delete(route('crop-cycles.harvests.destroy', [$cycle, $recolte]))->assertSessionHas('error');
    expect((float) $recolte->fresh()->quantity)->toBe(200.0);

    $corriger = fn (int $entree, int $sortie) => $this->put(route('crop-transformations.update', $t), ['input_product' => 'Maïs', 'output_product' => 'Farine',
        'transformation_type' => $t->transformation_type, 'input_quantity' => $entree, 'output_quantity' => $sortie, 'production_date' => today()->toDateString(), 'production_cost' => 0]);
    $corriger(400, 100)->assertSessionHasNoErrors();
    expect((float) $t->fresh()->input_cost)->toBe(800_000.0)->and((float) $t->fresh()->output_unit_cost)->toBe(8000.0);
    $corriger(100, 900)->assertSessionHasErrors('output_quantity');
});

test('un cycle clos ne se supprime pas ; rouvrir vérifie la surface ; effacer un cycle rend l’engrais', function () {
    $perdu = cycleDeMais($this->farm->id, ['status' => 'abandonne', 'closing_date' => today()->subMonth()]);
    $this->delete(route('crop-cycles.destroy', $perdu))->assertSessionHas('error');
    expect(CropCycle::whereKey($perdu->id)->exists())->toBeTrue();

    $suivant = CropCycle::create(['farm_id' => $this->farm->id, 'plot_id' => $perdu->plot_id, 'code' => 'C-SUIV', 'crop_name' => 'Riz', 'planting_date' => today(), 'area_used_ha' => 0.5, 'status' => 'en_cours']);
    $this->put(route('crop-cycles.reopen', $perdu))->assertSessionHas('error');
    expect($perdu->fresh()->status)->toBe('abandonne');

    $engrais = Stock::create(['farm_id' => $this->farm->id, 'item_name' => 'NPK', 'category' => Stock::CAT_INTRANTS, 'unit' => 'kg', 'current_quantity' => 60, 'alert_threshold' => 0]);
    $protocole = App\Models\CropProtocol::create(['farm_id' => $this->farm->id, 'name' => 'P', 'crop_name' => 'Riz']);
    $etape = App\Models\CropProtocolItem::create(['crop_protocol_id' => $protocole->id, 'day_number' => 10, 'action_name' => 'Fumure', 'type' => 'fertilisation']);
    CropProtocolCompletion::create(['farm_id' => $this->farm->id, 'crop_cycle_id' => $suivant->id, 'crop_protocol_item_id' => $etape->id, 'completed_at' => now(), 'consumed_stock_id' => $engrais->id, 'quantity' => 40, 'unit' => 'kg']);
    $this->delete(route('crop-cycles.destroy', $suivant))->assertSessionHas('success');
    expect((float) $engrais->fresh()->current_quantity)->toBe(100.0);
});

// ── STOCK, ŒUFS, LAIT, SANTÉ ────────────────────────────────────────────

test('renommer un aliment ne coupe pas son déstockage ; un prix vide ne remet pas le coût à zéro', function () {
    dixSacs($this->lot->id, $this->provider->name);
    $stock = Stock::where('item_name', 'Chair Démarrage')->firstOrFail();
    $this->put(route('stocks.update', $stock->id), ['item_name' => 'Aliment poussin Avipro', 'unit' => 'KG', 'alert_threshold' => 0, 'current_quantity' => 500, 'unit_price' => ''])->assertSessionHasNoErrors();
    expect((float) $stock->fresh()->last_unit_price)->toEqualWithDelta(6000, 0.5);

    StockIntegrationService::syncMovement('Chair Démarrage', 'conso', 50, 'out', 'Pointage', 'KG');
    expect((float) $stock->fresh()->current_quantity)->toBe(450.0);
    $this->put(route('stocks.update', $stock->id), ['item_name' => 'X', 'unit' => 'KG', 'alert_threshold' => 0, 'current_quantity' => -5])->assertSessionHasErrors('current_quantity');
});

test('trier puis rouvrir le tri laisse le stock d’œufs cassés où il était', function () {
    Stock::create(['farm_id' => $this->farm->id, 'item_name' => 'Cassé', 'category' => 'oeufs', 'unit' => 'Alvéole', 'current_quantity' => 7, 'alert_threshold' => 0]);
    $ponte = EggProduction::create(['farm_id' => $this->farm->id, 'batch_id' => $this->lot->id, 'production_date' => today(), 'total_eggs_collected' => 60, 'broken_eggs' => 30, 'small_eggs' => 0, 'laying_rate' => 60, 'is_graded' => false, 'user_id' => $this->adminUser->id]);
    app(GradeEggProduction::class)->execute($ponte, ['grade_l_alv' => 1, 'broken_eggs' => 30, 'small_eggs' => 0]);
    expect(kilos('Cassé'))->toBe(8.0);
    app(UngradeEggProduction::class)->execute($ponte->fresh());
    expect(kilos('Cassé'))->toBe(7.0);
});

test('la ponte d’un lot vidé se juge sur les poules de ce jour-là ; celle d’un lot clôturé ne bouge plus', function () {
    $ponte = EggProduction::create(['farm_id' => $this->farm->id, 'batch_id' => $this->lot->id, 'production_date' => today()->subDays(2), 'total_eggs_collected' => 80, 'broken_eggs' => 0, 'small_eggs' => 0, 'laying_rate' => 80, 'is_graded' => false, 'user_id' => $this->adminUser->id]);
    $this->lot->update(['current_quantity' => 0]);
    $this->put(route('egg-productions.update', $ponte), ['total_eggs_collected' => 70])->assertSessionMissing('error');
    expect((float) $ponte->fresh()->laying_rate)->toBe(70.0);
    $this->put(route('egg-productions.update', $ponte), ['total_eggs_collected' => 170])->assertSessionHas('error');

    $this->lot->update(['status' => 'Terminé']);
    $this->put(route('egg-productions.update', $ponte), ['total_eggs_collected' => 60])->assertSessionHas('error');
    $this->delete(route('egg-productions.destroy', $ponte))->assertSessionHas('error');
    expect((int) $ponte->fresh()->total_eggs_collected)->toBe(70);
});

test('un délai d’attente mal tapé se corrige et libère le lot ; un soin de lot clôturé ne bouge plus', function () {
    $soin = HealthCheck::create(['batch_id' => $this->lot->id, 'type' => 'Traitement', 'product_name' => 'Oxy', 'intervention_date' => today()->subDays(5), 'withdrawal_days' => 30, 'mode_administration' => 'Injection', 'cost' => 1000]);
    expect($this->lot->blocageSanitaire())->not->toBeNull();
    $champs = ['batch_id' => $this->lot->id, 'intervention_date' => today()->subDays(5)->toDateString(), 'type' => 'Traitement', 'product_name' => 'Oxy', 'mode_administration' => 'Injection', 'cost' => 1000];
    $this->get(route('health.edit', $soin))->assertOk()->assertSee('name="withdrawal_days"', false);
    $this->put(route('health.update', $soin), $champs + ['withdrawal_days' => 3])->assertSessionHasNoErrors();
    expect($this->lot->fresh()->blocageSanitaire())->toBeNull();

    $this->lot->update(['status' => 'Terminé']);
    $this->put(route('health.update', $soin), ['cost' => 9] + $champs)->assertSessionHasErrors('batch_id');
    $this->delete(route('health.destroy', $soin))->assertSessionHas('error');
    expect((float) $soin->fresh()->cost)->toBe(1000.0);
});

// ── DÉPENSES, CARBURANT, CONGÉS, ABATTOIR ───────────────────────────────

test('une dépense re-datée change aussi de mois en trésorerie ; un lot clôturé n’en reçoit plus', function () {
    $compte = TreasuryAccount::create(['farm_id' => $this->farm->id, 'name' => 'Caisse', 'type' => 'caisse', 'opening_balance' => 0, 'current_balance' => 100_000, 'is_active' => true]);
    $depense = Expense::create(['farm_id' => $this->farm->id, 'reference' => 'DEP-1', 'user_id' => $this->adminUser->id, 'category' => array_key_first(Expense::CATEGORIES), 'label' => 'Gasoil',
        'amount' => 40_000, 'expense_date' => today(), 'payment_method' => 'especes', 'treasury_account_id' => $compte->id, 'status' => 'valide']);
    $depense->update(['expense_date' => today()->subMonth()]);
    $ecriture = App\Models\TreasuryTransaction::where('source_id', $depense->id)->sole();
    expect(Carbon\Carbon::parse($ecriture->transaction_date)->toDateString())->toBe(today()->subMonth()->toDateString())
        ->and((float) $compte->fresh()->current_balance)->toBe(60_000.0);

    $attente = Expense::create(['farm_id' => $this->farm->id, 'reference' => 'DEP-2', 'user_id' => $this->adminUser->id, 'batch_id' => $this->lot->id, 'category' => array_key_first(Expense::CATEGORIES), 'label' => 'Paille',
        'amount' => 10, 'expense_date' => today(), 'payment_method' => 'especes', 'status' => 'en_attente', 'treasury_account_id' => $compte->id]);
    $this->get(route('expenses.edit', $attente))->assertOk()->assertSeeInOrder(['name="treasury_account_id"', 'value="' . $compte->id . '" selected'], false);
    $this->lot->update(['status' => 'Terminé']);
    expect(fn () => app(App\Actions\Expense\ApproveExpense::class)->execute($attente))->toThrow(RuntimeException::class, 'clôturé');
});

test('supprimer un plein rend à la cuve ce qu’elle avait reçu, et sa dépense ne s’annule pas seule', function () {
    $cuve = EnergySource::create(['farm_id' => $this->farm->id, 'name' => 'Groupe', 'type' => 'groupe', 'fuel_type' => 'gasoil', 'fuel_tank_capacity' => 300, 'current_fuel_level' => 100, 'maintenance_interval_hours' => 250, 'status' => 'operationnel', 'is_active' => true]);
    $this->post(route('utilities.fuel.store'), ['energy_source_id' => $cuve->id, 'purchase_date' => today()->toDateString(), 'quantity_liters' => 500, 'unit_price' => 12000])->assertSessionHasNoErrors();
    expect((float) $cuve->fresh()->current_fuel_level)->toBe(300.0);

    $plein = FuelPurchase::sole();
    $this->put(route('expenses.cancel', $plein->expense_id))->assertSessionHas('error');
    expect(Expense::find($plein->expense_id)->status)->toBe('valide');

    $this->delete(route('utilities.fuel.destroy', $plein));
    expect((float) $cuve->fresh()->current_fuel_level)->toBe(100.0);
});

test('enregistrer tard le retour d’un congé fini ne le rallonge pas', function () {
    $agent = Employee::factory()->create(['farm_id' => $this->farm->id, 'status' => 'En congé']);
    $conge = EmployeeLeave::create(['farm_id' => $this->farm->id, 'employee_id' => $agent->id, 'type' => 'sans_solde', 'start_date' => today()->subDays(25), 'end_date' => today()->subDays(20), 'days_count' => 5, 'status' => 'approuve', 'reason' => 'x']);
    $this->post(route('payroll.leaves.end', $conge));
    expect($conge->fresh())->status->toBe('termine')->and($conge->fresh()->end_date->toDateString())->toBe(today()->subDays(20)->toDateString());
});

test('un ordre d’abattage annulé ne revient pas par un blocage suivi d’une libération', function () {
    $ordre = SlaughterOrder::create(['order_number' => 'AB-X', 'batch_id' => $this->lot->id, 'planned_date' => today(), 'planned_quantity' => 1, 'status' => 'annule', 'requested_by' => $this->adminUser->id]);
    $this->patch(route('slaughter.orders.block', $ordre), ['reason' => 'Contrôle'])->assertSessionHas('error');
    expect($ordre->fresh()->status)->toBe('annule')
        ->and(fn () => app(App\Actions\Slaughter\ReleaseSlaughterOrder::class)->execute($ordre, 'x', $this->adminUser->id))->toThrow(DomainException::class);
});

test('modifier un soin d’un lot soldé ne le fait pas glisser sur un autre lot', function () {
    Batch::factory()->create(['farm_id' => $this->farm->id, 'building_id' => $this->building->id, 'status' => 'Actif', 'code' => 'AUTRE']);
    $soin = HealthCheck::create(['batch_id' => $this->lot->id, 'type' => 'Vitamine', 'product_name' => 'Vit C', 'intervention_date' => today()->subDays(5), 'mode_administration' => 'Injection', 'cost' => 0]);
    $this->lot->update(['current_quantity' => 0]);
    expect($this->get(route('health.edit', $soin))->assertOk()->getContent())->toMatch('/<option value="' . $this->lot->id . '" selected/');
});

test('ce n’est pas parce qu’on corrige une tâche qu’on peut la donner à un absent', function () {
    $agent = Employee::factory()->create(['farm_id' => $this->farm->id, 'status' => 'Actif']);
    EmployeeLeave::create(['farm_id' => $this->farm->id, 'employee_id' => $agent->id, 'type' => 'sans_solde', 'start_date' => today()->subDay(), 'end_date' => today()->addDays(3), 'days_count' => 4, 'status' => 'approuve', 'reason' => 'x']);
    $tache = App\Models\TaskAssignment::create(['farm_id' => $this->farm->id, 'title' => 'Peser', 'category' => array_key_first(App\Models\TaskTemplate::CATEGORIES), 'scheduled_date' => today(), 'priority' => 'normale', 'status' => 'a_faire']);
    $champs = ['title' => 'Peser', 'category' => $tache->category, 'scheduled_date' => today()->toDateString(), 'priority' => 'normale'];
    $this->put(route('tasks.update', $tache), $champs + ['employee_id' => $agent->id])->assertSessionHas('error');
    expect($tache->fresh()->employee_id)->toBeNull();

    $tache->update(['status' => 'fait']);
    $this->post(route('tasks.assign', $tache), ['employee_id' => $agent->id])->assertSessionHas('error');
});

test('corriger un lait suit les règles de sa saisie ; un incident résolu et un lot de stockage clos restent clos', function () {
    $incident = HealthIncident::create(['farm_id' => $this->farm->id, 'batch_id' => $this->lot->id, 'building_id' => $this->building->id, 'user_id' => $this->adminUser->id, 'symptoms' => 'Toux', 'status' => HealthIncident::STATUS_RESOLVED, 'incident_date' => today(), 'mortality_count' => 0]);
    $this->put(route('health.incidents.diagnose', $incident), ['suspected_disease' => 'Newcastle'])->assertSessionHas('error');
    expect($incident->fresh()->status)->toBe(HealthIncident::STATUS_RESOLVED);

    $garde = App\Models\StoredLot::create(['farm_id' => $this->farm->id, 'label' => 'Riz', 'stock_id' => Stock::create(['farm_id' => $this->farm->id, 'item_name' => 'Riz', 'category' => Stock::CAT_RECOLTES, 'unit' => 'kg', 'current_quantity' => 0, 'alert_threshold' => 0])->id, 'quantity_initial' => 100, 'quantity_current' => 100, 'unit' => 'kg', 'opened_at' => today(), 'status' => App\Models\StoredLot::STATUS_PERTE]);
    $this->post(route('stored-lots.close', $garde), ['status' => 'vendu'])->assertSessionHas('error');
    expect($garde->fresh()->status)->toBe('perte_totale');

    $lait = App\Models\MilkProduction::create(['farm_id' => $this->farm->id, 'batch_id' => $this->lot->id, 'production_date' => today(), 'morning_liters' => 5, 'evening_liters' => 0, 'total_liters' => 5, 'unit_price' => 0, 'recorded_by' => $this->adminUser->id]);
    $this->lot->update(['status' => 'Terminé']);
    $this->delete(route('milk-productions.destroy', $lait))->assertSessionHas('error');
    expect(App\Models\MilkProduction::count())->toBe(1);
});

test('un congé accordé et pas commencé s’annule et rend ses jours, une seule fois', function () {
    $agent = Employee::factory()->create(['farm_id' => $this->farm->id, 'status' => 'Actif', 'annual_leave_balance' => 20]);
    $conge = EmployeeLeave::create(['farm_id' => $this->farm->id, 'employee_id' => $agent->id, 'type' => 'conge_annuel', 'start_date' => today()->addDays(5), 'end_date' => today()->addDays(9), 'days_count' => 4, 'status' => 'approuve', 'reason' => 'x']);
    $this->get(route('payroll.leaves'))->assertOk()->assertSee(route('payroll.leaves.reject', $conge), false)->assertDontSee(route('payroll.leaves.end', $conge), false);

    $annuler = fn () => $this->post(route('payroll.leaves.reject', $conge), ['rejection_reason' => 'Vêlages avancés']);
    $annuler()->assertSessionHas('success');
    $annuler()->assertSessionHas('error');
    expect($conge->fresh()->status)->toBe('refuse')->and((float) $agent->fresh()->annual_leave_balance)->toBe(24.0);
});
