<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Gate;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use App\Extensions\OfflineUserProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

/**
 * AppServiceProvider — AviSmart ERP
 *
 * Gates HYBRIDES : Rôle global + Fallback permissions modules
 *
 * Schéma vérifié :
 *   module_permissions : id, role_id (FK), module_id (FK),
 *                        can_read, can_create, can_modify, can_delete
 *   modules            : id, slug, name, icon, color, is_active
 */
class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Sauvegarde préalable de `avismart:reset-test-data`. Liaison plutôt
        // qu'appel direct : les tests la remplacent pour éprouver le refus en
        // cas d'échec. `backup:run` rend FAILURE quand la sauvegarde échoue.
        $this->app->bind(\App\Console\Commands\ResetTestData::SAUVEGARDE, fn () => fn (): bool =>
            \Illuminate\Support\Facades\Artisan::call('backup:run', [
                '--only-db' => true, '--disable-notifications' => true,
            ]) === 0
        );

        Auth::provider('offline_eloquent', function ($app, array $config) {
            return new OfflineUserProvider($app['hash'], $config['model']);
        });
    }

    public function boot(): void
    {
        // ─── UNE SEULE RÈGLE DE MOT DE PASSE ───
        // L'application terrain exigeait 8 caractères AVEC lettres et chiffres ;
        // le web (profil, réinitialisation, création de compte) appelait
        // `Password::defaults()` sans l'avoir jamais réglé — 8 caractères, rien
        // d'autre — et l'assistant d'installation tenait sa propre règle. Un
        // utilisateur pouvait donc choisir au bureau « password », le mot de
        // passe public des comptes de démonstration, que le téléphone lui aurait
        // refusé. Toutes les portes lisent désormais celle-ci, la plus stricte
        // des trois. (Pas de `uncompromised()` : il interroge un service en
        // ligne, et l'installation doit fonctionner sans réseau.)
        \Illuminate\Validation\Rules\Password::defaults(
            fn () => \Illuminate\Validation\Rules\Password::min(8)->letters()->numbers()
        );

        // ─── CONFIGURATION E-MAIL DEPUIS LES RÉGLAGES ───
        // WhatsApp et SMS se réglaient déjà dans l'application ; l'e-mail exigeait
        // un accès SSH et l'édition du .env. Un réglage qui demande un terminal
        // est un réglage que le promoteur, à l'étranger, ne peut pas corriger le
        // jour où il échoue.
        //
        // Sans hôte saisi, cet appel ne touche à rien : le .env continue de faire
        // foi, et une mise à jour ne change pas le comportement d'un serveur déjà
        // configuré (cf. MailSettings::apply).
        \App\Support\MailSettings::apply();

        // ─── CANAL « webpush » ───
        // Enregistré ici pour que NotificationHub puisse le mettre dans la liste
        // des canaux d'un destinataire, au même titre que la cloche et l'e-mail :
        // une seule décision d'éligibilité, plusieurs porteurs.
        \Illuminate\Support\Facades\Notification::extend(
            'webpush',
            fn ($app) => $app->make(\App\Notifications\Channels\WebPushChannel::class)
        );

        // ─── BINDING {employee} : UNE seule règle de visibilité RH ───
        // La liste du personnel inclut les employés d'un AUTRE site dont le
        // compte a reçu l'accès à la ferme courante (agent prêté). Les routes à
        // paramètre, elles, passaient par le global scope de ferme : ces
        // employés étaient donc LISTÉS mais leur ouverture renvoyait 404
        // (« INTROUVABLE » sur /employees/4). On fait résoudre {employee} par la
        // même règle que la liste, pour que voir et ouvrir aillent ensemble.
        //
        // Strictement plus étroit que le withoutGlobalScopes() de la liste : un
        // employé d'un autre site dont le compte n'a PAS accès reste introuvable.
        // withTrashed : la fiche d'un employé ARCHIVÉ doit rester consultable
        // (historique de paie, dossier). Les écrans qui ne doivent pas y toucher
        // le refusent explicitement plutôt que de compter sur un 404 fortuit du
        // scope SoftDeletes — un refus dit pourquoi, un 404 laisse chercher.
        Route::bind('employee', function ($value) {
            return \App\Models\Employee::visibleInCurrentFarm()->withTrashed()->findOrFail($value);
        });

        // Même raisonnement pour un CONGÉ. Il est classé au dossier de l'agent,
        // donc sur son site d'ORIGINE, mais son site d'accueil doit pouvoir
        // l'approuver, le rejeter ou le clore : il l'a sous les yeux dans sa
        // propre liste. Filtré par ferme, le binding aurait rendu 404 sur un
        // congé pourtant affiché — « listé mais pas actionnable », le défaut
        // qu'on a déjà corrigé pour la fiche employé.
        //
        // La portée reste bornée : on n'atteint que les congés d'un agent que
        // l'on peut affecter ici.
        Route::bind('leave', function ($value) {
            return \App\Models\EmployeeLeave::withoutGlobalScope(\App\Scopes\FarmScope::class)
                // À L'EFFECTIF, pas « Actif » : approuver un congé fait passer
                // l'agent au statut « Congé ». Restreint aux actifs, le binding
                // aurait rendu son propre congé inaccessible — impossible de le
                // clore, de le rejeter ou de déléguer ses tâches.
                ->whereIn('employee_id', \App\Models\Employee::onStaffInCurrentFarm()->pluck('id'))
                ->findOrFail($value);
        });

        // ─── 0. PARITÉ MIGRATIONS MySQL (job « parité prod ») ───
        // La chaîne de migrations comporte des FK « en avant » : une table
        // référence une cible créée par une migration au timestamp POSTÉRIEUR
        // (ex. batches → providers/employees, stock_movements → stocks). SQLite
        // ignore ce cas, mais MySQL avec foreign_key_checks ON échoue (1824).
        // On désactive les contrôles FK le temps de la commande `migrate`
        // (MySQL uniquement) : les contraintes sont posées puis validées dès que
        // les tables cibles existent. Ces évènements ne se déclenchent QUE pendant
        // une migration : aucun impact au runtime, ni sur SQLite (suite de tests).
        Event::listen(MigrationsStarted::class, function () {
            if (DB::connection()->getDriverName() === 'mysql') {
                Schema::disableForeignKeyConstraints();
            }
        });
        Event::listen(MigrationsEnded::class, function () {
            if (DB::connection()->getDriverName() === 'mysql') {
                Schema::enableForeignKeyConstraints();
            }
        });

        // ─── 0 bis. JOURNAL DU CANAL E-MAIL ───
        // WhatsApp et SMS écrivaient leurs envois dans `notification_logs` ;
        // l'e-mail n'écrivait rien, et l'écran « Historique des notifications »
        // ne pouvait donc pas dire si un message était parti. Cf. le listener
        // pour la raison des trois évènements.
        Event::listen(\Illuminate\Notifications\Events\NotificationSending::class,
            [\App\Listeners\LogMailNotifications::class, 'sending']);
        Event::listen(\Illuminate\Notifications\Events\NotificationSent::class,
            [\App\Listeners\LogMailNotifications::class, 'sent']);
        Event::listen(\Illuminate\Notifications\Events\NotificationFailed::class,
            [\App\Listeners\LogMailNotifications::class, 'failed']);

        // ─── 1. DÉTECTION PANNE MySQL ───
        config(['app.database_down' => false]);

        if (! app()->runningInConsole()) {
            try {
                DB::connection()->getPdo();
            } catch (\Exception $e) {
                config(['app.database_down' => true]);
                Log::warning('AppServiceProvider: MySQL inaccessible — mode offline activé.');
            }
        }

        // ─── 1b. FUSEAU HORAIRE PILOTÉ PAR LES PARAMÈTRES ───
        // Le réglage general.timezone (Paramètres > Général) était éditable mais
        // jamais appliqué. On l'applique ici s'il est valide (sinon on ignore).
        //
        // Schema::hasTable() lui-même peut lever (ex : fichier SQLite encore
        // inexistant sur une toute première installation), donc il doit être
        // dans le try/catch, pas seulement la lecture du paramètre.
        try {
            if (! config('app.database_down') && Schema::hasTable('settings')) {
                $tz = setting('general.timezone');
                if ($tz && in_array($tz, timezone_identifiers_list(), true)) {
                    config(['app.timezone' => $tz]);
                    date_default_timezone_set($tz);
                }
            }
        } catch (\Throwable $e) {
            // Base de données ou paramètres indisponibles (installation en cours, etc.) : on garde la valeur par défaut.
        }

        // ─── 2. OBSERVERS ───
        if (! config('app.database_down')) {
            \App\Models\Batch::observe(\App\Observers\BatchObserver::class);
            \App\Models\CropCycle::observe(\App\Observers\CropCycleObserver::class);
            \App\Models\Harvest::observe(\App\Observers\HarvestObserver::class);
            \App\Models\DailyCheckExtension::observe(\App\Observers\DailyCheckExtensionObserver::class);
            \App\Models\CropInput::observe(\App\Observers\CropInputObserver::class);
            \App\Models\CropTransformation::observe(\App\Observers\CropTransformationObserver::class);
            \App\Models\Expense::observe(\App\Observers\ExpenseObserver::class);
            \App\Models\Payment::observe(\App\Observers\PaymentObserver::class);
            \App\Models\SupplierPayment::observe(\App\Observers\SupplierPaymentObserver::class);
        }

        // ─── 3. FIX SQL STRING LENGTH ───
        Schema::defaultStringLength(191);

        // ─── 4. BREADCRUMBS AUTO ───
        // Segments « conteneurs » sans page propre (ou redondants avec l'accueil
        // « Dashboard » déjà épinglé) : on les saute pour garder un fil d'Ariane
        // lisible. Ex. /utilities/dashboard → « Dashboard » seul ;
        // /utilities/water-sources → « Dashboard › Eau ».
        $skipSegments = ['utilities', 'manage-batches', 'batches-admin', 'dashboard'];
        $segmentLabels = [
            'water-sources'  => 'Eau',
            'energy-sources' => 'Énergie',
            'fuel-purchases' => 'Carburant',
        ];

        View::composer('*', function ($view) use ($skipSegments, $segmentLabels) {
            $segments = Request::segments();
            $breadcrumbs = [];
            $url = '';
            foreach ($segments as $segment) {
                $url .= '/' . $segment;
                if (is_numeric($segment) || in_array($segment, $skipSegments, true)) {
                    continue;
                }
                $breadcrumbs[] = [
                    'label' => $segmentLabels[$segment]
                        ?? Str::title(str_replace(['-', '_'], ' ', $segment)),
                    'url'   => url($url),
                ];
            }
            $view->with('autoBreadcrumbs', $breadcrumbs);
        });

        // ════════════════════════════════════════════════════════════════
        // 5. GATES HYBRIDES (GLOBAL + MODULES)
        //    Corrigé pour le schéma réel :
        //    - role_id (FK int), PAS role (string)
        //    - can_modify, PAS can_update
        //    - Pas de colonne is_active sur module_permissions
        // ════════════════════════════════════════════════════════════════

        // Correspondance "préfixe de nom de route" → slug module.
        // SOURCE DE VÉRITÉ UNIQUE : App\Models\Module::routePrefixMap().
        // Permet aux gates génériques L/C/M/S (utilisés par
        // ->middleware('can:L'|'can:C'|'can:M'|'can:S') dans routes/web.php)
        // de résoudre le module concerné par la requête en cours, et donc
        // d'appliquer la matrice Modules × Rôles route par route.
        $moduleRouteMap = \App\Models\Module::routePrefixMap();

        $resolveModuleSlug = function () use ($moduleRouteMap) {
            $name = request()->route()?->getName();
            if (! $name) return null;

            foreach ($moduleRouteMap as $prefix => $slug) {
                if (str_starts_with($name, $prefix)) return $slug;
            }

            return null;
        };

        /**
         * Helper : charge les permissions modules via role_id.
         * Cache 5 minutes. Vider avec : Cache::forget("rbac_perms_{$userId}")
         */
        $getModulePerms = function (int $userId) {
            return Cache::remember("rbac_perms_{$userId}", 300, function () use ($userId) {
                try {
                    if (! Schema::hasTable('module_permissions')) return [];

                    $user = User::find($userId);
                    if (! $user) return [];

                    // ✅ Utilise role_id (FK), pas role string
                    $roleId = $user->userRole?->id ?? null;
                    if (! $roleId) return [];

                    return DB::table('module_permissions')
                        ->join('modules', 'modules.id', '=', 'module_permissions.module_id')
                        ->where('module_permissions.role_id', $roleId) // ✅ role_id
                        // Pas de filtre is_active (colonne absente)       ✅
                        ->select(
                            'modules.slug',
                            'module_permissions.can_read',
                            'module_permissions.can_create',
                            'module_permissions.can_modify',  // ✅ can_modify, pas can_update
                            'module_permissions.can_delete'
                        )
                        ->get()
                        ->mapWithKeys(fn($r) => [$r->slug => [
                            'L' => (bool) $r->can_read,
                            'C' => (bool) $r->can_create,
                            'M' => (bool) $r->can_modify,    // ✅
                            'S' => (bool) $r->can_delete,
                        ]])
                        ->toArray();
                } catch (\Throwable $e) {
                    Log::debug("rbac_perms error user {$userId}: " . $e->getMessage());
                    return [];
                }
            });
        };

        // Résout le slug de module visé par une capacité (L/C/M/S génériques →
        // module de la route courante ; "slug.L" → slug explicite). Sert au
        // verrou d'abonnement ci-dessous.
        $licenseModuleForAbility = function (string $ability) use ($resolveModuleSlug) {
            if (in_array($ability, ['L', 'C', 'M', 'S'], true)) {
                return $resolveModuleSlug();
            }
            if (preg_match('/^([a-z0-9_-]+)\.(L|C|M|S)$/', $ability, $m)) {
                return $m[1];
            }
            return null;
        };

        // ─── A. ADMIN BYPASS (doit être défini EN PREMIER) ───
        Gate::before(function (?User $user, string $ability) use ($licenseModuleForAbility) {
            if (! $user || config('app.database_down')) return null;

            // VERROU COMMERCIAL : un module non inclus dans l'abonnement est
            // refusé à TOUS, administrateur compris (c'est une limite de
            // licence, pas une permission RBAC). Évalué avant le bypass admin.
            $licenses = app(\App\Services\LicenseService::class);
            if ($licenses->isEnabled()) {
                $slug = $licenseModuleForAbility($ability);
                if ($slug !== null && ! $licenses->allowsModule($slug)) {
                    return false;
                }
            }

            // Gates COMPOSITES (clients.*) : on NE court-circuite PAS l'admin ici.
            // Leur closure délègue aux gates modules (commerce.*/annuaire.*) qui
            // gèrent déjà admin ET verrou licence — sinon l'admin contournerait la
            // licence sur ces tiers partagés (le slug composite est invisible du
            // résolveur de licence ci-dessus).
            $composite = ['clients.read', 'clients.create', 'clients.modify', 'aliment.receptionner'];

            try {
                if (! in_array($ability, $composite, true) && ($user->userRole?->name ?? '') === 'admin') {
                    return true;
                }
            } catch (\Exception) {
                return null;
            }

            return null;
        });

        // ─── B. GATES GLOBAUX (L, C, M, S) ───
        // La matrice Modules × Rôles (`module_permissions`) est la SEULE
        // source de vérité (chaque rôle possède une ligne par module — cf.
        // migrations 2026_06_10_000004 et 2026_06_14_000001). Plus aucun
        // fallback sur un rôle global : un module non coché = aucun accès.
        foreach (['L', 'C', 'M', 'S'] as $perm) {
            Gate::define($perm, function (?User $user) use ($perm, $getModulePerms, $resolveModuleSlug) {
                if (! $user) return false;

                // Mode offline : L et C uniquement
                if (config('app.database_down')) return in_array($perm, ['L', 'C']);

                $modulePerms = $getModulePerms($user->id);
                $slug = $resolveModuleSlug();

                if ($slug !== null) {
                    // Module identifié : la matrice décide seule.
                    return ! empty($modulePerms[$slug][$perm]);
                }

                // Route non rattachée à un module précis (ex: dashboard) :
                // accès si au moins un module accorde cette permission.
                foreach ($modulePerms as $perms) {
                    if (! empty($perms[$perm])) return true;
                }

                return false;
            });
        }

        // ─── C. GATES PAR MODULE (elevage.L, commerce.C, annuaire.M, ...) ───
        // Slugs réels de la base. Ce tableau ne sert que de repli si la table
        // `modules` est indisponible (installation/offline) — il DOIT rester
        // synchronisé avec ModuleSeeder (dont le module « rh », cloisonnement
        // Annuaire/RH), sinon les gates du module manquant ne sont pas définies.
        $fallbackSlugs = [
            'dashboard', 'elevage', 'production', 'provenderie', 'planning',
            'abattoir', 'commerce', 'caisse', 'logistique', 'ressources', 'notifications',
            'annuaire', 'rh', 'admin', 'depenses', 'tresorerie', 'cultures',
        ];

        try {
            $slugs = Schema::hasTable('modules')
                ? \App\Models\Module::where('is_active', true)->pluck('slug')->toArray()
                : $fallbackSlugs;

            if (empty($slugs)) $slugs = $fallbackSlugs;
        } catch (\Throwable) {
            $slugs = $fallbackSlugs;
        }

        foreach ($slugs as $slug) {
            foreach (['L', 'C', 'M', 'S'] as $perm) {
                Gate::define("{$slug}.{$perm}", function (?User $user) use ($slug, $perm, $getModulePerms) {
                    if (! $user) return false;
                    if (config('app.database_down')) return in_array($perm, ['L', 'C']);

                    // Admin bypass (géré par Gate::before, mais sécurité double)
                    if (($user->userRole?->name ?? '') === 'admin') return true;

                    $modulePerms = $getModulePerms($user->id);

                    return ! empty($modulePerms[$slug][$perm]);
                });
            }
        }

        // ─── D. GATES COMPOSITES « TIERS PARTAGÉS » ───
        // Le client est un TIERS : consultable/créable/éditable depuis le
        // module Commerce (ventes) OU l'Annuaire (répertoire des tiers). La
        // gestion strictement commerciale (crédit, relevé, suppression) reste,
        // elle, gardée par commerce.* (cf. routes clients + ClientController).
        $clientsGate = fn (string $level) => function (?User $user) use ($level) {
            if (! $user) return false;

            return Gate::forUser($user)->allows("commerce.{$level}")
                || Gate::forUser($user)->allows("annuaire.{$level}");
        };
        Gate::define('clients.read', $clientsGate('L'));
        Gate::define('clients.create', $clientsGate('C'));
        Gate::define('clients.modify', $clientsGate('M'));

        // ─── E. VOIR L'ARGENT ───
        // Décision de l'exploitation : un technicien d'élevage voyait les
        // rapports financiers (bilan sanitaire en GNF), le compte de résultat
        // d'un lot, la valeur du stock, le CA du lait. Les écrans opérationnels
        // étaient gardés par leur module (elevage.L…), et l'argent qu'ils
        // portent suivait le même droit.
        //
        // UNE règle, lue partout (rapports financiers, clôture d'un lot,
        // indicateurs chiffrés des écrans opérationnels) : voit les montants
        // qui gère l'argent — consultation des Dépenses OU de la Trésorerie
        // (direction, gérant, comptable, auditeur). Aucun module de plus :
        // l'administrateur règle ce droit dans la matrice qu'il connaît déjà.
        // Les prix de VENTE restent au Commerce (le vendeur en a besoin).
        // RÉCEPTIONNER DE L'ALIMENT — la provenderie qui l'achète, ou le
        // magasin qui le reçoit au portail (logistique). Le terrain acceptait
        // les deux, le bureau la seule provenderie : un magasinier recevait le
        // camion au téléphone mais pas sur la fiche du lot. Une règle, deux portes.
        Gate::define('aliment.receptionner', function (?User $user) {
            if (! $user) return false;

            return Gate::forUser($user)->allows('provenderie.C')
                || Gate::forUser($user)->allows('logistique.C');
        });

        Gate::define('finances.voir', function (?User $user) {
            if (! $user) return false;

            return Gate::forUser($user)->allows('depenses.L')
                || Gate::forUser($user)->allows('tresorerie.L');
        });
    }
}