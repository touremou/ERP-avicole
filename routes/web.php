<?php

/**
 * AviSmart ERP — Routes web.php (v6 — 04/06/2026)
 *
 * MODULES (12) :
 * - Parc (bâtiments)
 * - Technique (lots, santé, rapports, protocoles)
 * - Production (œufs, couvoir)
 * - Provenderie (matières premières, formules, production, machines)
 * - Ventes & Facturation (clients, ventes/BL/factures, paiements)
 * - Logistique & Anti-Fraude (stocks, expéditions, réceptions, écarts)
 * - Eau & Énergie (sources eau/énergie, relevés, achats gasoil, maintenance)
 * - Planification des Bandes (calendrier, occupation bâtiments)
 * - Abattoir & Transformation (abattage, découpe, fumage, stock produits finis)
 * - Notifications WhatsApp (résumé quotidien, alertes temps réel)
 * - Annuaire (employés, fournisseurs, utilisateurs)
 * - Offline (API IndexedDB, sync)
 */

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\ProductionNormController;
use App\Http\Controllers\{
    ProfileController, DashboardController, BuildingController,
    BatchController, DailyCheckController, EmployeeController,
    ProviderController, UserController, TrashController,
    ProtocolController, HealthController, ReportController,
    FeedPurchaseController, EggProductionController, EggMovementController,
    IncubationController, IncubatorController, BatchTransferController, StockController,
    RawMaterialController, FormulaController, MillProductionController, MillMachineController,
    ProvenderieDashboardController, ProductionController, SyncGatewayController,
    ClientController, SaleController, PaymentController, DispatchController,
    UtilityController,
    NotificationController,
    PlanningController,
    SlaughterController,
    FarmController,
    ChickDispatchController,
    SettingsController,
    PayrollController,
    TaskController,
    SpeciesController,
    CampaignController,
    MilkProductionController,
    ExpenseController,
    EmployeeAccessController,
    EmployeeContractController,
    EmployeeSelfController,
    MediaController,
    InstallController,
    PwaController,
    CultureDashboardController,
    PlotController,
    CropCycleController,
    CropTransformationController,
    CropCatalogueController,
    CropCampaignController,
    CropRecipeController,
    CropProtocolController,
    CropReportController,
    CropCalendarEventController,
    WeatherController,
    TraceabilityController,
    NotificationTemplateController
};

Route::redirect('/', '/login');

// Manifest PWA dynamique (nom + icône pilotés par les paramètres).
Route::get('/manifest.webmanifest', [PwaController::class, 'manifest'])->name('pwa.manifest');

// Page de repli hors-ligne (PWA). VOLONTAIREMENT PUBLIQUE : c'est une coquille
// statique qui ne lit que le miroir IndexedDB côté client. Si elle était
// protégée par `auth`, le service worker (qui la pré-cache) ou un repli de
// navigation déclenché DÉCONNECTÉ la ferait mémoriser comme URL « intended » —
// l'utilisateur serait alors renvoyé sur /offline juste après connexion avant
// d'être redirigé vers son tableau de bord.
Route::get('/offline', fn () => view('offline'))->name('offline');

// ──────────────────────────────────────────────
// ASSISTANT D'INSTALLATION (premier démarrage)
// ──────────────────────────────────────────────
Route::prefix('install')->name('install.')->group(function () {
    Route::middleware('redirect.if.installed')->group(function () {
        Route::get('/', [InstallController::class, 'welcome'])->name('welcome');
        Route::get('/database', [InstallController::class, 'database'])->name('database');
        Route::post('/database', [InstallController::class, 'storeDatabase'])->name('database.store');
        Route::get('/migrate', [InstallController::class, 'migrate'])->name('migrate');
        Route::post('/migrate', [InstallController::class, 'runMigrate'])->name('migrate.run');
        Route::get('/admin', [InstallController::class, 'admin'])->name('admin');
        Route::post('/admin', [InstallController::class, 'storeAdmin'])->name('admin.store');
    });

    Route::get('/finish', [InstallController::class, 'finish'])->name('finish');
});

// Service des fichiers publics (logos, photos…) sans dépendre du symlink storage.
// Volontairement public : le logo de l'entreprise s'affiche aussi sur la page de connexion.
Route::get('/media/{path}', [MediaController::class, 'show'])
    ->where('path', '.*')
    ->name('media.show');

// ──────────────────────────────────────────────
// TRAÇABILITÉ PUBLIQUE (scan du QR d'un lot / carton d'œufs)
// ──────────────────────────────────────────────
// Volontairement publique : un client, un inspecteur ou un distributeur doit
// pouvoir vérifier l'origine d'un lot en scannant le QR de l'étiquette, sans
// compte. N'expose que des informations d'origine (aucune donnée financière).
Route::get('/trace/lot/{code}', [TraceabilityController::class, 'batch'])->name('trace.batch');
Route::get('/trace/op/{number}', [TraceabilityController::class, 'mill'])->name('trace.mill');
Route::get('/trace/transformation/{number}', [TraceabilityController::class, 'crop'])->name('trace.crop');
Route::get('/trace/expedition/{number}', [TraceabilityController::class, 'dispatch'])->name('trace.dispatch');
Route::get('/trace/recolte/{uuid}', [TraceabilityController::class, 'harvest'])->name('trace.harvest');

// ──────────────────────────────────────────────
// PROFIL & DASHBOARD (tout utilisateur connecté)
// ──────────────────────────────────────────────
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/analytics', [DashboardController::class, 'analytics'])->name('dashboard.analytics');

    // Personnalisation du tableau de bord (par utilisateur, aucun droit module requis).
    Route::get('/dashboard/preferences', [\App\Http\Controllers\DashboardConfigurationController::class, 'edit'])->name('dashboard.config');
    Route::put('/dashboard/preferences', [\App\Http\Controllers\DashboardConfigurationController::class, 'update'])->name('dashboard.config.update');

    // Espace personnel de l'utilisateur connecté (lecture seule).
    Route::get('/mon-espace', [EmployeeSelfController::class, 'index'])->name('mon-espace');

    Route::controller(ProfileController::class)->group(function () {
        Route::get('/profile', 'edit')->name('profile.edit');
        Route::patch('/profile', 'update')->name('profile.update');
        // Exige le mot de passe : bornée comme la connexion (cf. routes/auth.php).
        Route::delete('/profile', 'destroy')->middleware('throttle:6,1')->name('profile.destroy');
        // Photo de profil partagée avec le mobile (même champ users.avatar_path).
        Route::post('/profile/avatar', 'updateAvatar')->name('profile.avatar.update');
        Route::delete('/profile/avatar', 'destroyAvatar')->name('profile.avatar.destroy');
    });
});

// ──────────────────────────────────────────────
// ACCÈS SÉCURISÉ PAR PERMISSIONS (L, C, M, S)
// ──────────────────────────────────────────────
Route::middleware(['auth'])->group(function () {

    // ─── BÂTIMENTS ───
    Route::prefix('buildings')->name('buildings.')->controller(BuildingController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{building}', 'show')->name('show')->middleware('can:L');
        Route::get('/{building}/edit', 'edit')->name('edit')->middleware('can:M');
        Route::put('/{building}', 'update')->name('update')->middleware('can:M');
        Route::delete('/{building}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // ─── LOTS (Batches) ───
    Route::prefix('batches')->name('batches.')->controller(BatchController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/archives', 'archives')->name('archives')->middleware('can:L');
        Route::get('/{batch}/label', [TraceabilityController::class, 'batchLabel'])->name('label')->where('batch', '[0-9]+')->middleware('can:L');
        Route::get('/{batch}', 'show')->name('show')->where('batch', '[0-9]+')->middleware('can:L');

        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');

        Route::post('/bulk-assign', 'bulkAssign')->name('bulkAssign')->middleware('can:M');

        Route::get('/{batch}/edit', 'edit')->name('edit')->middleware('can:M');
        Route::put('/{batch}', 'update')->name('update')->middleware('can:M');
        // Clôturer = arrêter le compte de résultat du lot (prix de vente, marge) :
        // un acte de gestion, réservé à qui voit l'argent (finances.voir).
        Route::get('/{batch}/close', 'showCloseForm')->name('close_form')->middleware(['can:M', 'can:finances.voir']);
        Route::put('/{batch}/close', 'close')->name('close')->middleware(['can:M', 'can:finances.voir']);
        Route::put('/{batch}/reopen', 'reopen')->name('reopen')->middleware(['can:M', 'can:S']);
        Route::post('/{batch}/transfer', [BatchTransferController::class, 'transfer'])->name('transfer')->middleware('can:M');
        // Alimentation naturelle saisie AU BUREAU — la saisie n'existait qu'au
        // terrain : herbe coupée apportée, sortie au pâturage (même action).
        Route::post('/{batch}/raw-feedings', [\App\Http\Controllers\BatchNaturalFeedingController::class, 'storeRawFeeding'])->name('raw_feedings.store')->where('batch', '[0-9]+')->middleware('can:C');
        Route::post('/{batch}/grazings', [\App\Http\Controllers\BatchNaturalFeedingController::class, 'storeGrazing'])->name('grazings.store')->where('batch', '[0-9]+')->middleware('can:C');
        Route::delete('/{batch}/raw-feedings/{rawFeeding}', [\App\Http\Controllers\BatchNaturalFeedingController::class, 'destroyRawFeeding'])->name('raw_feedings.destroy')->where('batch', '[0-9]+')->middleware('can:M');
        Route::delete('/{batch}/grazings/{grazing}', [\App\Http\Controllers\BatchNaturalFeedingController::class, 'destroyGrazing'])->name('grazings.destroy')->where('batch', '[0-9]+')->middleware('can:M');

        // S-16 corrigé : syncAllStocks est une opération admin (recalcule TOUS les lots)
        Route::post('/sync-stocks', 'syncAllStocks')->name('sync_stocks')->middleware('can:S');

        Route::delete('/{batch}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // ─── CAMPAGNES SAISONNIÈRES (Tabaski/Eid, Ramadan...) ───
    Route::prefix('campaigns')->name('campaigns.')->controller(CampaignController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:elevage.L');
        Route::get('/create', 'create')->name('create')->middleware('can:elevage.C');
        Route::post('/', 'store')->name('store')->middleware('can:elevage.C');
        Route::get('/{campaign}', 'show')->name('show')->middleware('can:elevage.L');
        Route::get('/{campaign}/edit', 'edit')->name('edit')->middleware('can:elevage.M');
        Route::put('/{campaign}', 'update')->name('update')->middleware('can:elevage.M');
        Route::post('/{campaign}/attach-batch', 'attachBatch')->name('attachBatch')->middleware('can:elevage.M');
        Route::delete('/{campaign}/detach-batch/{batch}', 'detachBatch')->name('detachBatch')->middleware('can:elevage.M');
        Route::delete('/{campaign}', 'destroy')->name('destroy')->middleware('can:elevage.S');
    });

    // ─── STOCKS (Inventaire) ───
    Route::prefix('inventory')->name('stocks.')->controller(StockController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/item/{id}', 'show')->name('show')->middleware('can:L');
        Route::get('/item/{id}/label', [TraceabilityController::class, 'stockLabel'])->name('label')->middleware('can:L');
        Route::get('/export/{category}', 'export')->name('export')->middleware('can:L');

        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/store', 'store')->name('store')->middleware('can:C');
        // Mouvement (Entrée/Sortie/Ajustement) = modification du stock : niveau M,
        // cohérent avec MoveStockRequest::authorize() et le bouton @can('logistique.M').
        Route::post('/move', 'move')->name('move')->middleware('can:M');

        // S-16 corrigé : syncAll = opération de maintenance admin
        Route::post('/sync-all', 'syncAll')->name('syncAll')->middleware(['can:S', 'can:M']);

        Route::get('/{id}/edit', 'edit')->name('edit')->middleware('can:M');
        Route::put('/{id}', 'update')->name('update')->middleware('can:M');
        // `update_threshold` retirée : la méthode n'existait pas (erreur serveur
        // garantie) et aucun écran ne l'appelait — le seuil d'alerte s'édite dans
        // la fiche de l'article, avec le reste.

        Route::delete('/{id}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // ─── DÉMARQUE & AJUSTEMENTS D'INVENTAIRE (module: logistique) ───
    Route::prefix('stock-adjustments')->name('stock-adjustments.')->controller(\App\Http\Controllers\StockAdjustmentController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/csv', 'exportCsv')->name('csv')->middleware('can:L');
        Route::get('/pdf', 'exportPdf')->name('pdf')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
    });

    // ─── MAINTENANCE TECHNIQUE STOCKS (inventaire physique des œufs) ───
    // Le contrôleur (EggProductionController) impose production.S : on aligne
    // explicitement le middleware de route, le nom `stocks.*` résolvant sinon
    // vers le module logistique et créant une exigence croisée incohérente.
    Route::middleware('can:production.S')->group(function () {
        Route::get('admin/stock-maintenance', [EggProductionController::class, 'maintenance'])->name('stocks.maintenance');
        Route::post('admin/stock-rebase', [EggProductionController::class, 'rebase'])->name('stocks.rebase');
    });

    // ─── PROVENDERIE ───
    Route::prefix('provenderie')->group(function () {
        Route::get('/dashboard', [ProvenderieDashboardController::class, 'index'])->name('provenderie.dashboard')->middleware('can:L');

        Route::prefix('materials')->name('raw-materials.')->controller(RawMaterialController::class)->group(function () {
            Route::get('/', 'index')->name('index')->middleware('can:L');
            // Créer une matière ou en fixer le prix (P.M.P.) : une donnée de coût,
            // réservée à qui voit l'argent (finances.voir) — l'agent exécute.
            Route::post('/', 'store')->name('store')->middleware(['can:C', 'can:finances.voir']);
            Route::put('/{id}', 'update')->name('update')->middleware(['can:M', 'can:finances.voir']);
            Route::put('/{id}/add-stock', 'updateStock')->name('update-stock')->middleware(['can:M', 'can:C']);
            Route::put('/{id}/remove-stock', 'removeStock')->name('remove-stock')->middleware('can:M');
            Route::put('/{id}/nutrition', 'updateNutrition')->name('nutrition')->middleware('can:M');
            Route::delete('/{id}', 'destroy')->name('destroy')->middleware('can:S');
        });

        // Verrou de route par verbe (défense en profondeur, aligné sur les
        // FormRequests/gates du contrôleur) : lecture = L, création = C,
        // édition = M, suppression = S. Le référentiel normé s'importe en S.
        // AVANT la resource : « /formulas/norms/template » serait sinon capturé
        // par « /formulas/{formula} » et l'app chercherait une formule nommée
        // « norms ».
        Route::get('/formulas/norms/template', [FormulaController::class, 'normsTemplate'])->name('norms.template')->middleware('can:L');
        // Formuler = arbitrer le coût de l'aliment (moindre coût) : acte du
        // responsable de production, qui voit l'argent (finances.voir).
        // L'agent de provenderie exécute les ordres de fabrication.
        Route::middleware('can:L')->resource('formulas', FormulaController::class)
            ->middlewareFor(['create', 'store'], ['can:C', 'can:finances.voir'])
            ->middlewareFor(['edit', 'update'], ['can:M', 'can:finances.voir'])
            ->middlewareFor('destroy', 'can:S');
        Route::post('/formulas/norms/import', [FormulaController::class, 'importNorms'])->name('norms.import')->middleware('can:S');

        Route::prefix('production')->name('production.')->controller(MillProductionController::class)->group(function () {
            Route::get('/', 'index')->name('index')->middleware('can:L');
            Route::get('/create', 'create')->name('create')->middleware('can:C');
            Route::post('/', 'store')->name('store')->middleware('can:C');
            Route::get('/{id}/label', [TraceabilityController::class, 'millLabel'])->name('label')->middleware('can:L');
            Route::get('/{id}', 'show')->name('show')->middleware('can:L');
            Route::put('/{id}/complete', 'complete')->name('complete')->middleware('can:M');
            Route::post('/{production}/annuler-cloture', [\App\Http\Controllers\AnnulationController::class, 'production'])->name('annuler')->middleware('can:S');
            Route::put('/{id}/cancel', 'cancel')->name('cancel')->middleware('can:M');
        });

        Route::prefix('machines')->name('machines.')->controller(MillMachineController::class)->group(function () {
            Route::get('/', 'index')->name('index')->middleware('can:L');
            Route::post('/', 'store')->name('store')->middleware('can:C');
            Route::put('/{id}', 'update')->name('update')->middleware('can:M');
            Route::put('/{id}/reset', 'reset')->name('reset')->middleware('can:M');
            Route::put('/{id}/status', 'updateStatus')->name('status')->middleware('can:M');
            Route::post('/{id}/toggle', 'toggleStatus')->name('toggle')->middleware('can:M');
            Route::delete('/{id}', 'destroy')->name('destroy')->middleware('can:S');
        });
    });

    // ─── PRODUCTION VÉGÉTALE (parcelles, cycles de culture, récoltes) ───
    Route::get('/cultures/dashboard', [CultureDashboardController::class, 'index'])->name('cultures.dashboard')->middleware('can:L');

    Route::prefix('cultures/plots')->name('plots.')->controller(PlotController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{plot}', 'show')->name('show')->where('plot', '[0-9]+')->middleware('can:L');
        Route::get('/{plot}/edit', 'edit')->name('edit')->middleware('can:M');
        Route::put('/{plot}', 'update')->name('update')->middleware('can:M');
        Route::delete('/{plot}', 'destroy')->name('destroy')->middleware('can:S');
    });

    Route::prefix('cultures/cycles')->name('crop-cycles.')->controller(CropCycleController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{cropCycle}', 'show')->name('show')->where('cropCycle', '[0-9]+')->middleware('can:L');
        Route::get('/{cropCycle}/edit', 'edit')->name('edit')->where('cropCycle', '[0-9]+')->middleware('can:M');
        Route::put('/{cropCycle}', 'update')->name('update')->middleware('can:M');
        // RÉOUVERTURE d'un cycle clôturé : geste DISTINCT, droit S — comme la
        // réouverture d'un lot d'élevage. Elle se faisait jusqu'ici par le
        // formulaire ordinaire, avec le simple droit M, et sans effacer la date
        // de clôture : le cycle repartait « en cours » tout en restant compté
        // parmi les cycles CLÔTURÉS du compte de résultat.
        Route::put('/{cropCycle}/reopen', 'reopen')->name('reopen')->middleware('can:S');
        Route::delete('/{cropCycle}', 'destroy')->name('destroy')->middleware('can:S');
        // Récoltes (sous-ressource du cycle)
        Route::get('/{cropCycle}/harvests/create', 'createHarvest')->name('harvests.create')->middleware('can:C');
        Route::post('/{cropCycle}/harvests', 'storeHarvest')->name('harvests.store')->middleware('can:C');
        Route::get('/{cropCycle}/harvests/{harvest}/label', [TraceabilityController::class, 'harvestLabel'])->name('harvests.label')->middleware('can:L');
        Route::get('/{cropCycle}/harvests/{harvest}/edit', 'editHarvest')->name('harvests.edit')->middleware('can:M');
        Route::put('/{cropCycle}/harvests/{harvest}', 'updateHarvest')->name('harvests.update')->middleware('can:M');
        Route::delete('/{cropCycle}/harvests/{harvest}', 'destroyHarvest')->name('harvests.destroy')->middleware('can:S');
        // Intrants (sous-ressource du cycle)
        Route::get('/{cropCycle}/inputs/create', 'createInput')->name('inputs.create')->middleware('can:C');
        Route::post('/{cropCycle}/inputs', 'storeInput')->name('inputs.store')->middleware('can:C');
        Route::get('/{cropCycle}/inputs/{input}/edit', 'editInput')->name('inputs.edit')->middleware('can:M');
        Route::put('/{cropCycle}/inputs/{input}', 'updateInput')->name('inputs.update')->middleware('can:M');
        Route::delete('/{cropCycle}/inputs/{input}', 'destroyInput')->name('inputs.destroy')->middleware('can:S');

        // Validation des étapes de l'itinéraire technique appliqué au cycle.
        Route::post('/{cropCycle}/protocol-steps/{item}/complete', 'completeStep')->name('steps.complete')->middleware('can:M');
        Route::delete('/{cropCycle}/protocol-steps/{item}/complete', 'uncompleteStep')->name('steps.uncomplete')->middleware('can:M');
    });

    Route::prefix('cultures/transformations')->name('crop-transformations.')->controller(CropTransformationController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{cropTransformation}/label', [TraceabilityController::class, 'cropLabel'])->name('label')->where('cropTransformation', '[0-9]+')->middleware('can:L');
        Route::get('/{cropTransformation}', 'show')->name('show')->where('cropTransformation', '[0-9]+')->middleware('can:L');
        Route::get('/{cropTransformation}/edit', 'edit')->name('edit')->where('cropTransformation', '[0-9]+')->middleware('can:M');
        Route::put('/{cropTransformation}', 'update')->name('update')->middleware('can:M');
        Route::delete('/{cropTransformation}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // Catalogue des cultures (espèces & variétés)
    Route::prefix('cultures/catalogue')->name('crop-catalogue.')->controller(CropCatalogueController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/import', 'importForm')->name('import')->middleware('can:M');
        Route::post('/import', 'importStore')->name('import.store')->middleware('can:M');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{cropCatalogue}', 'show')->name('show')->where('cropCatalogue', '[0-9]+')->middleware('can:L');
        Route::get('/{cropCatalogue}/edit', 'edit')->name('edit')->where('cropCatalogue', '[0-9]+')->middleware('can:M');
        Route::put('/{cropCatalogue}', 'update')->name('update')->middleware('can:M');
        Route::post('/{cropCatalogue}/varieties', 'storeVariety')->name('varieties.store')->middleware('can:C');
        Route::put('/varieties/{variety}', 'updateVariety')->name('varieties.update')->middleware('can:M');
        Route::delete('/varieties/{variety}', 'destroyVariety')->name('varieties.destroy')->middleware('can:S');
    });

    // Campagnes agricoles
    Route::prefix('cultures/campaigns')->name('crop-campaigns.')->controller(CropCampaignController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{cropCampaign}', 'show')->name('show')->where('cropCampaign', '[0-9]+')->middleware('can:L');
        Route::get('/{cropCampaign}/edit', 'edit')->name('edit')->where('cropCampaign', '[0-9]+')->middleware('can:M');
        Route::put('/{cropCampaign}', 'update')->name('update')->middleware('can:M');
        Route::delete('/{cropCampaign}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // Recettes de transformation
    Route::prefix('cultures/recipes')->name('crop-recipes.')->controller(CropRecipeController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/import', 'importForm')->name('import')->middleware('can:M');
        Route::post('/import', 'importStore')->name('import.store')->middleware('can:M');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{cropRecipe}', 'show')->name('show')->where('cropRecipe', '[0-9]+')->middleware('can:L');
        Route::get('/{cropRecipe}/edit', 'edit')->name('edit')->where('cropRecipe', '[0-9]+')->middleware('can:M');
        Route::put('/{cropRecipe}', 'update')->name('update')->middleware('can:M');
        Route::delete('/{cropRecipe}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // Protocoles / itinéraires techniques par culture
    Route::prefix('cultures/protocols')->name('crop-protocols.')->controller(CropProtocolController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{cropProtocol}', 'show')->name('show')->where('cropProtocol', '[0-9]+')->middleware('can:L');
        Route::get('/{cropProtocol}/edit', 'edit')->name('edit')->where('cropProtocol', '[0-9]+')->middleware('can:M');
        Route::put('/{cropProtocol}', 'update')->name('update')->middleware('can:M');
        Route::delete('/{cropProtocol}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // Météo & pluviométrie
    Route::prefix('cultures/weather')->name('weather.')->controller(WeatherController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::post('/fetch', 'fetchNow')->name('fetch')->middleware('can:C');
        Route::get('/{weather}/edit', 'edit')->name('edit')->where('weather', '[0-9]+')->middleware('can:M');
        Route::put('/{weather}', 'update')->name('update')->middleware('can:M');
        Route::delete('/{weather}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // Calendrier cultural
    Route::get('/cultures/calendar', [CultureDashboardController::class, 'calendar'])->name('cultures.calendar')->middleware('can:L');

    // Événements calendaires libres
    Route::prefix('cultures/calendar-events')->name('crop-calendar-events.')->controller(CropCalendarEventController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{cropCalendarEvent}/edit', 'edit')->name('edit')->where('cropCalendarEvent', '[0-9]+')->middleware('can:M');
        Route::put('/{cropCalendarEvent}', 'update')->name('update')->middleware('can:M');
        Route::delete('/{cropCalendarEvent}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // Rapports production végétale
    Route::prefix('cultures/reports')->name('crop-reports.')->controller(CropReportController::class)->middleware('can:L')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/yield', 'yield')->name('yield');
        Route::get('/yield/pdf', 'yieldPdf')->name('yield.pdf');
        // Coûts des intrants, bilan des campagnes (revenus, marge) : règle
        // « voir l'argent » (finances.voir).
        Route::get('/inputs', 'inputs')->name('inputs')->middleware('can:finances.voir');
        Route::get('/inputs/pdf', 'inputsPdf')->name('inputs.pdf')->middleware('can:finances.voir');
        Route::get('/campaigns', 'campaigns')->name('campaigns')->middleware('can:finances.voir');
        Route::get('/campaigns/pdf', 'campaignsPdf')->name('campaigns.pdf')->middleware('can:finances.voir');
        Route::get('/transformations', 'transformations')->name('transformations');
        Route::get('/transformations/pdf', 'transformationsPdf')->name('transformations.pdf');
        // Confrontation délai avant récolte ↔ récoltes effectives : audit
        // manuel, seul possible sur l'historique (le délai n'y a jamais été
        // enregistré). Voir PhytoWithdrawalService.
        Route::get('/dar', 'withdrawal')->name('withdrawal');
        Route::get('/dar/pdf', 'withdrawalPdf')->name('withdrawal.pdf');
    });

    // ─── COUVOIR & INCUBATION ───
    Route::prefix('incubations')->name('incubations.')->controller(IncubationController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        // Création & édition se font via la modale et les actions mirage/éclosion
        // de la vue index : pas de méthodes create()/edit() dédiées au contrôleur.
        Route::post('/store', 'store')->name('store')->middleware('can:C');
        Route::post('/{incubation}/mirage', 'recordMirage')->name('mirage')->middleware('can:M');
        Route::post('/{incubation}/hatch', 'recordHatch')->name('hatch')->middleware('can:M');
        Route::post('/{incubation}/eclosion/annuler', [\App\Http\Controllers\AnnulationController::class, 'eclosion'])->name('hatch.annuler')->middleware('can:S');
        Route::delete('/{incubation}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // Dispatch poussins post-éclosion
    Route::get('/incubations/{incubation}/dispatch', [ChickDispatchController::class, 'show'])->name('chick-dispatches.show')->middleware('can:L');
    Route::post('/incubations/{incubation}/dispatch', [ChickDispatchController::class, 'store'])->name('chick-dispatches.store')->middleware('can:C');
    Route::post('/chick-dispatches/{depart}/annuler', [\App\Http\Controllers\AnnulationController::class, 'departPoussins'])->name('chick-dispatches.annuler')->middleware('can:S');

    Route::prefix('incubators-devices')->name('incubators.')->controller(IncubatorController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{incubator}/edit', 'edit')->name('edit')->middleware('can:M');
        Route::put('/{incubator}', 'update')->name('update')->middleware('can:M');
        Route::delete('/{incubator}', 'destroy')->name('destroy')->middleware('can:S');
        Route::post('/{incubator}/maintenance', 'addMaintenance')->name('maintenance.store')->middleware(['can:C', 'can:M']);
    });

    // ─── PRODUCTION ŒUFS ───
    Route::prefix('egg-production')->name('egg-productions.')->controller(EggProductionController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/store', 'store')->name('store')->middleware('can:C');
        // Feuille de tournée multi-lots (déclarée AVANT les routes {eggProduction})
        Route::get('/tour', 'tour')->name('tour')->middleware('can:C');
        Route::post('/tour', 'tourStore')->name('tour.store')->middleware('can:C');
        Route::get('/{eggProduction}/tri', 'tri')->name('tri')->middleware(['can:L', 'can:M']);
        Route::get('/{eggProduction}/label', [TraceabilityController::class, 'eggLabel'])->name('label')->middleware('can:L');
        Route::get('/{eggProduction}/edit', 'edit')->name('edit')->middleware('can:M');
        Route::put('/{eggProduction}', 'update')->name('update')->middleware('can:M');
        Route::put('/{eggProduction}/tri', 'updateTri')->name('update-tri')->middleware('can:M');
        Route::delete('/{eggProduction}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // Câblée sur `store`, méthode inexistante : la seule action du contrôleur
    // s'appelle storeMovement(). Tout appel finissait en erreur serveur.
    Route::post('/egg-movements/store', [EggMovementController::class, 'storeMovement'])->name('egg-movements.store')->middleware(['can:C', 'can:M']);

    // ─── COLLECTE DE LAIT (laiterie caprine) ───
    Route::prefix('milk-productions')->name('milk-productions.')->controller(MilkProductionController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:production.L');
        Route::get('/create', 'create')->name('create')->middleware('can:production.C');
        Route::post('/', 'store')->name('store')->middleware('can:production.C');
        Route::get('/{milkProduction}/edit', 'edit')->name('edit')->middleware('can:production.M');
        Route::put('/{milkProduction}', 'update')->name('update')->middleware('can:production.M');
        Route::delete('/{milkProduction}', 'destroy')->name('destroy')->middleware('can:production.S');
    });

    // ─── SANTÉ & PROPHYLAXIE ───
    Route::prefix('health')->name('health.')->controller(HealthController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{health}/edit', 'edit')->name('edit')->middleware('can:M');
        Route::put('/{health}', 'update')->name('update')->middleware('can:M');
        Route::delete('/{health}', 'destroy')->name('destroy')->middleware('can:S');

        // Incidents sanitaires → HealthIncidentController dédié
        Route::get('/incidents', [\App\Http\Controllers\HealthIncidentController::class, 'index'])->name('incidents.index')->middleware('can:L');
        Route::get('/incidents/create', [\App\Http\Controllers\HealthIncidentController::class, 'index'])->name('incidents.create')->middleware(['can:C', 'can:L']);
        Route::get('/incidents/{incident}', [\App\Http\Controllers\HealthIncidentController::class, 'show'])->name('incidents.show')->where('incident', '[0-9]+')->middleware('can:L');
        Route::post('/incidents', [\App\Http\Controllers\HealthIncidentController::class, 'store'])->name('incidents.store')->middleware('can:C');
        Route::put('/incidents/{incident}/diagnose', [\App\Http\Controllers\HealthIncidentController::class, 'diagnose'])->name('incidents.diagnose')->middleware('can:M');
        Route::patch('/incidents/{incident}/resolve', [\App\Http\Controllers\HealthIncidentController::class, 'resolve'])->name('incidents.resolve')->middleware('can:M');
        Route::patch('/incidents/{incident}/close-fast', [\App\Http\Controllers\HealthIncidentController::class, 'closeFast'])->name('incidents.closeFast')->middleware('can:M');
        Route::patch('/incidents/{incident}/quarantine', [\App\Http\Controllers\HealthIncidentController::class, 'toggleQuarantine'])->name('incidents.quarantine')->middleware('can:M');
    });

    // Verrou de route par verbe (défense en profondeur, en plus des gates du
    // contrôleur) : lecture = L, création = C, édition = M, suppression = S.
    // `show` exclue : le contrôleur ne l'implémente pas. Une route de ressource
    // annonce les sept verbes ; celui-ci n'en sert que six, et l'URL restante
    // menait à une erreur serveur pour qui y arrivait par un lien ou un signet.
    Route::middleware('can:L')->resource('daily-checks', DailyCheckController::class)
        ->except(['show'])
        ->middlewareFor(['create', 'store'], 'can:C')
        ->middlewareFor(['edit', 'update'], 'can:M')
        ->middlewareFor('destroy', 'can:S');

    /*
     * ─── PROTOCOLES ───
     *
     * Chaque route porte le verrou de SON geste, celui que le contrôleur exige
     * déjà : export = L (c'est une lecture), import/duplication = C, ajout
     * d'étape = M (on modifie un protocole existant), suppression d'étape = S.
     *
     * Ces cinq routes étaient groupées derrière un `can:C` unique. Le verrou de
     * route contredisait donc le contrôleur sur TROIS d'entre elles, et dans les
     * deux sens :
     *
     *   • un rôle L+S — qui détient le droit de supprimer qu'exige
     *     `destroyStep` — était REFUSÉ par la route, faute de C. La personne
     *     autorisée à supprimer ne pouvait pas supprimer ;
     *   • un rôle L seul ne pouvait pas EXPORTER un protocole, alors qu'exporter
     *     est une lecture et que le contrôleur ne demande que L.
     *
     * Le groupe juste en dessous énonce pourtant la règle mot pour mot :
     * « Verrou de route par verbe (défense en profondeur) : store = C, édition
     * = M, suppression = S ». Elle valait pour la ressource, pas pour ces
     * cinq-là.
     */
    Route::middleware('auth')->group(function () {
        Route::get('/protocols/export/{protocol}', [ProtocolController::class, 'export'])
            ->name('protocols.export')->middleware('can:L');
        Route::post('/protocols/import', [ProtocolController::class, 'import'])
            ->name('protocols.import')->middleware('can:C');
        Route::post('/protocols/{protocol}/duplicate', [ProtocolController::class, 'duplicate'])
            ->name('protocols.duplicate')->middleware('can:C');
        Route::post('/protocols/{protocol}/add-step', [ProtocolController::class, 'addStep'])
            ->name('protocols.addStep')->middleware('can:M');
        Route::delete('/step/{step}', [ProtocolController::class, 'destroyStep'])
            ->name('protocols.destroyStep')->middleware('can:S');
    });

    // Verrou de route par verbe (défense en profondeur) : store = C, édition = M,
    // suppression = S ; lecture (index/show) au niveau L.
    // `create` exclue : non implémentée. Un protocole se crée depuis la liste.
    Route::middleware(['auth', 'can:L'])->resource('protocols', ProtocolController::class)
        ->except(['create'])
        ->middlewareFor('store', 'can:C')
        ->middlewareFor(['edit', 'update'], 'can:M')
        ->middlewareFor('destroy', 'can:S');

    // ─── API INDEXEDDB (données du mode terrain) ───
    Route::middleware(['force.json', 'auth'])->prefix('api/offline')->name('offline.')->group(function () {
        // Controllers optimisés (colonnes limitées, sync incrémentale)
        Route::get('/batches', [BatchController::class, 'getOfflineBatches'])->name('batches');
        Route::get('/buildings', [BuildingController::class, 'getOfflineBuildings'])->name('buildings');

        // Référentiels simples (colonnes déjà limitées ou petites tables).
        //
        // GARDE `elevage.L`, alors que ces cinq-là n'en avaient AUCUNE : le groupe
        // ne demandait qu'un compte authentifié. Tout utilisateur du site —
        // caissier, profil en lecture seule, ouvrier dont la matrice est
        // entièrement décochée — pouvait donc récupérer et mettre en cache dans
        // son navigateur l'annuaire nominatif du personnel actif, les téléphones
        // des fournisseurs et l'inventaire complet. Leurs trois voisins
        // (`batches`, `buildings`, `clients`) vérifiaient bien un module.
        //
        // POURQUOI `elevage.L` ET NON LE MODULE D'ORIGINE (rh, annuaire,
        // logistique) : ces listes ne sont pas des écrans, ce sont les SÉLECTEURS
        // des formulaires du mode terrain — le responsable d'une bande
        // (batches/create), l'aliment d'un pointage (daily-checks/create). Les
        // verrouiller sur leur module d'origine viderait le sélecteur d'un
        // technicien qui a le droit de créer une bande sans avoir accès aux
        // fiches du personnel : le défaut « liste d'employés vide » que
        // l'exploitation a déjà signalé. `elevage.L` est le droit que possède
        // tout écran consommateur, et il ferme la porte à ceux qui n'en sont pas.
        Route::middleware('can:elevage.L')->group(function () {
            Route::get('/employees', fn() => \App\Models\Employee::active()
                ->get(['id', 'first_name', 'last_name', 'job_title as position']))->name('employees');
            Route::get('/providers', fn() => \App\Models\Provider::where('status', 'Actif')
                ->get(['id', 'name', 'phone']))->name('providers');
            Route::get('/protocols', fn() => \App\Models\Protocol::all(['id', 'name', 'type']))->name('protocols');
            Route::get('/norms', fn() => \App\Models\ProductionNorm::select('id', 'model_name', 'batch_type')
                ->distinct()->get())->name('norms');
            Route::get('/stocks', fn() => \App\Models\Stock::all(['id', 'item_name', 'current_quantity', 'category', 'unit']))->name('stocks');
        });
        Route::get('/clients', [ClientController::class, 'getOfflineClients'])->name('clients');
    });

    // ─── SYNCHRONISATION OFFLINE → SERVEUR (porte LEGACY, session web) ───
    // Endpoints appelés par sync-engine.js quand le réseau revient.
    // Depuis la fusion A2, la logique vit dans App\Services\Sync\SyncService ;
    // cette passerelle ne fait que traduire l'ancien contrat HTTP.
    // @deprecated → basculera sur /api/v1/sync/push avec la PWA.
    Route::middleware(['force.json', 'auth'])->prefix('api/sync')->name('sync.')->controller(SyncGatewayController::class)->group(function () {
        Route::post('/reconcile', 'reconcile')->name('reconcile');
        Route::post('/daily-checks', 'reconcileDailyCheck')->name('daily_checks');
        Route::post('/egg-collections', 'reconcileEggCollection')->name('egg_collections');
        Route::post('/stock-movements', 'reconcileStockMovement')->name('stock_movements');
        Route::post('/sales', 'reconcileSale')->name('sales');
        Route::post('/expenses', 'reconcileExpense')->name('expenses');
    });

    // ─── ACHATS ALIMENT ───
    Route::prefix('feed-purchases')->name('feed-purchases.')->controller(FeedPurchaseController::class)->group(function () {
        // Pas d'`index`. `create` : la réception hors de la fiche du lot, pour
        // qui réceptionne sans le module Élevage (magasin, provenderie).
        Route::get('/reception', 'create')->name('create')->middleware('can:aliment.receptionner');
        // Provenderie OU magasin (Gate aliment.receptionner), comme au terrain.
        Route::post('/', 'store')->name('store')->middleware('can:aliment.receptionner');
        Route::get('/{feed_purchase}/edit', 'edit')->name('edit')->middleware('can:M');
        Route::put('/{feed_purchase}', 'update')->name('update')->middleware('can:M');
        Route::delete('/{feed_purchase}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // ─── RAPPORTS ───
    Route::prefix('reports')->name('reports.')->controller(ReportController::class)->group(function () {
        // Hub (any-of élevage/finance/admin) + P&L (admin.L) : entrée TRANSVERSE,
        // gates portés par le contrôleur — pas par le can:L de groupe, qui
        // infère « elevage » du préfixe et fermerait la porte aux profils finance.
        Route::get('/', 'index')->name('index');
        // Compte de résultat et flux mensuel des charges : règle « voir
        // l'argent » (finances.voir) — le comptable y a accès, comme dans tout
        // ERP ; ils étaient réservés à l'administration (admin.L).
        Route::get('/profit-loss', 'profitLoss')->name('profit_loss')->middleware('can:finances.voir');
        Route::get('/profit-loss/pdf', 'profitLossPdf')->name('profit_loss.pdf')->middleware('can:finances.voir');
        Route::get('/monthly', 'monthlyExpenses')->name('monthly')->middleware('can:finances.voir');
        Route::get('/monthly/pdf', 'monthlyExpensesPdf')->name('monthly.pdf')->middleware('can:finances.voir');
    });
    Route::prefix('reports')->name('reports.')->controller(ReportController::class)->middleware('can:L')->group(function () {
        Route::get('/technical', 'technicalPerformance')->name('technical');
        Route::get('/technical/pdf', 'technicalPerformancePdf')->name('technical.pdf');
        Route::get('/nursery', 'nurseryReport')->name('nursery');
        Route::get('/nursery/pdf', 'nurseryReportPdf')->name('nursery.pdf');
        Route::get('/health-incidents', 'healthIncidentsReport')->name('health_incidents');
        // Bilan financier sanitaire : règle « voir l'argent » (finances.voir).
        Route::get('/health-finance', 'healthFinancialReport')->name('health_finance')->middleware('can:finances.voir');
        Route::get('/health-finance/pdf', 'healthFinancialReportPdf')->name('health_finance.pdf')->middleware('can:finances.voir');
        Route::get('/gmq', 'gmqReport')->name('gmq');
        Route::get('/gmq/pdf', 'gmqReportPdf')->name('gmq.pdf');
        Route::get('/aquaculture', 'aquacultureReport')->name('aquaculture');
        Route::get('/aquaculture/pdf', 'aquacultureReportPdf')->name('aquaculture.pdf');
    });

    // ──────────────────────────────────────────────
    // VENTES & FACTURATION
    // ──────────────────────────────────────────────

    // ─── CLIENTS ───
    // Clients = TIERS partagés : lecture/création/édition ouvertes au module
    // Commerce OU Annuaire (gates composites clients.*). Le relevé (financier),
    // la suppression et le crédit restent gardés par commerce.* .
    Route::prefix('clients')->name('clients.')->controller(ClientController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:clients.read');
        Route::get('/create', 'create')->name('create')->middleware('can:clients.create');
        Route::post('/', 'store')->name('store')->middleware('can:clients.create');
        Route::get('/{client}/statement', 'statement')->name('statement')->middleware('can:L');
        Route::get('/{client}/statement/pdf', 'statementPdf')->name('statement.pdf')->middleware('can:L');
        Route::get('/{client}', 'show')->name('show')->middleware('can:clients.read');
        Route::get('/{client}/edit', 'edit')->name('edit')->middleware('can:clients.modify');
        Route::put('/{client}', 'update')->name('update')->middleware('can:clients.modify');
        Route::delete('/{client}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // ─── VENTES & BONS DE LIVRAISON ───
    // ─── HUB COMMERCE (point d'entrée unifié du module) ───
    Route::get('/commerce', [\App\Http\Controllers\CommerceController::class, 'index'])->name('commerce.index')->middleware('can:L');

    // ─── POINT DE VENTE (POS / caisse, module: commerce) ───
    Route::prefix('pos')->name('pos.')->controller(\App\Http\Controllers\PosController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:C');
        Route::post('/checkout', 'checkout')->name('checkout')->middleware('can:C');
        Route::post('/clients', 'storeClient')->name('clients.store'); // autorisation gérée dans le contrôleur (JSON 403)
        Route::get('/receipt/{sale}', 'receipt')->name('receipt')->middleware('can:C');
        Route::post('/encash/{sale}', 'encash')->name('encash')->middleware('can:C');
        Route::get('/report', 'report')->name('report')->middleware('can:L');
    });

    // ─── SESSIONS DE CAISSE (ouverture/clôture + comptage, module: commerce) ───
    Route::prefix('cash-register')->name('cash-register.')->controller(\App\Http\Controllers\CashRegisterController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::post('/open', 'open')->name('open')->middleware('can:C');
        Route::post('/{session}/close', 'close')->name('close')->middleware('can:C');
    });

    // ─── JOURNAL DES AVOIRS (retours, module: commerce) ───
    Route::prefix('returns')->name('returns.')->controller(\App\Http\Controllers\SaleReturnController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/csv', 'exportCsv')->name('csv')->middleware('can:L');
        Route::get('/pdf', 'exportPdf')->name('pdf')->middleware('can:L');
    });

    // Catalogue d'articles vendables (commerce).
    Route::prefix('products')->name('products.')->controller(\App\Http\Controllers\ProductController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:commerce.L');
        Route::get('/create', 'create')->name('create')->middleware('can:commerce.C');
        Route::post('/', 'store')->name('store')->middleware('can:commerce.C');
        Route::get('/{product}/edit', 'edit')->name('edit')->middleware('can:commerce.M');
        Route::put('/{product}', 'update')->name('update')->middleware('can:commerce.M');
        Route::delete('/{product}', 'destroy')->name('destroy')->middleware('can:commerce.S');
    });

    Route::prefix('sales')->name('sales.')->controller(SaleController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');

        // Recouvrement : encours en retard + relances de paiement.
        Route::get('/receivables', [\App\Http\Controllers\ReceivablesController::class, 'index'])->name('receivables')->middleware('can:L');
        Route::post('/receivables/{sale}/remind', [\App\Http\Controllers\ReceivablesController::class, 'remind'])->name('receivables.remind')->where('sale', '[0-9]+')->middleware('can:M');

        // Groupes de prix (tarifs) — gestion + suggestion de prix pour le formulaire.
        Route::get('/price-lists', [\App\Http\Controllers\SalePriceListController::class, 'index'])->name('price-lists')->middleware('can:M');
        Route::post('/price-lists', [\App\Http\Controllers\SalePriceListController::class, 'store'])->name('price-lists.store')->middleware('can:M');
        Route::put('/price-lists/{priceList}', [\App\Http\Controllers\SalePriceListController::class, 'updateItems'])->name('price-lists.update')->middleware('can:M');
        Route::get('/suggest-price', [\App\Http\Controllers\SalePriceListController::class, 'suggest'])->name('suggest-price')->middleware('can:L');
        Route::get('/catalog-prices', [\App\Http\Controllers\SalePriceListController::class, 'catalogPrices'])->name('catalog-prices')->middleware('can:L');

        Route::get('/{sale}', 'show')->name('show')->middleware('can:L');
        Route::get('/{sale}/print', 'print')->name('print')->middleware('can:L');
        Route::put('/{sale}/validate', 'validate')->name('validate')->middleware('can:M');
        Route::put('/{sale}/deliver', 'deliver')->name('deliver')->middleware('can:M');
        Route::put('/{sale}/cancel', 'cancel')->name('cancel')->middleware('can:S');
        // Retours client & remboursements (avoirs).
        Route::get('/{sale}/return', [\App\Http\Controllers\SaleReturnController::class, 'create'])->name('return.create')->middleware('can:M');
        Route::post('/{sale}/return', [\App\Http\Controllers\SaleReturnController::class, 'store'])->name('return.store')->middleware('can:M');
    });

    // ─── PAIEMENTS / ENCAISSEMENTS ───
    Route::prefix('payments')->name('payments.')->controller(PaymentController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::post('/{payment}/annuler', [\App\Http\Controllers\AnnulationController::class, 'encaissement'])->name('annuler')->middleware('can:S');
    });

    // ─── REGISTRE DES DÉPENSES (module: depenses) ───
    // ─── TRÉSORERIE (comptes Caisse / Mobile Money / Banque, module: depenses) ───
    Route::prefix('treasury')->name('treasury.')->controller(\App\Http\Controllers\TreasuryController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/report', 'report')->name('report')->middleware('can:L');
        Route::get('/report/csv', 'reportCsv')->name('report.csv')->middleware('can:L');
        Route::get('/report/pdf', 'reportPdf')->name('report.pdf')->middleware('can:L');
        Route::post('/account', 'storeAccount')->name('account.store')->middleware('can:C');
        Route::post('/mapping', 'updateMapping')->name('mapping')->middleware('can:C');
        Route::post('/transfer', 'transfer')->name('transfer')->middleware('can:C');
        Route::get('/{account}', 'show')->name('show')->middleware('can:L');
        Route::post('/{account}/movement', 'storeMovement')->name('movement')->middleware('can:C');
        // Vérification du solde face au grand-livre : le garde-fou anti-dérive
        // existait au modèle depuis l'origine sans qu'aucun chemin n'y mène.
        Route::post('/{account}/verify-balance', 'verifyBalance')->name('verify-balance')->middleware('can:M');
        // Édition / suppression d'un compte (module Trésorerie).
        Route::put('/{account}', 'updateAccount')->name('account.update')->middleware('can:M');
        Route::delete('/{account}', 'destroyAccount')->name('account.destroy')->middleware('can:S');
    });

    // ─── HUB FINANCE (point d'entrée unifié Dépenses/Achats + Trésorerie) ───
    // Pas de can:L de groupe : il inférerait « depenses » du préfixe et
    // fermerait la porte aux profils Trésorerie seule. Le gate any-of
    // (depenses.L OU tresorerie.L) est porté par le contrôleur.
    Route::get('/finance', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finance.index');

    // ─── HUBS DE MODULES (points d'entrée unifiés : KPIs + accès groupés) ───
    Route::get('/elevage', [\App\Http\Controllers\ElevageHubController::class, 'index'])->name('elevage.index')->middleware('can:L');
    Route::get('/productions', [\App\Http\Controllers\ProductionHubController::class, 'index'])->name('productions.index')->middleware('can:L');
    Route::get('/annuaire', [\App\Http\Controllers\AnnuaireHubController::class, 'index'])->name('annuaire.index')->middleware('can:L');
    Route::get('/rh', [\App\Http\Controllers\RhHubController::class, 'index'])->name('rh.index')->middleware('can:L');
    Route::get('/logistique', [\App\Http\Controllers\LogistiqueHubController::class, 'index'])->name('logistique.index')->middleware('can:L');

    // ─── ACHATS FOURNISSEURS & DETTES (compte à payer, module: depenses) ───
    Route::prefix('purchases')->name('purchases.')->controller(\App\Http\Controllers\SupplierInvoiceController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/provider/{provider}/statement', 'statement')->name('statement')->middleware('can:L');
        Route::get('/provider/{provider}/statement/pdf', 'statementPdf')->name('statement.pdf')->middleware('can:L');
        Route::get('/{invoice}', 'show')->name('show')->middleware('can:L');
        Route::put('/{invoice}/validate', 'validateInvoice')->name('validate')->middleware('can:M');
        Route::put('/{invoice}/cancel', 'cancel')->name('cancel')->middleware('can:M');
        Route::post('/{invoice}/pay', 'pay')->name('pay')->middleware('can:C');
    });

    Route::prefix('expenses')->name('expenses.')->controller(ExpenseController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{expense}', 'show')->name('show')->middleware('can:L');
        Route::get('/{expense}/justificatif', 'downloadJustificatif')->name('justificatif')->middleware('can:L');
        Route::get('/{expense}/edit', 'edit')->name('edit')->middleware('can:M');
        Route::put('/{expense}', 'update')->name('update')->middleware('can:M');
        Route::put('/{expense}/approve', 'approve')->name('approve')->middleware('can:M');
        Route::put('/{expense}/cancel', 'cancel')->name('cancel')->middleware('can:M');
        Route::delete('/{expense}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // ─── SUIVI BUDGÉTAIRE (module: depenses — contrôle d'accès dans le contrôleur) ───
    Route::prefix('budgets')->name('budgets.')->controller(\App\Http\Controllers\BudgetController::class)->group(function () {
        // Verrou de route explicite (module depenses) en plus des gates du
        // contrôleur : défense en profondeur, aucune route ouverte.
        Route::get('/', 'index')->name('index')->middleware('can:depenses.L');
        Route::get('/export', 'export')->name('export')->middleware('can:depenses.L');
        Route::get('/export-pdf', 'exportPdf')->name('export-pdf')->middleware('can:depenses.L');
        Route::post('/', 'store')->name('store')->middleware('can:depenses.M');
        Route::post('/copy-previous', 'copyPrevious')->name('copy-previous')->middleware('can:depenses.M');
    });

    // ──────────────────────────────────────────────
    // LOGISTIQUE & ANTI-FRAUDE (Three-Way Matching)
    // ──────────────────────────────────────────────

    // ─── EXPÉDITIONS & RÉCEPTIONS ───
    Route::prefix('dispatches')->name('dispatches.')->controller(DispatchController::class)->group(function () {
        // Rapports d'écart (AVANT les routes à paramètre pour éviter le conflit {dispatch})
        Route::get('/reports/discrepancies', 'discrepancies')->name('discrepancies')->middleware('can:L');
        Route::put('/reports/{report}/resolve', 'resolveDiscrepancy')->name('discrepancy.resolve')->middleware('can:S');

        // CRUD Expéditions
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{dispatch}/label', [TraceabilityController::class, 'dispatchLabel'])->name('label')->where('dispatch', '[0-9]+')->middleware('can:L');
        Route::get('/{dispatch}', 'show')->name('show')->middleware('can:L');

        // Réception (saisie par le magasin). L'accès est gouverné DANS le
        // contrôleur (canReceive) : le récepteur DÉSIGNÉ à l'expédition peut
        // valider même sans logistique.M, et un responsable logistique.M reste
        // habilité en secours. L'anti-fraude expéditeur ≠ récepteur est appliquée
        // dans ValidateReception.
        Route::get('/{dispatch}/reception', 'showReceptionForm')->name('reception.create');
        Route::post('/{dispatch}/reception', 'storeReception')->name('reception.store');
        Route::post('/receptions/{reception}/annuler', [\App\Http\Controllers\AnnulationController::class, 'receptionExpedition'])->name('reception.annuler')->middleware('can:S');
        Route::post('/{dispatch}/annuler', [\App\Http\Controllers\AnnulationController::class, 'expedition'])->name('annuler')->middleware('can:S');
    });

    // ──────────────────────────────────────────────
    // EAU & ÉNERGIE
    // ──────────────────────────────────────────────

    // ─── RESSOURCES EAU & ÉNERGIE ───
    Route::prefix('utilities')->name('utilities.')->controller(UtilityController::class)->group(function () {
        Route::get('/dashboard', 'dashboard')->name('dashboard')->middleware('can:L');

        // Sources d'eau
        Route::get('/water-sources', 'waterSources')->name('water.sources')->middleware('can:L');
        Route::post('/water-sources', 'storeWaterSource')->name('water.sources.store')->middleware('can:C');
        Route::get('/water-sources/{source}/edit', 'editWaterSource')->name('water.sources.edit')->middleware('can:M');
        Route::put('/water-sources/{source}', 'updateWaterSource')->name('water.sources.update')->middleware('can:M');
        Route::delete('/water-sources/{source}', 'destroyWaterSource')->name('water.sources.destroy')->middleware('can:S');
        Route::post('/water-readings', 'storeWaterReading')->name('water.readings.store')->middleware('can:C');
        Route::post('/water-sources/{source}/refill', 'refillWaterSource')->name('water.sources.refill')->middleware('can:C');
        Route::post('/water-refills/{releve}/annuler', [\App\Http\Controllers\AnnulationController::class, 'ravitaillement'])->name('water.refills.annuler')->middleware('can:S');

        // Sources d'énergie
        Route::get('/energy-sources', 'energySources')->name('energy.sources')->middleware('can:L');
        Route::post('/energy-sources', 'storeEnergySource')->name('energy.sources.store')->middleware('can:C');
        Route::get('/energy-sources/{source}/edit', 'editEnergySource')->name('energy.sources.edit')->middleware('can:M');
        Route::put('/energy-sources/{source}', 'updateEnergySource')->name('energy.sources.update')->middleware('can:M');
        Route::delete('/energy-sources/{source}', 'destroyEnergySource')->name('energy.sources.destroy')->middleware('can:S');
        Route::post('/energy-readings', 'storeEnergyReading')->name('energy.readings.store')->middleware('can:C');
        Route::put('/energy-sources/{source}/maintenance', 'recordMaintenance')->name('energy.maintenance')->middleware('can:M');
        Route::get('/energy-sources/{source}/logs', 'assetLogs')->name('energy.logs')->middleware('can:L');

        // Achats carburant
        Route::get('/fuel-purchases', 'fuelPurchases')->name('fuel.index')->middleware('can:L');
        Route::post('/fuel-purchases', 'storeFuelPurchase')->name('fuel.store')->middleware('can:C');
        Route::get('/fuel-purchases/{purchase}/edit', 'editFuelPurchase')->name('fuel.edit')->middleware('can:M');
        Route::put('/fuel-purchases/{purchase}', 'updateFuelPurchase')->name('fuel.update')->middleware('can:M');
        Route::delete('/fuel-purchases/{purchase}', 'destroyFuelPurchase')->name('fuel.destroy')->middleware('can:S');
    });

    // ─── NOTIFICATIONS WHATSAPP ───
    Route::prefix('notifications')->name('notifications.')->controller(NotificationController::class)->group(function () {
        Route::get('/preferences', 'preferences')->name('preferences')->middleware('can:L');
        // ÉCRITURES en M, pas en L. Enregistrer des préférences est une
        // modification ; envoyer un test consomme des crédits SMS/e-mail réels.
        // Les garder en L laissait n'importe quel lecteur reconfigurer les
        // alertes de la ferme et vider le crédit de messagerie.
        Route::put('/preferences', 'updatePreferences')->name('preferences.update')->middleware('can:M');
        Route::post('/test', 'sendTest')->name('test')->middleware(['can:M', 'can:S']);
        Route::post('/test-sms', 'sendTestSms')->name('test_sms')->middleware('can:M');
        Route::post('/test-mail', 'sendTestMail')->name('test_mail')->middleware('can:M');
        Route::get('/logs', 'logs')->name('logs')->middleware('can:S');
        // Journal d'audit (qui a modifié quoi) — lecture seule, admin.
        Route::get('/audit', [\App\Http\Controllers\AuditLogController::class, 'index'])->name('audit')->middleware('can:admin.S');
        // Modèles de messages éditables (admin).
        // MODÈLES DE MESSAGES — un seul droit, explicite : `admin.S`.
        //
        // Ces trois routes portaient le gate GÉNÉRIQUE `can:S`, que le préfixe
        // `notifications.` résout en `notifications.S` (cf. Module::routePrefixMap).
        // Or le contrôleur exige `admin.S`, et la vue n'affiche le lien qu'à
        // `admin.S`. Trois déclarations, deux droits différents : un rôle ayant
        // admin.S sans notifications.S VOYAIT le bouton « Modèles de messages » et
        // se prenait un 403 en cliquant. Un bouton visible qui refuse use la
        // confiance plus qu'un bouton absent.
        //
        // On retient `admin.S`, le droit déjà exigé par les deux autres
        // déclarations : aligner sur l'autre aurait ouvert l'écran à des rôles que
        // personne n'a décidé d'y admettre.
        Route::get('/templates', [NotificationTemplateController::class, 'index'])->name('templates')->middleware('can:admin.S');
        Route::put('/templates/{template}', [NotificationTemplateController::class, 'update'])->name('templates.update')->middleware('can:admin.S');
        Route::put('/templates/{template}/reset', [NotificationTemplateController::class, 'reset'])->name('templates.reset')->middleware('can:admin.S');
        // Essai d'un modèle : teste la configuration ET le texte enregistré. Les
        // essais existants envoient un texte codé en dur, donc ne disent rien des
        // modèles — on pouvait garder un modèle troué sans jamais le voir.
        Route::post('/templates/{template}/test', [NotificationTemplateController::class, 'sendTest'])->name('templates.test')->middleware('can:admin.S');
        // Cloche in-app : gérer ses propres notifications (aucun droit module requis).
        // Le centre d'alertes personnel n'est pas « notifications.logs » : celui-ci
        // est le journal des messages SORTANTS, réservé aux administrateurs.
        Route::get('/', 'index')->name('index');
        Route::post('/read-all', 'markAllRead')->name('read-all');
        Route::get('/{id}/read', 'markRead')->name('read');
    });

    // ──────────────────────────────────────────────
    // PLANIFICATION DES BANDES
    // ──────────────────────────────────────────────

    Route::prefix('planning')->name('planning.')->controller(PlanningController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/create', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{plan}', 'show')->name('show')->middleware('can:L');
        Route::get('/{plan}/activate', 'activateForm')->name('activate')->middleware('can:M');
        Route::put('/{plan}/status', 'updateStatus')->name('status')->middleware('can:M');
        Route::delete('/{plan}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // ──────────────────────────────────────────────
    // ABATTOIR & TRANSFORMATION
    // ──────────────────────────────────────────────

    Route::prefix('slaughter')->name('slaughter.')->controller(SlaughterController::class)->group(function () {
        Route::get('/dashboard', 'dashboard')->name('dashboard')->middleware('can:L');

        // Ordres d'abattage
        Route::get('/orders/create', 'createOrder')->name('orders.create')->middleware('can:C');
        Route::post('/orders', 'storeOrder')->name('orders.store')->middleware('can:C');
        Route::patch('/orders/{order}/cancel', 'cancelOrder')->name('orders.cancel')->middleware('can:M');

        // Blocage / libération qualité (RG-02/RG-03) — libération réservée
        // au niveau QUALITÉ (S), motif obligatoire dans les deux sens.
        Route::get('/orders/{order}/tracabilite', 'traceability')->name('orders.traceability')->middleware('can:L');
        Route::patch('/orders/{order}/block', 'blockOrder')->name('orders.block')->middleware('can:M');
        Route::patch('/orders/{order}/release', 'releaseOrder')->name('orders.release')->middleware('can:S');

        // Réception du vif (CCP 1) — registre IMMUABLE : pas d'edit/update/destroy.
        Route::get('/receptions', [\App\Http\Controllers\SlaughterReceptionController::class, 'index'])->name('receptions.index')->middleware('can:L');
        Route::get('/receptions/create', [\App\Http\Controllers\SlaughterReceptionController::class, 'create'])->name('receptions.create')->middleware('can:C');
        Route::post('/receptions', [\App\Http\Controllers\SlaughterReceptionController::class, 'store'])->name('receptions.store')->middleware('can:C');
        Route::post('/receptions/{reception}/annuler', [\App\Http\Controllers\AnnulationController::class, 'receptionVif'])->name('receptions.annuler')->middleware('can:S');

        // Registres HACCP (CCP, températures, nettoyage) — INSERT-ONLY (RG-06).
        Route::get('/registres', [\App\Http\Controllers\HaccpRegisterController::class, 'registersHub'])->name('registres.index')->middleware('can:L');
        Route::get('/registres/ccp', [\App\Http\Controllers\HaccpRegisterController::class, 'ccpIndex'])->name('registres.ccp')->middleware('can:L');
        Route::get('/registres/ccp/create', [\App\Http\Controllers\HaccpRegisterController::class, 'ccpCreate'])->name('registres.ccp.create')->middleware('can:C');
        Route::post('/registres/ccp', [\App\Http\Controllers\HaccpRegisterController::class, 'ccpStore'])->name('registres.ccp.store')->middleware('can:C');
        Route::get('/registres/temperatures', [\App\Http\Controllers\HaccpRegisterController::class, 'temperatureIndex'])->name('registres.temperatures')->middleware('can:L');
        Route::post('/registres/temperatures', [\App\Http\Controllers\HaccpRegisterController::class, 'temperatureStore'])->name('registres.temperatures.store')->middleware('can:C');
        Route::post('/registres/temperatures/tournee', [\App\Http\Controllers\HaccpRegisterController::class, 'temperatureStoreBatch'])->name('registres.temperatures.batch')->middleware('can:C');
        Route::get('/registres/nettoyage', [\App\Http\Controllers\HaccpRegisterController::class, 'cleaningIndex'])->name('registres.nettoyage')->middleware('can:L');
        Route::post('/registres/nettoyage', [\App\Http\Controllers\HaccpRegisterController::class, 'cleaningStore'])->name('registres.nettoyage.store')->middleware('can:C');
        Route::post('/registres/nettoyage/tournee', [\App\Http\Controllers\HaccpRegisterController::class, 'cleaningStoreBatch'])->name('registres.nettoyage.batch')->middleware('can:C');
        Route::get('/registres/sous-produits', [\App\Http\Controllers\HaccpRegisterController::class, 'byproductsIndex'])->name('registres.sous_produits')->middleware('can:L');
        Route::post('/registres/sous-produits', [\App\Http\Controllers\HaccpRegisterController::class, 'byproductsStore'])->name('registres.sous_produits.store')->middleware('can:C');
        Route::post('/registres/sous-produits/tournee', [\App\Http\Controllers\HaccpRegisterController::class, 'byproductsStoreBatch'])->name('registres.sous_produits.batch')->middleware('can:C');
        Route::get('/registres/export', [\App\Http\Controllers\HaccpRegisterController::class, 'export'])->name('registres.export')->middleware('can:L');

        // Exécution abattage
        Route::get('/orders/{order}/execute', 'showExecuteForm')->name('execute.form')->middleware('can:M');
        Route::post('/orders/{order}/execute', 'executeSlaughter')->name('execute.store')->middleware('can:M');
        Route::post('/orders/{order}/annuler-abattage', [\App\Http\Controllers\AnnulationController::class, 'abattage'])->name('execute.annuler')->middleware('can:S');

        // Découpe
        Route::get('/orders/{order}/cutting', 'showCuttingForm')->name('cutting.form')->middleware('can:C');
        Route::post('/orders/{order}/cutting', 'storeCutting')->name('cutting.store')->middleware('can:C');
        Route::post('/decoupes/{session}/annuler', [\App\Http\Controllers\AnnulationController::class, 'decoupe'])->name('cutting.annuler')->middleware('can:S');

        // Recettes de désassemblage (BOM inversée) — paramétrage par ferme.
        Route::get('/recipes', [\App\Http\Controllers\CuttingRecipeController::class, 'index'])->name('recipes.index')->middleware('can:L');
        Route::post('/recipes/seed/{family}', [\App\Http\Controllers\CuttingRecipeController::class, 'seed'])->name('recipes.seed')->middleware('can:M');
        Route::get('/recipes/{recipe}', [\App\Http\Controllers\CuttingRecipeController::class, 'edit'])->name('recipes.edit')->middleware('can:M');
        Route::put('/recipes/{recipe}', [\App\Http\Controllers\CuttingRecipeController::class, 'update'])->name('recipes.update')->middleware('can:M');
        Route::post('/recipes/{recipe}/lines', [\App\Http\Controllers\CuttingRecipeController::class, 'storeLine'])->name('recipes.lines.store')->middleware('can:M');
        Route::delete('/recipes/{recipe}/lines/{line}', [\App\Http\Controllers\CuttingRecipeController::class, 'destroyLine'])->name('recipes.lines.destroy')->middleware('can:M');

        // Clôture de cycle (checklist HACCP / déchets de fin de cycle)
        Route::get('/orders/{order}/closure', 'showClosureForm')->name('closure.form')->middleware('can:M');
        Route::post('/orders/{order}/closure', 'storeClosure')->name('closure.store')->middleware('can:M');

        // Transformation
        Route::get('/transform', 'showTransformForm')->name('transform.form')->middleware('can:C');
        Route::post('/transform', 'storeTransformation')->name('transform.store')->middleware('can:C');
        Route::patch('/transform/{transformation}/complete', 'completeTransformation')->name('transform.complete')->middleware('can:M');

        // Stock produits finis
        Route::get('/finished-products', 'finishedProducts')->name('finished')->middleware('can:L');
        Route::put('/finished-products/{product}', 'updateProduct')->name('finished.update')->middleware('can:M');
        Route::post('/finished-products/{product}/transfer', 'transferToStock')->name('finished.transfer')->middleware('can:M');
        Route::post('/finished-products/{product}/adjust', 'adjustQuantity')->name('finished.adjust')->middleware('can:M');
        Route::post('/finished-products/{product}/dispose', 'dispose')->name('finished.dispose')->middleware('can:M');
    });

    // ─── EMPLOYÉS & FOURNISSEURS ───
    // S-17 corrigé : Sortis du bloc can:S.
    // Les controllers gèrent les permissions fines en interne :
    //   EmployeeController::index() → Gate::denies('L')
    //   EmployeeController::store() → Form Request authorize() → Gate::allows('C')
    //   EmployeeController::destroy() → Gate::denies('S')
    // Verrou de route par verbe (défense en profondeur, en plus des gates du
    // contrôleur/FormRequests) : L/C/M/S sur le module annuaire.
    // ─── CONTRATS À TERME (CDD / Journalier) : prolonger ou notifier la fin ───
    // Déclaré AVANT la resource : /employees/contracts serait sinon capté par
    // /employees/{employee} (show), et « contracts » cherché comme un matricule.
    // Lecture en L, décisions en M — décider de l'avenir d'un contrat n'est pas
    // une consultation.
    Route::controller(EmployeeContractController::class)->group(function () {
        Route::get('/employees/contracts', 'index')->name('employees.contracts.index')->middleware('can:L');
        Route::post('/employees/{employee}/contract/prolong', 'prolong')->name('employees.contracts.prolong')->middleware('can:M');
        Route::post('/employees/{employee}/contract/notice', 'notice')->name('employees.contracts.notice')->middleware('can:M');
        // Régularisation en lot des contrats entrés en base avant l'introduction
        // du terme : sans date, ils n'entrent dans aucune fenêtre d'échéance.
        Route::post('/employees/contracts/backfill', 'backfill')->name('employees.contracts.backfill')->middleware('can:M');
    });

    Route::middleware('can:L')->resource('employees', EmployeeController::class)
        ->middlewareFor(['create', 'store'], 'can:C')
        ->middlewareFor(['edit', 'update'], 'can:M')
        ->middlewareFor('destroy', 'can:S');
    Route::put('/employees/{id}/status', [EmployeeController::class, 'updateStatus'])->name('employees.status')->middleware('can:M');

    // ─── AFFECTATION AUX SITES : mutation et mise à disposition ───
    Route::controller(\App\Http\Controllers\EmployeeAssignmentController::class)->group(function () {
        Route::post('/employees/{employee}/transfer', 'transfer')->name('employees.transfer')->middleware('can:S');
        Route::post('/employees/{employee}/lend', 'lend')->name('employees.lend')->middleware('can:M');
        Route::post('/assignments/{assignment}/end', 'end')->name('employees.assignment.end')->middleware('can:M');
    });

    // ─── ESPACE EMPLOYÉ : gestion du compte de connexion (réservé admin.S) ───
    // Verrou de route explicite : création/gestion d'identités = admin.S.
    Route::controller(EmployeeAccessController::class)->middleware('can:admin.S')->group(function () {
        // Liaison en masse (littérale, avant les routes {employee}).
        Route::post('/employees/access/bulk', 'bulkStore')->name('employees.access.bulk');
        Route::post('/employees/{employee}/access', 'store')->name('employees.access.store');
        Route::put('/employees/{employee}/access', 'update')->name('employees.access.update');
        Route::put('/employees/{employee}/access/password', 'resetPassword')->name('employees.access.password');
    });

    // Verrou de route par verbe (annuaire) : L/C/M/S en défense en profondeur.
    Route::middleware('can:L')->resource('providers', ProviderController::class)
        ->middlewareFor(['create', 'store'], 'can:C')
        ->middlewareFor(['edit', 'update'], 'can:M')
        ->middlewareFor('destroy', 'can:S');
    // S-18 corrigé : une seule route PUT (sémantiquement correct pour changement d'état)
    Route::put('/providers/{provider}/blacklist', [ProviderController::class, 'blacklist'])->name('providers.blacklist')->middleware('can:M');

    // Référentiel des NORMES zootechniques : rattaché à l'ÉLEVAGE (il est
    // consulté depuis les lots, « Référentiel Normes »), donc préfixe/nom
    // batches.norms.* → fil d'Ariane « Lots › Normes » et retour vers les
    // lots, et NON vers l'admin.
    //
    // VERROU PAR VERBE, et non par groupe. Hériter du `can:S` de
    // l'administration verrouillait aussi la CONSULTATION : l'écran des lots
    // offrait le bouton « Référentiel Normes » sous `@can('elevage.C')`, et
    // le rôle à qui il l'offrait était refusé en cliquant dessus. Le lecteur,
    // lui, voit déjà ces objectifs sur la fiche du lot — `BatchController::show`
    // (can:L) bâtit la courbe de poids sur eux — mais ne pouvait pas ouvrir
    // la table qui les porte, donc pas savoir contre quoi son lot est jugé.
    //
    // On applique la règle que ce fichier énonce plus haut : lecture = L,
    // store = C, édition = M, suppression = S. L'IMPORT reste en S — c'est la
    // règle déjà déclarée pour le référentiel normé voisin, et un CSV écrase
    // des lignes existantes en masse.
    Route::prefix('batches/norms')->name('batches.norms.')->controller(ProductionNormController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::post('/import', 'import')->name('import')->middleware('can:S');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        // AVANT `/{norm}`, qui capturerait sinon « strain-cycle ».
        Route::put('/strain-cycle', 'updateStrainCycle')->name('strain_cycle')->middleware('can:M');
        Route::put('/{norm}', 'update')->name('update')->middleware('can:M');
        Route::delete('/{norm}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // ─── ADMINISTRATION (S requis) ───
    Route::middleware('can:S')->group(function () {
        Route::resource('users', UserController::class)->only(['index', 'store', 'destroy']);
        Route::patch('/users/{user}/role', [UserController::class, 'updateRole'])->name('users.update_role');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::patch('/users/{user}/toggle-active', [UserController::class, 'toggleActive'])->name('users.toggle_active');
        Route::put('/users/{user}/password', [UserController::class, 'resetPassword'])->name('users.reset_password');
        Route::post('/roles', [UserController::class, 'storeRole'])->name('roles.store');
        Route::patch('/roles/{role}/workspace', [UserController::class, 'updateRoleWorkspace'])->name('roles.update_workspace');
        Route::delete('/roles/{role}', [UserController::class, 'destroyRole'])->name('roles.destroy');
        Route::post('/roles/module-matrix', [UserController::class, 'updateModuleMatrix'])->name('roles.update_module_matrix');

        // B-19 corrigé : ProductionNormController (pas NormController)
        Route::prefix('admin')->name('admin.')->group(function () {
            // Gestion des espèces (multiespèces) — relève bien de l'administration.
            Route::get('/species', [SpeciesController::class, 'index'])->name('species.index');
            Route::patch('/species/{species}/toggle', [SpeciesController::class, 'toggle'])->name('species.toggle');
            // Durée d'incubation : la seule donnée zootechnique que la ferme doit
            // pouvoir corriger sans nous (un canard de Barbarie incube 35 jours,
            // pas 28). Sans cette route, le référentiel restait en lecture seule.
            Route::patch('/species/{species}/incubation', [SpeciesController::class, 'updateIncubation'])->name('species.incubation')->middleware('can:M');
            Route::delete('/species/{species}', [SpeciesController::class, 'destroy'])->name('species.destroy');
            // Taxonomie animale : espèces et souches paramétrées par l'administrateur.
            Route::post('/species', [SpeciesController::class, 'storeSpecies'])->name('species.store');
            Route::put('/species/{species}', [SpeciesController::class, 'updateSpecies'])->name('species.update');
            Route::post('/species/{species}/breeds', [SpeciesController::class, 'storeBreed'])->name('species.breeds.store');
            Route::put('/breeds/{breed}', [SpeciesController::class, 'updateBreed'])->name('breeds.update');
            Route::patch('/breeds/{breed}/toggle', [SpeciesController::class, 'toggleBreed'])->name('breeds.toggle');
            Route::delete('/breeds/{breed}', [SpeciesController::class, 'destroyBreed'])->name('breeds.destroy');
        });

    });

    // API espèces — référentiel zootechnique consulté depuis les LOTS.
    //
    // Cette route vivait DANS le groupe d'administration : son droit résolu était
    // donc `admin.S`. Un chef de site ayant `elevage.C` recevait un 403 en
    // choisissant une espèce non volaille à la création d'une bande, et l'écran
    // avalait le refus — sélecteur vide, champ obligatoire, bande impossible à
    // créer, sans un mot d'explication.
    //
    // Elle sort du groupe et prend le droit de ce qu'elle décrit : lire le
    // référentiel des types de production relève de l'élevage, pas de
    // l'administration. (L'écran de création n'en dépend plus — il lit la donnée
    // déjà chargée — mais un endpoint dont le droit ment reste un piège.)
    Route::get('/api/species/{species}/production-types', [SpeciesController::class, 'productionTypesForSpecies'])
        ->middleware('can:elevage.L')
        ->name('api.species.production-types');

    // ─── PLANNING TÂCHES OPÉRATIONNELLES ───
    Route::prefix('tasks')->name('tasks.')->controller(TaskController::class)->group(function () {
        // PAS de can:L ici : un technicien doit voir SES tâches sans droit RH.
        // Le contrôleur arbitre — il verrouille la portée sur sa fiche RH tant
        // qu'il n'est pas encadrant (rh.M). Idem pour cocher une tâche : le
        // mobile l'autorisait déjà au titulaire, le web l'exigeait en rh.M.
        Route::get('/', 'index')->name('index');
        // Routes littérales EN PREMIER (avant {task})
        Route::post('/generate', 'generate')->name('generate')->middleware('can:M');
        Route::post('/store', 'storeManual')->name('store')->middleware('can:C');
        // Sa propre liste : tout employé, comme au terrain (CreatePersonalTask).
        Route::post('/personnelle', 'storePersonal')->name('store_personal');
        Route::get('/templates', 'templates')->name('templates')->middleware('can:M');
        Route::post('/templates', 'storeTemplate')->name('templates.store')->middleware('can:M');
        // Routes avec template paramétrisé
        Route::get('/templates/{template}/edit', 'editTemplate')->name('templates.edit')->middleware('can:M');
        Route::put('/templates/{template}', 'updateTemplate')->name('templates.update')->middleware('can:M');
        Route::post('/templates/{template}/toggle', 'toggleTemplate')->name('templates.toggle')->middleware('can:M');
        Route::delete('/templates/{template}', 'destroyTemplate')->name('templates.destroy')->middleware('can:S');
        // Routes avec task paramétrisé EN DERNIER
        Route::get('/{task}/edit', 'edit')->name('edit')->middleware('can:M');
        Route::put('/{task}', 'update')->name('update')->middleware('can:M');
        Route::post('/{task}/complete', 'complete')->name('complete');
        Route::post('/{task}/assign', 'assign')->name('assign')->middleware('can:M');
        Route::delete('/{task}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // ─── REPRISE D'HISTORIQUE CULTURES (import en lot, module: cultures) ───
    Route::prefix('cultures/reprise')->name('crop-backfill.')->controller(\App\Http\Controllers\CropBackfillController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:C');
        Route::get('/modele', 'template')->name('template')->middleware('can:C');
        // Fiche PAPIER : le technicien qui connaît l'historique est au champ,
        // sans ordinateur. Elle s'imprime, se remplit au stylo et revient en
        // photo ; le bureau recopie ensuite dans le classeur.
        Route::get('/fiche', 'fieldSheet')->name('sheet')->middleware('can:L');
        Route::post('/analyse', 'analyse')->name('analyse')->middleware('can:C');
        Route::post('/importer', 'commit')->name('commit')->middleware('can:C');
    });

    // ─── CONSERVATION : lots gardés pour vendre plus tard (module: logistique) ───
    Route::prefix('conservation')->name('stored-lots.')->controller(\App\Http\Controllers\StoredLotController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::get('/nouveau', 'create')->name('create')->middleware('can:C');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/{storedLot}', 'show')->name('show')->middleware('can:L');
        Route::post('/{storedLot}/controle', 'storeCheck')->name('checks.store')->middleware('can:C');
        Route::post('/{storedLot}/cloture', 'close')->name('close')->middleware('can:M');
    });

    // ─── VUE CONSOLIDÉE MULTI-SITES (promoteur) ───
    // Aucun middleware can:* : la page n'appartient à AUCUN module (elle les
    // traverse tous). L'autorisation est portée par ConsolidatedSitesService
    // (propriétaire d'un site OU admin) et le périmètre par le farm_user.
    Route::get('/consolide', [\App\Http\Controllers\ConsolidatedSitesController::class, 'index'])->name('consolide.index');

    // ─── FICHE DE SUIVI HEBDOMADAIRE PAR TECHNICIEN (module: rh) ───
    // Volontairement SANS middleware can:L sur l'index : un technicien consulte
    // SA fiche sans droit RH (auto-suivi du lundi) — le contrôleur arbitre entre
    // « ma fiche » et « toutes les fiches + comparatif ».
    Route::get('/rh/semaine', [\App\Http\Controllers\TechnicianWeekController::class, 'index'])->name('rh.semaine');
    Route::get('/rh/semaine/pdf', [\App\Http\Controllers\TechnicianWeekController::class, 'pdf'])->name('rh.semaine.pdf')->middleware('can:L');

    // ─── PAIE & CONGÉS (RH) ───
    // ─── POINTAGE DE PRÉSENCE (RH léger, module: annuaire) ───
    Route::prefix('attendance')->name('attendance.')->controller(\App\Http\Controllers\AttendanceController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::post('/', 'store')->name('store')->middleware('can:C');
        Route::get('/report', 'report')->name('report')->middleware('can:L');
        Route::get('/report/csv', 'exportCsv')->name('report.csv')->middleware('can:L');
        Route::get('/report/pdf', 'exportPdf')->name('report.pdf')->middleware('can:L');
    });

    Route::prefix('payroll')->name('payroll.')->controller(PayrollController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:L');
        Route::post('/period', 'createPeriod')->name('create-period')->middleware('can:C');
        Route::get('/{period}', 'show')->name('show')->middleware('can:L');
        Route::post('/{period}/generate', 'generate')->name('generate')->middleware('can:M');
        Route::post('/{period}/validate', 'validatePeriod')->name('validate')->middleware('can:S');
        // Retirer une approbation est du RANG de l'approbation : sous `can:M`,
        // un responsable rouvrirait puis modifierait, et le gel des montants
        // validés ne vaudrait pas plus que son absence.
        Route::post('/{period}/reopen', 'reopenPeriod')->name('reopen')->middleware('can:S');
        Route::post('/payslip/{payslip}/line', 'addLine')->name('add-line')->middleware('can:M');
        Route::post('/payslip/{payslip}/overtime', 'recordOvertime')->name('overtime')->middleware('can:M');
        Route::delete('/line/{line}', 'removeLine')->name('remove-line')->middleware('can:M');
        Route::post('/payslip/{payslip}/pay', 'markPaid')->name('mark-paid')->middleware('can:M');
        // Congés
        Route::get('/leaves/manage', 'leaves')->name('leaves')->middleware('can:L');
        Route::post('/leaves', 'storeLeave')->name('leaves.store')->middleware('can:C');
        Route::post('/leaves/{leave}/approve', 'approveLeave')->name('leaves.approve')->middleware('can:S');
        Route::post('/leaves/{leave}/reject', 'rejectLeave')->name('leaves.reject')->middleware('can:S');
        Route::post('/leaves/{leave}/delegate', 'delegateLeaveTasks')->name('leaves.delegate')->middleware('auth');
        Route::post('/leaves/{leave}/end', 'endLeave')->name('leaves.end')->middleware('can:M');
        // Impression & Historique
        Route::get('/payslip/{payslip}/print', 'printPayslip')->name('print')->middleware('can:L');
        Route::get('/employee/{employee}/history', 'employeeHistory')->name('employee-history')->middleware('can:L');
    });

    // ─── PARAMÈTRES SYSTÈME ───
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index')->middleware('can:S');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update')->middleware('can:S');
    Route::get('/settings/logs', [SettingsController::class, 'logs'])->name('settings.logs')->middleware('can:S');

    // ─── LICENCE / ABONNEMENT ───
    // edit : accessible à tout utilisateur connecté (écran de renouvellement) ;
    // update : activation réservée à l'administrateur (contrôle dans le contrôleur).
    Route::get('/license', [\App\Http\Controllers\LicenseController::class, 'edit'])->name('license.edit');
    Route::put('/license', [\App\Http\Controllers\LicenseController::class, 'update'])->name('license.update');

    // ─── SAUVEGARDES (admin) ───
    // Verrou de route explicite admin.S (le préfixe 'backups.' n'est pas dans
    // routePrefixMap : un 'can:S' générique retomberait sur le fallback
    // « au moins un module » — on cible donc admin.S nommément). En défense en
    // profondeur des gates admin.S déjà présentes dans BackupController.
    Route::middleware('can:admin.S')->group(function () {
        Route::get('/backups', [\App\Http\Controllers\BackupController::class, 'index'])->name('backups.index');
        Route::post('/backups/run', [\App\Http\Controllers\BackupController::class, 'run'])->name('backups.run');
        Route::get('/backups/download/{name}', [\App\Http\Controllers\BackupController::class, 'download'])->name('backups.download');
    });

    // ─── MULTI-FERME / MULTI-SITE ───
    Route::prefix('farms')->name('farms.')->controller(FarmController::class)->group(function () {
        Route::get('/', 'index')->name('index')->middleware('can:S');
        Route::post('/', 'store')->name('store')->middleware('can:S');
        Route::put('/{farm}', 'update')->name('update')->middleware('can:S');
        Route::post('/switch', 'switchFarm')->name('switch');
        Route::post('/{farm}/users', 'manageUsers')->name('users')->middleware('can:S');
        // Désactiver / réactiver : l'état existait déjà et était honoré partout,
        // sans qu'aucun écran ne puisse l'écrire.
        Route::patch('/{farm}/active', 'toggleActive')->name('toggleActive')->middleware('can:S');
        // Suppression réservée aux sites VIDES (cf. FarmController::destroy).
        Route::delete('/{farm}', 'destroy')->name('destroy')->middleware('can:S');
    });

    // ─── CORBEILLE ───
    Route::controller(TrashController::class)->group(function () {
        Route::get('/trash', 'index')->name('trash.index')->middleware(['can:L', 'can:S']);
        Route::post('/trash/restore/{type}/{id}', 'restore')->name('trash.restore')->middleware(['can:M', 'can:S']);
        Route::delete('/trash/force-delete/{type}/{id}', 'forceDelete')->name('trash.forceDelete')->middleware('can:S');
        Route::delete('/trash/clear-all', 'clearAll')->name('trash.clearAll')->middleware('can:S');
    });
});

require __DIR__ . '/auth.php';
