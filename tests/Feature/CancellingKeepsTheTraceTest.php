<?php

use App\Actions\Dispatch\CreateDispatch;
use App\Actions\MillProduction\CompleteMillProduction;
use App\Actions\Slaughter\RecordSlaughterReception;
use App\Models\Batch;
use App\Models\ChickDispatch;
use App\Models\Client;
use App\Models\CuttingSession;
use App\Models\Dispatch;
use App\Models\FinishedProduct;
use App\Models\Formula;
use App\Models\FormulaItem;
use App\Models\Incubation;
use App\Models\Incubator;
use App\Models\MillMachine;
use App\Models\MillProduction;
use App\Models\Payment;
use App\Models\Provider;
use App\Models\RawMaterial;
use App\Models\Sale;
use App\Models\SlaughterOrder;
use App\Models\SlaughterReception;
use App\Models\Stock;
use App\Models\SupplierInvoice;
use App\Models\Transformation;
use App\Models\TreasuryAccount;
use App\Models\WaterReading;
use App\Models\WaterSource;
use App\Services\SlaughterService;
use App\Support\SitesDuCompte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Helpers\AviSmartTestHelper;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class, AviSmartTestHelper::class);

/*
 * ANNULER DÉFAIT TOUT, ET GARDE LA TRACE.
 *
 * Huit saisies ne pouvaient pas être annulées : une erreur restait dans l'argent,
 * le stock ou l'effectif. Chaque test saisit, annule par l'écran, et compte.
 */

const MOTIF_ANNULATION = ['motif_annulation' => 'Saisi deux fois'];

beforeEach(function () {
    $this->setUpRbac();
    $this->setUpBaseData();
    SitesDuCompte::rattacher($this->adminUser, [$this->farm->id]);
    $this->actingAs($this->adminUser);
    $this->lot = Batch::factory()->create(['farm_id' => $this->farm->id, 'building_id' => $this->building->id, 'status' => 'Actif',
        'initial_quantity' => 500, 'current_quantity' => 500, 'qty_alive' => 500, 'buy_price_per_unit' => 1000]);
});

function clientAnnulation(int $ferme): Client
{
    return Client::create(['farm_id' => $ferme, 'client_id' => 'CLI-' . Str::random(6), 'name' => 'Grossiste',
        'type' => 'entreprise', 'category' => 'grossiste', 'status' => 'actif']);
}

/* ───────────── Encaissement ───────────── */

function venteEncaisseeAnnulable(int $ferme): Sale
{
    $caisse = TreasuryAccount::create(['farm_id' => $ferme, 'name' => 'Caisse test', 'type' => 'caisse', 'current_balance' => 0, 'is_active' => true]);
    $vente  = (new \App\Actions\Sale\CreateSale())->execute(['client_id' => clientAnnulation($ferme)->id, 'sale_date' => today()->subDays(40)->toDateString(),
        'type' => 'bon_livraison', 'tax_rate' => 0,
        'items' => [['product_type' => 'service', 'product_name' => 'Transport', 'quantity' => 1, 'unit' => 'piece', 'unit_price' => 50_000]]]);
    app(\App\Actions\Sale\ValidateSale::class)->execute($vente);
    app(\App\Actions\Sale\RecordPayment::class)->execute($vente->fresh(), ['amount' => 50_000, 'method' => 'especes',
        'payment_date' => today()->subDays(35)->toDateString(), 'treasury_account_id' => $caisse->id]);

    return $vente->fresh();
}

test('encaissement annulé : vente due, compte vidé, original intact, écriture datée du jour', function () {
    $vente = venteEncaisseeAnnulable($this->farm->id);
    $paiement = $vente->payments()->first();
    expect($vente->payment_status)->toBe('solde')
        ->and((float) TreasuryAccount::where('name', 'Caisse test')->firstOrFail()->current_balance)->toBe(50_000.0);

    $this->post(route('payments.annuler', $paiement), MOTIF_ANNULATION)->assertSessionHas('success');

    $inverse = $paiement->fresh()->annulation;
    expect($vente->fresh()->payment_status)->toBe('impaye')
        ->and((float) $vente->fresh()->remaining_amount)->toBe(50_000.0)
        ->and((float) $paiement->fresh()->amount)->toBe(50_000.0)
        ->and((float) $inverse->amount)->toBe(-50_000.0)
        ->and($inverse->payment_date->isToday())->toBeTrue()
        ->and($inverse->notes)->toContain('Saisi deux fois')
        ->and((float) TreasuryAccount::where('name', 'Caisse test')->firstOrFail()->current_balance)->toBe(0.0)
        ->and((float) $vente->client->fresh()->balance)->toBe(50_000.0);

    // Double-clic, ou annulation de l'annulation : refusés.
    $this->post(route('payments.annuler', $paiement), MOTIF_ANNULATION)->assertSessionHas('error');
    $this->post(route('payments.annuler', $inverse), MOTIF_ANNULATION)->assertSessionHas('error');
    expect(Payment::count())->toBe(2);

    // La vente se ré-encaisse, et les deux écrans montrent l'annulation.
    app(\App\Actions\Sale\RecordPayment::class)->execute($vente->fresh(), ['amount' => 50_000, 'method' => 'especes', 'payment_date' => today()->toDateString()]);
    expect($vente->fresh()->payment_status)->toBe('solde');
    $this->get(route('sales.show', $vente))->assertOk()->assertSee('Saisi deux fois');
    $this->get(route('payments.index'))->assertOk()->assertSee('Annulé');
});

test('un encaissement déjà remboursé au client ne s’annule plus', function () {
    $vente = venteEncaisseeAnnulable($this->farm->id);
    $paiement = $vente->payments()->first();
    Payment::create(['farm_id' => $this->farm->id, 'sale_id' => $vente->id, 'amount' => -20_000, 'method' => 'especes',
        'payment_date' => today(), 'received_by' => $this->adminUser->id]);

    $this->post(route('payments.annuler', $paiement), MOTIF_ANNULATION)->assertSessionHas('error');
    expect(Payment::count())->toBe(2);
});

/* ───────────── Droit et motif ───────────── */

test('sans motif ou sans le droit S, rien ne s’annule', function () {
    $paiement = venteEncaisseeAnnulable($this->farm->id)->payments()->first();

    $this->post(route('payments.annuler', $paiement), [])->assertSessionHasErrors('motif_annulation');
    $this->actingAs($this->operatorUser)->post(route('payments.annuler', $paiement), MOTIF_ANNULATION);

    expect(Payment::count())->toBe(1);
});

test('chaque porte d’annulation exige le droit S', function () {
    $portes = collect(\Illuminate\Support\Facades\Route::getRoutes())
        ->filter(fn ($r) => str_starts_with($r->getActionName(), \App\Http\Controllers\AnnulationController::class));

    expect($portes)->toHaveCount(10);
    foreach ($portes as $porte) {
        expect($porte->gatherMiddleware())->toContain('can:S');
    }
});

/* ───────────── Expédition ───────────── */

function bonAnnulable(int $ferme, int $lot, ?int $vente = null): Dispatch
{
    Stock::firstOrCreate(['farm_id' => $ferme, 'item_name' => 'Poulet fumé', 'category' => Stock::CAT_PRODUITS_FINIS],
        ['unit' => 'kg', 'current_quantity' => 200, 'alert_threshold' => 0, 'unit_price' => 2000, 'last_unit_price' => 2000]);

    return app(CreateDispatch::class)->execute(['sale_id' => $vente, 'dispatch_date' => today()->toDateString(), 'destination' => 'Boutique', 'driver_name' => 'Chauffeur',
        'items' => [
            ['product_type' => 'produits_finis', 'product_name' => 'Poulet fumé', 'quantity' => 50, 'unit' => 'kg', 'condition' => 'bon'],
            ['product_type' => 'animal_vif', 'product_name' => 'Poulet vif', 'batch_id' => $lot, 'quantity' => 100, 'unit' => 'tete', 'condition' => 'bon'],
        ]]);
}

test('expédition annulée : marchandise et sujets reviennent, le bon reste consultable', function () {
    $bon = bonAnnulable($this->farm->id, $this->lot->id);
    expect((float) Stock::where('item_name', 'Poulet fumé')->value('current_quantity'))->toBe(150.0)
        ->and((int) $this->lot->fresh()->current_quantity)->toBe(400);

    $this->post(route('dispatches.annuler', $bon), MOTIF_ANNULATION)->assertSessionHas('success');
    $this->post(route('dispatches.annuler', $bon), MOTIF_ANNULATION)->assertSessionHas('error');

    expect((float) Stock::where('item_name', 'Poulet fumé')->value('current_quantity'))->toBe(200.0)
        ->and((int) $this->lot->fresh()->current_quantity)->toBe(500)
        ->and(Dispatch::count())->toBe(0);

    $this->get(route('dispatches.show', $bon))->assertOk()->assertSee('Saisi deux fois')->assertDontSee(route('dispatches.annuler', $bon));
    $this->get(route('dispatches.index'))->assertOk()->assertSee($bon->dispatch_number);
    $this->get(route('dispatches.index', ['status' => 'expedie']))->assertOk()->assertDontSee($bon->dispatch_number);
});

test('le bon d’une vente déjà sortie du stock ne rend rien : c’est la vente qui a sorti', function () {
    $bon = bonAnnulable($this->farm->id, $this->lot->id);
    $bon->update(['destocke' => false]);

    $this->post(route('dispatches.annuler', $bon), MOTIF_ANNULATION)->assertSessionHas('success');

    expect((float) Stock::where('item_name', 'Poulet fumé')->value('current_quantity'))->toBe(150.0)
        ->and((int) $this->lot->fresh()->current_quantity)->toBe(400);
});

test('expédition réceptionnée ou lot clôturé : refus, et rien n’a bougé', function () {
    $recu = bonAnnulable($this->farm->id, $this->lot->id);
    $recu->update(['status' => 'receptionne']);
    $this->post(route('dispatches.annuler', $recu), MOTIF_ANNULATION)->assertSessionHas('error');

    $bon = bonAnnulable($this->farm->id, $this->lot->id);
    $this->lot->fresh()->forceFill(['status' => 'Terminé'])->saveQuietly();
    $this->post(route('dispatches.annuler', $bon), MOTIF_ANNULATION)->assertSessionHas('error');

    expect((float) Stock::where('item_name', 'Poulet fumé')->value('current_quantity'))->toBe(100.0)
        ->and(Dispatch::count())->toBe(2);
});

/* ───────────── Réception du vif ───────────── */

function vifAnnulable(int $controleur): SlaughterReception
{
    return app(RecordSlaughterReception::class)->execute(['provider_id' => Provider::factory()->create()->id, 'origin' => 'achat',
        'uuid' => (string) Str::uuid(), 'reception_date' => today()->toDateString(), 'received_quantity' => 20, 'rejected_quantity' => 0, 'total_live_weight_kg' => 40,
        'sanitary_state' => 'conforme', 'fasting_respected' => 'oui', 'decision' => 'accepte', 'controller_id' => $controleur,
        'purchase_basis' => 'par_sujet', 'purchase_unit_price' => 3000]);
}

test('réception du vif annulée : l’achat tombe, la ligne reste au registre', function () {
    $vif = vifAnnulable($this->adminUser->id);

    $this->post(route('slaughter.receptions.annuler', $vif), MOTIF_ANNULATION)->assertSessionHas('success');

    expect(SupplierInvoice::find($vif->supplier_invoice_id)->status)->toBe('annule')
        ->and(SlaughterReception::count())->toBe(0)
        ->and(SlaughterReception::withoutGlobalScopes()->where('uuid', $vif->uuid)->exists())->toBeTrue();
    $this->get(route('slaughter.receptions.index'))->assertOk()->assertSee('Saisi deux fois');
});

test('réception du vif : refusée si un ordre d’abattage l’utilise ou si l’éleveur est payé', function () {
    $vif = vifAnnulable($this->adminUser->id);
    $ordre = SlaughterOrder::create(['order_number' => SlaughterOrder::generateNumber(), 'reception_id' => $vif->id, 'planned_date' => today(),
        'planned_quantity' => 10, 'status' => 'planifie', 'requested_by' => $this->adminUser->id]);
    $this->post(route('slaughter.receptions.annuler', $vif), MOTIF_ANNULATION)->assertSessionHas('error');

    $ordre->update(['status' => 'annule']);
    \App\Models\SupplierPayment::create(['farm_id' => $this->farm->id, 'supplier_invoice_id' => $vif->supplier_invoice_id, 'amount' => 1000,
        'payment_date' => today(), 'method' => 'especes', 'paid_by' => $this->adminUser->id]);
    $this->post(route('slaughter.receptions.annuler', $vif), MOTIF_ANNULATION)->assertSessionHas('error');

    expect(SlaughterReception::count())->toBe(1);
});

/* ───────────── Découpe ───────────── */

function ordreAbattu(int $lot, int $demandeur, string $presentation = 'brut'): SlaughterOrder
{
    $ordre = SlaughterOrder::create(['order_number' => SlaughterOrder::generateNumber(), 'batch_id' => $lot, 'planned_date' => today(),
        'planned_quantity' => 60, 'status' => 'planifie', 'requested_by' => $demandeur]);
    app(SlaughterService::class)->executeSlaughter($ordre, ['actual_quantity' => 60, 'total_live_weight_kg' => 120, 'total_carcass_weight_kg' => 90,
        'execution_date' => today()->toDateString(), 'presentation' => $presentation]);

    return $ordre->fresh();
}

function decoupeAnnulable(SlaughterOrder $ordre): CuttingSession
{
    return app(SlaughterService::class)->executeCutting($ordre, ['total_input_kg' => 60, 'products' => [
        ['type' => 'cuisse', 'name' => 'Cuisses', 'kg' => 40, 'pieces' => 80, 'price' => 2000, 'calibre' => 'M', 'packaging' => 'barquette'],
        ['type' => 'aile', 'name' => 'Ailes', 'kg' => 10, 'price' => 1000, 'destination' => 'transformation'],
    ]]);
}

test('découpe annulée : morceaux sortis, carcasse rendue à son coût, transformation abandonnée', function () {
    $ordre = ordreAbattu($this->lot->id, $this->adminUser->id);
    $avant = FinishedProduct::where('product_type', 'entier_frais')->first();
    $decoupe = decoupeAnnulable($ordre);
    expect((float) $avant->fresh()->current_quantity_kg)->toBe(30.0);

    $this->post(route('slaughter.cutting.annuler', $decoupe), MOTIF_ANNULATION)->assertSessionHas('success');

    $morceau = FinishedProduct::where('product_type', 'cuisse')->first();
    expect((float) $avant->fresh()->current_quantity_kg)->toBe(90.0)
        ->and((float) $avant->fresh()->unit_cost)->toBe((float) $avant->unit_cost)
        ->and((float) $morceau->current_quantity_kg)->toBe(0.0)
        ->and((int) $morceau->current_quantity_pieces)->toBe(0)
        ->and(Transformation::first()->status)->toBe('annule')
        ->and($ordre->fresh()->carcasseADecouper())->toBe(90.0);

    $this->get(route('slaughter.orders.traceability', $ordre))->assertOk()->assertSee('Saisi deux fois');
    // Même les écrans qui montrent l'annulée ne la recomptent pas.
    $this->get(route('slaughter.orders.traceability', $ordre))->assertViewHas('order', fn ($o) => $o->cuttingSessions->isEmpty());
    decoupeAnnulable($ordre->fresh());   // et l'on recommence
    expect((float) $avant->fresh()->current_quantity_kg)->toBe(30.0);
});

test('découpe : refus si un morceau est déjà parti, ou transformé', function () {
    $decoupe = decoupeAnnulable(ordreAbattu($this->lot->id, $this->adminUser->id));

    Transformation::query()->update(['status' => 'termine']);
    $this->post(route('slaughter.cutting.annuler', $decoupe), MOTIF_ANNULATION)->assertSessionHas('error');

    Transformation::query()->update(['status' => 'en_cours']);
    FinishedProduct::where('product_type', 'cuisse')->update(['current_quantity_kg' => 39]);
    $this->post(route('slaughter.cutting.annuler', $decoupe), MOTIF_ANNULATION)->assertSessionHas('error');

    expect(CuttingSession::count())->toBe(1)
        ->and(Transformation::first()->status)->toBe('en_cours')
        ->and((float) FinishedProduct::where('product_type', 'entier_frais')->value('current_quantity_kg'))->toBe(30.0);
});

test('découper un PAC baisse le stock de PAC, pas celui du brut', function () {
    $brut = ordreAbattu($this->lot->id, $this->adminUser->id);
    $pac  = ordreAbattu($this->lot->id, $this->adminUser->id, 'pac');
    decoupeAnnulable($pac);

    $stock = fn ($p) => (float) FinishedProduct::where('product_name', \App\Services\ButcheryNomenclature::presentationProductName($p, $brut->batch->species))->value('current_quantity_kg');
    expect($stock('brut'))->toBe(90.0)->and($stock('pac'))->toBe(30.0);
});

/* ───────────── Abattage exécuté ───────────── */

test('abattage annulé : carcasses sorties, sujets revenus, ordre à refaire, estimations retirées', function () {
    $ordre = ordreAbattu($this->lot->id, $this->adminUser->id);   // 60 sujets, 90 kg
    $deux  = ordreAbattu($this->lot->id, $this->adminUser->id);   // un autre abattage, même article
    $resultat = $ordre->result;
    $resultat->forceFill(['uuid' => (string) Str::uuid()])->save();
    \App\Models\SlaughterByproduct::create(['slaughter_order_id' => $ordre->id, 'type' => 'sang', 'quantity_kg' => 3, 'method' => 'pese',
        'destination' => 'equarrissage', 'operator_id' => $this->adminUser->id, 'collected_at' => now()]);
    $carcasse = FinishedProduct::where('product_type', 'entier_frais')->first();
    $cout = (float) $carcasse->unit_cost;
    $cessions = (float) $this->lot->fresh()->cessions_abattoir;
    expect((int) $this->lot->fresh()->current_quantity)->toBe(380)->and((float) $carcasse->current_quantity_kg)->toBe(180.0);
    $this->get(route('slaughter.orders.traceability', $ordre))->assertOk()->assertSee(route('slaughter.execute.annuler', $ordre));

    $this->post(route('slaughter.execute.annuler', $ordre), MOTIF_ANNULATION)->assertSessionHas('success');
    $this->post(route('slaughter.execute.annuler', $ordre), MOTIF_ANNULATION)->assertSessionHas('error');

    expect((int) $this->lot->fresh()->current_quantity)->toBe(440)
        ->and((float) $carcasse->fresh()->current_quantity_kg)->toBe(90.0)
        ->and((int) $carcasse->fresh()->current_quantity_pieces)->toBe(60)
        ->and(abs((float) $carcasse->fresh()->unit_cost - $cout))->toBeLessThan(0.05)
        ->and((float) $this->lot->fresh()->cessions_abattoir)->toBe($cessions - (float) $ordre->material_cost)
        ->and($ordre->fresh())->status->toBe('planifie')->actual_quantity->toBeNull()->material_cost->toBeNull()->result->toBeNull()
        ->and($ordre->byproducts()->pluck('method')->all())->toBe(['pese'])
        ->and(app(SlaughterService::class)->getKPI()['total_slaughtered'])->toBe(60);

    $this->get(route('slaughter.orders.traceability', $ordre))->assertOk()->assertSee('Saisi deux fois');

    $this->get(route('slaughter.orders.traceability', $ordre))->assertDontSee('Économie du lot');
    $this->get(route('slaughter.orders.traceability', $deux))->assertSee('Économie du lot');

    // Le téléphone qui renvoie l'ancienne exécution ne la refait pas.
    $rejeu = app(\App\Services\Sync\SyncService::class)->handle('slaughter.execute', ['uuid' => $resultat->uuid, 'slaughter_order_id' => $ordre->id,
        'execution_date' => today()->toDateString(), 'actual_quantity' => 60, 'total_live_weight_kg' => 120, 'total_carcass_weight_kg' => 90]);
    expect(json_encode($rejeu))->toContain('already_synced')->and($ordre->fresh()->status)->toBe('planifie');

    // Puis l'ordre se ressaisit avec les bons chiffres.
    app(SlaughterService::class)->executeSlaughter($ordre->fresh(), ['actual_quantity' => 50, 'total_live_weight_kg' => 100, 'total_carcass_weight_kg' => 75, 'execution_date' => today()->toDateString()]);
    expect((int) $this->lot->fresh()->current_quantity)->toBe(390)->and((float) $carcasse->fresh()->current_quantity_kg)->toBe(165.0);
});

test('abattre tout le lot puis annuler : le lot soldé redevient actif', function () {
    $this->lot->update(['current_quantity' => 60]);
    $ordre = ordreAbattu($this->lot->id, $this->adminUser->id);
    expect($this->lot->fresh()->status)->not->toBe('Actif');

    $this->post(route('slaughter.execute.annuler', $ordre), MOTIF_ANNULATION)->assertSessionHas('success');
    expect($this->lot->fresh())->status->toBe('Actif')->current_quantity->toBe(60);
});

test('abattage : refus si découpé, carcasse partie, cycle clôturé, ordre bloqué ou lot clôturé', function () {
    $ordre = ordreAbattu($this->lot->id, $this->adminUser->id);
    $refuse = function () use ($ordre) {
        $this->post(route('slaughter.execute.annuler', $ordre), MOTIF_ANNULATION)->assertSessionHas('error');
        expect($ordre->fresh()->result)->not->toBeNull()->and((int) $this->lot->fresh()->current_quantity)->toBe(440);
    };

    $decoupe = decoupeAnnulable($ordre);
    $refuse();
    $this->post(route('slaughter.cutting.annuler', $decoupe), MOTIF_ANNULATION)->assertSessionHas('success');

    FinishedProduct::where('product_type', 'entier_frais')->update(['current_quantity_kg' => 89]);
    $refuse();
    FinishedProduct::where('product_type', 'entier_frais')->update(['current_quantity_kg' => 90]);

    $ordre->fresh()->forceFill(['closed_at' => now()])->save();
    $refuse();
    $ordre->fresh()->forceFill(['closed_at' => null, 'status' => 'bloque'])->save();
    $refuse();
    $ordre->fresh()->forceFill(['status' => 'termine'])->save();
    $this->lot->fresh()->forceFill(['status' => 'Terminé'])->saveQuietly();
    $refuse();
    expect((float) FinishedProduct::where('product_type', 'entier_frais')->value('current_quantity_kg'))->toBe(90.0);
});

test('abattage à façon : la facture en brouillon tombe ; validée, elle bloque l’annulation', function () {
    $faconExecute = function () {
        $ordre = SlaughterOrder::create(['order_number' => SlaughterOrder::generateNumber(), 'client_id' => clientAnnulation($this->farm->id)->id, 'reception_id' => vifAnnulable($this->adminUser->id)->id,
            'planned_date' => today(), 'planned_quantity' => 20, 'status' => 'planifie', 'requested_by' => $this->adminUser->id,
            'service_type' => 'facon', 'billing_model' => 'par_sujet', 'billing_rate' => 5000]);
        app(SlaughterService::class)->executeSlaughter($ordre, ['actual_quantity' => 20, 'total_live_weight_kg' => 40, 'total_carcass_weight_kg' => 30, 'execution_date' => today()->toDateString()]);

        return $ordre->fresh();
    };

    $ordre = $faconExecute();
    $facture = Sale::findOrFail($ordre->service_sale_id);
    $this->post(route('slaughter.execute.annuler', $ordre), MOTIF_ANNULATION)->assertSessionHas('success');
    expect($facture->fresh()->status)->toBe('annule')->and($ordre->fresh())->service_sale_id->toBeNull()->service_fee->toBeNull();

    $ordre = $faconExecute();
    app(\App\Actions\Sale\ValidateSale::class)->execute(Sale::findOrFail($ordre->service_sale_id));
    $this->post(route('slaughter.execute.annuler', $ordre), MOTIF_ANNULATION)->assertSessionHas('error');
    expect($ordre->fresh()->status)->toBe('termine');
});

/* ───────────── Réception d'expédition ───────────── */

/** Saisie de réception ; $manque unités manquent sur la première ligne. */
function saisieReception(Dispatch $bon, float $manque = 0): array
{
    return ['reception_date' => today()->toDateString(), 'items' => $bon->items->values()->map(fn ($l, $i) => [
        'dispatch_item_id' => $l->id, 'quantity_received' => (float) $l->quantity_dispatched - ($i === 0 ? $manque : 0), 'quantity_damaged' => 0])->all()];
}

test('réception annulée : l’écart tombe avec elle, le bon se réceptionne de nouveau ou s’annule', function () {
    $bon = bonAnnulable($this->farm->id, $this->lot->id);   // expédié par l'administrateur
    $this->actingAs($this->managerUser)->post(route('dispatches.reception.store', $bon), saisieReception($bon, 20));
    $recu = $bon->fresh()->reception;
    $rapport = $recu->discrepancyReport;
    expect($recu->status)->toBe('litige')->and($rapport)->not->toBeNull();

    // L'expéditeur n'efface pas l'écart qui le concerne, même administrateur.
    $this->actingAs($this->adminUser)->post(route('dispatches.reception.annuler', $recu), MOTIF_ANNULATION)->assertSessionHas('error');
    // Sans le droit S non plus.
    $this->actingAs($this->managerUser)->post(route('dispatches.reception.annuler', $recu), MOTIF_ANNULATION);
    expect($bon->fresh()->reception)->not->toBeNull();

    $responsable = \App\Models\User::factory()->create(['role_id' => $this->adminUser->role_id]);
    SitesDuCompte::rattacher($responsable, [$this->farm->id]);
    $this->actingAs($responsable);
    $this->get(route('dispatches.show', $bon))->assertOk()->assertSee(route('dispatches.reception.annuler', $recu));
    $this->post(route('dispatches.reception.annuler', $recu), MOTIF_ANNULATION)->assertSessionHas('success');
    $this->post(route('dispatches.reception.annuler', $recu), MOTIF_ANNULATION)->assertSessionHas('error');

    expect($bon->fresh())->status->toBe('expedie')->reception->toBeNull()->discrepancyReport->toBeNull()
        ->and((float) Stock::where('item_name', 'Poulet fumé')->value('current_quantity'))->toBe(150.0);
    $this->get(route('dispatches.show', $bon))->assertOk()->assertSee('Saisi deux fois')->assertSee($recu->reception_number);

    // Le rapport annulé ne se tranche plus : il aurait clos l'expédition.
    $this->put(route('dispatches.discrepancy.resolve', $rapport), ['resolution' => 'justifie', 'resolution_notes' => 'Casse'])->assertSessionHas('error');
    expect($bon->fresh()->status)->toBe('expedie');

    // Bonne saisie cette fois.
    $this->actingAs($this->managerUser)->post(route('dispatches.reception.store', $bon), saisieReception($bon));
    expect($bon->fresh()->reception->status)->toBe('valide');

    // Réception annulée, l'expédition elle-même peut l'être : la marchandise revient.
    $this->actingAs($responsable)->post(route('dispatches.reception.annuler', $bon->fresh()->reception), MOTIF_ANNULATION)->assertSessionHas('success');
    $this->post(route('dispatches.annuler', $bon), MOTIF_ANNULATION)->assertSessionHas('success');
    expect((float) Stock::where('item_name', 'Poulet fumé')->value('current_quantity'))->toBe(200.0);
});

test('réception dont l’écart est tranché : elle ne s’annule plus', function () {
    $bon = bonAnnulable($this->farm->id, $this->lot->id);
    $this->actingAs($this->managerUser)->post(route('dispatches.reception.store', $bon), saisieReception($bon, 20));
    $recu = $bon->fresh()->reception;
    $responsable = \App\Models\User::factory()->create(['role_id' => $this->adminUser->role_id]);
    SitesDuCompte::rattacher($responsable, [$this->farm->id]);
    $this->actingAs($responsable)->put(route('dispatches.discrepancy.resolve', $recu->discrepancyReport), ['resolution' => 'injustifie', 'resolution_notes' => 'Vol'])->assertSessionHas('success');

    $this->post(route('dispatches.reception.annuler', $recu), MOTIF_ANNULATION)->assertSessionHas('error');
    expect($bon->fresh())->status->toBe('clos')->reception->not->toBeNull();
});

/* ───────────── Éclosion et départs ───────────── */

function eclosionAnnulable(int $ferme, int $lot): Incubation
{
    $machine = Incubator::create(['farm_id' => $ferme, 'name' => 'Couveuse A', 'capacity' => 1000, 'status' => 'Occupé']);
    $cycle = Incubation::create(['farm_id' => $ferme, 'incubator_id' => $machine->id, 'batch_id' => $lot, 'code_incubation' => 'INC-ANN-1',
        'eggs_count' => 1000, 'start_date' => today()->subDays(21), 'hatch_date_expected' => today(), 'status' => 'mirage_fait',
        'fertile_eggs' => 900, 'egg_unit_cost' => 500]);

    return app(\App\Actions\Incubation\RecordHatching::class)->execute($cycle, ['hatched_chicks' => 800])->fresh();
}

test('éclosion annulée : le cycle revient au mirage et se ressaisit', function () {
    $cycle = eclosionAnnulable($this->farm->id, $this->lot->id);
    $this->get(route('chick-dispatches.show', $cycle))->assertOk()->assertSee(route('incubations.hatch.annuler', $cycle));

    $this->post(route('incubations.hatch.annuler', $cycle), MOTIF_ANNULATION)->assertSessionHas('success');

    expect($cycle->fresh())->status->toBe('mirage_fait')->hatched_chicks->toBeNull()->finished_at->toBeNull()
        ->and($cycle->incubator->fresh()->status)->toBe('Occupé');
    $this->get(route('chick-dispatches.show', $cycle))->assertOk()->assertSee('Saisi deux fois')->assertDontSee('Tous les poussins ont été dispatchés');

    app(\App\Actions\Incubation\RecordHatching::class)->execute($cycle->fresh(), ['hatched_chicks' => 700]);
    expect((int) $cycle->fresh()->hatched_chicks)->toBe(700);
});

test('éclosion : refus si la couveuse a été rechargée', function () {
    $cycle = eclosionAnnulable($this->farm->id, $this->lot->id);
    Incubation::create(['farm_id' => $this->farm->id, 'incubator_id' => $cycle->incubator_id, 'batch_id' => $this->lot->id, 'code_incubation' => 'INC-ANN-2',
        'eggs_count' => 600, 'start_date' => today(), 'hatch_date_expected' => today()->addDays(21), 'status' => 'incubation']);

    $this->post(route('incubations.hatch.annuler', $cycle), MOTIF_ANNULATION)->assertSessionHas('error');
    expect($cycle->fresh()->status)->toBe('clos');
});

test('départs de poussins annulés un à un, puis l’éclosion', function () {
    $cycle = eclosionAnnulable($this->farm->id, $this->lot->id);
    $envoyer = fn (array $champs) => $this->post(route('chick-dispatches.store', $cycle), $champs + ['quality_grade' => 'A', 'dispatch_date' => today()->toDateString()])->assertSessionHasNoErrors();
    $envoyer(['destination_type' => 'stock', 'quantity' => 300]);
    $envoyer(['destination_type' => 'elevage', 'quantity' => 200, 'building_id' => $this->building->id, 'employee_id' => \App\Models\Employee::factory()->create(['farm_id' => $this->farm->id])->id]);
    $envoyer(['destination_type' => 'perte', 'quantity' => 50]);
    expect(ChickDispatch::count())->toBe(3);

    // Tant que des poussins sont partis, l'éclosion ne s'annule pas.
    $this->post(route('incubations.hatch.annuler', $cycle), MOTIF_ANNULATION)->assertSessionHas('error');

    $lotNe = Batch::find(ChickDispatch::where('destination_type', 'elevage')->value('batch_id'));
    foreach (ChickDispatch::all() as $depart) {
        $this->post(route('chick-dispatches.annuler', $depart), MOTIF_ANNULATION)->assertSessionHas('success');
    }

    expect($cycle->fresh()->poussinsPartis())->toBe(0)
        ->and((float) Stock::where('item_name', "Poussins d'un jour")->value('current_quantity'))->toBe(0.0)
        ->and($lotNe->fresh()->status)->toBe(Batch::STATUS_ANNULE);
    $this->get(route('chick-dispatches.show', $cycle))->assertOk()->assertSee('Saisi deux fois');

    $this->post(route('incubations.hatch.annuler', $cycle), MOTIF_ANNULATION)->assertSessionHas('success');
});

test('départ vers l’élevage : refus dès que le lot a vécu', function () {
    $cycle = eclosionAnnulable($this->farm->id, $this->lot->id);
    $ne = Batch::factory()->create(['farm_id' => $this->farm->id, 'building_id' => $this->building->id, 'status' => 'Actif', 'initial_quantity' => 200, 'current_quantity' => 190]);
    $depart = ChickDispatch::create(['farm_id' => $this->farm->id, 'incubation_id' => $cycle->id, 'batch_id' => $ne->id, 'destination_type' => 'elevage',
        'quantity' => 200, 'quality_grade' => 'A', 'dispatch_date' => today(), 'dispatched_by' => $this->adminUser->id]);

    $this->post(route('chick-dispatches.annuler', $depart), MOTIF_ANNULATION)->assertSessionHas('error');
    expect(ChickDispatch::count())->toBe(1)->and($ne->fresh()->status)->toBe('Actif');
});

/* ───────────── Production d'aliment ───────────── */

function productionCloturee(int $ferme, int $operateur): MillProduction
{
    $mais = RawMaterial::create(['farm_id' => $ferme, 'name' => 'Maïs', 'unit' => 'kg', 'stock_qty' => 5000, 'unit_cost' => 3000]);
    $soja = RawMaterial::create(['farm_id' => $ferme, 'name' => 'Soja', 'unit' => 'kg', 'stock_qty' => 2000, 'unit_cost' => 6000]);
    $formule = Formula::create(['farm_id' => $ferme, 'code' => 'F-ANN', 'name' => 'Ponte Production', 'target_type' => 'Ponte', 'poultry_type' => 'Ponte',
        'total_batch_weight' => 1000, 'is_locked' => false, 'is_active' => true]);
    FormulaItem::create(['formula_id' => $formule->id, 'raw_material_id' => $mais->id, 'percentage' => 70]);
    FormulaItem::create(['formula_id' => $formule->id, 'raw_material_id' => $soja->id, 'percentage' => 30]);
    $machine = MillMachine::create(['farm_id' => $ferme, 'name' => 'Broyeur', 'type' => 'Broyeur', 'capacity_per_hour' => 500,
        'maintenance_interval_hours' => 100, 'total_hours_run' => 10, 'status' => 'Opérationnel']);
    $op = MillProduction::create(['farm_id' => $ferme, 'batch_number' => 'OP-ANN-1', 'formula_id' => $formule->id, 'machine_id' => $machine->id,
        'quantity_produced' => 1000, 'operator_id' => $operateur, 'status' => 'Planifié']);
    $op->machines()->attach([$machine->id => ['snapshot_capacity_per_hour' => 500]]);
    app(CompleteMillProduction::class)->execute($op->fresh());

    return $op->fresh();
}

test('production annulée : aliment retiré, matières et heures rendues, même si la formule a changé', function () {
    Stock::where('category', 'conso')->update(['current_quantity' => 0]);
    $op = productionCloturee($this->farm->id, $this->adminUser->id);
    $aliment = Stock::find(\App\Models\StockMovement::where('notes', 'like', '%OP-ANN-1%')->value('stock_id'));
    expect((float) RawMaterial::where('name', 'Maïs')->value('stock_qty'))->toBe(4300.0);

    // La formule est revue après coup : c'est ce qui est SORTI qui revient.
    FormulaItem::query()->update(['percentage' => 50, 'updated_at' => now()->addHour()]);
    $this->post(route('production.annuler', $op), MOTIF_ANNULATION)->assertSessionHas('success');

    expect((float) RawMaterial::where('name', 'Maïs')->value('stock_qty'))->toBe(5000.0)
        ->and((float) RawMaterial::where('name', 'Maïs')->value('unit_cost'))->toBe(3000.0)
        ->and((float) RawMaterial::where('name', 'Soja')->value('stock_qty'))->toBe(2000.0)
        ->and((float) $aliment->fresh()->current_quantity)->toBe(0.0)
        ->and((float) MillMachine::first()->total_hours_run)->toBe(10.0)
        ->and($op->fresh()->status)->toBe('Annulé');
    $this->get(route('production.show', $op))->assertOk()->assertSee('Saisi deux fois');
});

test('production : refus si l’aliment est entamé, ou si une vieille OP a perdu sa formule', function () {
    $op = productionCloturee($this->farm->id, $this->adminUser->id);
    $aliment = Stock::find(\App\Models\StockMovement::where('notes', 'like', '%OP-ANN-1%')->value('stock_id'));

    $op->forceFill(['consommation' => null])->save();
    FormulaItem::query()->update(['updated_at' => now()->addHour()]);
    $this->post(route('production.annuler', $op), MOTIF_ANNULATION)->assertSessionHas('error');

    FormulaItem::query()->update(['updated_at' => now()->subDay(), 'created_at' => now()->subDay()]);
    $aliment->update(['current_quantity' => 999]);
    $this->post(route('production.annuler', $op), MOTIF_ANNULATION)->assertSessionHas('error');

    expect($op->fresh()->status)->toBe('Terminé')
        ->and((float) RawMaterial::where('name', 'Maïs')->value('stock_qty'))->toBe(4300.0);
});

/* ───────────── Ravitaillement en eau ───────────── */

test('ravitaillement annulé : eau et coût retirés ; le téléphone qui renvoie ne le recrée pas', function () {
    $citerne = WaterSource::create(['farm_id' => $this->farm->id, 'name' => 'Citerne A', 'type' => 'citerne', 'capacity_liters' => 10000,
        'current_level_liters' => 2000, 'current_level_percent' => 20, 'is_active' => true]);
    $this->post(route('utilities.water.sources.refill', $citerne), ['volume_added_liters' => 5000, 'refill_date' => today()->toDateString(), 'cost' => 15000])->assertSessionHasNoErrors();
    $releve = WaterReading::first();
    $releve->forceFill(['uuid' => (string) Str::uuid()])->save();

    $this->post(route('utilities.water.refills.annuler', $releve), MOTIF_ANNULATION)->assertSessionHas('success')->assertSessionMissing('warning');

    expect((float) $citerne->fresh()->current_level_liters)->toBe(2000.0)
        ->and((float) WaterReading::sum('cost'))->toBe(0.0)
        ->and(WaterReading::withoutGlobalScopes()->where('uuid', $releve->uuid)->exists())->toBeTrue();
    $this->get(route('utilities.water.sources'))->assertOk()->assertSee('Saisi deux fois');
});

test('ravitaillement déjà entamé : la citerne tombe à zéro et l’écran le signale', function () {
    $citerne = WaterSource::create(['farm_id' => $this->farm->id, 'name' => 'Citerne A', 'type' => 'citerne', 'capacity_liters' => 10000,
        'current_level_liters' => 0, 'current_level_percent' => 0, 'is_active' => true]);
    $this->post(route('utilities.water.sources.refill', $citerne), ['volume_added_liters' => 5000, 'refill_date' => today()->toDateString()]);
    $citerne->refresh()->update(['current_level_liters' => 3000]);

    $this->post(route('utilities.water.refills.annuler', WaterReading::first()), MOTIF_ANNULATION)->assertSessionHas('warning');
    expect((float) $citerne->fresh()->current_level_liters)->toBe(0.0);
});
