<?php

use App\Http\Controllers\Api\SyncController;
use Tests\TestCase;

uses(TestCase::class);

/*
 * CE QUE LE SERVEUR SERT AU TÉLÉPHONE A UNE VERSION, ET ELLE SE RELÈVE.
 *
 * La synchronisation ne renvoie que ce qui a changé. Un attribut AJOUTÉ à une
 * entité n'atteint donc jamais les enregistrements inchangés déjà en mémoire,
 * sauf si `PULL_SCHEMA` (mobile/src/offline/sync.ts) est relevé, ce qui force
 * un chargement complet. L'oubli est arrivé deux fois sans que rien ne le dise.
 *
 * Ce test échoue dès que la liste des colonnes ou attributs servis change :
 * relever PULL_SCHEMA, puis reporter ici la version et la nouvelle empreinte.
 */
const PULL_SCHEMA_CONNU = 8;
const PULL_EMPREINTE_CONNUE = 'f90c8b337b5f9f2a7a9d3ec82e126fbf';

test('changer ce qui est servi au téléphone oblige à relever PULL_SCHEMA', function () {
    $entites = (new ReflectionClass(SyncController::class))->getConstant('PULL_ENTITIES');
    $servi = collect($entites)->map(fn ($c) => [
        $c['columns'], $c['append'] ?? [], $c['scope'] ?? null, $c['reduit']['columns'] ?? [], $c['reduit']['append'] ?? [],
    ])->all();
    ksort($servi);

    preg_match('/^const PULL_SCHEMA = (\d+)/m', file_get_contents(base_path('mobile/src/offline/sync.ts')), $m);

    expect(md5(json_encode($servi)))->toBe(PULL_EMPREINTE_CONNUE,
        'Colonnes ou attributs servis modifiés : relever PULL_SCHEMA dans mobile/src/offline/sync.ts, puis mettre à jour ce test.')
        ->and((int) $m[1])->toBe(PULL_SCHEMA_CONNU);
});
