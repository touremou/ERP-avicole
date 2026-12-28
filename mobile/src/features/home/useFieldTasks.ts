/**
 * useFieldTasks — source unique des « tâches du jour » terrain, partagée par
 * le tableau de bord (accueil, en lecture agrégée) et l'écran « Nouvelle
 * saisie » (cible du bouton +, en lanceurs de formulaires). Doctrine RFC §1 :
 * on ne liste que ce qui reste À FAIRE, calculé hors-ligne depuis le miroir
 * Dexie et les saisies locales du jour.
 */
import { useEffect, useState } from 'react'
import { useAuth } from '../../app/AuthContext'
import { db } from '../../offline/db'
import { onSyncChange } from '../../offline/sync'
import { safeLoad } from '../../offline/safeLoad'
import type { RefBatch, RefCropCycle, RefMillProduction, RefSlaughterOrder } from '../../api/types'
import { estLotReel } from '../../offline/virtuels'
import { blocageDuJour } from '../../offline/eligibilite'

export interface FieldTasks {
  batches: RefBatch[]
  checksTodo: RefBatch[]
  eggsTodo: RefBatch[]
  slaughterOrders: RefSlaughterOrder[]
  millProductions: RefMillProduction[]
  cropCycles: RefCropCycle[]
  savedToday: number
  can: ReturnType<typeof useAuth>['can']
}

export function useFieldTasks(): FieldTasks {
  const { can, me } = useAuth()
  const [batches, setBatches] = useState<RefBatch[]>([])
  const [ponteIds, setPonteIds] = useState<Set<number>>(new Set())
  const [doneToday, setDoneToday] = useState<{ checks: Set<number>; eggs: Set<number> }>({
    checks: new Set(),
    eggs: new Set(),
  })
  const [cropCycles, setCropCycles] = useState<RefCropCycle[]>([])
  const [slaughterOrders, setSlaughterOrders] = useState<RefSlaughterOrder[]>([])
  const [millProductions, setMillProductions] = useState<RefMillProduction[]>([])
  const [savedToday, setSavedToday] = useState(0)

  useEffect(() => {
    const load = async () => {
      // Lots actifs RÉELS (volaille) : on exclut les lots « virtuels » de
      // traçabilité créés pour l'incubation (source d'œufs externe) — quantités
      // initiale ET courante à 0. Ils fausseraient le compte « Lots actifs » et
      // apparaîtraient à tort en pointage/collecte.
      const active = (await db.ref_batches.where('status').equals('Actif').toArray()).filter(estLotReel)
      setBatches(active)

      const ponteTypes = await db.ref_production_types.where('slug').equals('ponte').toArray()
      const ponteTypeIds = new Set(ponteTypes.map((pt) => pt.id))
      setPonteIds(
        new Set(
          active
            .filter((b) => b.production_type_id && ponteTypeIds.has(b.production_type_id))
            .map((b) => b.id),
        ),
      )

      const today = new Date().toISOString().slice(0, 10)
      const records = await db.my_records.toArray()
      const checks = new Set<number>()
      const eggs = new Set<number>()
      const executedOrders = new Set<number>()
      const completedOps = new Set<number>()
      let savedCount = 0
      for (const record of records) {
        const payload = record.payload as {
          batch_id?: number
          check_date?: string
          production_date?: string
          slaughter_order_id?: number
          mill_production_id?: number
        }
        if (typeof record.created_at === 'string' && record.created_at.slice(0, 10) === today) savedCount++
        if (record.type === 'daily_check.create' && payload.batch_id && payload.check_date === today) checks.add(payload.batch_id)
        if (record.type === 'egg_collection.create' && payload.batch_id && payload.production_date === today) eggs.add(payload.batch_id)
        if (record.type === 'slaughter.execute' && payload.slaughter_order_id) executedOrders.add(payload.slaughter_order_id)
        if (record.type === 'mill_production.complete' && payload.mill_production_id) completedOps.add(payload.mill_production_id)
      }
      setDoneToday({ checks, eggs })
      setSavedToday(savedCount)

      setCropCycles(await db.ref_crop_cycles.where('status').anyOf('en_cours', 'recolte').toArray())
      const orders = await db.ref_slaughter_orders.where('status').equals('planifie').toArray()
      // Les BLOQUÉS (lot en quarantaine, machine en panne…) restent listés,
      // signalés par l'écran et après les autres : retirés, ils disparaissaient
      // d'un téléphone hors ligne même une fois le blocage levé.
      const jour = new Date().toISOString().slice(0, 10)
      const bloquesALaFin = <T,>(liste: T[], bloque: (x: T) => boolean) =>
        [...liste.filter((x) => !bloque(x)), ...liste.filter(bloque)]
      setSlaughterOrders(bloquesALaFin(orders.filter((o) => !executedOrders.has(o.id)), (o) => blocageDuJour(o, jour) !== null))
      const ops = await db.ref_mill_productions.where('status').anyOf('Planifié', 'En cours').toArray()
      setMillProductions(bloquesALaFin(ops.filter((op) => !completedOps.has(op.id)), (op) => Boolean(op.blocage_de_cloture)))
    }

    void safeLoad('champ:taches', load)
    return onSyncChange(() => void safeLoad('champ:taches', load))
  }, [])

  // Scoping « mes opérations » : on ne montre que ce dont l'utilisateur est
  // responsable. Repli par catégorie : s'il n'a AUCUN élément affecté dans
  // une catégorie, on montre tout (superviseur/admin/non affecté) — sinon il
  // ne verrait rien. Clés : lots & cultures par employé, abattages & OP par
  // utilisateur (voir colonnes exposées au pull).
  const myEmployeeId = me?.scope.employee_id ?? null
  const myUserId = me?.user.id ?? null
  const scoped = <T,>(items: T[], mineOf: (i: T) => boolean): T[] => {
    const mine = items.filter(mineOf)
    return mine.length > 0 ? mine : items
  }

  const scopedBatches = myEmployeeId != null ? scoped(batches, (b) => b.employee_id === myEmployeeId) : batches
  const scopedCrops = myEmployeeId != null ? scoped(cropCycles, (c) => c.employee_id === myEmployeeId) : cropCycles
  const scopedOrders = myUserId != null
    ? scoped(slaughterOrders, (o) => o.requested_by === myUserId || o.executed_by === myUserId)
    : slaughterOrders
  const scopedMill = myUserId != null
    ? scoped(millProductions, (m) => m.operator_id === myUserId || m.supervisor_id === myUserId)
    : millProductions

  const checksTodo = scopedBatches.filter((b) => !doneToday.checks.has(b.id))
  // Éligibilité collecte : booléen calculé serveur (âge/phase de ponte selon la
  // souche). Repli sur le slug 'ponte' si le serveur ne l'a pas encore fourni.
  const eggsTodo = scopedBatches.filter(
    (b) => (b.can_collect_eggs ?? ponteIds.has(b.id)) && !doneToday.eggs.has(b.id),
  )

  return {
    batches: scopedBatches,
    checksTodo,
    eggsTodo,
    slaughterOrders: scopedOrders,
    millProductions: scopedMill,
    cropCycles: scopedCrops,
    savedToday,
    can,
  }
}
