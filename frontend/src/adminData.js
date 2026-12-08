const SCORE_ENTRY = /^\s*(\d{1,2})\s*-\s*(\d{1,2})\s*[:=]\s*(\d+(?:[.,]\d+)?)\s*$/

export function parseCorrectScoreOdds(text) {
  const odds = {}
  const lines = text.split(/\r?\n/).map((line) => line.trim()).filter(Boolean)

  if (lines.length === 0) {
    throw new Error('Saisis au moins une cote de score exact.')
  }

  for (const [index, line] of lines.entries()) {
    const match = line.match(SCORE_ENTRY)
    if (!match) {
      throw new Error(`Format incorrect à la ligne ${index + 1}. Utilise « 0-0 = 7,50 ».`)
    }

    const key = `${Number(match[1])}-${Number(match[2])}`
    const value = Number(match[3].replace(',', '.'))

    if (Object.hasOwn(odds, key)) {
      throw new Error(`Le score ${key} apparaît plusieurs fois.`)
    }

    if (!Number.isFinite(value) || value <= 0) {
      throw new Error(`La cote du score ${key} doit être supérieure à zéro.`)
    }

    odds[key] = value
  }

  return odds
}

export function createRuleTestPayload({
  homeScore,
  awayScore,
  oddsText,
  vitalityScore,
  oddsChangePercent,
  tendanceSource = '',
  tendanceSeuilStable = '',
  halftime = false,
  under25Odds = '',
}) {
  const parsedHomeScore = Number(homeScore)
  const parsedAwayScore = Number(awayScore)
  const parsedVitality = vitalityScore === '' ? null : Number(vitalityScore)
  const parsedOddsChange = oddsChangePercent === '' ? null : Number(oddsChangePercent)
  const parsedUnder25 = under25Odds === '' ? null : Number(under25Odds)

  if (!Number.isInteger(parsedHomeScore) || parsedHomeScore < 0
    || !Number.isInteger(parsedAwayScore) || parsedAwayScore < 0) {
    throw new Error('Les scores doivent être des nombres entiers positifs ou nuls.')
  }

  if (parsedVitality !== null && (!Number.isFinite(parsedVitality) || parsedVitality < 0 || parsedVitality > 100)) {
    throw new Error('La vitalité doit être comprise entre 0 et 100.')
  }

  if (parsedOddsChange !== null && !Number.isFinite(parsedOddsChange)) {
    throw new Error('La variation des cotes sur deux minutes doit être un nombre valide.')
  }

  if (parsedUnder25 !== null && (!Number.isFinite(parsedUnder25) || parsedUnder25 <= 0)) {
    throw new Error('La cote Under 2.5 doit être supérieure à zéro.')
  }

  const parsedStableThreshold = tendanceSeuilStable === '' ? null : Number(tendanceSeuilStable)
  if (tendanceSource !== '' && tendanceSource !== 'cote_suggeree') {
    throw new Error('La source de tendance doit être cote_suggeree ou rester non confirmée.')
  }
  if (parsedStableThreshold !== null && (!Number.isFinite(parsedStableThreshold) || parsedStableThreshold < 0)) {
    throw new Error('Le seuil de tendance stable doit être un nombre positif ou nul.')
  }

  const exactScoreOdds = halftime && oddsText.trim() === '' ? {} : parseCorrectScoreOdds(oddsText)
  const requiredScores = halftime ? [] : [
    `${parsedHomeScore}-${parsedAwayScore}`,
    `${parsedHomeScore + 1}-${parsedAwayScore}`,
    `${parsedHomeScore}-${parsedAwayScore + 1}`,
  ]
  const missingScore = requiredScores.find((score) => !Object.hasOwn(exactScoreOdds, score))

  if (missingScore) {
    throw new Error(`La cote du score ${missingScore} est nécessaire pour tester F121-C.`)
  }

  return {
    home_score: parsedHomeScore,
    away_score: parsedAwayScore,
    exact_score_odds: exactScoreOdds,
    vitality_score: parsedVitality,
    odds_change_percent: parsedOddsChange,
    tendance_source: tendanceSource || null,
    tendance_seuil_stable: parsedStableThreshold,
    halftime: Boolean(halftime),
    under_2_5_odds: parsedUnder25,
  }
}

export async function requestAdminApi(path, csrfToken, { method = 'GET', body } = {}) {
  const headers = { Accept: 'application/json' }
  if (body !== undefined) {
    headers['Content-Type'] = 'application/json'
  }
  if (method !== 'GET') {
    headers['X-CSRF-TOKEN'] = csrfToken
  }

  const response = await fetch(path, {
    method,
    credentials: 'same-origin',
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  if (!response.headers.get('content-type')?.includes('application/json')) {
    throw new Error(`Réponse admin inattendue (HTTP ${response.status}). Vérifiez la session administrateur.`)
  }
  const result = await response.json()

  if (!response.ok) {
    const validationMessage = result.errors ? Object.values(result.errors).flat().join(' ') : ''
    throw new Error(validationMessage || result.message || 'La requête admin a échoué.')
  }

  return result
}

const TEAM_STATISTICS = [
  ['shots', 'Tirs'],
  ['shots_on_target', 'Tirs cadrés'],
  ['corners', 'Corners'],
  ['possession', 'Possession'],
]

/**
 * Lignes brutes par équipe. Une valeur absente ou null reste « Non disponible », jamais 0.
 */
export function teamStatisticsRows(teamStatistics) {
  if (!teamStatistics || typeof teamStatistics !== 'object') return []

  const format = (key, value) => {
    if (typeof value !== 'number' || !Number.isFinite(value)) return 'Non disponible'
    return key === 'possession' ? `${value} %` : String(value)
  }

  return TEAM_STATISTICS.map(([key, label]) => ({
    key,
    label,
    home: format(key, teamStatistics.home?.[key]),
    away: format(key, teamStatistics.away?.[key]),
  }))
}

const JOURNAL_INCIDENTS = {
  football_data_missing: 'Incident : données du match manquantes',
  football_provider_unavailable: 'Incident : fournisseur football indisponible',
  odds_provider_unavailable: 'Incident : fournisseur de cotes indisponible',
  odds_market_unavailable: 'Incident : marché des scores exacts indisponible',
  odds_data_missing: 'Incident : cotes du match manquantes',
  statistics_unavailable: 'Incident : statistiques indisponibles',
  match_stopped: 'Match arrêté',
  quota_threshold_reached: 'Quota épuisé',
  match_processing_error: 'Incident : erreur de traitement',
  scan_paused: 'Pas de scan (écart trop grand)',
  scan_resumed: 'Scan repris',
  match_finished: 'Match terminé : suivi arrêté',
  penalty_shootout: 'Tirs au but : pas d’analyse',
  plancher_scan: 'Plancher : aucun pari',
  plancher_plus_scan: 'Plancher+ : aucun pari',
}

const JOURNAL_DECISIONS = {
  alert: 'Alerte',
  duplicate_suppressed: 'Doublon évité',
  reevaluate: 'But détecté',
  invalidated: 'Alerte invalidée',
  expired: 'Alerte expirée',
}

/**
 * Libellé français d'une ligne du Journal, à partir de sa décision et de son type d'événement.
 */
export function journalDecisionLabel({ decision, eventType }) {
  if (eventType === 'plancher_scan' && decision === 'alert') return 'Plancher'
  if (eventType === 'plancher_plus_scan' && decision === 'alert') return 'Plancher+'
  if (decision === 'no_alert') {
    return eventType === 'evaluation' ? 'Abstention' : (JOURNAL_INCIDENTS[eventType] ?? 'Incident')
  }

  return JOURNAL_DECISIONS[decision] ?? decision
}

const ALERT_LEVELS = {
  'ALERTE CRITIQUE': ['critical', 'Alerte Critique'],
  'ALERTE HAUTE': ['high', 'Alerte Haute'],
  'SIGNAL MI-TEMPS': ['halftime', 'Signal Mi-temps'],
  'PARI NEUTRE': ['neutral', 'Pari Neutre'],
  PLANCHER: ['neutral', 'Plancher'],
  'PLANCHER+': ['neutral', 'Plancher+'],
}

const LEVEL_SEVERITY = ['critical', 'high', 'halftime', 'neutral', 'other']

function titleCase(text) {
  return text.toLowerCase().replace(/(^|[\s-])(\p{L})/gu, (_, separator, letter) => separator + letter.toUpperCase())
}

function parseDecimal(value) {
  const number = Number(String(value).replace(',', '.').replace(/[^\d.+-]/g, ''))
  return Number.isFinite(number) ? number : null
}

/**
 * Lit le message d'alerte réel (format fixe d'AlertMessageFormatter) pour l'afficher en carte.
 * Retourne null si le message ne suit pas ce format : l'interface affiche alors le texte brut.
 */
export function parseAlertMessage(message) {
  let lines = String(message ?? '').split(/\r?\n/).map((line) => line.trim()).filter(Boolean)
  // Profil v6.1 : l’alerte forte ajoute une première ligne « >>> ALERTE FORTE · confiance … <<< » avant le titre.
  const strong = Boolean(lines[0]?.startsWith('>>>') && lines[0].includes('ALERTE FORTE'))
  if (strong) lines = lines.slice(1)
  if (lines.length < 2) return null

  const [titleLine, matchLine, ...rest] = lines
  const [title, validity = ''] = titleLine.split(' · ')
  const known = ALERT_LEVELS[title]
  if (!known && !title.startsWith('ALERTE ')) return null

  const matchParts = matchLine.match(/^(.+?)\s{2,}(\?-\?|\d+-\d+)(?:\s{2,}(\d+)')?$/)
  const parsed = {
    level: known ? known[0] : 'other',
    label: known ? known[1] : titleCase(title),
    validUntil: validity.match(/\d{1,2}:\d{2}/)?.[0] ?? null,
    match: matchParts ? matchParts[1] : matchLine,
    score: matchParts && matchParts[2] !== '?-?' ? matchParts[2] : null,
    minute: matchParts?.[3] === undefined ? null : Number(matchParts[3]),
    target: null,
    bet: null,
    suggestedScore: null,
    odds: [],
    gap: null,
    vitality: null,
    trend: null,
    rule: null,
    confidence: null,
    vitalityNote: null,
    options: [],
    strong,
  }

  for (const line of rest) {
    for (const part of line.split(' | ')) {
      const separator = part.indexOf(' : ')
      if (separator < 0) continue
      const key = part.slice(0, separator).trim()
      const value = part.slice(separator + 3).trim()

      if (key === 'Prochain but') parsed.target = value
      else if (key === 'Pari') parsed.bet = value
      else if (key === 'Pari central' || key === 'Pari prudent') {
        parsed.options.push({ label: key, text: value })
        parsed.bet ??= value
      }
      else if (key === 'Écart') parsed.gap = value === 'n.c.' ? null : value
      else if (key === 'Vitalité' && value.startsWith('non disponible')) parsed.vitalityNote = `Vitalité ${value}`
      else if (key === 'Vitalité') parsed.vitality = value === 'n.c.' ? null : parseDecimal(value.split('/')[0])
      else if (key.startsWith('Option')) parsed.options.push({ label: key, text: value })
      else if (key === 'Tendance') parsed.trend = value === 'n.c.' ? null : value
      else if (key === 'Règle') parsed.rule = value
      else if (key === 'Confiance') parsed.confidence = value
      else if (key.startsWith('Cote')) {
        const suggested = key.match(/^Cote suggérée \((\d+-\d+)\)$/)
        if (suggested) parsed.suggestedScore = suggested[1]
        parsed.odds.push({ label: suggested ? 'Cote' : key, value })
      }
    }
  }

  return parsed
}

/**
 * Décision affichée pour un match suivi : niveau de son alerte active la plus forte, sinon l'état connu
 * (vitalité sous le minimum réglé = abstention, sinon surveillance). Toujours un libellé, jamais la couleur seule.
 */
export function trackedMatchDecision(match, parsedAlerts, minimumVitality = 41) {
  const name = `${match.homeTeam} - ${match.awayTeam}`
  const alerts = parsedAlerts
    .filter((alert) => alert.matchName === name && alert.parsed)
    .sort((left, right) => LEVEL_SEVERITY.indexOf(left.parsed.level) - LEVEL_SEVERITY.indexOf(right.parsed.level))

  if (alerts.length) return { tone: alerts[0].parsed.level, label: alerts[0].parsed.label }
  if (!match.capturedAt) return { tone: 'watch', label: 'En attente du premier relevé' }
  if (match.vitality === null || match.vitality === undefined) return { tone: 'dead', label: 'Vitalité non calculable · abstention' }
  if (Number(match.vitality) < minimumVitality) return { tone: 'dead', label: 'Match mort · abstention' }

  return { tone: 'watch', label: 'Surveillance' }
}

/**
 * Quota API restant d'après le dernier relevé des en-têtes du fournisseur (cotes, sinon football).
 */
export function quotaSummary(providerStatus) {
  // Football et cotes partagent le même quota de compte API-Football : le restant affiché est le plus bas (relevé le
  // plus récent), la limite est celle du jour envoyée par le fournisseur (en-tête x-ratelimit-requests-limit).
  const statuses = [providerStatus?.odds, providerStatus?.football].filter(Boolean)
  const remainings = statuses.map((status) => status.requestsRemaining).filter((value) => typeof value === 'number')
  if (!remainings.length) return { remaining: null, limit: null, percent: null }

  const remaining = Math.min(...remainings)
  const limits = statuses.map((status) => status.requestsLimit).filter((value) => typeof value === 'number' && value > 0)
  const limit = limits.length ? Math.max(...limits) : null
  const percent = limit ? Math.round((remaining / limit) * 100) : null

  return { remaining, limit, percent }
}

/**
 * Durée écoulée lisible (« il y a 12 s »), à partir d'une date ISO et de l'heure courante en millisecondes.
 */
export function elapsedLabel(value, now) {
  if (!value) return 'aucun relevé'
  if (!now) return '…'
  const seconds = Math.max(0, Math.floor((now - Date.parse(value)) / 1000))
  if (seconds < 60) return `il y a ${seconds} s`
  if (seconds < 3600) return `il y a ${Math.floor(seconds / 60)} min`
  if (seconds < 86400) return `il y a ${Math.floor(seconds / 3600)} h`

  return `il y a ${Math.floor(seconds / 86400)} j`
}

// Statuts API-Football (libellés longs renvoyés par fixtures?live=all, codes courts et statuts du pilote fictif).
const MATCH_STATUSES = [
  [['first half', 'first half, kick off', '1h'], '1re MT', true],
  [['halftime', 'ht'], 'Mi-temps', false],
  [['second half', 'second half, 2nd half started', '2h'], '2e MT', true],
  [['extra time', 'et'], 'Prolongation', true],
  [['break time', 'bt'], 'Pause avant prolongation', false],
  [['penalty in progress', 'p'], 'Tirs au but', false],
  [['match suspended', 'susp'], 'Suspendu', false],
  [['match interrupted', 'int'], 'Interrompu', false],
  [['match finished', 'ft', 'finished'], 'Terminé', false],
  [['match finished after extra time', 'aet'], 'Terminé après prolongation', false],
  [['match finished after penalty', 'pen'], 'Terminé aux tirs au but', false],
  [['match postponed', 'pst'], 'Reporté', false],
  [['match cancelled', 'canc'], 'Annulé', false],
  [['match abandoned', 'abd'], 'Abandonné', false],
  [['technical loss', 'awd'], 'Défaite technique', false],
  [['walkover', 'wo'], 'Forfait', false],
  [['in progress', 'live'], 'En cours', true],
  [['not started', 'ns', 'upcoming'], 'À venir', false],
  [['time to be defined', 'tbd'], 'Horaire à définir', false],
]

/**
 * État d'un match en français, avec la minute pour les phases de jeu : « 1re MT · 6' », « Mi-temps », « Terminé ».
 */
export function matchStatusLabel(status, minute) {
  const key = String(status ?? '').trim().toLowerCase()
  const known = MATCH_STATUSES.find(([names]) => names.includes(key))
  const label = known ? known[1] : (String(status ?? '').trim() || 'État inconnu')
  const withMinute = (known ? known[2] : true) && typeof minute === 'number'

  return withMinute ? `${label} · ${minute}'` : label
}

/**
 * Raison pour laquelle un match ne peut pas être suivi, ou null s'il peut l'être.
 */
export function unavailableReason(match, quotaRemaining, allowWithoutStatistics = true) {
  if (match.tracked) return null
  const reasons = []
  if (!match.exactScoreMarketAvailable) reasons.push('cotes de score exact non disponibles pour ce match')
  if (match.statisticsCoverage === false && !allowWithoutStatistics) reasons.push('statistiques non couvertes pour cette compétition')
  if (quotaRemaining === 0) reasons.push('quota API épuisé')
  if (!reasons.length) return null

  const text = reasons.join(' ; ')
  return `${text[0].toUpperCase()}${text.slice(1)}.`
}

// Noms affichés des championnats suivis par défaut (identifiants API-Football).
const LEAGUE_NAMES = {
  39: ['premier-league', 'Premier League'],
  140: ['liga', 'Liga'],
  135: ['serie-a', 'Serie A'],
  78: ['bundesliga', 'Bundesliga'],
  61: ['ligue-1', 'Ligue 1'],
  2: ['ligue-des-champions', 'Ligue des champions'],
  3: ['europa-league', 'Europa League'],
}

export const DEFAULT_TRACKED_LEAGUE_IDS = [39, 140, 135, 78, 61, 2, 3]

/**
 * Pastilles du filtre par championnat : « Tous » (championnats suivis), un par championnat suivi, « Autres ».
 * Chaque pastille a une clé stable, utilisée dans l'URL (?ligue=).
 */
export function leagueFilters(leagueIds = DEFAULT_TRACKED_LEAGUE_IDS) {
  const ids = leagueIds.map(Number).filter(Number.isFinite)

  return [
    { key: 'tous', label: 'Tous', leagueIds: ids },
    ...ids.map((id) => ({ key: LEAGUE_NAMES[id]?.[0] ?? `ligue-${id}`, label: LEAGUE_NAMES[id]?.[1] ?? `Ligue ${id}`, leagueIds: [id] })),
    { key: 'autres', label: 'Autres', leagueIds: null, excludedLeagueIds: ids },
  ]
}

function matchesLeagueFilter(match, filter) {
  const leagueId = Number(match.leagueId)
  if (filter.leagueIds === null) return !filter.excludedLeagueIds.includes(leagueId)

  return filter.leagueIds.includes(leagueId)
}

/**
 * Nombre de matchs du flux en direct par pastille (indépendant de la recherche).
 */
export function leagueFilterCounts(matches, filters) {
  return Object.fromEntries(filters.map((filter) => [filter.key, matches.filter((match) => matchesLeagueFilter(match, filter)).length]))
}

/**
 * Clé de pastille valide à partir du paramètre ?ligue= de l'URL ; « tous » par défaut.
 */
export function leagueFilterFromUrl(search, filters) {
  const value = new URLSearchParams(search).get('ligue')

  return filters.some((filter) => filter.key === value) ? value : 'tous'
}

function normalizeSearch(text) {
  return String(text ?? '').normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase()
}

/**
 * Rencontres à afficher : championnat choisi (« Tous » = championnats suivis, « Autres » = le reste), recherche sur
 * les équipes et la compétition, puis matchs suivis ou en alerte d'abord, et minute la plus avancée d'abord.
 */
export function availableMatchesView(matches, { leagueIds = DEFAULT_TRACKED_LEAGUE_IDS, league = 'tous', query = '', alertMatchNames = [] } = {}) {
  const filters = leagueFilters(leagueIds)
  const filter = filters.find((candidate) => candidate.key === league) ?? filters[0]
  const alerts = new Set(alertMatchNames)
  const search = normalizeSearch(query.trim())
  const priority = (match) => (match.tracked || alerts.has(`${match.homeTeam} - ${match.awayTeam}`) ? 0 : 1)
  const minute = (match) => (typeof match.minute === 'number' ? match.minute : -1)

  return matches
    .filter((match) => matchesLeagueFilter(match, filter))
    .filter((match) => search === '' || normalizeSearch(`${match.homeTeam} ${match.awayTeam} ${match.competition}`).includes(search))
    .sort((left, right) => priority(left) - priority(right) || minute(right) - minute(left))
}

/**
 * Pastille réellement affichée : si l'administrateur n'a pas choisi de championnat et qu'aucun match des
 * championnats suivis n'est en direct, « Autres » s'ouvre à la place de « Tous » (vide).
 */
export function effectiveLeagueFilter(selected, chosen, counts) {
  if (chosen || selected !== 'tous') return selected

  return counts.tous === 0 && counts.autres > 0 ? 'autres' : 'tous'
}

/**
 * Le paramètre ?ligue= désigne-t-il un choix explicite de l'administrateur (et non « auto ») ?
 */
export function leagueChosenInUrl(search, filters) {
  const value = new URLSearchParams(search).get('ligue')

  return value !== null && value !== 'auto' && filters.some((filter) => filter.key === value)
}

/**
 * État du scan affiché : « Scan automatique », « Scan manuel » ou « Scan en pause ».
 */
export function scanModeLabel(scanMode) {
  if (!scanMode) return 'État du scan…'
  if (scanMode.paused) return 'Scan en pause'

  return scanMode.mode === 'manual' ? 'Scan manuel' : 'Scan automatique'
}

/**
 * Matchs à venir : même filtre par championnat et même recherche que les matchs en direct ; ordre du serveur
 * (heure de coup d’envoi) conservé.
 */
export function upcomingMatchesView(matches, { leagueIds = DEFAULT_TRACKED_LEAGUE_IDS, league = 'tous', query = '' } = {}) {
  const filters = leagueFilters(leagueIds)
  const filter = filters.find((candidate) => candidate.key === league) ?? filters[0]
  const search = normalizeSearch(query.trim())

  return matches
    .filter((match) => matchesLeagueFilter(match, filter))
    .filter((match) => search === '' || normalizeSearch(`${match.homeTeam} ${match.awayTeam} ${match.competition}`).includes(search))
}

export const OPTION_TYPE_LABELS = {
  targeted: 'Ciblée',
  neutral: 'Neutre',
  over45: 'Over buts + 0.5 (F121-D)',
  halftime_over05: 'Over 0.5 2e MT (F121-E2)',
  plancher_central: 'Plancher central',
  plancher_prudent: 'Plancher prudent',
  plancher_plus_central: 'Plancher+ central',
  plancher_plus_prudent: 'Plancher+ prudent',
}

export const PLANCHER_SCAN_LABELS = { depart: 'départ', pause: 'pause (E2)', soixante: 'soixante' }

const formatOdds = (value) => {
  if (value === null || value === undefined || !Number.isFinite(Number(value))) return null
  const text = Number(value).toFixed(3)
  return text.endsWith('0') ? text.slice(0, -1) : text
}

/**
 * Scan Plancher du Journal : textes prêts à afficher (scan, liste ≤ 8.00, total_max, plancher, paris et cotes,
 * « valeur faible », paris écartés, Under 2.5, Under de la ligne total_max + 0.5, signal E2 d’origine).
 */
export function plancherSummary(plancher) {
  if (!plancher) return null
  const limit = formatOdds(plancher.scoreOddsLimit ?? 8)
  const list = plancher.list ?? []
  const floor = plancher.floor
  const underAbove = plancher.underAboveTotalMax
  const e2 = plancher.e2Signal

  return {
    title: `Mode ${plancher.mode ?? 'Plancher'} · scan ${PLANCHER_SCAN_LABELS[plancher.scan] ?? plancher.scan}`,
    moment: [plancher.minute === null || plancher.minute === undefined ? null : `${plancher.minute}'`, plancher.score].filter(Boolean).join(' · '),
    list: list.length ? `Liste ≤ ${limit} : ${list.map((item) => item.score).join(', ')}` : `Liste ≤ ${limit} : aucun score atteignable`,
    listLabel: `Liste ≤ ${limit}`,
    scores: list.map((item) => item.score),
    floor: plancher.totalMax === null || plancher.totalMax === undefined ? null : `total_max ${plancher.totalMax} · Plancher ${floor > 0 ? '+' : ''}${floor} but${Math.abs(floor) > 1 ? 's' : ''}`,
    bets: (plancher.proposals ?? []).map((bet) => ({
      key: bet.type,
      label: bet.type === 'central' ? 'Pari central' : 'Pari prudent',
      text: `${bet.bet} @${formatOdds(bet.odds)}`,
      lowValue: bet.lowValue === true,
    })),
    skipped: (plancher.skipped ?? []).map((bet) => `${bet.bet} : ${bet.reason}`),
    unders: [
      plancher.under25 === null || plancher.under25 === undefined ? null : `Under 2.5 : ${formatOdds(plancher.under25)}`,
      underAbove?.odds ? `Under ${underAbove.line} : ${formatOdds(underAbove.odds)}` : null,
      e2 ? `Signal E2 d’origine : ${e2.inBand ? 'oui' : 'non'} (${formatOdds(e2.minimum)} à ${formatOdds(e2.maximum)}, sans décider)` : null,
    ].filter(Boolean).join(' · '),
    notified: plancher.notified === true,
  }
}

export const PLANCHER_PLUS_SCAN_LABELS = { depart: 'départ', suivi: 'suivi', pause: 'pause' }

/**
 * Scan Plancher+ du Journal (annexe « Quoi coder v5 », section 8) : régime, plafond et sa source (lignes Under, Totaux
 * d’équipe), T_P et le nombre de scores qui le soutiennent, « but possible », T_U (et la cote Under lue), N, plafonné,
 * confiance faible, lecture unique, action, pari et cote ; colonnes de test sans décider (Plancher élargi, répartition
 * des buts restants, ancienne échelle A, hypothèse « 0-0 ≤ 8.00 »). Les lignes plus anciennes (v3) restent lisibles.
 */
export function plancherPlusSummary(plancher) {
  if (!plancher) return null
  const limit = formatOdds(plancher.scoreOddsLimit ?? 8)
  const proposal = plancher.proposal
  const distribution = (plancher.distribution ?? []).filter((row) => row.percent !== null && row.percent !== undefined)

  return {
    title: `Mode Plancher+ · scan ${PLANCHER_PLUS_SCAN_LABELS[plancher.scan] ?? plancher.scan}`,
    moment: [plancher.minute === null || plancher.minute === undefined ? null : `${plancher.minute}'`, plancher.score].filter(Boolean).join(' · '),
    regime: plancherPlusRegime(plancher),
    ceiling: plancherPlusCeiling(plancher),
    tp: plancher.tp === null || plancher.tp === undefined ? `T_P absent (aucun total soutenu par ${plancher.minScores ?? 2} scores ≤ ${limit})` : `T_P ${plancher.tp} (${plancher.tpCount} score${plancher.tpCount > 1 ? 's' : ''} ≤ ${limit} à ce total)`,
    possible: plancher.butPossible ? `But possible : ${plancher.possible} buts (un seul score, 50 %, jamais parié)` : null,
    tu: (plancher.tu === null || plancher.tu === undefined ? `T_U absent (pas de cote Under ${plancher.underLine})` : `T_U ${plancher.tu} (Under ${plancher.underLine} à ${formatOdds(plancher.underOdds)}, ${plancher.scale === 'premier chiffre' ? 'premier chiffre' : `échelle ${plancher.scale}`})`)
      + (plancher.tuIgnored ? ` · ignoré (${plancher.underIgnoredFromGoals} buts ou plus)` : ''),
    n: plancher.n === null || plancher.n === undefined ? 'N absent' : `N = ${plancher.n}${plancher.tuIgnored ? ', T_P seul' : ''}${plancher.reference === null || plancher.reference === undefined ? '' : ` (référence ${plancher.reference})`}`,
    flags: [plancher.capped ? 'Plafonné' : null, plancher.singleReading ? 'Lecture unique' : null, plancher.lowConfidence ? 'Confiance faible' : null].filter(Boolean),
    action: plancher.action ?? null,
    bet: proposal ? { label: proposal.type === 'prudent' ? 'Pari prudent' : 'Pari central', text: `${proposal.bet} @${formatOdds(proposal.odds)}`, lowValue: proposal.lowValue === true } : null,
    skipped: plancher.skipped ? `${plancher.skipped.bet} : ${plancher.skipped.reason}` : null,
    tests: [
      plancher.wide ? `Plancher élargi (≤ ${formatOdds(plancher.wide.limit)}) : ${plancher.wide.tp ?? 'absent'}` : null,
      distribution.length ? `Buts de plus selon l’Under : ${distribution.map((row) => `${row.goals} → ${String(row.percent).replace('.', ',')} %`).join(', ')}` : null,
      plancher.oldScaleA === null || plancher.oldScaleA === undefined ? null : `Ancienne échelle A : ${plancher.oldScaleA}`,
      plancher.zeroZero ? `0-0 ≤ ${limit} : ${plancher.zeroZero.atMostLimit ? 'oui' : 'non'}${plancher.zeroZero.odds ? ` (${formatOdds(plancher.zeroZero.odds)})` : ''}` : null,
    ].filter(Boolean).join(' · '),
    notified: plancher.notified === true,
  }
}

function plancherPlusRegime(plancher) {
  if (!('regime' in plancher)) return null
  if (!plancher.regime) return `Régime : ${plancher.regimeNote ?? 'non lu'}`
  const over = plancher.regimeOver25 ? ` (Over 2.5 à ${formatOdds(plancher.regimeOver25)}${plancher.scan === 'depart' ? '' : ', lu au départ'})` : ''
  return `Régime ${plancher.regime}${over}${plancher.advice ? ` : ${plancher.advice}` : ''}`
}

function plancherPlusCeiling(plancher) {
  if (!('ceiling' in plancher) || !('regime' in plancher)) return null
  const detail = plancher.ceilingDetail
  const team = detail?.teamControl === 'appliqué'
    ? `Totaux d’équipe ${detail.teamTotals.home.goals} + ${detail.teamTotals.away.goals} = ${detail.teamCeiling}`
    : detail?.teamControl ? `Totaux d’équipe ${detail.teamControl}` : null
  const head = plancher.ceiling === null || plancher.ceiling === undefined
    ? 'Aucun plafond'
    : `Plafond ${plancher.ceiling} (${plancher.ceilingSource}${plancher.ceilingFromDeparture ? ', fixé au départ' : ''})`
  return [head, team].filter(Boolean).join(' · ')
}

/**
 * Comparaison Plancher / Plancher+ des statistiques : une colonne par pari, dans l'ordre du tableau.
 */
export function goalFloorComparisonColumns(statistics) {
  const comparison = statistics?.goalFloorComparison ?? {}

  return ['plancher_central', 'plancher_prudent', 'plancher_plus_central', 'plancher_plus_prudent']
    .filter((type) => comparison[type] && (comparison[type].options > 0 || type === 'plancher_central' || type === 'plancher_plus_central'))
    .map((type) => ({ type, label: OPTION_TYPE_LABELS[type], ...comparison[type] }))
}

/**
 * Requêtes API-Football par jour (UTC) : total, échecs de connexion et détail par type, du plus fréquent au plus rare.
 */
export function apiRequestRows(statistics) {
  return (statistics?.apiRequests ?? []).map((day) => ({
    key: day.day,
    day: day.day.split('-').reverse().join('/'),
    total: day.total,
    failures: day.failures,
    detail: Object.entries(day.byType ?? {}).sort(([, left], [, right]) => right - left).map(([type, count]) => `${type} : ${count}`).join(' · '),
  }))
}

/**
 * Bilan du radar F122 (profil v6, section 7) : une ligne par groupe, taux en pourcentage français.
 */
export function radarGroupRows(statistics) {
  return (statistics?.radar?.groups ?? []).map((row) => ({
    label: row.label,
    good: row.good,
    bad: row.bad,
    rate: row.rate === null || row.rate === undefined ? '—' : `${String(row.rate).replace('.', ',')} %`,
  }))
}

/**
 * Journal du radar F122 : derniers signaux (niveau, baisse, ×n, écart, pression F124, résultat).
 */
export function radarSignalRows(statistics) {
  const number = (value, digits) => (value === null || value === undefined ? 'n.c.' : Number(value).toFixed(digits).replace('.', ','))

  return (statistics?.radar?.signals ?? []).map((signal, index) => ({
    key: `${signal.at}-${signal.team}-${signal.level}-${index}`,
    match: `${signal.match} (${signal.score})`,
    minute: signal.minute === null || signal.minute === undefined ? '—' : `${signal.minute}’`,
    team: signal.team,
    level: `${signal.level}${signal.streak > 0 ? ` · ×${signal.streak}` : ''}${signal.role === 'contre_verrou' ? ' · contre-verrou' : signal.role === 'renforce' ? ' · renfort du verrou' : ''}`,
    drop: `${number(Math.abs(signal.drop), 2)} %`,
    gap: signal.gap === null || signal.gap === undefined ? 'n.c.' : `${signal.gap > 0 ? '+' : ''}${number(signal.gap, 2)}`,
    pressure: signal.pressureKnown ? (signal.pressure ? 'de son côté' : 'adverse ou égale') : 'n.c.',
    result: signal.result,
  }))
}

export const OPTION_DECISIONS = [['unset', 'Non renseignée'], ['played', 'Jouée'], ['ignored', 'Ignorée']]

export const OPTION_OUTCOMES = [['pending', 'En attente'], ['won', 'Gagnée'], ['lost', 'Perdue'], ['cancelled', 'Annulée']]

/**
 * Lignes « règle × type d’option » des statistiques, avec le taux sur toutes les options et sur les seules jouées.
 */
export function statisticsOptionRows(byRule) {
  return Object.entries(byRule ?? {}).flatMap(([rule, data]) => Object.entries(data.byType ?? {}).map(([type, block]) => ({
    key: `${rule}-${type}`,
    rule,
    type,
    label: OPTION_TYPE_LABELS[type] ?? type,
    ...block,
  })))
}

/**
 * Taux d’une origine de résultats (automatique ou notée à la main) : « 41,8 % (74 / 177) », ou « — » sans résultat.
 */
export function sourceRate(block) {
  const won = block?.won ?? 0
  const total = won + (block?.lost ?? 0)
  if (total === 0) return '—'
  return `${((won / total) * 100).toLocaleString('fr-FR', { minimumFractionDigits: 1, maximumFractionDigits: 1 })} % (${won} / ${total})`
}

/** Lignes « niveau de confiance » des statistiques : élevée, faible, sans score, puis les tranches de score. */
export function confidenceStatisticsRows(statistics) {
  const levels = [['élevée', 'Confiance élevée (≥ seuil du profil)'], ['faible', 'Confiance faible'], ['sans score', 'Sans score']]
  const bands = ['0-20', '20-30', '30-40', '40-55', '55+']
  return [
    ...levels.map(([key, label]) => ({ key: `level-${key}`, label, ...(statistics?.byConfidence?.[key] ?? {}) })),
    ...bands.map((band) => ({ key: `band-${band}`, label: `Score ${band.replace('-', ' à ')} %`.replace('55+ %', '55 % et plus'), ...(statistics?.byConfidenceBand?.[band] ?? {}) })),
  ].filter((row) => row.targeted || row.neutral)
}

export const CONFIDENCE_RULES = ['F121-E1', 'F121-C', 'F162-Bis', 'F121-D', 'F121-E2', 'F121-C.2']

/** Score de confiance automatique (V12) : libellé court, ou null si l’évaluation n’en a pas. */
/**
 * Profil v6.1 : les 4 niveaux du score de confiance (seuils réglables : 20, 30 et 55 % aujourd’hui).
 */
export const CONFIDENCE_TIERS = {
  abstention: { label: 'Abstention', tone: 'dead' },
  neutre_seul: { label: 'Neutre seul', tone: 'neutral' },
  neutre_cible: { label: 'Neutre + ciblé', tone: 'high' },
  alerte_forte: { label: 'Alerte forte', tone: 'critical' },
}

export function confidenceSummary(confidence, tier = null) {
  if (!confidence) return null
  if (confidence.score === null || confidence.score === undefined) return 'Non calculé'
  const format = (value) => Number(value).toLocaleString('fr-FR', { minimumFractionDigits: 1, maximumFractionDigits: 1 })
  const tierInfo = CONFIDENCE_TIERS[tier ?? confidence.tier]
  if (tierInfo) return `${format(confidence.score)} % · ${tierInfo.label.toLowerCase()}`
  if (confidence.threshold === undefined || confidence.threshold === null) return `${format(confidence.score)} %`
  const level = Number(confidence.score) >= Number(confidence.threshold) ? 'confiance élevée' : 'confiance faible'
  return `${format(confidence.score)} % · ${level} (seuil ${format(confidence.threshold)} %)`
}

/**
 * Pari ciblé à la cote réelle du marché « prochain but » (relevée depuis le 8 décembre 2026), par tranche de confiance.
 * Gain net à mise 1 sur les options réglées dont la cote est connue ; cote moyenne du score exact à côté.
 */
export function targetedRealGainRows(statistics) {
  const decimal = (value, digits = 2) => (value === null || value === undefined ? '—' : Number(value).toFixed(digits).replace('.', ','))
  const labels = { toutes: 'Toutes les tranches', '0-20': '0 à 20 %', '20-30': '20 à 30 %', '30-40': '30 à 40 %', '40-55': '40 à 55 %', '55+': '55 % et plus (alerte forte)' }

  return Object.entries(labels).map(([key, label]) => {
    const block = statistics?.targetedRealGain?.[key] ?? {}

    return {
      key,
      label,
      options: block.options ?? 0,
      withOdds: block.withNextGoalOdds ?? 0,
      settled: block.settledWithOdds ?? 0,
      rate: block.successRatePercent === null || block.successRatePercent === undefined ? '—' : `${String(block.successRatePercent).replace('.', ',')} %`,
      nextGoalOdds: decimal(block.averageNextGoalOdds),
      exactScoreOdds: decimal(block.averageExactScoreOdds),
      net: block.netUnits === null || block.netUnits === undefined ? '—' : `${block.netUnits > 0 ? '+' : ''}${decimal(block.netUnits)}`,
      roi: block.roiPercent === null || block.roiPercent === undefined ? '—' : `${block.roiPercent > 0 ? '+' : ''}${decimal(block.roiPercent, 1)} %`,
    }
  })
}

const ALERT_OPTION_KINDS = {
  targeted: 'Ciblée',
  neutral: 'Neutre',
  over45: 'Over (F121-D)',
  halftime_over05: 'Mi-temps',
  plancher_central: 'Plancher central',
  plancher_prudent: 'Plancher prudent',
  plancher_plus_central: 'Plancher+ central',
  plancher_plus_prudent: 'Plancher+ prudent',
}

/**
 * Cartes du tableau de bord : une carte par match et par équipe désignée (les alertes de plusieurs règles sur la même
 * équipe, à quelques secondes d’écart, sont réunies : la plus récente est affichée, les règles sont listées). Les alertes
 * sans équipe (neutre, Plancher, mi-temps) gardent une carte chacune.
 */
export function alertCards(alerts) {
  const groups = new Map()
  for (const alert of alerts ?? []) {
    const team = alert.selection === 'home' || alert.selection === 'away'
    const key = team && alert.matchId ? `${alert.matchId}-${alert.selection}` : `alerte-${alert.id}`
    const group = groups.get(key) ?? { key, alerts: [] }
    group.alerts.push(alert)
    groups.set(key, group)
  }

  return [...groups.values()].map((group) => {
    const sorted = [...group.alerts].sort((left, right) => String(right.createdAt ?? '').localeCompare(String(left.createdAt ?? '')) || right.id - left.id)
    const alert = sorted[0]
    const parsed = parseAlertMessage(alert.message)

    return {
      key: group.key,
      alert,
      parsed,
      rules: [...new Set(sorted.map((item) => item.rule).filter(Boolean))],
      strong: alert.confidenceTier === 'alerte_forte' || parsed?.strong === true,
    }
  })
}

/**
 * Encadrés des options d’une alerte, tous au même format : type, pari, cotes, minute. Une alerte ciblée sans option
 * neutre affiche quand même l’encadré neutre, avec le motif (ligne déjà proposée, cote absente).
 */
export function alertOptionBoxes(alert) {
  const decimal = (value) => (value === null || value === undefined ? null : Number(value).toFixed(2))
  const minute = alert?.minute === null || alert?.minute === undefined ? null : `${alert.minute}’`
  const team = (side) => (side === 'home' ? alert.homeTeam : side === 'away' ? alert.awayTeam : null)
  const boxes = (alert?.options ?? []).map((option) => {
    if (option.type === 'targeted') {
      return {
        key: option.id,
        kind: ALERT_OPTION_KINDS.targeted,
        tone: 'targeted',
        title: `Prochain but ${team(option.side) ?? 'de l’équipe désignée'}`,
        odds: [
          { label: 'Cote prochain but', value: decimal(option.nextGoalOdds) ?? 'n.c.' },
          { label: `Cote du score ${option.scoreKey ?? ''}`.trim(), value: decimal(option.odds) ?? 'n.c.' },
        ],
        minute,
        note: null,
      }
    }

    return {
      key: option.id,
      kind: ALERT_OPTION_KINDS[option.type] ?? option.label,
      tone: option.type === 'neutral' ? 'neutral' : 'other',
      title: option.type === 'neutral' ? `Un but de plus · ${option.line ?? ''}`.trim() : option.line ?? option.label,
      odds: [{ label: 'Cote', value: decimal(option.odds) ?? 'non disponible' }],
      minute,
      note: null,
    }
  })

  if (boxes.some((box) => box.tone === 'targeted') && !boxes.some((box) => box.tone === 'neutral')) {
    boxes.push({ key: 'neutre-absent', kind: ALERT_OPTION_KINDS.neutral, tone: 'neutral', title: 'Un but de plus', odds: [], minute, note: alert.neutralNote ?? 'non proposé avec cette alerte' })
  }

  return boxes
}

/**
 * Montant en FCFA : espaces entre milliers, signe facultatif (« +2 285 F », « −10 000 F »).
 */
export function coverageMoney(amount, signed = false) {
  if (amount === null || amount === undefined || !Number.isFinite(Number(amount))) return '—'
  const value = Math.round(Number(amount))
  const digits = String(Math.abs(value)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ')

  return `${value < 0 ? '−' : signed && value > 0 ? '+' : ''}${digits} F`
}

const COVERAGE_RESULTS = { aucun_but: 'aucun but', hors_liste: 'score hors liste' }

/**
 * Bloc « couverture » (document v2) : une ligne par case (cote, mise, gain net si elle gagne), la ligne « perte si
 * aucune case ne gagne » toujours présente, le seuil d’équilibre et, une fois le match fini, le résultat réel.
 * Jamais « sûr » ni « garanti ».
 */
export function coverageView(coverage) {
  if (!coverage) return null
  const decimal = (value) => (value === null || value === undefined ? '—' : Number(value).toFixed(3).replace(/0$/, ''))
  const legs = (coverage.legs ?? []).map((leg) => ({
    key: leg.key,
    label: coverage.kind === 'prochain_but' ? `${leg.label}${leg.chosen ? ' (équipe choisie)' : ''}` : `Score ${leg.label}`,
    odds: decimal(leg.odds),
    stake: coverageMoney(leg.stake),
    net: coverageMoney(leg.netIfWins, true),
  }))
  const lossLine = coverage.kind === 'prochain_but'
    ? `Pas de but${coverage.noGoalOdds ? ` (cote ${decimal(coverage.noGoalOdds)}, ~${coverage.noGoalPercent} %)` : ''} → perte de ${coverageMoney(Math.abs(coverage.lossIfNone))}`
    : `Score final hors de ces cases → perte de ${coverageMoney(Math.abs(coverage.lossIfNone))}`
  const settled = coverage.outcome !== 'pending'
  const winner = coverage.winningLeg === null || coverage.winningLeg === undefined
    ? null
    : COVERAGE_RESULTS[coverage.winningLeg] ?? legs.find((leg) => leg.key === coverage.winningLeg)?.label ?? coverage.winningLeg

  return {
    title: `Couverture · ${coverage.kindLabel}${coverage.total ? ` (total ${coverage.total})` : ''}`,
    mode: coverage.kind === 'prochain_but' ? (coverage.mode === 'pondere' ? 'mode pondéré' : 'mode équilibré') : 'un montant par score',
    budget: coverageMoney(coverage.budget),
    legs,
    lossLine,
    threshold: coverage.mode === 'pondere' && coverage.kind === 'prochain_but'
      ? 'Mode pondéré : les deux gains sont différents.'
      : `Seuil d’équilibre : une case doit gagner dans plus de ${coverage.thresholdPercent} % des cas.`,
    result: !settled ? null : coverage.outcome === 'cancelled' ? 'Match annulé : mises rendues (0 F).' : `Résultat : ${winner} · gain net réel ${coverageMoney(coverage.netResult, true)}`,
    context: [coverage.minute === null || coverage.minute === undefined ? null : `${coverage.minute}’`, coverage.score].filter(Boolean).join(' · '),
  }
}

/**
 * Statistiques des couvertures, par type : proposées, jouées, résultats, gain net réel (toutes les réglées et les jouées).
 */
export function coverageStatisticsRows(statistics) {
  const percent = (value) => (value === null || value === undefined ? '—' : `${String(value).replace('.', ',')} %`)
  const labels = { toutes: 'Toutes', prochain_but: 'Prochain but', scores_mi_temps: 'Scores, mi-temps 0-0', scores_fin: 'Scores, fin de match' }

  return Object.entries(labels).map(([key, label]) => {
    const block = statistics?.coverage?.[key] ?? {}

    return {
      key,
      label,
      proposed: block.proposed ?? 0,
      played: block.played ?? 0,
      results: `${block.won ?? 0} gagnée(s) · ${block.noGoal ?? 0} aucun but · ${block.outsideList ?? 0} hors liste`,
      pending: block.pending ?? 0,
      rate: percent(block.successRatePercent),
      net: coverageMoney(block.net ?? 0, true),
      roi: percent(block.roiPercent),
      netPlayed: coverageMoney(block.netPlayed ?? 0, true),
    }
  })
}
