/**
 * Moteur de synchronisation — le cycle décrit dans la RFC §3.2 :
 *
 *   saisie → my_records (affichage) + outbox (pending)
 *   retour réseau (ou bouton) :
 *     1. PUSH : vider l'outbox par lot → statut PAR opération
 *     2. PULL : /sync/pull?since=last_pull_at → upserts + tombstones
 *     3. last_pull_at = server_time (le SERVEUR fait foi, jamais l'horloge locale)
 *
 * Traitement des statuts (phase-0-spec §4.2) :
 *   success / already_synced → retirer de l'outbox, marquer my_records synced
 *   conflict / validation_failed → sortir de la file → bac « À corriger »
 *   permission_denied → idem review (les droits ont changé depuis le cache)
 *   error (5xx serveur) → RESTE pending, retenté au prochain cycle (backoff)
 */
import { api, ApiError } from '../api/client'
import { lotsParSite } from './lots'
import { db, getMeta, setMeta, session, type OutboxEntry } from './db'
import { validateOp, OpValidationError } from './opRules'
import { allows, OP_ACCESS, OpForbiddenError } from './access'
import { t } from '../i18n'
import type { MeResponse, OperationType, PullResponse } from '../api/types'
import { perimetreChange } from './miroir'

export type SyncState = 'idle' | 'syncing' | 'offline' | 'error'

type Listener = (state: SyncState, pendingCount: number) => void
const listeners = new Set<Listener>()
let currentState: SyncState = 'idle'
let running = false

// Dernière raison d'échec de sync — affichée au tap du badge pour diagnostic
// terrain (sinon « Erreur réseau » est trop opaque pour trancher).
let lastError: string | null = null
export function getLastSyncError(): string | null {
  return lastError
}

export function onSyncChange(listener: Listener): () => void {
  listeners.add(listener)
  void notify()
  return () => listeners.delete(listener)
}

async function notify(state?: SyncState): Promise<void> {
  if (state) currentState = state
  const pending = await db.outbox.where('status').equals('pending').count()
  listeners.forEach((l) => l(currentState, pending))
}

/** Enregistre une saisie : affichage immédiat + file d'attente. Offline-safe. */
/**
 * Horodatage DÉCLARÉ d'un acte terrain (S2).
 *
 * À joindre à toute opération dont la PONCTUALITÉ est mesurée. Sans lui, le
 * serveur retient l'heure d'ARRIVÉE : une tâche faite lundi et poussée mercredi
 * (site sans couverture réseau) compterait comme faite mercredi, donc en retard.
 * L'indicateur punirait alors le réseau, pas un manquement — et un indicateur
 * injuste n'est jamais utilisé.
 */
/**
 * Décalage entre l'horloge du SERVEUR et celle du téléphone, en millisecondes.
 *
 * Les appareils du terrain dérivent. Un horodatage déclaré avec quelques secondes
 * d'avance était refusé par le serveur (`before_or_equal:now`) et la saisie
 * partait au bac « À corriger », d'où elle ne revient pas : le technicien devait
 * tout ressaisir pour une dérive d'horloge.
 *
 * Le serveur reste l'autorité de temps — c'est déjà le cas pour le `since` de
 * synchronisation. On mesure l'écart à chaque cycle et on l'applique aux
 * horodatages déclarés, plutôt que de compter sur la tolérance du serveur.
 */
let serverClockOffsetMs = 0

/** Mémorise l'écart d'horloge d'après l'instant serveur renvoyé par un pull. */
export function noteServerTime(serverTime: string): void {
  const server = Date.parse(serverTime)
  if (!Number.isNaN(server)) serverClockOffsetMs = server - Date.now()
}

/** Écart mesuré, exposé pour le diagnostic terrain. */
export function clockOffsetSeconds(): number {
  return Math.round(serverClockOffsetMs / 1000)
}

/**
 * Instant DÉCLARÉ d'un acte, corrigé de la dérive d'horloge du téléphone.
 * Reste l'heure du téléphone tant qu'aucune synchronisation n'a eu lieu — mieux
 * vaut un horodatage approché qu'aucun.
 */
export function declaredNow(): string {
  return new Date(Date.now() + serverClockOffsetMs).toISOString()
}

/**
 * REMET une saisie refusée dans la file d'attente.
 *
 * Un `validation_failed` était TERMINAL : la saisie restait au bac « À corriger »
 * et le seul geste offert était de l'ABANDONNER, donc de tout ressaisir. Or le
 * motif du refus peut très bien avoir disparu depuis — une règle serveur corrigée,
 * un employé enfin rattaché à la ferme, une dérive d'horloge résorbée. Condamner
 * la saisie revenait alors à jeter un travail de terrain valide.
 */
export async function retryOperation(opUuid: string): Promise<void> {
  await db.outbox.update(opUuid, {
    status: 'pending',
    attempts: 0,
    last_error: null,
    server_errors: null,
  })
  await db.my_records.update(opUuid, { sync_status: 'pending' })

  await syncNow()
}

/**
 * Vérifie le droit d'exécuter une opération, d'après la matrice `me` en cache
 * (donc HORS-LIGNE : c'est tout l'intérêt).
 *
 * Sans session en cache on laisse passer : le seul cas est un appareil dont le
 * cache `me` a été purgé alors que des saisies restent à pousser. Bloquer
 * détruirait des données de terrain déjà saisies ; le serveur, lui, tranchera.
 */
async function assertOpAllowed(type: OperationType): Promise<void> {
  const me = await getMeta<MeResponse>('me')
  if (!me) return

  const spec = OP_ACCESS[type]
  if (!spec) return // op inconnue du miroir : le serveur la refusera proprement

  const ok = allows(spec, {
    can: (module, level) => me.permissions[module]?.includes(level) ?? false,
    hasEmployee: me.scope.employee_id != null,
  })

  if (!ok) {
    const message = t("Vous n'avez pas le droit d'enregistrer cette opération.")
    window.dispatchEvent(new CustomEvent('op:rejected', { detail: { errors: [message] } }))
    throw new OpForbiddenError(type)
  }
}

export async function enqueue(
  type: OperationType,
  payload: Record<string, unknown>,
  label: string,
): Promise<string> {
  // GARDE DE DROITS — avant toute chose. Une op que le compte n'a pas le droit
  // d'exécuter n'entre PAS en file : sinon elle monte, le serveur la refuse
  // (permission_denied), et elle atterrit dans « À corriger » — un bac que
  // l'agent ne peut pas vider, pour une chose qu'il n'a jamais eu le droit de
  // faire. Le serveur reste l'autorité (il re-vérifie au push) ; ici on évite
  // l'aller-retour inutile et le message incompréhensible.
  await assertOpAllowed(type)

  // Garde-fou : les règles de champ (miroir du serveur) sont validées AVANT la
  // mise en file. Une saisie invalide ne part JAMAIS (pas de « À corriger »
  // après un aller-retour) ; on signale l'erreur via un événement global.
  const errors = validateOp(type, payload)
  if (errors.length > 0) {
    window.dispatchEvent(new CustomEvent('op:rejected', { detail: { errors } }))
    throw new OpValidationError(errors)
  }

  const opUuid = crypto.randomUUID()
  // Le payload porte son propre uuid métier = op_uuid (idempotence serveur).
  const fullPayload = { uuid: opUuid, ...payload }
  const now = new Date().toISOString()

  // AUTEUR de la saisie. Les téléphones de service sont partagés : sans cette
  // marque, « Mon activité » montrait l'historique du technicien précédemment
  // connecté, et une saisie non poussée partait sous le jeton du suivant.
  const authorId = (await session.me())?.user.id
  // SITE de la saisie : elle partira sous SON en-tête, même après une bascule.
  const farmId = (await db.meta.get('farm_id'))?.value as number | undefined

  await db.transaction('rw', db.outbox, db.my_records, async () => {
    await db.outbox.add({
      op_uuid: opUuid,
      type,
      payload: fullPayload,
      status: 'pending',
      attempts: 0,
      created_at: now,
      last_error: null,
      server_errors: null,
      user_id: authorId,
      farm_id: farmId,
    })
    await db.my_records.add({
      uuid: opUuid,
      type,
      label,
      payload: fullPayload,
      sync_status: 'pending',
      created_at: now,
      user_id: authorId,
    })
  })

  await notify()
  // Tentative opportuniste — silencieuse si hors-ligne.
  void syncNow()
  return opUuid
}

/**
 * Saisies en attente APPARTENANT au compte connecté.
 *
 * Un téléphone de service passe de main en main. Pousser les saisies d'un
 * technicien sous le jeton du suivant ferait attribuer son travail au mauvais
 * compte par le serveur — qui écrit toujours au nom de l'utilisateur authentifié.
 * Les indicateurs par technicien créditeraient alors la mauvaise personne.
 *
 * Les saisies d'un AUTRE compte restent en file : elles repartiront quand leur
 * auteur se reconnectera. On ne détruit pas du travail de terrain.
 *
 * Les entrées sans auteur (antérieures à la v14 du schéma) sont poussées : elles
 * précèdent la notion d'auteur, et les bloquer les condamnerait.
 */
async function myPendingOperations(): Promise<OutboxEntry[]> {
  const meId = (await session.me())?.user.id
  const pending = await db.outbox.where('status').equals('pending').toArray()

  if (!meId) return pending

  return pending.filter((op) => op.user_id === undefined || op.user_id === meId)
}

/** Cycle complet push → pull. Réentrant-safe (une seule exécution à la fois). */
export async function syncNow(): Promise<void> {
  if (running) return
  if (!navigator.onLine) {
    await notify('offline')
    return
  }

  running = true
  await notify('syncing')

  try {
    await pushOutbox()
    await pullDelta()
    await refreshNotifications()
    await refreshTasks()
    lastError = null
    await notify('idle')
  } catch (e) {
    // Réseau tombé en plein cycle : l'outbox est intacte, on retentera.
    // On garde la RAISON exacte pour la révéler au tap du badge.
    if (e instanceof ApiError) {
      // 402 a son message, comme 401 : l'agent de terrain n'a pas à déchiffrer
      // un code HTTP. Et il doit savoir l'essentiel — ses saisies ne sont PAS
      // perdues : le push a échoué AVANT le traitement par opération, la file
      // est intacte, elle partira au renouvellement.
      lastError =
        e.status === 401
          ? 'Session expirée — reconnectez-vous (Mon espace → Se déconnecter).'
          : e.status === 402
            ? 'Abonnement expiré — vos saisies restent sur ce téléphone et partiront au renouvellement.'
            : `Réponse serveur ${e.status} : ${e.message}`
    } else {
      lastError = "Échec réseau : le téléphone n'a pas pu joindre le serveur (erp.biocrest.fr). Vérifiez la connexion / le certificat."
    }
    await notify(navigator.onLine ? 'error' : 'offline')
  } finally {
    running = false
  }
}

// Au-delà de ce nombre d'échecs 'error' (5xx interne), une op sort de la file
// vers « À corriger » : assez de tentatives pour absorber un déploiement/incident
// serveur transitoire, sans laisser une op fantôme « en attente » à l'infini.
const MAX_OP_ATTEMPTS = 10

async function pushOutbox(): Promise<void> {
  // Uniquement MES saisies : cf. myPendingOperations(). Celles d'un autre compte
  // attendent son retour plutôt que d'être poussées en son nom.
  const pending = (await myPendingOperations())
    .sort((a, b) => a.created_at.localeCompare(b.created_at))

  if (pending.length === 0) return

  // Photos d'abord : une op qui référence une photo locale (payload.photo_uuid)
  // ne part qu'une fois la photo téléversée et son chemin serveur substitué.
  // Rejouable : le chemin est persisté sur la photo ET dans le payload — un
  // échec de push ultérieur ne re-téléverse pas.
  //
  // RÉSILIENCE : un téléversement de photo qui échoue (réseau/5xx) NE DOIT PAS
  // bloquer toute la file. On isole l'op concernée (elle reste `pending`, sera
  // retentée) et on continue avec les AUTRES — sinon une op à photo coincée
  // gèlerait toutes les saisies suivantes, même sans photo (ex. ravitaillement).
  const blocked = new Set<string>()
  for (const entry of pending) {
    const photoUuid = entry.payload.photo_uuid as string | undefined
    if (!photoUuid) continue

    try {
      const photo = await db.photos.get(photoUuid)
      if (!photo) {
        // Photo disparue (purge navigateur) : l'op part sans photo plutôt
        // que de bloquer la file.
        delete entry.payload.photo_uuid
        await db.outbox.update(entry.op_uuid, { payload: entry.payload })
        continue
      }

      const path = photo.uploaded_path ?? (await api.uploadPhoto(photo.blob, photo.context)).path
      await db.photos.update(photoUuid, { uploaded_path: path })

      entry.payload.photo_path = path
      delete entry.payload.photo_uuid
      await db.outbox.update(entry.op_uuid, { payload: entry.payload })
    } catch (error) {
      // Téléversement KO : on saute CETTE op ce tour-ci (photo pas encore
      // substituée), sans faire échouer les autres.
      console.error('[sync:photo]', entry.op_uuid, error)
      blocked.add(entry.op_uuid)
    }
  }

  // On ne pousse que les ops prêtes (photo substituée ou sans photo).
  const ready = pending.filter((e) => !blocked.has(e.op_uuid))

  // Lots de 50 (le serveur accepte max 100) pour borner la taille de requête,
  // UN SITE PAR LOT : chaque saisie part sous l'en-tête du site où elle a été
  // faite (cf. OutboxEntry.farm_id), pas celui du site actif.
  for (const batch of lotsParSite(ready, 50)) {
    const response = await api.syncPush(
      batch.map(({ op_uuid, type, payload }) => ({ op_uuid, type, payload })),
      batch[0].farm_id,
    )

    for (const result of response.results) {
      const entry = batch.find((e) => e.op_uuid === result.op_uuid)
      if (!entry) continue

      switch (result.status) {
        case 'success':
        case 'already_synced': {
          await db.outbox.delete(result.op_uuid)
          await db.my_records.update(result.op_uuid, { sync_status: 'synced' })
          // La photo est au serveur : on libère l'espace local.
          const path = entry.payload.photo_path as string | undefined
          if (path) await db.photos.where('uploaded_path').equals(path).delete()
          break
        }

        case 'conflict':
        case 'validation_failed':
        case 'permission_denied':
          // Refus définitif : sort de la file, visible dans « À corriger »
          // avec le motif serveur — l'utilisateur arbitre, la file ne bloque pas.
          await db.outbox.update(result.op_uuid, {
            status: 'review',
            last_error: result.message ?? result.status,
            server_errors: result.errors ?? null,
          } satisfies Partial<OutboxEntry>)
          await db.my_records.update(result.op_uuid, { sync_status: 'review' })
          break

        default: {
          // 'error' (5xx interne) : reste pending, sera retenté — MAIS pas
          // indéfiniment. Au-delà de MAX_OP_ATTEMPTS, on la sort vers « À
          // corriger » avec le motif, pour qu'elle cesse d'être une op fantôme
          // « en attente » et que l'utilisateur puisse l'abandonner.
          const attempts = entry.attempts + 1
          const msg = result.message ?? 'Erreur serveur'
          if (attempts >= MAX_OP_ATTEMPTS) {
            await db.outbox.update(result.op_uuid, {
              status: 'review', attempts, last_error: msg,
            } satisfies Partial<OutboxEntry>)
            await db.my_records.update(result.op_uuid, { sync_status: 'review' })
          } else {
            await db.outbox.update(result.op_uuid, {
              attempts, last_error: msg,
            } satisfies Partial<OutboxEntry>)
          }
        }
      }
    }
  }
}

// Version du JEU d'entités du pull. À incrémenter dès qu'on AJOUTE une entité
// (ex. water_sources) : un pull delta (`updated_at > since`) ne rapatrie jamais
// les enregistrements PRÉEXISTANTS d'une entité nouvelle, donc on force un
// bootstrap complet (since=null) une fois quand la version change.
// 7 : stade, famille d'espèce, aliments du secteur et lot laitier servis avec
// les lots — un ATTRIBUT ajouté à une entité existante pose le même problème
// qu'une entité nouvelle : les lots inchangés ne le recevaient jamais (la
// traite listait alors encore des lots de volaille). Les lots virtuels, que le
// serveur n'envoie plus, sont purgés par le même bootstrap.
// 8 : attributs ajoutés APRÈS la 7 sans la relever (intrants des recettes,
// gammes, sous-produits et carcasse restante des ordres) — les enregistrements
// inchangés ne les recevaient pas. Le serveur tient désormais l'empreinte de ce
// qu'il sert (tests/Feature/PullSchemaIsBumpedTest) : l'oubli fait échouer la CI.
const PULL_SCHEMA = 8

async function pullDelta(relance = false): Promise<void> {
  // Nouvelle entité côté serveur → on repart d'un bootstrap complet une fois.
  const schema = await getMeta<number>('pull_schema')
  if (schema !== PULL_SCHEMA) {
    await db.meta.delete('last_pull_at')
    await setMeta('pull_schema', PULL_SCHEMA)
  }

  const since = (await getMeta<string>('last_pull_at')) ?? null
  const response: PullResponse = await api.syncPull(since)

  // Droits changés depuis la dernière synchro : un module ACCORDÉ ouvre des
  // enregistrements plus anciens que `since`, qu'un delta ne rapatrie jamais.
  const perimetre = await getMeta<string>('pull_perimetre')
  if (since !== null && !relance && perimetreChange(perimetre, response.perimetre)) {
    await db.meta.delete('last_pull_at')
    return pullDelta(true)
  }

  const {
    batches, buildings, stocks, clients, products, production_types,
    plots, crop_cycles, slaughter_orders, providers, formulas, mill_productions,
    water_sources, crop_species,
    sales,
    sale_items,
    mill_machines,
    employees,
    incubations,
    energy_sources,
    sale_price_lists,
    sale_price_list_items,
    employee_leaves,
    crop_recipes,
    pending_harvests,
    stored_lots,
    animal_breeds,
  } = response.entities

  const refTables = [
    db.ref_batches, db.ref_buildings, db.ref_stocks, db.ref_clients, db.ref_products,
    db.ref_production_types, db.ref_plots, db.ref_crop_cycles, db.ref_slaughter_orders,
    db.ref_providers, db.ref_formulas, db.ref_mill_productions, db.ref_water_sources,
    db.ref_crop_species, db.ref_sales, db.ref_sale_items,
    db.ref_mill_machines, db.ref_employees, db.ref_incubations, db.ref_energy_sources,
    db.ref_sale_price_lists, db.ref_sale_price_list_items, db.ref_employee_leaves,
    db.ref_crop_recipes, db.ref_pending_harvests, db.ref_stored_lots,
    db.ref_animal_breeds,
  ]

  await db.transaction(
    'rw',
    refTables,
    async () => {
      // Bootstrap complet (since=null) : on PURGE d'abord les miroirs de
      // référence. Un delta ne supprime que les tombstones ; il laisse donc
      // traîner des enregistrements PÉRIMÉS (ex. citernes d'un ancien contexte
      // de ferme après renommage) → water_source_id « invalide » au push. Le
      // bootstrap réécrit un miroir propre et cohérent avec la ferme courante.
      if (since === null) {
        await Promise.all(refTables.map((table) => table.clear()))
      }

      // Droit retiré depuis la dernière synchro : le serveur ne renvoie plus
      // rien, mais le miroir local gardait hors ligne ce qui avait été
      // téléchargé avant (clients, coûts…). On le purge. Chaque miroir porte
      // le nom de son référentiel, préfixé « ref_ ».
      await Promise.all(
        Object.entries(response.entities)
          .filter(([, entity]) => (entity as { forbidden?: boolean } | undefined)?.forbidden === true)
          .map(([name]) => refTables.find((table) => table.name === `ref_${name}`)?.clear()),
      )
      await db.ref_batches.bulkPut(batches.upserts)
      await db.ref_batches.bulkDelete(batches.deletes)
      await db.ref_buildings.bulkPut(buildings.upserts)
      await db.ref_buildings.bulkDelete(buildings.deletes)
      await db.ref_stocks.bulkPut(stocks.upserts)
      await db.ref_stocks.bulkDelete(stocks.deletes)
      await db.ref_clients.bulkPut(clients.upserts)
      await db.ref_clients.bulkDelete(clients.deletes)
      await db.ref_products.bulkPut(products.upserts)
      await db.ref_products.bulkDelete(products.deletes)
      if (production_types) {
        // Envoi INTÉGRAL (`full`) : on remplace, un type retiré disparaît.
        await db.ref_production_types.clear()
        await db.ref_production_types.bulkPut(production_types.upserts)
      }
      // Phase 3 — gardés optionnels (serveur antérieur = entités absentes).
      if (plots) {
        await db.ref_plots.bulkPut(plots.upserts)
        await db.ref_plots.bulkDelete(plots.deletes)
      }
      if (crop_cycles) {
        await db.ref_crop_cycles.bulkPut(crop_cycles.upserts)
        await db.ref_crop_cycles.bulkDelete(crop_cycles.deletes)
      }
      if (slaughter_orders) {
        await db.ref_slaughter_orders.bulkPut(slaughter_orders.upserts)
        await db.ref_slaughter_orders.bulkDelete(slaughter_orders.deletes)
      }
      if (incubations) {
        await db.ref_incubations.bulkPut(incubations.upserts)
        await db.ref_incubations.bulkDelete(incubations.deletes)
      }
      if (energy_sources) {
        await db.ref_energy_sources.bulkPut(energy_sources.upserts)
        await db.ref_energy_sources.bulkDelete(energy_sources.deletes)
      }
      if (sale_price_lists) {
        await db.ref_sale_price_lists.bulkPut(sale_price_lists.upserts)
        await db.ref_sale_price_lists.bulkDelete(sale_price_lists.deletes)
      }
      if (sale_price_list_items) {
        await db.ref_sale_price_list_items.bulkPut(sale_price_list_items.upserts)
        await db.ref_sale_price_list_items.bulkDelete(sale_price_list_items.deletes)
      }
      if (employee_leaves) {
        await db.ref_employee_leaves.bulkPut(employee_leaves.upserts)
        await db.ref_employee_leaves.bulkDelete(employee_leaves.deletes)
      }
      if (crop_recipes) {
        await db.ref_crop_recipes.bulkPut(crop_recipes.upserts)
        await db.ref_crop_recipes.bulkDelete(crop_recipes.deletes)
      }
      // Souches : liste COMPLÈTE à chaque synchro (une souche supprimée ou
      // désactivée par l'administrateur disparaît ainsi du terrain).
      if (animal_breeds) {
        await db.ref_animal_breeds.clear()
        await db.ref_animal_breeds.bulkPut(animal_breeds.upserts)
      }
      if (stored_lots) {
        // Remplacement COMPLET (entité `full` côté serveur) : un lot vendu ou
        // détruit quitte le périmètre sans tombstone. Un delta le laisserait dans
        // la liste de contrôle, et le terrain pèserait un lot qui n'existe plus.
        await db.ref_stored_lots.clear()
        await db.ref_stored_lots.bulkPut(stored_lots.upserts)
      }
      if (pending_harvests) {
        // Remplacement COMPLET : une récolte déjà transformée quitte le scope
        // serveur sans tombstone (elle n'est pas supprimée, juste plus
        // « en attente »). Un delta la laisserait traîner dans la liste de
        // travail de l'atelier, et l'opérateur l'engagerait deux fois.
        await db.ref_pending_harvests.clear()
        await db.ref_pending_harvests.bulkPut(pending_harvests.upserts)
      }
      if (mill_machines) {
        await db.ref_mill_machines.bulkPut(mill_machines.upserts)
        await db.ref_mill_machines.bulkDelete(mill_machines.deletes)
      }
      if (employees) {
        await db.ref_employees.bulkPut(employees.upserts)
        await db.ref_employees.bulkDelete(employees.deletes)
      }
      if (sales) {
        await db.ref_sales.bulkPut(sales.upserts)
        await db.ref_sales.bulkDelete(sales.deletes)
      }
      if (sale_items) {
        await db.ref_sale_items.bulkPut(sale_items.upserts)
        await db.ref_sale_items.bulkDelete(sale_items.deletes)
      }
      if (providers) {
        await db.ref_providers.bulkPut(providers.upserts)
        await db.ref_providers.bulkDelete(providers.deletes)
      }
      if (formulas) {
        await db.ref_formulas.bulkPut(formulas.upserts)
        await db.ref_formulas.bulkDelete(formulas.deletes)
      }
      if (mill_productions) {
        await db.ref_mill_productions.bulkPut(mill_productions.upserts)
        await db.ref_mill_productions.bulkDelete(mill_productions.deletes)
      }
      if (water_sources) {
        await db.ref_water_sources.bulkPut(water_sources.upserts)
        await db.ref_water_sources.bulkDelete(water_sources.deletes)
      }
      if (crop_species) {
        await db.ref_crop_species.bulkPut(crop_species.upserts)
        await db.ref_crop_species.bulkDelete(crop_species.deletes)
      }
    },
  )

  // L'instant serveur sert aussi à mesurer la dérive de l'horloge locale.
  noteServerTime(response.server_time)

  await setMeta('last_pull_at', response.server_time)
  if (response.perimetre) await setMeta('pull_perimetre', response.perimetre)
}

/** Miroir local des notifications (lecture hors-ligne du centre d'alertes). */
async function refreshNotifications(): Promise<void> {
  const response = await api.notifications()
  await db.transaction('rw', db.notifications, async () => {
    // Remplacement complet : le serveur renvoie les 50 dernières, qui sont
    // la fenêtre utile terrain — pas de pagination locale à gérer.
    await db.notifications.clear()
    await db.notifications.bulkPut(response.notifications)
  })
  window.dispatchEvent(new CustomEvent('notifications:updated'))
}

/** Miroir local des tâches assignées (remplacement complet, comme les notifs). */
async function refreshTasks(): Promise<void> {
  const response = await api.tasks()
  await db.transaction('rw', db.tasks, async () => {
    await db.tasks.clear()
    await db.tasks.bulkPut(response.tasks)
  })
  // Récap « ma journée » (dont le « fait aujourd'hui », absent de la liste) —
  // conservé en meta pour rester affichable hors-ligne.
  if (response.summary) await setMeta('tasks_summary', response.summary)
  window.dispatchEvent(new CustomEvent('tasks:updated'))
}

/**
 * Bascule le terrain sur une autre ferme : purge les miroirs référentiels
 * (bornés ferme) + les tâches, puis force une resynchronisation COMPLÈTE
 * (bootstrap) pour la nouvelle ferme. Les saisies non poussées (outbox /
 * my_records, propriété de l'appareil) sont préservées. À utiliser depuis le
 * sélecteur de ferme de « Mon espace » — corrige le cas « je ne vois pas mon
 * stock » quand la marchandise vit sur un autre site que la ferme par défaut.
 */
export async function switchFarm(farmId: number): Promise<void> {
  await setMeta('farm_id', farmId)
  await db.meta.delete('last_pull_at') // → prochain pull = bootstrap complet
  // Le miroir appartient désormais à ce site (cf. offline/miroir.ts).
  const owner = await getMeta<{ user_id: number; farm_id: number | null }>('mirror_owner')
  if (owner) await setMeta('mirror_owner', { ...owner, farm_id: farmId })
  await db.transaction(
    'rw',
    [
      db.ref_batches, db.ref_buildings, db.ref_stocks, db.ref_clients, db.ref_products,
      db.ref_production_types, db.ref_plots, db.ref_crop_cycles, db.ref_slaughter_orders,
      db.ref_providers, db.ref_formulas, db.ref_mill_productions, db.tasks,
      db.ref_sales, db.ref_sale_items, db.ref_mill_machines, db.ref_employees,
      db.ref_incubations, db.ref_energy_sources,
      db.ref_sale_price_lists, db.ref_sale_price_list_items, db.ref_employee_leaves,
      db.ref_crop_recipes, db.ref_pending_harvests, db.ref_stored_lots,
    ],
    async () => {
      await Promise.all([
        db.ref_batches.clear(), db.ref_buildings.clear(), db.ref_stocks.clear(),
        db.ref_clients.clear(), db.ref_products.clear(), db.ref_production_types.clear(),
        db.ref_plots.clear(), db.ref_crop_cycles.clear(), db.ref_slaughter_orders.clear(),
        db.ref_providers.clear(), db.ref_formulas.clear(), db.ref_mill_productions.clear(),
        db.tasks.clear(), db.ref_sales.clear(), db.ref_sale_items.clear(),
        db.ref_mill_machines.clear(), db.ref_employees.clear(),
        db.ref_incubations.clear(), db.ref_energy_sources.clear(),
        db.ref_sale_price_lists.clear(), db.ref_sale_price_list_items.clear(),
        db.ref_employee_leaves.clear(),
        db.ref_crop_recipes.clear(), db.ref_pending_harvests.clear(),
        db.ref_stored_lots.clear(),
      ])
    },
  )
  window.dispatchEvent(new CustomEvent('tasks:updated'))
  await syncNow()
}

/** À appeler une fois au démarrage de l'app. */
export function startSyncLoop(): void {
  window.addEventListener('online', () => void syncNow())
  window.addEventListener('offline', () => void notify('offline'))
  // Cycle périodique de filet (10 min) — le gros du travail se fait au
  // retour réseau et après chaque saisie.
  setInterval(() => void syncNow(), 10 * 60 * 1000)
  void syncNow()
}
