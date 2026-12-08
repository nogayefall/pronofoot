import assert from 'node:assert/strict'
import test from 'node:test'
import { createRuleTestPayload, parseCorrectScoreOdds, teamStatisticsRows, journalDecisionLabel, parseAlertMessage, trackedMatchDecision, quotaSummary, elapsedLabel, matchStatusLabel, unavailableReason, availableMatchesView, leagueFilters, leagueFilterCounts, leagueFilterFromUrl, effectiveLeagueFilter, leagueChosenInUrl, scanModeLabel, upcomingMatchesView, statisticsOptionRows, confidenceSummary, plancherSummary, plancherPlusSummary, goalFloorComparisonColumns, apiRequestRows, sourceRate, confidenceStatisticsRows, radarGroupRows, radarSignalRows, CONFIDENCE_TIERS, targetedRealGainRows, alertCards, alertOptionBoxes, coverageView, coverageStatisticsRows } from '../src/adminData.js'

test('parseCorrectScoreOdds reads decimal comma and dot formats', () => {
  assert.deepEqual(parseCorrectScoreOdds('0-0 = 7,50\n1-0 : 8.60\n0-1 = 9,80'), {
    '0-0': 7.5,
    '1-0': 8.6,
    '0-1': 9.8,
  })
})

test('parseCorrectScoreOdds rejects duplicate scores, malformed lines and non-positive odds', () => {
  assert.throws(() => parseCorrectScoreOdds('0-0 = 7.5\n0-0 = 8.5'), /apparaît plusieurs fois/)
  assert.throws(() => parseCorrectScoreOdds('invalid'), /Format incorrect/)
  assert.throws(() => parseCorrectScoreOdds('0-0 = 0'), /supérieure à zéro/)
})

test('createRuleTestPayload validates the score, vitality and required correct-score odds', () => {
  const fields = {
    homeScore: '0',
    awayScore: '0',
    oddsText: '0-0 = 7,50\n1-0 = 8,60\n0-1 = 9,80',
    vitalityScore: '61',
    oddsChangePercent: '-1',
    tendanceSource: 'cote_suggeree',
    tendanceSeuilStable: '3',
  }

  assert.deepEqual(createRuleTestPayload(fields), {
    home_score: 0,
    away_score: 0,
    exact_score_odds: { '0-0': 7.5, '1-0': 8.6, '0-1': 9.8 },
    vitality_score: 61,
    odds_change_percent: -1,
    tendance_source: 'cote_suggeree',
    tendance_seuil_stable: 3,
    halftime: false,
    under_2_5_odds: null,
  })
  assert.equal(createRuleTestPayload({ ...fields, vitalityScore: '', oddsChangePercent: '' }).vitality_score, null)
  assert.deepEqual(
    createRuleTestPayload({ ...fields, oddsText: '', halftime: true, under25Odds: '1.36' }).under_2_5_odds,
    1.36,
  )
  assert.throws(() => createRuleTestPayload({ ...fields, under25Odds: '0' }), /Under 2.5/)
  assert.throws(() => createRuleTestPayload({ ...fields, oddsText: '0-0=7.5' }), /cote du score 1-0 est nécessaire/)
  assert.throws(() => createRuleTestPayload({ ...fields, homeScore: '-1' }), /scores doivent être/)
  assert.throws(() => createRuleTestPayload({ ...fields, vitalityScore: '101' }), /vitalité doit être/)
  assert.throws(() => createRuleTestPayload({ ...fields, oddsChangePercent: 'stable' }), /variation des cotes/)
})

test('teamStatisticsRows formats raw team statistics and never turns missing values into zero', () => {
  assert.deepEqual(teamStatisticsRows({
    home: { shots: 5, shots_on_target: 3, corners: 0, possession: 40 },
    away: { shots: 9, shots_on_target: null, possession: 60 },
  }), [
    { key: 'shots', label: 'Tirs', home: '5', away: '9' },
    { key: 'shots_on_target', label: 'Tirs cadrés', home: '3', away: 'Non disponible' },
    { key: 'corners', label: 'Corners', home: '0', away: 'Non disponible' },
    { key: 'possession', label: 'Possession', home: '40 %', away: '60 %' },
  ])
  assert.deepEqual(teamStatisticsRows(null), [])
})

test('journalDecisionLabel shows French labels instead of internal codes', () => {
  assert.equal(journalDecisionLabel({ decision: 'no_alert', eventType: 'evaluation' }), 'Abstention')
  assert.equal(journalDecisionLabel({ decision: 'no_alert', eventType: 'odds_data_missing' }), 'Incident : cotes du match manquantes')
  assert.equal(journalDecisionLabel({ decision: 'no_alert', eventType: 'inconnu' }), 'Incident')
  assert.equal(journalDecisionLabel({ decision: 'duplicate_suppressed', eventType: 'evaluation' }), 'Doublon évité')
  assert.equal(journalDecisionLabel({ decision: 'reevaluate', eventType: 'goal_detected' }), 'But détecté')
  assert.equal(journalDecisionLabel({ decision: 'alert', eventType: 'evaluation' }), 'Alerte')
  assert.equal(journalDecisionLabel({ decision: 'no_alert', eventType: 'scan_paused' }), 'Pas de scan (écart trop grand)')
  assert.equal(journalDecisionLabel({ decision: 'no_alert', eventType: 'scan_resumed' }), 'Scan repris')
})

const CRITICAL_MESSAGE = [
  'ALERTE CRITIQUE · valable jusqu’à 21:15',
  "Arsenal - Everton  1-0  63'",
  'Prochain but : Arsenal',
  'Cote suggérée (2-0) : 2.50 | Écart : -0.12',
  'Vitalité : 72/100 | Tendance : -6.0 %',
  'Règle : F121-E1',
  'Signal de détection, sans garantie de gain. Aucun pari n’est placé.',
].join('\n')

test('parseAlertMessage reads the level, match, suggested score, odds and gap of a real alert message', () => {
  const parsed = parseAlertMessage(CRITICAL_MESSAGE)

  assert.equal(parsed.level, 'critical')
  assert.equal(parsed.label, 'Alerte Critique')
  assert.equal(parsed.validUntil, '21:15')
  assert.equal(parsed.match, 'Arsenal - Everton')
  assert.equal(parsed.score, '1-0')
  assert.equal(parsed.minute, 63)
  assert.equal(parsed.target, 'Arsenal')
  assert.equal(parsed.suggestedScore, '2-0')
  assert.deepEqual(parsed.odds, [{ label: 'Cote', value: '2.50' }])
  assert.equal(parsed.gap, '-0.12')
  assert.equal(parsed.vitality, 72)
  assert.equal(parsed.trend, '-6.0 %')
  assert.equal(parsed.rule, 'F121-E1')
})

test('parseAlertMessage handles bets without a target, unknown scores and renamed levels', () => {
  const neutral = parseAlertMessage(['PARI NEUTRE · valable jusqu’à 22:40', 'Lens - Nantes  ?-?', 'Pari : Over 4.5', 'Cote 3-2 : 7.80 | Cote 2-3 : 8.00', 'Règle : F121-D | Confiance : 80 %'].join('\n'))
  assert.equal(neutral.level, 'neutral')
  assert.equal(neutral.score, null)
  assert.equal(neutral.minute, null)
  assert.equal(neutral.bet, 'Over 4.5')
  assert.equal(neutral.suggestedScore, null)
  assert.deepEqual(neutral.odds, [{ label: 'Cote 3-2', value: '7.80' }, { label: 'Cote 2-3', value: '8.00' }])
  assert.equal(neutral.confidence, '80 %')

  const renamed = parseAlertMessage("ALERTE ROUGE · valable jusqu’à 9:05\nA - B  0-0  12'\nÉcart : n.c.")
  assert.equal(renamed.level, 'other')
  assert.equal(renamed.label, 'Alerte Rouge')
  assert.equal(renamed.gap, null)

  assert.equal(parseAlertMessage('TEST PRONOFOOT\nLe canal fonctionne.'), null)
  assert.equal(parseAlertMessage(''), null)
})

test('trackedMatchDecision shows the strongest active alert, otherwise the vitality state, always with a label', () => {
  const match = { homeTeam: 'Arsenal', awayTeam: 'Everton', capturedAt: '2026-11-20T20:00:00+00:00', vitality: 72 }
  const alerts = [
    { matchName: 'Arsenal - Everton', parsed: { level: 'high', label: 'Alerte Haute' } },
    { matchName: 'Arsenal - Everton', parsed: { level: 'critical', label: 'Alerte Critique' } },
    { matchName: 'Inter - Torino', parsed: { level: 'critical', label: 'Alerte Critique' } },
  ]

  assert.deepEqual(trackedMatchDecision(match, alerts), { tone: 'critical', label: 'Alerte Critique' })
  assert.deepEqual(trackedMatchDecision(match, []), { tone: 'watch', label: 'Surveillance' })
  assert.deepEqual(trackedMatchDecision({ ...match, vitality: 40 }, []), { tone: 'dead', label: 'Match mort · abstention' })
  assert.deepEqual(trackedMatchDecision({ ...match, vitality: 41 }, []), { tone: 'watch', label: 'Surveillance' })
  assert.deepEqual(trackedMatchDecision({ ...match, vitality: 45 }, [], 50), { tone: 'dead', label: 'Match mort · abstention' })
  assert.deepEqual(trackedMatchDecision({ ...match, vitality: null }, []), { tone: 'dead', label: 'Vitalité non calculable · abstention' })
  assert.deepEqual(trackedMatchDecision({ ...match, capturedAt: null }, []), { tone: 'watch', label: 'En attente du premier relevé' })
})

test('quotaSummary and elapsedLabel describe the real provider quota and scan freshness', () => {
  assert.deepEqual(
    quotaSummary({ odds: { requestsUsed: 1, requestsRemaining: 5617 }, football: { requestsUsed: 2, requestsRemaining: 5618, requestsLimit: 7500 } }),
    { remaining: 5617, limit: 7500, percent: 75 },
    'Limite du jour envoyée par le fournisseur, jamais « restant + dernier appel » (5 617 / 5 618 auparavant).',
  )
  assert.deepEqual(quotaSummary({ odds: { requestsUsed: 1, requestsRemaining: 6480, requestsLimit: 7500 } }), { remaining: 6480, limit: 7500, percent: 86 })
  assert.deepEqual(quotaSummary({ football: { requestsRemaining: 90 } }), { remaining: 90, limit: null, percent: null })
  assert.deepEqual(quotaSummary({}), { remaining: null, limit: null, percent: null })

  const now = Date.parse('2026-11-20T10:00:30Z')
  assert.equal(elapsedLabel('2026-11-20T10:00:18Z', now), 'il y a 12 s')
  assert.equal(elapsedLabel('2026-11-20T09:57:30Z', now), 'il y a 3 min')
  assert.equal(elapsedLabel(null, now), 'aucun relevé')
})

test('matchStatusLabel translates every API-Football status and adds the minute only while the ball is in play', () => {
  assert.equal(matchStatusLabel('First Half', 6), "1re MT · 6'")
  assert.equal(matchStatusLabel('First Half, Kick Off', 6), "1re MT · 6'")
  assert.equal(matchStatusLabel('Second Half', 63), "2e MT · 63'")
  assert.equal(matchStatusLabel('Halftime', 45), 'Mi-temps')
  assert.equal(matchStatusLabel('Match Finished', 90), 'Terminé')
  assert.equal(matchStatusLabel('Extra Time', 97), "Prolongation · 97'")
  assert.equal(matchStatusLabel('Penalty In Progress', 120), 'Tirs au but')
  assert.equal(matchStatusLabel('Match Postponed', null), 'Reporté')
  assert.equal(matchStatusLabel('WalkOver', null), 'Forfait')
  assert.equal(matchStatusLabel('In Progress', null), 'En cours')
  assert.equal(matchStatusLabel('2H', 70), "2e MT · 70'")
  assert.equal(matchStatusLabel('live', 12), "En cours · 12'")
  assert.equal(matchStatusLabel('upcoming', null), 'À venir')
  assert.equal(matchStatusLabel('Statut inédit', 30), "Statut inédit · 30'")
})

test('unavailableReason explains why a match cannot be tracked', () => {
  assert.equal(unavailableReason({ tracked: false, exactScoreMarketAvailable: true, statisticsCoverage: true }, 100), null)
  assert.equal(unavailableReason({ tracked: true, exactScoreMarketAvailable: false }, 0), null)
  assert.equal(unavailableReason({ tracked: false, exactScoreMarketAvailable: false, statisticsCoverage: true }, 100), 'Cotes de score exact non disponibles pour ce match.')
  assert.equal(unavailableReason({ tracked: false, exactScoreMarketAvailable: true, statisticsCoverage: false }, 0, false), 'Statistiques non couvertes pour cette compétition ; quota API épuisé.')
  assert.equal(unavailableReason({ tracked: false, exactScoreMarketAvailable: true, statisticsCoverage: false }, 100), null, 'Suivi sans statistiques autorisé par défaut.')
  assert.equal(unavailableReason({ tracked: false, exactScoreMarketAvailable: false, statisticsCoverage: false }, 100), 'Cotes de score exact non disponibles pour ce match.')
})

const LIVE_MATCHES = [
  { providerMatchId: 1, homeTeam: 'Van', awayTeam: 'Ararat-Armenia', competition: 'Premier League · Armenia', leagueId: 342, minute: 8, tracked: false },
  { providerMatchId: 2, homeTeam: 'Arsenal', awayTeam: 'Everton', competition: 'Premier League · England', leagueId: 39, minute: 20, tracked: false },
  { providerMatchId: 3, homeTeam: 'Lens', awayTeam: 'Nantes', competition: 'Ligue 1 · France', leagueId: 61, minute: 70, tracked: false },
  { providerMatchId: 4, homeTeam: 'Atlético', awayTeam: 'Getafe', competition: 'La Liga · Spain', leagueId: 140, minute: 10, tracked: true },
  { providerMatchId: 5, homeTeam: 'Zira', awayTeam: 'Imisli', competition: 'Premyer Liqa · Azerbaijan', leagueId: 419, minute: 37, tracked: true },
  { providerMatchId: 6, homeTeam: 'Chelsea', awayTeam: 'Fulham', competition: 'Premier League · England', leagueId: 39, minute: 75, tracked: false },
]
const ids = (matches) => matches.map((match) => match.providerMatchId)

test('leagueFilters builds Tous, one chip per tracked league and Autres, with live counts including empty leagues', () => {
  const filters = leagueFilters()

  assert.deepEqual(filters.map((filter) => filter.label), ['Tous', 'Premier League', 'Liga', 'Serie A', 'Bundesliga', 'Ligue 1', 'Ligue des champions', 'Europa League', 'Autres'])
  assert.deepEqual(leagueFilterCounts(LIVE_MATCHES, filters), {
    tous: 4,
    'premier-league': 2,
    liga: 1,
    'serie-a': 0,
    bundesliga: 0,
    'ligue-1': 1,
    'ligue-des-champions': 0,
    'europa-league': 0,
    autres: 2,
  })
  assert.deepEqual(leagueFilters([39, 999]).map((filter) => filter.key), ['tous', 'premier-league', 'ligue-999', 'autres'])
})

test('availableMatchesView filters by league chip, combines with the search and keeps tracked or alerted matches first, then by minute', () => {
  assert.deepEqual(ids(availableMatchesView(LIVE_MATCHES)), [4, 6, 3, 2], 'Tous : les championnats suivis seulement, la Premier League arménienne exclue')
  assert.deepEqual(ids(availableMatchesView(LIVE_MATCHES, { league: 'premier-league' })), [6, 2])
  assert.deepEqual(ids(availableMatchesView(LIVE_MATCHES, { league: 'autres' })), [5, 1])
  assert.deepEqual(ids(availableMatchesView(LIVE_MATCHES, { league: 'serie-a' })), [])
  assert.deepEqual(ids(availableMatchesView(LIVE_MATCHES, { league: 'premier-league', alertMatchNames: ['Arsenal - Everton'] })), [2, 6])
  assert.deepEqual(ids(availableMatchesView(LIVE_MATCHES, { league: 'premier-league', query: 'everton' })), [2])
  assert.deepEqual(ids(availableMatchesView(LIVE_MATCHES, { league: 'autres', query: 'premier league' })), [1])
  assert.deepEqual(ids(availableMatchesView(LIVE_MATCHES, { league: 'tous', query: 'atletico' })), [4])
  assert.deepEqual(ids(availableMatchesView(LIVE_MATCHES, { league: 'inconnu' })), [4, 6, 3, 2], 'Clé inconnue : retour à « Tous »')
})

test('leagueFilterFromUrl reads ?ligue= and falls back to Tous', () => {
  const filters = leagueFilters()

  assert.equal(leagueFilterFromUrl('?ligue=ligue-1', filters), 'ligue-1')
  assert.equal(leagueFilterFromUrl('?page=matches&ligue=autres', filters), 'autres')
  assert.equal(leagueFilterFromUrl('?ligue=n-importe-quoi', filters), 'tous')
  assert.equal(leagueFilterFromUrl('', filters), 'tous')
})

test('effectiveLeagueFilter opens Autres when Tous is empty, unless the administrator chose a league', () => {
  assert.equal(effectiveLeagueFilter('tous', false, { tous: 0, autres: 15 }), 'autres')
  assert.equal(effectiveLeagueFilter('tous', false, { tous: 3, autres: 15 }), 'tous')
  assert.equal(effectiveLeagueFilter('tous', false, { tous: 0, autres: 0 }), 'tous')
  assert.equal(effectiveLeagueFilter('tous', true, { tous: 0, autres: 15 }), 'tous')
  assert.equal(effectiveLeagueFilter('ligue-1', false, { tous: 0, autres: 15 }), 'ligue-1')

  const filters = leagueFilters()
  assert.equal(leagueChosenInUrl('?ligue=tous', filters), true)
  assert.equal(leagueChosenInUrl('?ligue=auto', filters), false)
  assert.equal(leagueChosenInUrl('?ligue=inconnu', filters), false)
  assert.equal(leagueChosenInUrl('', filters), false)
})

test('journalDecisionLabel names the match end and the penalty shootout', () => {
  assert.equal(journalDecisionLabel({ decision: 'no_alert', eventType: 'match_finished' }), 'Match terminé : suivi arrêté')
  assert.equal(journalDecisionLabel({ decision: 'no_alert', eventType: 'penalty_shootout' }), 'Tirs au but : pas d’analyse')
})

test('parseAlertMessage reads the two options and the missing vitality note', () => {
  const parsed = parseAlertMessage([
    'ALERTE CRITIQUE · valable jusqu’à 21:15',
    "Grimsby - Cheltenham  1-1  68'",
    'Prochain but : Grimsby',
    'Cote suggérée (2-1) : 3.10 | Écart : -0.09',
    'Option 1 (ciblée) : prochain but Grimsby — score 2-1, cote 3.10, écart -0.09',
    'Option 2 (neutre) : un but de plus dans le match — Over 2.5, cote non disponible',
    'Aucune option n’est jouée automatiquement.',
    'Vitalité : non disponible (statistiques non couvertes) | Tendance : stable',
    'Règle : F121-E1',
  ].join('\n'))

  assert.deepEqual(parsed.options.map((option) => option.label), ['Option 1 (ciblée)', 'Option 2 (neutre)'])
  assert.equal(parsed.options[1].text, 'un but de plus dans le match — Over 2.5, cote non disponible')
  assert.equal(parsed.vitality, null)
  assert.equal(parsed.vitalityNote, 'Vitalité non disponible (statistiques non couvertes)')
})

test('scanModeLabel shows automatic, manual or paused', () => {
  assert.equal(scanModeLabel({ mode: 'auto', paused: false }), 'Scan automatique')
  assert.equal(scanModeLabel({ mode: 'manual', paused: false }), 'Scan manuel')
  assert.equal(scanModeLabel({ mode: 'manual', paused: true }), 'Scan en pause')
  assert.equal(scanModeLabel(null), 'État du scan…')
})

test("upcomingMatchesView applies the league chip and the search and keeps the kickoff order", () => {
  const upcoming = [
    { providerMatchId: "901", homeTeam: "Arsenal", awayTeam: "Everton", competition: "Premier League · England", leagueId: 39, kickoffAt: "2026-11-21T21:00:00+00:00" },
    { providerMatchId: "902", homeTeam: "Van", awayTeam: "Ararat", competition: "Premier League · Armenia", leagueId: 342, kickoffAt: "2026-11-21T22:00:00+00:00" },
    { providerMatchId: "903", homeTeam: "Lens", awayTeam: "Nantes", competition: "Ligue 1 · France", leagueId: 61, kickoffAt: "2026-11-21T23:00:00+00:00" },
  ]
  const ids = (matches) => matches.map((match) => match.providerMatchId)

  assert.deepEqual(ids(upcomingMatchesView(upcoming)), ["901", "903"])
  assert.deepEqual(ids(upcomingMatchesView(upcoming, { league: "autres" })), ["902"])
  assert.deepEqual(ids(upcomingMatchesView(upcoming, { league: "tous", query: "nantes" })), ["903"])
})

test('statisticsOptionRows lists one row per rule and option type with both rates', () => {
  const block = (won, lost, playedRate) => ({ options: won + lost, won, lost, cancelled: 0, pending: 0, successRatePercent: won + lost ? Math.round(won / (won + lost) * 100) : null, played: { options: 1, won: 1, lost: 0, successRatePercent: playedRate } })
  const rows = statisticsOptionRows({
    'F121-C': { alerts: 2, byType: { targeted: block(1, 1, 100), neutral: block(2, 0, null) } },
    'F121-D': { alerts: 1, byType: { over45: block(0, 1, null) } },
  })
  assert.deepEqual(rows.map((row) => [row.key, row.label, row.successRatePercent, row.played.successRatePercent]), [
    ['F121-C-targeted', 'Ciblée', 50, 100],
    ['F121-C-neutral', 'Neutre', 100, null],
    ['F121-D-over45', 'Over buts + 0.5 (F121-D)', 0, null],
  ])
  assert.deepEqual(statisticsOptionRows(undefined), [])
})

test('sourceRate shows the rate and the counts of one result origin', () => {
  assert.equal(sourceRate(undefined), '—')
  assert.equal(sourceRate({ won: 0, lost: 0, cancelled: 2 }), '—')
  assert.equal(sourceRate({ won: 73, lost: 104 }).replace(/\s/g, ' '), '41,2 % (73 / 177)')
  assert.equal(sourceRate({ won: 108, lost: 2 }).replace(/\s/g, ' '), '98,2 % (108 / 110)')
})

test('confidenceStatisticsRows lists the confidence levels then the score bands that have results', () => {
  const rows = confidenceStatisticsRows({
    byConfidence: { 'élevée': { targeted: { auto: { won: 1, lost: 1 } } }, faible: { neutral: { auto: { won: 3, lost: 1 } } } },
    byConfidenceBand: { '55+': { targeted: { auto: { won: 1, lost: 1 } } }, '20-30': { neutral: { auto: { won: 3, lost: 1 } } } },
  })
  assert.deepEqual(rows.map((row) => row.label), ['Confiance élevée (≥ seuil du profil)', 'Confiance faible', 'Score 20 à 30 %', 'Score 55 % et plus'])
  assert.deepEqual(confidenceStatisticsRows(null), [])
})

test('confidenceSummary shows the automatic confidence score with its threshold', () => {
  assert.equal(confidenceSummary(null), null)
  assert.equal(confidenceSummary({ score: null, threshold: 55 }), 'Non calculé')
  assert.equal(confidenceSummary({ score: 37, threshold: 55 }).replace(/\s/g, ' '), '37,0 % · confiance faible (seuil 55,0 %)')
  assert.equal(confidenceSummary({ score: 55, threshold: 55 }).replace(/\s/g, ' '), '55,0 % · confiance élevée (seuil 55,0 %)')
})

test('plancherSummary shows the scan, the list, the floor and the bets with their low value flag', () => {
  assert.equal(plancherSummary(null), null)
  const summary = plancherSummary({
    mode: 'Plancher', scan: 'pause', minute: 45, score: '0-2', scoreOddsLimit: 8,
    list: [{ score: '0-2', odds: 4.25 }, { score: '0-3', odds: 3.75 }, { score: '0-4', odds: 7 }, { score: '1-2', odds: 7 }, { score: '1-3', odds: 7 }],
    totalMax: 4, floor: 2,
    proposals: [{ type: 'central', bet: 'Over 3.5', odds: 2.064, lowValue: false }, { type: 'prudent', bet: 'Over 2.5', odds: 1.225, lowValue: true }],
    skipped: [], under25: 4, underAboveTotalMax: { line: '4.5', odds: 1.22 },
    e2Signal: { under25: 4, minimum: 1.15, maximum: 1.4, inBand: false }, notified: true,
  })
  assert.equal(summary.title, 'Mode Plancher · scan pause (E2)')
  assert.equal(summary.moment, "45' · 0-2")
  assert.equal(summary.list, 'Liste ≤ 8.00 : 0-2, 0-3, 0-4, 1-2, 1-3')
  assert.equal(summary.floor, 'total_max 4 · Plancher +2 buts')
  assert.deepEqual(summary.bets.map((bet) => [bet.label, bet.text, bet.lowValue]), [['Pari central', 'Over 3.5 @2.064', false], ['Pari prudent', 'Over 2.5 @1.225', true]])
  assert.equal(summary.unders, 'Under 2.5 : 4.00 · Under 4.5 : 1.22 · Signal E2 d’origine : non (1.15 à 1.40, sans décider)')

  const none = plancherSummary({ scan: 'depart', minute: 8, score: '2-1', list: [], totalMax: null, floor: null, proposals: [], skipped: [] })
  assert.equal(none.list, 'Liste ≤ 8.00 : aucun score atteignable')
  assert.equal(none.floor, null)
  assert.equal(journalDecisionLabel({ decision: 'no_alert', eventType: 'plancher_scan' }), 'Plancher : aucun pari')
  assert.equal(journalDecisionLabel({ decision: 'alert', eventType: 'plancher_scan' }), 'Plancher')
})

test('parseAlertMessage reads a Plancher alert with its central and prudent bets', () => {
  const parsed = parseAlertMessage(['PLANCHER · scan de la pause (E2)', "Getafe - Atlético  0-2  45'", 'Liste ≤ 8.00 : 0-2, 0-3, 0-4, 1-2, 1-3', 'total_max 4 · Plancher +2 buts', 'Pari central : Over 3.5 @2.064', 'Pari prudent : Over 2.5 @1.225 (valeur faible)', 'Mode Plancher. Résultat probable, jamais garanti. Aucun pari n’est placé.'].join('\n'))
  assert.equal(parsed.label, 'Plancher')
  assert.equal(parsed.score, '0-2')
  assert.equal(parsed.minute, 45)
  assert.equal(parsed.bet, 'Over 3.5 @2.064')
  assert.deepEqual(parsed.options.map((option) => option.label), ['Pari central', 'Pari prudent'])
})

test('plancherPlusSummary shows T_P, T_U, N, the action, the bet and the test columns', () => {
  assert.equal(plancherPlusSummary(null), null)
  const summary = plancherPlusSummary({
    mode: 'Plancher+', scan: 'suivi', minute: 16, score: '1-0', scoreOddsLimit: 8, tp: 3, tpCount: 1, tu: 3, underLine: '4.5', underOdds: 1.5, scale: 'B', n: 3, reference: 2,
    singleReading: false, lowConfidence: true, action: 'nouvelle suggestion', proposal: { type: 'central', bet: 'Over 2.5', odds: 1.62, lowValue: false }, skipped: null,
    wide: { limit: 9, tp: 4 }, distribution: [{ goals: 0, percent: 25 }, { goals: 1, percent: 30.5 }, { goals: 2, percent: null }], notified: true,
  })
  assert.equal(summary.title, 'Mode Plancher+ · scan suivi')
  assert.equal(summary.moment, "16' · 1-0")
  assert.equal(summary.tp, 'T_P 3 (1 score ≤ 8.00 à ce total)')
  assert.equal(summary.tu, 'T_U 3 (Under 4.5 à 1.50, échelle B)')
  assert.equal(summary.n, 'N = 3 (référence 2)')
  assert.deepEqual(summary.flags, ['Confiance faible'])
  assert.deepEqual(summary.bet, { label: 'Pari central', text: 'Over 2.5 @1.62', lowValue: false })
  assert.equal(summary.tests, 'Plancher élargi (≤ 9.00) : 4 · Buts de plus selon l’Under : 0 → 25 %, 1 → 30,5 %')

  const single = plancherPlusSummary({ scan: 'depart', tp: null, tpCount: 0, tu: 4, underLine: '2.5', underOdds: 3.545, scale: 'A', n: 4, reference: null, singleReading: true, action: 'proposer', proposal: null, skipped: { bet: 'Over 3.5', reason: 'cote absente ou verrouillée' } })
  assert.equal(single.tp, 'T_P absent (aucun total soutenu par 2 scores ≤ 8.00)')
  assert.deepEqual(single.flags, ['Lecture unique'])
  assert.equal(single.skipped, 'Over 3.5 : cote absente ou verrouillée')
  assert.equal(single.bet, null)
})

test('Plancher+ alerts, journal lines and the comparison columns', () => {
  assert.equal(journalDecisionLabel({ decision: 'alert', eventType: 'plancher_plus_scan' }), 'Plancher+')
  assert.equal(journalDecisionLabel({ decision: 'no_alert', eventType: 'plancher_plus_scan' }), 'Plancher+ : aucun pari')
  const parsed = parseAlertMessage("PLANCHER+ · scan de départ\nArsenal - Dortmund  0-0  5'\nT_P 3 · T_U 2 (Under 2.5 à 2.16) · N = 2\nPari central : Over 1.5 @1.236 (valeur faible)\nMode Plancher+. Résultat probable, jamais garanti. Aucun pari n’est placé.")
  assert.equal(parsed.label, 'Plancher+')
  assert.equal(parsed.bet, 'Over 1.5 @1.236 (valeur faible)')

  const columns = goalFloorComparisonColumns({ goalFloorComparison: {
    plancher_central: { options: 4, won: 2, lost: 2 }, plancher_prudent: { options: 0 },
    plancher_plus_central: { options: 3, won: 3, lost: 0, netUnits: 0.6 }, plancher_plus_prudent: { options: 0 },
  } })
  assert.deepEqual(columns.map((column) => column.label), ['Plancher central', 'Plancher+ central'])
  assert.equal(sourceRate(columns[1]), '100,0 % (3 / 3)')
  assert.deepEqual(goalFloorComparisonColumns({}), [])
})

test('Plancher+ journal line when T_U is ignored from three goals', () => {
  const summary = plancherPlusSummary({ scan: 'pause', tp: 5, tpCount: 1, tu: 4, underLine: '4.5', underOdds: 1.3, scale: 'B', n: 5, reference: null, tuIgnored: true, underIgnoredFromGoals: 3, action: 'proposer' })
  assert.equal(summary.tu, 'T_U 4 (Under 4.5 à 1.30, échelle B) · ignoré (3 buts ou plus)')
  assert.equal(summary.n, 'N = 5, T_P seul')
})

test('apiRequestRows lists each day with its total and its types by count', () => {
  const rows = apiRequestRows({ apiRequests: [{ day: '2026-12-01', total: 4, failures: 1, byType: { 'odds/live bet=36': 1, 'odds/live bet=23': 2, 'fixtures (live)': 1 } }] })
  assert.deepEqual(rows, [{ key: '2026-12-01', day: '01/12/2026', total: 4, failures: 1, detail: 'odds/live bet=23 : 2 · odds/live bet=36 : 1 · fixtures (live) : 1' }])
  assert.deepEqual(apiRequestRows({}), [])
})

test('plancherPlusSummary shows the v5 regime, ceiling, supported T_P and possible goal', () => {
  const summary = plancherPlusSummary({
    mode: 'Plancher+', scan: 'depart', minute: 5, score: '0-0', scoreOddsLimit: 8, minScores: 2,
    regime: 'fermé', regimeOver25: 1.81, advice: 'à jouer : Under 4.5', ceiling: 4, ceilingSource: 'Under 4.5', ceilingFromDeparture: false,
    ceilingDetail: { teamControl: 'appliqué', teamCeiling: 5, teamTotals: { home: { goals: 2 }, away: { goals: 3 } } },
    tp: 2, tpCount: 2, possible: 3, butPossible: true, tu: 2, underLine: '2.5', underOdds: 2.16, scale: 'premier chiffre', n: 2, capped: false,
    reference: null, singleReading: false, lowConfidence: false, action: 'proposer', proposal: { type: 'central', bet: 'Over 1.5', odds: 1.236, lowValue: true },
    oldScaleA: 2, zeroZero: { odds: 9, atMostLimit: false }, wide: { limit: 9, tp: 2 }, distribution: [],
  })
  assert.equal(summary.regime, 'Régime fermé (Over 2.5 à 1.81) : à jouer : Under 4.5')
  assert.equal(summary.ceiling, 'Plafond 4 (Under 4.5) · Totaux d’équipe 2 + 3 = 5')
  assert.equal(summary.tp, 'T_P 2 (2 scores ≤ 8.00 à ce total)')
  assert.equal(summary.possible, 'But possible : 3 buts (un seul score, 50 %, jamais parié)')
  assert.equal(summary.tu, 'T_U 2 (Under 2.5 à 2.16, premier chiffre)')
  assert.equal(summary.tests, 'Plancher élargi (≤ 9.00) : 2 · Ancienne échelle A : 2 · 0-0 ≤ 8.00 : non (9.00)')

  const pause = plancherPlusSummary({ scan: 'pause', regime: null, regimeNote: 'pas de scan de départ : ni régime ni plafond', ceiling: 4, ceilingSource: 'Under 4.5', ceilingFromDeparture: true, ceilingDetail: null, tp: null, minScores: 2, tu: 5, underLine: '4.5', underOdds: 1.9, scale: 'B', n: 4, capped: true, action: 'proposer' })
  assert.equal(pause.regime, 'Régime : pas de scan de départ : ni régime ni plafond')
  assert.equal(pause.ceiling, 'Plafond 4 (Under 4.5, fixé au départ)')
  assert.equal(pause.tp, 'T_P absent (aucun total soutenu par 2 scores ≤ 8.00)')
  assert.deepEqual(pause.flags, ['Plafonné'])
})

test('radar F122 bilan and journal rows (profil v6, section 7)', () => {
  const statistics = {
    radar: {
      groups: [{ label: 'Tous les signaux', good: 2, bad: 1, rate: 66.7 }, { label: 'Très forte', good: 0, bad: 0, rate: null }],
      signals: [{ match: 'Leipzig - Lens', score: '2-1', at: '2026-12-02T18:02:00+00:00', minute: 77, team: 'Leipzig', level: 'alerte critique', drop: -14.67, streak: 2, gap: 1.2, role: 'renforce', pressure: true, pressureKnown: true, result: 'juste' }],
    },
  }
  assert.deepEqual(radarGroupRows(statistics), [{ label: 'Tous les signaux', good: 2, bad: 1, rate: '66,7 %' }, { label: 'Très forte', good: 0, bad: 0, rate: '—' }])
  const [row] = radarSignalRows(statistics)
  assert.equal(row.match, 'Leipzig - Lens (2-1)')
  assert.equal(row.minute, '77’')
  assert.equal(row.level, 'alerte critique · ×2 · renfort du verrou')
  assert.equal(row.drop, '14,67 %')
  assert.equal(row.gap, '+1,20')
  assert.equal(row.pressure, 'de son côté')
  assert.deepEqual(radarSignalRows({}), [])
})

test('confidenceSummary names the v6.1 tier when it is known', () => {
  assert.equal(confidenceSummary({ score: 62, threshold: 55 }, 'alerte_forte').replace(/\s/g, ' '), '62,0 % · alerte forte')
  assert.equal(confidenceSummary({ score: 35, tier: 'neutre_cible' }).replace(/\s/g, ' '), '35,0 % · neutre + ciblé')
  assert.equal(confidenceSummary({ score: 25 }, 'neutre_seul').replace(/\s/g, ' '), '25,0 % · neutre seul')
  assert.deepEqual(Object.keys(CONFIDENCE_TIERS), ['abstention', 'neutre_seul', 'neutre_cible', 'alerte_forte'])
  assert.equal(CONFIDENCE_TIERS.alerte_forte.tone, 'critical')
})

test('targetedRealGainRows shows the real gain of the targeted bet by confidence band', () => {
  const rows = targetedRealGainRows({ targetedRealGain: {
    toutes: { options: 10, withNextGoalOdds: 4, settledWithOdds: 3, successRatePercent: 50, averageNextGoalOdds: 2.05, averageExactScoreOdds: 4.81, netUnits: 0.15, roiPercent: 5 },
    '55+': { options: 3, withNextGoalOdds: 1, settledWithOdds: 1, successRatePercent: 0, averageNextGoalOdds: 1.9, averageExactScoreOdds: 4.94, netUnits: -1, roiPercent: -100 },
  } })

  assert.equal(rows.length, 6)
  assert.deepEqual(rows[0], { key: 'toutes', label: 'Toutes les tranches', options: 10, withOdds: 4, settled: 3, rate: '50 %', nextGoalOdds: '2,05', exactScoreOdds: '4,81', net: '+0,15', roi: '+5,0 %' })
  assert.deepEqual([rows[5].label, rows[5].net, rows[5].roi], ['55 % et plus (alerte forte)', '-1,00', '-100,0 %'])
  assert.deepEqual([rows[1].options, rows[1].net, rows[1].nextGoalOdds], [0, '—', '—'])
})

test('parseAlertMessage reads a strong alert whose first line is the ALERTE FORTE banner', () => {
  const parsed = parseAlertMessage('>>> ALERTE FORTE · confiance 57 % (seuil 55 %) <<<\nALERTE CRITIQUE · valable jusqu’à 21:23\nSevilla - Malaga  2-1  48\'\nProchain but : Sevilla\nCote suggérée (3-1) : 3.75 | Écart : -0.33\nRègle : F162-Bis | Confiance : 57 % · niveau : alerte forte')

  assert.equal(parsed.strong, true)
  assert.deepEqual([parsed.level, parsed.label, parsed.match, parsed.score, parsed.minute, parsed.target], ['critical', 'Alerte Critique', 'Sevilla - Malaga', '2-1', 48, 'Sevilla'])
  assert.equal(parseAlertMessage('ALERTE HAUTE · valable jusqu’à 21:00\nA - B  0-0  20\'').strong, false)
})

test('alertCards merges the alerts of one match and one team into a single card', () => {
  const base = { message: 'ALERTE CRITIQUE · valable jusqu’à 21:22\nSevilla - Malaga  2-1  47\'', matchId: 195, selection: 'home', options: [] }
  const cards = alertCards([
    { ...base, id: 1458, rule: 'F121-E1', createdAt: '2026-12-07T21:07:50Z', confidenceTier: 'neutre_cible' },
    { ...base, id: 1459, rule: 'F162-Bis', createdAt: '2026-12-07T21:08:52Z', confidenceTier: 'alerte_forte', message: '>>> ALERTE FORTE · confiance 57 % (seuil 55 %) <<<\n' + base.message },
    { ...base, id: 1460, rule: 'Plancher', selection: null, createdAt: '2026-12-07T21:20:42Z', message: 'PLANCHER · scan de la 60e\nSevilla - Malaga  3-1  60\'' },
  ])

  assert.equal(cards.length, 2)
  assert.deepEqual([cards[0].alert.id, cards[0].rules, cards[0].strong, cards[0].parsed.level], [1459, ['F162-Bis', 'F121-E1'], true, 'critical'])
  assert.equal(cards[1].alert.id, 1460)
})

test('alertOptionBoxes formats targeted and neutral options alike and explains a missing neutral bet', () => {
  const alert = { minute: 48, homeTeam: 'Sevilla', awayTeam: 'Malaga', neutralNote: 'Over 3.5 non proposé : cote non disponible', options: [{ id: 1, type: 'targeted', side: 'home', scoreKey: '3-1', odds: 3.75, nextGoalOdds: 1.727 }] }
  const boxes = alertOptionBoxes(alert)

  assert.deepEqual(boxes[0], { key: 1, kind: 'Ciblée', tone: 'targeted', title: 'Prochain but Sevilla', odds: [{ label: 'Cote prochain but', value: '1.73' }, { label: 'Cote du score 3-1', value: '3.75' }], minute: '48’', note: null })
  assert.deepEqual([boxes[1].kind, boxes[1].tone, boxes[1].note, boxes[1].minute], ['Neutre', 'neutral', 'Over 3.5 non proposé : cote non disponible', '48’'])

  const both = alertOptionBoxes({ ...alert, options: [...alert.options, { id: 2, type: 'neutral', line: 'Over 3.5', odds: 1.125 }] })
  assert.equal(both.length, 2)
  assert.deepEqual([both[1].title, both[1].odds], ['Un but de plus · Over 3.5', [{ label: 'Cote', value: '1.13' }]])
})

test('coverageView shows each case, always the loss line, the threshold and the real result', () => {
  const coverage = { kind: 'prochain_but', kindLabel: 'Prochain but', mode: 'equilibre', budget: 10000, total: null, minute: 53, score: '0-0', noGoalOdds: 3.72, noGoalPercent: 27, thresholdPercent: 81, lossIfNone: -10000, outcome: 'pending', winningLeg: null, netResult: null, legs: [
    { key: 'home', label: 'Al Hilal', odds: 1.575, stake: 7800, netIfWins: 2285, chosen: true },
    { key: 'away', label: 'Al Ain', odds: 5.65, stake: 2200, netIfWins: 2430, chosen: false },
  ] }
  const view = coverageView(coverage)

  assert.deepEqual(view.legs[0], { key: 'home', label: 'Al Hilal (équipe choisie)', odds: '1.575', stake: '7 800 F', net: '+2 285 F' })
  assert.equal(view.lossLine, 'Pas de but (cote 3.72, ~27 %) → perte de 10 000 F')
  assert.equal(view.threshold, 'Seuil d’équilibre : une case doit gagner dans plus de 81 % des cas.')
  assert.deepEqual([view.mode, view.result, view.context], ['mode équilibré', null, '53’ · 0-0'])
  assert.equal(JSON.stringify(view).includes('garanti'), false)
  assert.equal(JSON.stringify(view).includes('sûr'), false)

  const lost = coverageView({ ...coverage, kind: 'scores_fin', kindLabel: 'Scores, fin de match', total: 5, outcome: 'lost', winningLeg: 'hors_liste', netResult: -10000, legs: [{ key: '2-3', label: '2-3', odds: 4, stake: 5800, netIfWins: 13200 }] })
  assert.deepEqual([lost.title, lost.lossLine, lost.result, lost.legs[0].label], ['Couverture · Scores, fin de match (total 5)', 'Score final hors de ces cases → perte de 10 000 F', 'Résultat : score hors liste · gain net réel −10 000 F', 'Score 2-3'])
  assert.equal(coverageView({ ...coverage, outcome: 'won', winningLeg: 'away', netResult: 2430 }).result, 'Résultat : Al Ain · gain net réel +2 430 F')
  assert.equal(coverageView(null), null)
})

test('coverageStatisticsRows formats each coverage kind', () => {
  const rows = coverageStatisticsRows({ coverage: { toutes: { proposed: 3, played: 1, won: 1, noGoal: 1, outsideList: 1, pending: 0, successRatePercent: 33.3, net: -7715, roiPercent: -25.7, netPlayed: 2285 } } })

  assert.deepEqual(rows.map((row) => row.key), ['toutes', 'prochain_but', 'scores_mi_temps', 'scores_fin'])
  assert.deepEqual(rows[0], { key: 'toutes', label: 'Toutes', proposed: 3, played: 1, results: '1 gagnée(s) · 1 aucun but · 1 hors liste', pending: 0, rate: '33,3 %', net: '−7 715 F', roi: '-25,7 %', netPlayed: '+2 285 F' })
})
