/**
 * Nouvelle saisie — cible du bouton « + ». Encastre TOUS les lanceurs de
 * formulaires terrain, filtrés par la matrice de permissions (hors-ligne).
 * Les formulaires contextuels (pointage, collecte, abattage, récolte, OP)
 * listent les entités éligibles ; les formulaires libres (température, CCP,
 * vente…) s'ouvrent directement. Libère l'accueil, devenu tableau de bord.
 */
import { Link } from 'react-router-dom'
import { t, dateLocale } from '../../i18n'
import { useFieldTasks } from '../home/useFieldTasks'
import { blocageDuJour } from '../../offline/eligibilite'

export function NouvelleSaisieScreen() {
  const { batches, checksTodo, eggsTodo, slaughterOrders, millProductions, cropCycles, can } = useFieldTasks()

  const canElevage = can('elevage', 'C')
  const canProduction = can('production', 'C')
  const canCultures = can('cultures', 'C')
  const canAbattoir = can('abattoir', 'M')
  const abattoirC = can('abattoir', 'C')
  const canProvenderie = can('provenderie', 'M')

  const hasContextual =
    (canElevage && checksTodo.length > 0) ||
    (canProduction && eggsTodo.length > 0) ||
    (canAbattoir && slaughterOrders.length > 0) ||
    (canProvenderie && millProductions.length > 0) ||
    (canCultures && cropCycles.length > 0)
  const canRessources = can('ressources', 'C')
  const canRh = can('rh', 'C')
  // Affecter une tâche suit le planning (SyncService::taskDispatch), pas la RH.
  const canAffecter = can('planning', 'C')
  const hasQuick =
    can('commerce', 'C') || can('commerce', 'M') || can('logistique', 'M') || can('logistique', 'C') ||
    can('depenses', 'C') || abattoirC || canRessources || canElevage || can('provenderie', 'C') ||
    canProduction || canRh || canAffecter
  const nothing = !hasContextual && !hasQuick && !(canElevage || canProduction)

  return (
    <div className="screen">
      <h2>{t('Nouvelle saisie')}</h2>
      <p className="muted">{t('Choisissez ce que vous voulez enregistrer.')}</p>

      {(canElevage || canProduction) && (
        <Link to="/scan" className="task-card scan-card">
          <span className="task-title">📷 {t('Scanner un lot')}</span>
          <span className="task-meta">{t('QR de traçabilité')}</span>
        </Link>
      )}

      {canElevage && checksTodo.length > 0 && (
        <section>
          <div className="section-head"><h3>{t('Pointages du jour')}</h3><span className="section-count">{checksTodo.length}</span></div>
          {checksTodo.map((batch) => (
            <Link key={batch.id} to={`/elevage/pointage/${batch.id}`} className="task-card">
              <span className="task-title">{t('Pointage')} — {batch.code}</span>
              <span className="task-meta">{batch.current_quantity} {t('sujets')}</span>
            </Link>
          ))}
        </section>
      )}

      {canProduction && eggsTodo.length > 0 && (
        <section>
          <div className="section-head"><h3>{t("Collectes d'œufs")}</h3><span className="section-count">{eggsTodo.length}</span></div>
          {eggsTodo.map((batch) => (
            <Link key={batch.id} to={`/elevage/collecte/${batch.id}`} className="task-card">
              <span className="task-title">🥚 {t('Collecte')} — {batch.code}</span>
              <span className="task-meta">{batch.current_quantity} {t('pondeuses')}</span>
            </Link>
          ))}
        </section>
      )}

      {canAbattoir && slaughterOrders.length > 0 && (
        <section>
          <div className="section-head"><h3>{t('Abattages à exécuter')}</h3><span className="section-count">{slaughterOrders.length}</span></div>
          {slaughterOrders.map((order) => (
            <Link key={order.id} to={`/abattoir/execution/${order.id}`} className="task-card">
              <span className="task-title">{blocageDuJour(order, new Date().toISOString().slice(0, 10)) ? '⛔' : '🔪'} {order.order_number}</span>
              <span className="task-meta">{order.planned_quantity} {t('sujets')} · {order.planned_date}</span>
            </Link>
          ))}
        </section>
      )}

      {canProvenderie && millProductions.length > 0 && (
        <section>
          <div className="section-head"><h3>{t('OP provenderie à clôturer')}</h3><span className="section-count">{millProductions.length}</span></div>
          {millProductions.map((op) => (
            <Link key={op.id} to={`/provenderie/cloture/${op.id}`} className="task-card">
              <span className="task-title">{op.blocage_de_cloture ? '⛔' : '🏭'} {op.batch_number}</span>
              <span className="task-meta">{Number(op.quantity_produced).toLocaleString(dateLocale())} kg · {op.status}</span>
            </Link>
          ))}
        </section>
      )}

      {canCultures && (
        <section>
          <h3>{t('Cultures')}</h3>
          <Link to="/cultures/semis" className="task-card">
            <span className="task-title">🌱 {t('Pointer un semis')}</span>
            <span className="task-meta">{t('Déclarer une nouvelle culture sur une parcelle')}</span>
          </Link>
          <Link to="/cultures/transformation" className="task-card">
            <span className="task-title">🏭 {t('Atelier de transformation')}</span>
            <span className="task-meta">{t('séchage · mouture · rendement')}</span>
          </Link>
        </section>
      )}

      {canCultures && cropCycles.length > 0 && (
        <section>
          <div className="section-head"><h3>{t('Cultures en cours')}</h3><span className="section-count">{cropCycles.length}</span></div>
          {cropCycles.map((cycle) => (
            <Link key={cycle.id} to={`/cultures/recolte/${cycle.id}`} className="task-card">
              <span className="task-title">🌾 {cycle.crop_name} — {cycle.code}</span>
              <span className="task-meta">{cycle.status === 'recolte' ? t('récolte en cours') : t('récolte · intrant')}</span>
            </Link>
          ))}
        </section>
      )}

      {hasQuick && (
        <section>
          <h3>{t('Actions rapides')}</h3>
          {canElevage && (
            <Link to="/elevage/soin" className="task-card">
              <span className="task-title">💉 {t('Soin / vaccination')}</span>
              <span className="task-meta">{t('produit · dose · délai d’attente')}</span>
            </Link>
          )}
          {canProduction && (
            <Link to="/elevage/couvoir" className="task-card">
              <span className="task-title">🥚 {t('Couvoir')}</span>
              <span className="task-meta">{t('mirage · éclosion')}</span>
            </Link>
          )}
          {canProduction && (
            <Link to="/elevage/traite" className="task-card">
              <span className="task-title">🥛 {t('Traite du jour')}</span>
              <span className="task-meta">{t('matin · soir')}</span>
            </Link>
          )}
          {canRh && (
            <Link to="/rh/presence" className="task-card">
              <span className="task-title">🧑‍🌾 {t('Présence du jour')}</span>
              <span className="task-meta">{t('toute l’équipe · 1 validation')}</span>
            </Link>
          )}
          {canAffecter && (
            <Link to="/taches/affecter" className="task-card">
              <span className="task-title">📋 {t('Affecter une tâche')}</span>
              <span className="task-meta">{t('au collègue ou au libre-service')}</span>
            </Link>
          )}
          {canRessources && (
            <Link to="/ressources/releve" className="task-card">
              <span className="task-title">🔢 {t('Relevé de compteur')}</span>
              <span className="task-meta">{t('eau · énergie')}</span>
            </Link>
          )}
          {can('provenderie', 'C') && (
            <Link to="/provenderie/lancer" className="task-card">
              <span className="task-title">🏭 {t('Lancer un OP au moulin')}</span>
              <span className="task-meta">{t('formule · machines · sacs')}</span>
            </Link>
          )}
          {can('logistique', 'C') && (
            <Link to="/logistique/inventaire" className="task-card">
              <span className="task-title">📋 {t('Inventaire physique')}</span>
              <span className="task-meta">{t('comptage · écarts')}</span>
            </Link>
          )}
          {can('logistique', 'C') && (
            <Link to="/logistique/conservation" className="task-card">
              <span className="task-title">📦 {t('Contrôle de conservation')}</span>
              <span className="task-meta">{t('pesée · état · cours du marché')}</span>
            </Link>
          )}
          {can('logistique', 'C') && (
            <Link to="/logistique/reception-aliment" className="task-card">
              <span className="task-title">🚚 {t('Réception d’aliment')}</span>
              <span className="task-meta">{t('au portail · fournisseur')}</span>
            </Link>
          )}
          {can('commerce', 'C') && (
            <Link to="/commerce/encaisser" className="task-card">
              <span className="task-title">💰 {t('Encaisser une créance')}</span>
              <span className="task-meta">{t('chez le client')}</span>
            </Link>
          )}
          {can('commerce', 'M') && (
            <Link to="/commerce/retour" className="task-card">
              <span className="task-title">↩️ {t('Retour client')}</span>
              <span className="task-meta">{t('reprise · avoir')}</span>
            </Link>
          )}
          {can('commerce', 'C') && (
            <Link to="/commerce/vente" className="task-card">
              <span className="task-title">💰 {t('Vente rapide')}</span>
              <span className="task-meta">{t('brouillon')}</span>
            </Link>
          )}
          {can('logistique', 'M') && (
            <Link to="/logistique/mouvement" className="task-card">
              <span className="task-title">📦 {t('Mouvement de stock')}</span>
              <span className="task-meta">{t('entrée · sortie')}</span>
            </Link>
          )}
          {can('depenses', 'C') && (
            <Link to="/depenses/nouvelle" className="task-card">
              <span className="task-title">🧾 {t('Dépense')}</span>
              <span className="task-meta">{t('reçu photo')}</span>
            </Link>
          )}
          {canRessources && (
            <Link to="/ressources/ravitaillement" className="task-card">
              <span className="task-title">💧 {t('Ravitaillement citerne')}</span>
              <span className="task-meta">{t('appoint d’eau')}</span>
            </Link>
          )}
          {abattoirC && (
            <>
              {/* Tournées : tous les points/zones en une validation (les
                  écrans unitaires restent accessibles depuis les tournées). */}
              <Link to="/abattoir/temperature/tournee" className="task-card">
                <span className="task-title">🌡️ {t('Tournée températures')}</span>
                <span className="task-meta">{t('tous les points · 1 validation')}</span>
              </Link>
              <Link to="/abattoir/nettoyage/tournee" className="task-card">
                <span className="task-title">🧽 {t('Tournée nettoyage')}</span>
                <span className="task-meta">{t('toutes les zones · 1 validation')}</span>
              </Link>
              <Link to="/abattoir/reception" className="task-card">
                <span className="task-title">🚚 {t('Réception vif')}</span>
                <span className="task-meta">{t('contrôle ante-mortem')}</span>
              </Link>
              <Link to="/abattoir/ccp" className="task-card">
                <span className="task-title">📋 {t('Relevé CCP')}</span>
                <span className="task-meta">{t('points critiques')}</span>
              </Link>
              <Link to="/abattoir/sousproduit/tournee" className="task-card">
                <span className="task-title">♻️ {t('Tournée sous-produits')}</span>
                <span className="task-meta">{t('sang · plumes · viscères · 1 validation')}</span>
              </Link>
              <Link to="/abattoir/decoupe" className="task-card">
                <span className="task-title">✂️ {t('Découpe')}</span>
                <span className="task-meta">{t('atelier de désassemblage')}</span>
              </Link>
            </>
          )}
        </section>
      )}

      {batches.length === 0 && (
        <p className="muted">
          {t('Aucun lot local — la synchronisation les rapatriera au premier passage réseau.')}
        </p>
      )}
      {nothing && batches.length > 0 && (
        <p className="muted">
          {t("Votre rôle n'a pas encore d'action terrain dans cette version — consultez « Mon espace ».")}
        </p>
      )}

      <div style={{ height: 24 }} aria-hidden="true" />
    </div>
  )
}
