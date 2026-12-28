/**
 * Lancement d'un OP au moulin — le meunier démarre la fabrication SUR PLACE
 * (jusqu'ici il ne pouvait que clôturer un OP planifié au bureau).
 * L'OP naît « Planifié » ; la consommation des matières et le coût réel sont
 * calculés à la clôture (mill_production.complete, déjà en place).
 * Contrat : SyncService::millProductionCreate (gate provenderie.C).
 */
import { useEffect, useState, type FormEvent } from 'react'
import { useNavigate } from 'react-router-dom'
import { db } from '../../offline/db'
import { enqueue } from '../../offline/sync'
import { lastPayloadOf } from '../../offline/prefill'
import { useAuth } from '../../app/AuthContext'
import { NumberStepper } from '../../ui/NumberStepper'
import { t } from '../../i18n'
import type { RefEmployee, RefFormula, RefMillMachine } from '../../api/types'
import { machineOperationnelle } from '../../offline/eligibilite'

/**
 * Poids d'un sac : celui RÉGLÉ au serveur (UnitConverter::bagWeight, servi par
 * /auth/me). Il était écrit en dur à 50 kg : avec des sacs de 25 kg, l'écran
 * annonçait 1 000 kg planifiés pour un ordre enregistré à 500 kg.
 * 50 kg seulement en repli, pour un serveur plus ancien.
 */
const KG_PER_BAG_REPLI = 50

export function MillStartScreen() {
  const navigate = useNavigate()
  const { me } = useAuth()
  const kgPerBag = Number(me?.settings?.feed_bag_weight) || KG_PER_BAG_REPLI

  const [formulas, setFormulas] = useState<RefFormula[]>([])
  const [machines, setMachines] = useState<RefMillMachine[]>([])
  const [employees, setEmployees] = useState<RefEmployee[]>([])
  const [formulaId, setFormulaId] = useState('')
  const [machineIds, setMachineIds] = useState<number[]>([])
  const [nbBags, setNbBags] = useState(0)
  const [supervisorId, setSupervisorId] = useState('')
  const [saved, setSaved] = useState(false)

  useEffect(() => {
    void db.ref_formulas.toArray().then((l) => setFormulas(l.filter((f) => f.is_active !== false)))
    void db.ref_mill_machines.toArray().then((l) => setMachines(l.filter(machineOperationnelle)))
    void db.ref_employees.toArray().then(setEmployees)
  }, [])

  // Anti-corvée : on refabrique souvent la même formule avec les mêmes
  // machines et le même superviseur.
  useEffect(() => {
    void lastPayloadOf('mill_production.create', () => true).then((last) => {
      if (!last) return
      if (last.formula_id) setFormulaId(String(last.formula_id))
      if (last.supervisor_id) setSupervisorId(String(last.supervisor_id))
      if (Array.isArray(last.machine_ids)) setMachineIds(last.machine_ids as number[])
    })
  }, [])

  // Une machine ou une formule rappelée de la dernière fois mais absente de la
  // liste (en panne, désactivée) restait choisie SANS être visible : l'OP
  // partait avec elle et revenait refusé.
  const machinesChoisies = machineIds.filter((id) => machines.some((m) => m.id === id))
  const formuleChoisie = formulas.some((f) => String(f.id) === formulaId)

  function toggleMachine(id: number) {
    setMachineIds((prev) => (prev.includes(id) ? prev.filter((m) => m !== id) : [...prev, id]))
  }

  const totalKg = nbBags * kgPerBag
  const canSubmit = formuleChoisie && Boolean(supervisorId) && machinesChoisies.length > 0 && nbBags > 0

  async function onSubmit(event: FormEvent) {
    event.preventDefault()
    if (!canSubmit) return

    const formula = formulas.find((f) => f.id === Number(formulaId))
    await enqueue(
      'mill_production.create',
      {
        formula_id: Number(formulaId),
        machine_ids: machinesChoisies,
        nb_bags: nbBags,
        supervisor_id: Number(supervisorId),
      },
      t('OP moulin :formula — :n sacs', { formula: formula?.name ?? formulaId, n: nbBags }),
    )

    setSaved(true)
    setTimeout(() => navigate('/'), 1100)
  }

  if (saved) {
    return (
      <div className="screen-center">
        <p className="success big">{t('✓ OP lancée')}</p>
        <p className="muted">{t('L’occupation des machines sera re-vérifiée par le serveur au push ; clôturez l’OP après la fabrication.')}</p>
      </div>
    )
  }

  return (
    <form className="screen" onSubmit={onSubmit}>
      <h2>🏭 {t('Lancer un OP au moulin')}</h2>

      <label htmlFor="formula">{t('Formule à fabriquer')}</label>
      <select id="formula" required value={formulaId} onChange={(e) => setFormulaId(e.target.value)}>
        <option value="">{t('Sélectionner…')}</option>
        {formulas.map((f) => (
          <option key={f.id} value={f.id}>{f.name}</option>
        ))}
      </select>
      {formulas.length === 0 && (
        <p className="muted">{t('Aucune formule en local — synchronisez d’abord.')}</p>
      )}

      <label>{t('Machine(s) engagée(s)')}</label>
      <div className="chip-row">
        {machines.map((m) => (
          <button
            key={m.id}
            type="button"
            className={`chip ${machineIds.includes(m.id) ? 'chip-on' : ''}`}
            onClick={() => toggleMachine(m.id)}
          >
            {m.name}
          </button>
        ))}
      </div>
      {machines.length === 0 && (
        <p className="muted">{t('Aucune machine en local — synchronisez d’abord.')}</p>
      )}
      <p className="muted">{t('Une machine déjà engagée sur un OP ouvert sera refusée au push.')}</p>

      <NumberStepper label={t('Nombre de sacs à produire')} value={nbBags} onChange={setNbBags} min={0} />
      {nbBags > 0 && (
        <p className="proof-hint">{t('Soit :kg kg planifiés', { kg: totalKg })}</p>
      )}

      <label htmlFor="supervisor">{t('Superviseur')}</label>
      <select id="supervisor" required value={supervisorId} onChange={(e) => setSupervisorId(e.target.value)}>
        <option value="">{t('Sélectionner…')}</option>
        {employees.map((e) => (
          <option key={e.id} value={e.id}>
            {[e.first_name, e.last_name].filter(Boolean).join(' ')}{e.job_title ? ` · ${e.job_title}` : ''}
          </option>
        ))}
      </select>
      {employees.length === 0 && (
        <p className="muted">{t('Aucun employé en local — synchronisez d’abord.')}</p>
      )}

      <button type="submit" className="btn-primary" disabled={!canSubmit}>
        {t('Lancer la fabrication')}
      </button>
    </form>
  )
}
