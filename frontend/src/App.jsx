import { Fragment, useEffect, useRef, useState } from 'react'
import { radarGroupRows, radarSignalRows, CONFIDENCE_TIERS, targetedRealGainRows, alertCards, alertOptionBoxes, coverageView, coverageStatisticsRows, createRuleTestPayload, requestAdminApi, teamStatisticsRows, journalDecisionLabel, parseAlertMessage, trackedMatchDecision, quotaSummary, elapsedLabel, scanModeLabel, upcomingMatchesView, statisticsOptionRows, sourceRate, confidenceStatisticsRows, confidenceSummary, plancherSummary, plancherPlusSummary, goalFloorComparisonColumns, apiRequestRows, OPTION_DECISIONS, OPTION_OUTCOMES, matchStatusLabel, unavailableReason, availableMatchesView, leagueFilters, leagueFilterCounts, leagueFilterFromUrl, effectiveLeagueFilter, leagueChosenInUrl, DEFAULT_TRACKED_LEAGUE_IDS } from './adminData'
import { AlertCard, AlertOptionsEditor, CoverageBlock, Brand, ConfidenceBreakdown, PlancherDetails, PlancherPlusDetails, ReasonText, EmptyState, Icon, MetricCard, Pill, ScanModeControl, Section, VitalityBar } from './ui'
import './App.css'

const navigation = [
  { id: 'overview', label: 'Tableau de bord', icon: 'grid' },
  { id: 'matches', label: 'Matchs suivis', icon: 'target' },
  { id: 'rules', label: 'Moteur de règles', icon: 'sliders' },
  { id: 'tester', label: 'Testeur manuel', icon: 'flask' },
  { id: 'journal', label: 'Journal des décisions', icon: 'list' },
  { id: 'statistics', label: 'Statistiques', icon: 'chart' },
  { id: 'settings', label: 'Paramètres', icon: 'settings' },
]

const providerLabels = { api_football: 'API-Football', real: 'API-Football', the_odds_api: 'The Odds API', fake: 'pilote fictif' }

const journalTones = { alert: 'alert', duplicate_suppressed: 'watch', reevaluate: 'high', invalidated: 'dead', expired: 'dead' }

const MATCHES_PAGE_SIZE = 15

function formatTime(value) {
  return value ? new Date(value).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' }) : '—'
}

function initials(name) {
  return name.split(/\s+/).filter(Boolean).slice(0, 2).map((word) => word[0].toUpperCase()).join('') || 'A'
}

function plural(count, word) {
  return `${count} ${word}${count > 1 ? 's' : ''}`
}

const ruleDescriptions = [
  { id: 'F121-C', title: 'Écart des deux équipes', status: 'Disponible', detail: 'Pour chaque équipe : écart = cote du score de son prochain but − cote du score actuel, et tendance de cette cote. Les deux équipes sont évaluées ; la plus forte alerte l’emporte (critique, puis écart le plus négatif, puis baisse la plus forte, à confirmer).' },
  { id: 'F121-C.2', title: 'Avantage de deux buts', status: 'Disponible', detail: 'Indicatif : ne désigne plus l’équipe, puisque les deux équipes sont évaluées.' },
  { id: 'F121-D', title: 'Match ouvert', status: 'Disponible', detail: 'Au moins 4 buts et cotes des scores suivants ≤ 8.00 : Over (buts marqués + 0.5), seulement avec sa cote.' },
  { id: 'F162-Bis', title: 'Baisse obligatoire', status: 'Disponible', detail: 'Cote du prochain but en baisse de plus de 5 % en 2 minutes : alerte critique, prioritaire sur l’écart.' },
  { id: 'F121-E1', title: 'Écart négatif', status: 'Disponible', detail: 'Cote du prochain but inférieure à celle du score actuel : alerte critique.' },
  { id: 'F121-G', title: 'Filtre d’abstention', status: 'Disponible', detail: 'Écart positif au-delà de 0.50 sans forte baisse : abstention. Entre 0 et 0.50 : alerte haute.' },
  { id: 'F121-E2', title: 'Signal mi-temps', status: 'Disponible', detail: 'Under 2.5 (total du match, pari API-Football 36) entre 1.15 et 1.40 à la mi-temps : Over 0.5 en 2e mi-temps.' },
  { id: 'F121-K · T · X', title: 'Écarts et tendance', status: 'Non défini', detail: 'La formule exacte doit être fournie avant activation.' },
  { id: 'F122 · F124 · F126', title: 'Règles complémentaires', status: 'Non défini', detail: 'Formules métier à confirmer par le client.' },
]

// Réglages provisoires du Plancher+ (annexe v5) : échelle B, régimes, plafond, Totaux d’équipe, choix du pari, à recalibrer avec le Journal.
const PROVISIONAL_SETTINGS = ['plancher_plus.under45_scale', 'plancher_plus.bet_line', 'plancher_plus.tp_min_scores', 'plancher_plus.regime_festival_below', 'plancher_plus.regime_controlled_up_to', 'plancher_plus.regime_closed_above', 'plancher_plus.ceiling_validated_percent', 'plancher_plus.team_totals_enabled', 'plancher_plus.team_total_scale', 'radar.window_minutes', 'radar.high_percent', 'radar.step_percent']

const settingLabels = {
  'scan.odds_interval_seconds': 'Fréquence de lecture des cotes (secondes)',
  'scan.statistics_interval_seconds': 'Fréquence des statistiques (secondes)',
  'scan.goal_interval_seconds': 'Fréquence de détection de but (secondes)',
  'scan.goal_window_seconds': 'Fenêtre de relance après un but (secondes)',
  'alerts.expiration_minutes': 'Expiration des alertes (minutes)',
  'rules.maximum_directional_gap': 'F121-A : écart maximal (inactif)',
  'rules.zero_zero_odds_wait_threshold': 'Règle 0–0 : seuil de cote (inactif)',
  'rules.zero_zero_gap_threshold': 'Règle 0–0 : seuil d’écart (inactif)',
  'rules.upcoming_score_odds_limit': 'Limite de cote des scores suivants',
  'rules.minimum_vitality': 'Vitalité minimale',
  'rules.minimum_convergence_score': 'Convergence minimale',
  'tendance_source': 'Source de tendance',
  'tendance_seuil_stable': 'Seuil de baisse de la tendance (%)',
  'rules.vitality_normalization_references': 'Barème de la vitalité',
  'rules.halftime_under25_min': 'F121-E2 : Under 2.5 minimal',
  'rules.halftime_under25_max': 'F121-E2 : Under 2.5 maximal',
  'rules.open_match_min_goals': 'F121-D : nombre minimal de buts',
  'rules.abstention_gap_threshold': 'F121-G : seuil d’écart d’abstention',
  'rules.minutes_remaining_enabled': 'Abstention s’il reste peu de minutes',
  'rules.minutes_remaining_min': 'Minutes de jeu restantes (abstention à partir de 90 − N)',
  'rules.f121k_enabled': 'F121-K : fausse favori (retire le pari ciblé)',
  'rules.f121k_cross_gap_min': 'F121-K : écart croisé minimal',
  'radar.enabled': 'F122 : radar de baisse (lecture et journal)',
  'radar.alerts_enabled': 'F122 : le radar agit sur les alertes',
  'radar.window_minutes': 'F122 : fenêtre de la référence (minutes)',
  'radar.high_percent': 'F122 : seuil « alerte haute » (%)',
  'radar.critical_percent': 'F122 : seuil « alerte critique » (%)',
  'radar.very_strong_percent': 'F122 : seuil « très forte » (%)',
  'radar.step_percent': 'F122 : baisse minimale d’une lecture (×n, %)',
  'radar.hot_odds_interval_seconds': 'F122 : relecture des cotes avec un match chaud (s)',
  'alerts.level_negative_gap': 'Niveau d’alerte : écart négatif',
  'alerts.level_positive_gap': 'Niveau d’alerte : écart sous le seuil',
  'rules.decision_pipeline': 'Ordre de décision (à confirmer)',
  'rules.convergence_enabled': 'Étape « convergence » (score de confiance)',
  'scan.quota_economy_percent': 'Seuil d’alerte et mode économie du quota (%)',
  'scan.hot_interval_seconds': 'Fréquence des matchs chauds (secondes)',
  'scan.calm_interval_seconds': 'Fréquence des matchs calmes (secondes)',
  'scan.hot_gap_threshold': 'Écart d’un match chaud (à confirmer)',
  'scan.no_scan_gap_threshold': 'Écart au-delà duquel un match n’est pas scanné (à confirmer)',
  'scan.auto_mode': 'Mode de scan automatique (sinon manuel)',
  'scan.auto_league_ids': 'Ligues suivies automatiquement (identifiants API-Football)',
  'scan.missing_readings_before_end': 'Relevés absents du flux avant la fin d’un match',
  'scan.max_match_duration_minutes': 'Durée maximale de suivi d’un match (minutes)',
  'scan.idle_interval_seconds': 'Pause sans match à suivre (secondes, à confirmer)',
  'scan.allow_tracking_without_statistics': 'Autoriser le suivi sans statistiques',
  'results.bet_validity': 'Validité du pari pour le résultat automatique',
  'results.count_extra_time': 'Compter la prolongation dans le résultat automatique',
  'scan.paused': 'Scan en pause',
  'plancher.scan_depart_enabled': 'Plancher : scan « départ »',
  'plancher.depart_minute_from': 'Plancher : départ, première minute',
  'plancher.depart_minute_to': 'Plancher : départ, dernière minute',
  'plancher.scan_pause_enabled': 'Plancher : scan « pause » (E2)',
  'plancher.scan_soixante_enabled': 'Plancher : scan « soixante »',
  'plancher.soixante_minute_from': 'Plancher : soixante, première minute',
  'plancher.soixante_minute_to': 'Plancher : soixante, dernière minute',
  'plancher.notify_depart': 'Plancher : Telegram au scan « départ »',
  'plancher.notify_pause': 'Plancher : Telegram au scan « pause »',
  'plancher.notify_soixante': 'Plancher : Telegram au scan « soixante »',
  'plancher.score_odds_limit': 'Plancher : cote maximale des scores de la liste',
  'plancher.low_value_odds': 'Plancher : seuil « valeur faible »',
  'scan.goal_lines_retry_seconds': 'Plancher et Plancher+ : délai entre deux essais d’un scan (secondes)',
  'scan.goal_lines_max_attempts': 'Plancher et Plancher+ : essais d’un scan avant abandon',
  'plancher_plus.enabled': 'Plancher+ : module activé',
  'plancher_plus.depart_minute_from': 'Plancher+ : départ, première minute',
  'plancher_plus.depart_minute_to': 'Plancher+ : départ, dernière minute',
  'plancher_plus.scan_suivi_enabled': 'Plancher+ : scans de suivi',
  'plancher_plus.suivi_interval_minutes': 'Plancher+ : minutes entre deux suivis',
  'plancher_plus.scan_pause_enabled': 'Plancher+ : scan de la pause',
  'plancher_plus.notify': 'Plancher+ : alerte Telegram',
  'plancher_plus.bet_line': 'Plancher+ : pari proposé',
  'plancher_plus.score_odds_limit': 'Plancher+ : cote maximale des scores (T_P)',
  'plancher_plus.low_value_odds': 'Plancher+ : seuil « valeur faible »',
  'plancher_plus.reading_gap_max': 'Plancher+ : écart T_P / T_U « confiance faible »',
  'plancher_plus.wide_score_odds_limit': 'Plancher+ : Plancher élargi (test)',
  'plancher_plus.under45_scale': 'Plancher+ : échelle B (Under 4.5 → buts de plus)',
  'plancher_plus.tp_min_scores': 'Plancher+ : scores nécessaires pour compter un total (T_P)',
  'plancher_plus.regime_festival_below': 'Plancher+ : régime festival sous (Over 2.5)',
  'plancher_plus.regime_controlled_up_to': 'Plancher+ : régime maîtrisé jusqu’à (Over 2.5)',
  'plancher_plus.regime_closed_above': 'Plancher+ : régime fermé au-dessus de (Over 2.5)',
  'plancher_plus.ceiling_validated_percent': 'Plancher+ : ligne Under validée à partir de (%)',
  'plancher_plus.team_totals_enabled': 'Plancher+ : contrôle des Totaux d’équipe',
  'plancher_plus.team_total_scale': 'Plancher+ : table des Totaux d’équipe (Under 2.5 → buts max)',
  'rules.f121x_enabled': 'F121-X : pari neutre sur écart croisé (à confirmer)',
  'rules.f121x_cross_gap_max': 'F121-X : écart croisé maximal (à confirmer)',
  'rules.follow_leader_enabled': 'F121-C.2 : suivre l’équipe qui mène de 2 buts (à confirmer)',
  'rules.targeted_requires_gap_and_confidence': 'Section 8 : seuils de confiance et écart pour les paris',
  'rules.targeted_min_confidence': 'Seuil du pari ciblé (score de confiance, %)',
  'rules.neutral_min_confidence': 'Seuil du pari neutre (score de confiance, %)',
  'rules.strong_alert_min_confidence': 'Seuil de l’alerte forte (score de confiance, %)',
  'coverage.enabled': 'Couverture : proposée',
  'coverage.budget': 'Couverture : budget (FCFA)',
  'coverage.rounding': 'Couverture : arrondi des mises (FCFA)',
  'coverage.mode': 'Couverture prochain but : mode',
  'coverage.weighted_share': 'Couverture pondérée : part de l’équipe choisie',
  'coverage.halftime_max_total': 'Couverture mi-temps 0-0 : total maximal du Plancher+',
  'coverage.end_of_match_enabled': 'Couverture de fin de match (F121-D, plafond − 1)',
  'rules.f162_post_goal_drop_percent': 'Verrou F162-Bis après un but : baisse minimale (%)',
}

const settingDescriptions = {
  'scan.odds_interval_seconds': 'Fréquence de mise à jour des cotes.',
  'scan.statistics_interval_seconds': 'Fréquence de mise à jour des statistiques.',
  'scan.goal_interval_seconds': 'Fréquence de vérification après un but.',
  'scan.goal_window_seconds': 'Durée de la vérification accélérée après un but.',
  'alerts.expiration_minutes': 'Durée avant qu’une alerte expire.',
  'rules.maximum_directional_gap': 'N’intervient plus dans l’ordre de décision du complément 2 ; conservé comme paramètre.',
  'rules.zero_zero_odds_wait_threshold': 'N’intervient plus dans l’ordre de décision du complément 2 ; conservé comme paramètre.',
  'rules.zero_zero_gap_threshold': 'N’intervient plus dans l’ordre de décision du complément 2 ; conservé comme paramètre.',
  'rules.upcoming_score_odds_limit': 'Limite de cote pour les scores suivants.',
  'rules.minimum_vitality': 'Niveau minimal de vitalité requis.',
  'rules.minimum_convergence_score': 'Niveau minimal de convergence requis.',
  tendance_source: 'Valeur de cote utilisée pour calculer la tendance.',
  tendance_seuil_stable: 'Baisse de plus de ce pourcentage : alerte critique (F162-Bis). Une hausse donne une abstention.',
  'rules.vitality_normalization_references': 'Paliers [minimum inclus, points] par statistique, totaux des deux équipes.',
  'rules.halftime_under25_min': 'Borne basse incluse de la cote Under 2.5 à la mi-temps.',
  'rules.halftime_under25_max': 'Borne haute incluse de la cote Under 2.5 à la mi-temps.',
  'rules.open_match_min_goals': 'Total de buts à partir duquel le score est « élevé » pour F121-D.',
  'rules.abstention_gap_threshold': 'Au-delà, abstention (F121-G) ; entre 0 exclu et ce seuil inclus, alerte haute.',
  'rules.minutes_remaining_enabled': 'Règle hors pseudo-code du client, désactivée par défaut.',
  'rules.minutes_remaining_min': 'Abstention dès qu’il reste ces minutes ou moins sur 90 : 5 → à partir de 85’ (décision du client du 3 décembre 2026).',
  'rules.f121k_enabled': 'Écart croisé = |cote prochain but domicile − cote prochain but extérieur|. Sous le seuil : piège, pas de pari ciblé ; le neutre reste proposé. Pari inversé non activé.',
  'rules.f121k_cross_gap_min': 'Sous cet écart croisé (1.00), le pari ciblé est retiré.',
  'radar.enabled': 'Lit la cote « prochain but » de chaque équipe à chaque relevé et l’inscrit au journal du radar, avec la pression des 10 dernières minutes (F124). Avec un match chaud, passages et cotes toutes les 30 s : environ 1 300 (10 matchs) à 2 300 (18 matchs) requêtes de plus par jour ; plafond à 80 % du quota. Désactivé tant que le client n’a pas validé.',
  'radar.alerts_enabled': 'Signal dès l’alerte haute ; après un verrou F162-Bis : renfort ou contre-verrou ; pari ciblé avec un écart > 0.50 seulement si « très forte » ou « baisse continue ×2 » (seuil ciblé de 30 % gardé). Demande aussi le radar actif.',
  'radar.window_minutes': 'Référence = la cote la plus haute de ces dernières minutes ; remise à zéro à chaque but.',
  'radar.high_percent': 'Baisse depuis la référence à partir de laquelle le niveau est « alerte haute » (inclus).',
  'radar.critical_percent': 'Au-delà (« plus de 10 % »), le niveau est « alerte critique ».',
  'radar.very_strong_percent': 'À partir de cette baisse (incluse), « très forte » : peut remplacer le verrou F162-Bis.',
  'radar.step_percent': 'Une lecture qui baisse d’au moins ce pourcentage sur la précédente prolonge la « baisse continue ×n ».',
  'radar.hot_odds_interval_seconds': 'Une requête pour tous les matchs ; seulement si le radar est actif et qu’un match chaud est suivi.',
  'alerts.level_negative_gap': 'Libellé d’une alerte F121-E1.',
  'alerts.level_positive_gap': 'Libellé d’une alerte sur écart positif inférieur au seuil.',
  'rules.decision_pipeline': 'Étapes : F121-E2, F121-D, designation, vitality, trend, gap. La convergence s’active avec le paramètre dédié.',
  'rules.convergence_enabled': 'Désactivée par défaut : le score de confiance est seulement calculé et affiché. Activée : alerte seulement si le score dépasse le seuil du profil. Scores calculés automatiquement (formules V12).',
  'scan.quota_economy_percent': 'Pourcentage du quota journalier restant qui déclenche l’alerte et le mode économie.',
  'scan.hot_interval_seconds': 'En permanence. Match chaud : écart sous le seuil, ou baisse de la cote suggérée de plus de 5 % (seuil de tendance).',
  'scan.calm_interval_seconds': 'En permanence, hors mode économie (où seuls les matchs chauds sont scannés).',
  'scan.hot_gap_threshold': 'Écart sous lequel un match est chaud.',
  'scan.no_scan_gap_threshold': 'Au-delà de cet écart, le match n’est jamais scanné.',
  'scan.auto_mode': 'Suit tous les matchs des ligues listées ayant les cotes de score exact et les statistiques, en plus du Scan Ciblé.',
  'scan.auto_league_ids': 'Par défaut : Premier League 39, Liga 140, Serie A 135, Bundesliga 78, Ligue 1 61, Ligue des champions 2, Europa League 3.',
  'scan.missing_readings_before_end': 'Filet de sécurité : un match absent du flux en direct pendant ce nombre de relevés consécutifs est considéré terminé (4 ≈ 2 minutes).',
  'scan.max_match_duration_minutes': 'Un match dont le coup d’envoi date de plus de ce nombre de minutes est retiré du suivi (270 = 4 h 30).',
  'results.bet_validity': 'Confirmé par le client : fin du match (un but marqué jusqu’au coup de sifflet final compte ; les 15 minutes ne concernent que l’expiration de l’alerte). Durée de l’alerte : seuls les buts marqués avant son expiration comptent (options ciblée et neutre).',
  'results.count_extra_time': 'Confirmé par le client (activé) : les buts de la prolongation comptent comme ceux du temps réglementaire (sauf pour Over 0.5 en 2e mi-temps). Désactivé : seul le temps réglementaire compte.',
  'scan.allow_tracking_without_statistics': 'Permet de suivre un match dont la ligue ne couvre pas les statistiques, si ses cotes de score exact sont disponibles : aucun appel de statistiques, vitalité non disponible et filtre vitalité non appliqué (à confirmer).',
  'scan.paused': 'Aucun appel API tant que le scan est en pause. Se règle aussi avec le bouton Pause / Reprendre.',
  'plancher.scan_depart_enabled': 'Premier relevé de la 1re mi-temps dans la fenêtre (3e à 11e par défaut). Point ouvert du document : seul le cas de la 11e est testé.',
  'plancher.depart_minute_from': 'Minute incluse.',
  'plancher.depart_minute_to': 'Minute incluse.',
  'plancher.scan_pause_enabled': 'Statut mi-temps. C’est le scan E2 : il n’a lieu que si F121-E2 est cochée dans le profil actif.',
  'plancher.scan_soixante_enabled': 'Premier relevé de la 2e mi-temps dans la fenêtre (60e à 65e par défaut). Point ouvert du document : logique à confirmer.',
  'plancher.soixante_minute_from': 'Minute incluse.',
  'plancher.soixante_minute_to': 'Minute incluse.',
  'plancher.notify_depart': 'Désactivé : le scan est seulement inscrit au Journal (les paris sont quand même notés en fin de match).',
  'plancher.notify_pause': 'Désactivé : le scan est seulement inscrit au Journal (les paris sont quand même notés en fin de match).',
  'plancher.notify_soixante': 'Désactivé : le scan est seulement inscrit au Journal (les paris sont quand même notés en fin de match).',
  'plancher.score_odds_limit': 'Scores exacts atteignables retenus si leur cote est inférieure ou égale à ce seuil (8.00 inclus).',
  'plancher.low_value_odds': 'Un pari dont la cote est sous ce seuil est affiché « valeur faible », sans être bloqué.',
  'scan.goal_lines_retry_seconds': 'Un scan dû qui ne peut pas se faire (pas de cotes de score exact, cotes suspendues, lignes Over/Under indisponibles) n’est retenté qu’après ce délai. Les lignes Over/Under ne sont demandées que pour un scan prêt à être tenté, et seulement si le match a des cotes de score exact.',
  'scan.goal_lines_max_attempts': 'Au dernier essai sans résultat, le scan est marqué « tenté sans résultat » au Journal, avec le motif.',
  'plancher_plus.enabled': 'Module séparé du Plancher (annexe v3) : N = le plus bas de T_P (scores exacts) et T_U (cotes Under). Une seule lecture disponible : on la prend (« lecture unique »).',
  'plancher_plus.depart_minute_from': 'Minute incluse.',
  'plancher_plus.depart_minute_to': 'Minute incluse.',
  'plancher_plus.scan_suivi_enabled': 'Après le départ, un scan toutes les N minutes de jeu, en 1re et en 2e mi-temps, jamais au relevé d’un but. Désactivé par défaut depuis le 1er décembre 2026 : départ et pause seulement (comme le document).',
  'plancher_plus.tp_min_scores': 'Un total ne compte dans T_P que s’il est donné par au moins ce nombre de scores ≤ 8.00. Un total à un seul score est le « but possible » (50 %), noté, jamais parié.',
  'plancher_plus.regime_festival_below': 'Lu au départ, à 0-0 seulement. Festival : aucun plafond.',
  'plancher_plus.regime_controlled_up_to': 'Maîtrisé (borne incluse) : plafond 4 si l’Under 4.5 est validé, sinon 5 si l’Under 5.5 l’est.',
  'plancher_plus.regime_closed_above': 'Fermé : plafond 3 si l’Under 3.5 est validé, sinon 4 si l’Under 4.5 l’est. Entre maîtrisé et fermé : zone grise, aucun plafond.',
  'plancher_plus.ceiling_validated_percent': 'Une ligne Under est validée quand 1/cote atteint ce pourcentage (80 % = cote de 1.25 ou moins). Le plafond est fixé au départ et jamais recalculé.',
  'plancher_plus.team_totals_enabled': 'Au départ, à 0-0 : somme des buts max de chaque équipe d’après son Under 2.5 (paris live 58 et 39, 2 requêtes). Le plafond garde le plus bas. Cote absente : contrôle ignoré, noté au Journal.',
  'plancher_plus.team_total_scale': '[1.4, 1.6, 2] = moins de 1.40 → 1 but ; 1.40 à 1.59 → 2 ; 1.60 à 1.99 → 3 ; 2.00 et plus → 4.',
  'plancher_plus.suivi_interval_minutes': 'Chaque scan dû demande les lignes Over/Under (2 requêtes, communes à tous les matchs du passage et au Plancher).',
  'plancher_plus.scan_pause_enabled': 'Statut mi-temps : confirmer, nouvelle suggestion, un but de plus ou rien. Indépendant de F121-E2.',
  'plancher_plus.notify': 'Désactivé : le scan est seulement inscrit au Journal (les paris sont quand même notés en fin de match).',
  'plancher_plus.bet_line': 'Central : Over (N − 0.5). Prudent : Over (N − 1.5). Point ouvert du document, à décider avec les premiers chiffres.',
  'plancher_plus.score_odds_limit': 'T_P = plus grand total des scores atteignables de cote inférieure ou égale à ce seuil (8.00 inclus).',
  'plancher_plus.low_value_odds': 'Un pari dont la cote est sous ce seuil est affiché « valeur faible », sans être bloqué.',
  'plancher_plus.reading_gap_max': 'Au-delà de cet écart entre T_P et T_U, le scan est marqué « confiance faible » (affiché, pas bloqué).',
  'plancher_plus.wide_score_odds_limit': 'Colonne de test du Journal, sans décider : T_P avec les scores jusqu’à ce seuil.',
  'plancher_plus.under45_scale': 'Avec au moins un but, ajoutés aux buts marqués (à 0-0, T_U = premier chiffre de l’Under 2.5) : [1.35, 2, 3] = moins de 1.35 → 1 but de plus ; 1.35 à 1.99 → 2 ; 2.00 à 2.99 → 3 ; 3.00 et plus → 4.',
  'rules.f121x_enabled': '|écart domicile − écart extérieur| sous le seuil dans un match ouvert : pari neutre « un but de plus ». Désactivée par défaut.',
  'rules.f121x_cross_gap_max': 'Seuil de l’écart croisé pour F121-X.',
  'rules.follow_leader_enabled': 'Si une équipe mène de 2 buts ou plus, seule cette équipe est évaluée. Désactivée par défaut.',
  'rules.targeted_requires_gap_and_confidence': 'Activé : sous le seuil du pari neutre (20 %), abstention ; jusqu’au seuil du pari ciblé (30 %), pari neutre seul ; au-delà, pari ciblé (si l’écart est d’au plus 0,50 et que l’équipe n’a pas de carton rouge) + pari neutre. Le neutre n’est affiché que si sa cote existe. Motif au Journal et dans Telegram.',
  'rules.targeted_min_confidence': 'À partir de ce score de confiance (inclus), le pari ciblé est proposé (écart d’au plus 0,50, équipe sans carton rouge).',
  'coverage.enabled': 'Montant réparti sur plusieurs issues en même temps : jamais sans risque (perte si aucune case ne gagne). Rien n’est misé par PronoFoot.',
  'coverage.budget': 'Budget total d’une couverture, réparti entre les cases.',
  'coverage.rounding': 'Les mises sont arrondies à ce multiple ; le plus gros pari absorbe l’écart.',
  'coverage.mode': '« equilibre » : même gain si l’une ou l’autre équipe marque. « pondere » : part du budget sur l’équipe choisie (deux gains différents).',
  'coverage.weighted_share': 'Entre 0 et 1, par exemple 0.70 = 70 % du budget sur l’équipe choisie par le système.',
  'coverage.halftime_max_total': 'Score 0-0 à la pause : couverture sur les scores exacts du total vu par le Plancher+ si ce total vaut 1 à cette valeur.',
  'coverage.end_of_match_enabled': 'Scores exacts du total suivant quand F121-D est déclenchée ou que les buts marqués valent le plafond − 1.',
  'rules.strong_alert_min_confidence': 'Profil v6.1 : à partir de ce score (inclus), l’alerte est « alerte forte », annoncée en tête du message Telegram et signalée dans le Journal. Ne change pas les options proposées.',
  'rules.neutral_min_confidence': 'Sous ce score de confiance : abstention. De ce seuil (inclus) au seuil du pari ciblé : pari neutre seul.',
  'rules.f162_post_goal_drop_percent': 'Après un but, la première équipe dont la cote « prochain but » baisse d’au moins ce pourcentage (inclus) depuis la première cote après le but est verrouillée jusqu’au but suivant. Seules ses nouvelles baisses (confirmations) donnent un signal F162-Bis ; une baisse de l’autre équipe est notée comme opposition.',
  'scan.idle_interval_seconds': 'Quand aucun match n’est suivi et qu’aucun match des championnats suivis n’est en direct : pas de statistiques ni de cotes, et le flux n’est relu qu’après cette pause.',
}

const decisionStepLabels = {
  'F121-E2': 'Signal mi-temps (F121-E2)',
  'F121-D': 'Match ouvert (F121-D)',
  minutes_remaining: 'Minutes restantes (facultatif)',
  trend_drop: 'Forte baisse (F162-Bis)',
  targeted_gate: 'Pari ciblé (écart et confiance)',
  trend_rise: 'Hausse de la cote',
  gap_negative: 'Écart négatif (F121-E1)',
  gap_too_high: 'Écart trop grand (F121-G)',
  gap_small: 'Petit écart (alerte haute)',
  fin: 'Fin de l’ordre de décision',
  post_goal: 'Après un but',
  post_goal_first_reading: 'Premier relevé après un but',
  post_goal_window: 'Fenêtre après un but (2 min)',
  vitality: 'Vitalité',
  convergence: 'Convergence',
}

const decisionOutcomeLabels = {
  alert: 'Alerte',
  proposal: 'Alerte proposée',
  continue: 'Validé',
  non_applicable: 'Non applicable',
  abstention: 'Abstention',
  neutral_only: 'Pari neutre seul',
}

function SimulationResult({ result }) {
  const decision = result.decision
  const direction = result.rules['F121-C']?.details?.selectedTeam
  const directionLabel = direction === 'home' ? 'Équipe à domicile' : direction === 'away' ? 'Équipe à l’extérieur' : 'Direction indéterminée'

  return (
    <div className="simulation-result">
      <div className={`simulation-verdict ${decision.shouldAlert ? 'verdict-alert' : 'verdict-neutral'}`}>
        <span className="verdict-mark">{decision.shouldAlert ? '✓' : '—'}</span>
        <div><strong>{decision.shouldAlert ? `Alerte ${decision.level} théorique — ${decision.rule}` : 'Abstention'}</strong><p>{decision.shouldAlert ? `${decision.suggestedAction}${decision.selection ? ` : ${decision.selection === 'home' ? 'équipe à domicile' : 'équipe à l’extérieur'}` : ''}. ` : ''}{decision.reason}</p></div>
      </div>
      {decision.steps?.length > 0 && <div className="simulation-section"><h3>Ordre de décision (à confirmer)</h3>
        {decision.steps.map((step) => (
          <div className="simulation-line" key={`${step.side ?? 'match'}-${step.step}`}><span>{decisionStepLabels[step.step] ?? step.step}{step.side ? ` — ${step.side === 'home' ? 'domicile' : 'extérieur'}` : ''}</span><strong>{decisionOutcomeLabels[step.outcome] ?? step.outcome}</strong></div>
        ))}
      </div>}
      {decision.options?.length > 0 && <div className="simulation-section"><h3>Options proposées (aucune n’est jouée automatiquement)</h3>
        {decision.options.map((option, index) => (
          <div className="simulation-line" key={`${option.type}-${index}`}><span>{option.type === 'neutral' ? `Neutre : un but de plus dans le match (${option.line})` : `Ciblée : ${option.label.toLowerCase()} (score ${option.scoreKey})`}</span><strong>{option.odds ? `cote ${option.odds.toFixed(2)}` : 'cote non disponible'}</strong></div>
        ))}
      </div>}
      {decision.sides?.length > 0 && <div className="simulation-section"><h3>Deux équipes (règle F121)</h3>
        {decision.sides.map((side) => (
          <div className="simulation-line" key={side.side}><span>{side.side === 'home' ? 'Domicile' : 'Extérieur'} ({side.scoreKey ?? '?'}) · cote {side.nextOdds ?? 'n.c.'} · écart {side.gap === null || side.gap === undefined ? 'n.c.' : `${side.gap > 0 ? '+' : ''}${side.gap.toFixed(2)}`} · tendance {side.change === null || side.change === undefined ? 'n.c.' : `${side.change > 0 ? '+' : ''}${Math.round(side.change * 10) / 10} %`}</span><strong>{side.alert ? `Alerte ${side.level}` : 'Abstention'}</strong></div>
        ))}
      </div>}
      <div className="simulation-section"><h3>Règles évaluées</h3>
        {Object.values(result.rules).map((rule) => (
          <div className="simulation-line" key={rule.ruleId}><span>{rule.ruleId}</span><strong>{rule.verdict === 'candidate' ? (rule.suggestedAction || directionLabel) : rule.verdict === 'not_defined' ? 'Non définie' : rule.verdict === 'abstain' ? 'Abstention' : 'Aucun signal'}</strong></div>
        ))}
      </div>
      <div className="simulation-section"><h3>Filtres de sécurité</h3>
        {Object.entries(result.filters).map(([filter, outcome]) => (
          <div className="simulation-line" key={filter}><span>{outcome.label}</span><strong className={outcome.passed ? 'filter-passed' : 'filter-failed'}>{outcome.passed ? 'Validé' : 'Refusé'}</strong></div>
        ))}
      </div>
      <div className="simulation-section"><h3>Score de confiance automatique (formules V12){decision.confidenceProfile ? ` · poids du profil « ${decision.confidenceProfile} »` : ''}</h3>{decision.confidence ? <ConfidenceBreakdown confidence={decision.confidence} convergenceStep={decision.convergenceStep} /> : <p className="field-help">Non calculé.</p>}</div>
      <div className="simulation-disclaimer"><Icon name="shield" size={17} /><span>Simulation uniquement : aucune alerte n’est transmise.</span></div>
    </div>
  )
}

function formatDate(value) {
  return value ? new Date(value).toLocaleString('fr-FR') : '—'
}

function formatCountdown(value, now) {
  if (!value) return 'Sans expiration'
  if (!now) return 'Calcul…'
  const remaining = Math.max(0, Math.floor((Date.parse(value) - now) / 1000))
  return `${Math.floor(remaining / 60)} min ${String(remaining % 60).padStart(2, '0')} s`
}

function App() {
  const [activePage, setActivePage] = useState(() => (new URLSearchParams(window.location.search).has('ligue') ? 'matches' : 'overview'))
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false)
  const burgerRef = useRef(null)
  const drawerCloseRef = useRef(null)
  const drawerWasOpen = useRef(false)
  const [dashboard, setDashboard] = useState(null)
  const [matchesData, setMatchesData] = useState(null)
  const [settings, setSettings] = useState([])
  const [settingsDraft, setSettingsDraft] = useState({})
  const [settingsHistory, setSettingsHistory] = useState([])
  const [ruleProfile, setRuleProfile] = useState(null)
  const [profileDraft, setProfileDraft] = useState({ id: null, activeRules: [], methodWeights: {}, validationThreshold: '' })
  const [newProfileName, setNewProfileName] = useState('')
  const [combinationResult, setCombinationResult] = useState(null)
  const [combinationError, setCombinationError] = useState('')
  const [journalData, setJournalData] = useState(null)
  const [journalFilters, setJournalFilters] = useState({ date_from: '', date_to: '', match_id: '', rule_id: '', status: '' })
  const [statistics, setStatistics] = useState(null)
  const [statisticsFilters, setStatisticsFilters] = useState({ date_from: '', date_to: '' })
  const [apiError, setApiError] = useState('')
  const [actionMessage, setActionMessage] = useState('')
  const [notificationTest, setNotificationTest] = useState(null)
  const [isBusy, setIsBusy] = useState(false)
  const [now, setNow] = useState(0)
  const [testFields, setTestFields] = useState({
    homeScore: '0',
    awayScore: '0',
    oddsText: '0-0 = 7,50\n1-0 = 8,60\n0-1 = 9,80',
    vitalityScore: '61',
    oddsChangePercent: '-6',
    tendanceSource: 'cote_suggeree',
    tendanceSeuilStable: '5',
    halftime: false,
    under25Odds: '',
  })
  const [testResult, setTestResult] = useState(null)
  const [matchSearch, setMatchSearch] = useState('')
  const [leagueFilter, setLeagueFilter] = useState(() => leagueFilterFromUrl(window.location.search, leagueFilters(DEFAULT_TRACKED_LEAGUE_IDS)))
  const [leagueChosen, setLeagueChosen] = useState(() => leagueChosenInUrl(window.location.search, leagueFilters(DEFAULT_TRACKED_LEAGUE_IDS)))
  const [visibleMatchCount, setVisibleMatchCount] = useState(MATCHES_PAGE_SIZE)
  const [upcomingData, setUpcomingData] = useState(null)
  const [upcomingError, setUpcomingError] = useState('')
  const [visibleUpcomingCount, setVisibleUpcomingCount] = useState(MATCHES_PAGE_SIZE)
  const [testError, setTestError] = useState('')
  const [isTesting, setIsTesting] = useState(false)
  const [logoutError, setLogoutError] = useState('')

  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ?? ''
  const adminName = document.querySelector('[data-admin-name]')?.dataset.adminName || 'Administrateur'

  useEffect(() => {
    let active = true
    requestAdminApi('/admin/api/dashboard', csrfToken)
      .then((result) => {
        if (active) setDashboard(result)
      })
      .catch((error) => {
        if (active) setApiError(error.message)
      })

    return () => { active = false }
  }, [csrfToken])

  useEffect(() => {
    if (!new URLSearchParams(window.location.search).has('ligue')) return undefined
    let active = true
    requestAdminApi('/admin/api/matches', csrfToken)
      .then((result) => {
        if (active) setMatchesData(result)
      })
      .catch((error) => {
        if (active) setApiError(error.message)
      })
    requestAdminApi('/admin/api/matches/upcoming', csrfToken)
      .then((result) => {
        if (active) setUpcomingData(result)
      })
      .catch((error) => {
        if (active) setApiError(error.message)
      })

    return () => { active = false }
  }, [csrfToken])

  useEffect(() => {
    if (!mobileMenuOpen) {
      if (drawerWasOpen.current) burgerRef.current?.focus()
      drawerWasOpen.current = false
      return undefined
    }

    drawerWasOpen.current = true
    drawerCloseRef.current?.focus()
    document.body.classList.add('drawer-open')
    const closeOnEscape = (event) => {
      if (event.key === 'Escape') setMobileMenuOpen(false)
    }
    document.addEventListener('keydown', closeOnEscape)

    return () => {
      document.body.classList.remove('drawer-open')
      document.removeEventListener('keydown', closeOnEscape)
    }
  }, [mobileMenuOpen])

  useEffect(() => {
    if (activePage !== 'matches') return
    // Ramène la pastille active dans la rangée (défilement horizontal seulement, la page ne bouge pas).
    const chip = document.querySelector('.league-chip[aria-pressed="true"]')
    const row = chip?.parentElement
    if (chip && row && row.scrollWidth > row.clientWidth) row.scrollLeft = chip.offsetLeft - row.offsetLeft - (row.clientWidth - chip.offsetWidth) / 2
  }, [activePage, leagueFilter, leagueChosen, matchesData])

  useEffect(() => {
    const timer = window.setInterval(() => setNow(Date.now()), 1000)
    return () => window.clearInterval(timer)
  }, [])

  async function adminRequest(path, method = 'GET', body) {
    setApiError('')
    setApiError('')
    try {
      return await requestAdminApi(path, csrfToken, { method, body })
    } catch (error) {
      setApiError(error.message)
      return null
    }
  }

  async function loadDashboard() {
    const result = await adminRequest('/admin/api/dashboard')
    if (result) setDashboard(result)
  }

  async function loadMatches() {
    const result = await adminRequest('/admin/api/matches')
    if (result) setMatchesData(result)
  }

  function profileToDraft(profile) {
    return {
      id: profile?.id ?? null,
      activeRules: profile?.activeRules ?? [],
      methodWeights: profile?.methodWeights ?? {},
      validationThreshold: profile?.validationThreshold ?? '',
    }
  }

  async function loadRuleProfile(selectedId = profileDraft.id) {
    const result = await adminRequest('/admin/api/rule-profile')
    if (result) {
      setRuleProfile(result)
      const selected = result.profiles?.find((profile) => profile.id === selectedId) ?? result.profile ?? result.profiles?.[0]
      setProfileDraft(profileToDraft(selected))
    }
  }

  async function loadSettings() {
    const result = await adminRequest('/admin/api/settings')
    if (!result) return

    setSettings(result.settings)
    setSettingsDraft(Object.fromEntries(result.settings.map((setting) => [
      setting.key,
      setting.type === 'json' && setting.value !== null
        ? JSON.stringify(setting.value, null, 2)
        : setting.value ?? '',
    ])))
    const history = await adminRequest('/admin/api/settings/history')
    if (history) setSettingsHistory(history.data)
  }

  async function loadJournal(filters = journalFilters) {
    const params = new URLSearchParams(Object.entries(filters).filter(([, value]) => value !== ''))
    const result = await adminRequest(`/admin/api/journal${params.size ? `?${params}` : ''}`)
    if (result) setJournalData(result)
  }

  async function loadStatistics(filters = statisticsFilters) {
    const params = new URLSearchParams(Object.entries(filters).filter(([, value]) => value !== ''))
    const result = await adminRequest(`/admin/api/statistics${params.size ? `?${params}` : ''}`)
    if (result) setStatistics(result)
  }

  function syncLeagueInUrl(page, league, chosen) {
    const url = new URL(window.location.href)
    if (page === 'matches') url.searchParams.set('ligue', chosen ? league : 'auto')
    else url.searchParams.delete('ligue')
    window.history.replaceState(null, '', url)
  }

  function chooseLeague(league) {
    setLeagueFilter(league)
    setLeagueChosen(true)
    setVisibleMatchCount(MATCHES_PAGE_SIZE)
    syncLeagueInUrl('matches', league, true)
  }

  function selectPage(page) {
    setActivePage(page)
    syncLeagueInUrl(page, leagueFilter, leagueChosen)
    setMobileMenuOpen(false)
    setActionMessage('')
    setApiError('')
    setTestResult(null)
    setTestError('')
    if (page === 'overview') void loadDashboard()
    if (page === 'matches') {
      void loadMatches()
      void loadUpcoming()
    }
    if (page === 'rules') void loadRuleProfile()
    if (page === 'settings') void loadSettings()
    if (page === 'journal') void loadJournal()
    if (page === 'statistics') void loadStatistics()
  }

  const updateTestField = (field) => (event) => {
    setTestFields((previous) => ({ ...previous, [field]: event.target.value }))
    setTestResult(null)
    setTestError('')
  }

  async function testRules(event) {
    event.preventDefault()
    setIsTesting(true)
    setTestError('')
    setTestResult(null)
    try {
      const payload = createRuleTestPayload(testFields)
      const result = await requestAdminApi('/admin/rule-test', csrfToken, { method: 'POST', body: payload })
      setTestResult(result)
    } catch (error) {
      setTestError(error.message)
    } finally {
      setIsTesting(false)
    }
  }

  async function logout() {
    setLogoutError('')
    try {
      const response = await fetch('/logout', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-CSRF-TOKEN': csrfToken, Accept: 'application/json' },
      })
      if (!response.ok) throw new Error('La déconnexion a échoué. Réessaie.')
      window.location.assign('/login')
    } catch (error) {
      setLogoutError(error.message)
    }
  }

  async function toggleMatch(match) {
    setIsBusy(true)
    const result = match.tracked
      ? await adminRequest(`/admin/api/matches/${match.trackedId}`, 'DELETE')
      : await adminRequest('/admin/api/matches', 'POST', { provider_match_id: match.providerMatchId })
    if (result) {
      const warnings = result.warnings?.length ? ` ${result.warnings.join(' ')}` : ''
      setActionMessage(match.tracked ? 'Rencontre retirée du suivi.' : `Rencontre ajoutée au suivi.${warnings}`)
      await loadMatches()
      await loadDashboard()
    }
    setIsBusy(false)
  }

  async function saveSettings(event) {
    event.preventDefault()
    setIsBusy(true)
    try {
      const values = Object.fromEntries(settings.map((setting) => {
        const draft = settingsDraft[setting.key]
        if (setting.type === 'boolean') return [setting.key, draft === true]
        if (draft === '') return [setting.key, null]
        if (setting.type === 'integer' || setting.type === 'decimal') return [setting.key, Number(draft)]
        if (setting.type === 'json') return [setting.key, JSON.parse(draft)]
        return [setting.key, draft]
      }))
      const result = await adminRequest('/admin/api/settings', 'PATCH', { settings: values })
      if (result) {
        setActionMessage('Paramètres enregistrés.')
        await loadSettings()
      }
    } catch (error) {
      setApiError(error.message)
    } finally {
      setIsBusy(false)
    }
  }

  async function resetSettings() {
    setIsBusy(true)
    const result = await adminRequest('/admin/api/settings/reset', 'POST')
    if (result) {
      setActionMessage('Paramètres réinitialisés.')
      await loadSettings()
    }
    setIsBusy(false)
  }

  async function saveRuleProfile(event) {
    event.preventDefault()
    setIsBusy(true)
    const methodWeights = Object.fromEntries(Object.entries(profileDraft.methodWeights)
      .filter(([, weight]) => weight !== '' && weight !== null)
      .map(([rule, weight]) => [rule, Number(weight)]))
    const body = {
      active_rules: profileDraft.activeRules,
      method_weights: methodWeights,
      validation_threshold: profileDraft.validationThreshold === '' ? null : Number(profileDraft.validationThreshold),
    }
    const result = profileDraft.id
      ? await adminRequest(`/admin/api/rule-profiles/${profileDraft.id}`, 'PUT', body)
      : await adminRequest('/admin/api/rule-profile', 'PUT', body)
    if (result) {
      setActionMessage('Profil de règles sauvegardé.')
      await loadRuleProfile(profileDraft.id)
    }
    setIsBusy(false)
  }

  async function createRuleProfile() {
    if (newProfileName.trim() === '') return
    setIsBusy(true)
    const result = await adminRequest('/admin/api/rule-profiles', 'POST', { name: newProfileName.trim() })
    if (result) {
      setNewProfileName('')
      setActionMessage(`Profil « ${result.created.name} » créé. Les règles par défaut sont cochées ; les poids restent vides tant qu’ils ne sont pas confirmés.`)
      await loadRuleProfile(result.created.id)
    }
    setIsBusy(false)
  }

  async function activateRuleProfile() {
    if (!profileDraft.id) return
    setIsBusy(true)
    const result = await adminRequest(`/admin/api/rule-profiles/${profileDraft.id}/activate`, 'POST', {})
    if (result) {
      setActionMessage('Profil activé : il sera utilisé au prochain passage du scan.')
      await loadRuleProfile(profileDraft.id)
    }
    setIsBusy(false)
  }

  async function testCombination() {
    setCombinationError('')
    setCombinationResult(null)
    try {
      const payload = { ...createRuleTestPayload(testFields), rule_profile_id: profileDraft.id }
      setCombinationResult(await requestAdminApi('/admin/rule-test', csrfToken, { method: 'POST', body: payload }))
    } catch (error) {
      setCombinationError(error.message)
    }
  }

  async function loadUpcoming() {
    setUpcomingError('')
    try {
      setUpcomingData(await requestAdminApi('/admin/api/matches/upcoming', csrfToken))
    } catch (error) {
      setUpcomingError(error.message)
    }
  }

  async function toggleSchedule(match) {
    setIsBusy(true)
    const result = match.scheduled
      ? await adminRequest(`/admin/api/matches/${match.trackedId}`, 'DELETE')
      : await adminRequest('/admin/api/matches/scheduled', 'POST', { provider_match_id: match.providerMatchId })
    if (result) {
      setActionMessage(match.scheduled ? 'Suivi planifié annulé.' : `Suivi planifié : ${match.homeTeam} – ${match.awayTeam} démarrera dès le coup d’envoi.`)
      await loadUpcoming()
    }
    setIsBusy(false)
  }

  async function changeScanMode(changes, message) {
    setIsBusy(true)
    const result = await adminRequest('/admin/api/settings', 'PATCH', { settings: changes })
    if (result) {
      await loadSettings()
      await loadDashboard()
      setActionMessage(message)
    }
    setIsBusy(false)
  }

  async function runNotificationTest() {
    setIsBusy(true)
    setNotificationTest(null)
    try {
      const result = await requestAdminApi('/admin/notifications/test', csrfToken, { method: 'POST', body: {} })
      setNotificationTest({ status: result.fallbackUsed || result.simulation ? 'warning' : 'success', text: result.message })
    } catch (error) {
      setNotificationTest({ status: 'error', text: error.message })
    } finally {
      setIsBusy(false)
    }
  }

  async function updateOption(optionId, changes) {
    setIsBusy(true)
    const result = await adminRequest(`/admin/api/alert-options/${optionId}`, 'PATCH', changes)
    if (result) {
      await loadJournal()
      await loadStatistics()
    }
    setIsBusy(false)
  }

  // Couverture (document v2) : décision Joué / Ignoré, comme les options. PronoFoot ne mise rien.
  async function decideCoverage(coverageId, decision) {
    setIsBusy(true)
    const result = await adminRequest(`/admin/api/coverages/${coverageId}`, 'PATCH', { decision })
    if (result) {
      if (activePage === 'journal') await loadJournal()
      else await loadDashboard()
    }
    setIsBusy(false)
  }

  async function updateOutcome(logId, outcome) {
    const result = await adminRequest(`/admin/api/journal/${logId}/outcome`, 'PATCH', { outcome: outcome || null })
    if (result) {
      await loadJournal()
      await loadStatistics()
    }
  }

  const simulation = dashboard?.simulation || matchesData?.simulation
  const trackedMatches = dashboard?.trackedMatches ?? []
  const activeAlerts = dashboard?.activeAlerts ?? []

  useEffect(() => {
    let active = true
    requestAdminApi('/admin/api/settings', csrfToken)
      .then((result) => {
        if (!active) return
        setSettings(result.settings)
        setSettingsDraft(Object.fromEntries(result.settings.map((setting) => [
          setting.key,
          setting.type === 'json' && setting.value !== null ? JSON.stringify(setting.value, null, 2) : setting.value ?? '',
        ])))
      })
      .catch(() => {})

    return () => { active = false }
  }, [csrfToken])

  const settingValue = (key) => settings.find((setting) => setting.key === key)?.value ?? null
  const minimumVitality = typeof settingValue('rules.minimum_vitality') === 'number' ? settingValue('rules.minimum_vitality') : 41
  const hotInterval = settingValue('scan.hot_interval_seconds')
  const calmInterval = settingValue('scan.calm_interval_seconds')
  const expirationMinutes = settingValue('alerts.expiration_minutes')
  const ruleTitles = Object.fromEntries(ruleDescriptions.map((rule) => [rule.id, rule.title]))
  const parsedAlerts = activeAlerts.map((alert) => ({ alert, matchName: alert.match, parsed: parseAlertMessage(alert.message) }))
  const competitionOf = (matchName) => trackedMatches.find((match) => `${match.homeTeam} - ${match.awayTeam}` === matchName)?.competition ?? null
  const criticalCount = parsedAlerts.filter((item) => item.parsed?.level === 'critical').length
  const competitionCount = new Set(trackedMatches.map((match) => match.competition).filter(Boolean)).size
  const quota = quotaSummary(dashboard?.providerStatus)
  const oddsDriver = dashboard?.providerStatus?.odds?.driver
  const alertChannels = [...new Set(activeAlerts.map((alert) => alert.channel).filter(Boolean))]
  const lastPassAt = dashboard?.scan?.lastPassAt
  const scanActive = dashboard?.scan?.active === true
  const scanMode = dashboard?.scanMode ?? null
  const scanStateLabel = scanModeLabel(scanMode)
  const allowWithoutStatistics = settingValue('scan.allow_tracking_without_statistics') !== false
  const scanModeControl = <ScanModeControl scanMode={scanMode} label={scanStateLabel} busy={isBusy} onMode={(mode) => void changeScanMode({ 'scan.auto_mode': mode === 'auto' }, mode === 'auto' ? 'Mode de scan : automatique. Pris en compte au prochain tour.' : 'Mode de scan : manuel. Pris en compte au prochain tour.')} onPause={(paused) => void changeScanMode({ 'scan.paused': paused }, paused ? 'Scan en pause : aucun appel API à partir du prochain tour.' : 'Scan repris au prochain tour.')} />
  const autoLeagueIds = Array.isArray(settingValue('scan.auto_league_ids')) ? settingValue('scan.auto_league_ids') : null
  const alertMatchNames = activeAlerts.map((alert) => alert.match).filter(Boolean)
  const trackedLeagueIds = autoLeagueIds ?? DEFAULT_TRACKED_LEAGUE_IDS
  const leagueChips = leagueFilters(trackedLeagueIds)
  const leagueCounts = leagueFilterCounts(matchesData?.matches ?? [], leagueChips)
  const shownLeague = effectiveLeagueFilter(leagueFilter, leagueChosen, leagueCounts)
  const autoOpenedOthers = shownLeague !== leagueFilter
  const activeLeague = leagueChips.find((chip) => chip.key === shownLeague) ?? leagueChips[0]
  const matchesView = availableMatchesView(matchesData?.matches ?? [], { leagueIds: trackedLeagueIds, league: activeLeague.key, query: matchSearch, alertMatchNames })
  const upcomingView = upcomingMatchesView(upcomingData?.matches ?? [], { leagueIds: trackedLeagueIds, league: activeLeague.key, query: matchSearch })
  const visibleUpcoming = upcomingView.slice(0, visibleUpcomingCount)
  const scheduleButton = (match) => (match.scheduled
    ? <button className="button button-compact button-ghost" type="button" disabled={isBusy} onClick={() => void toggleSchedule(match)}>Annuler</button>
    : <button className="button button-compact button-secondary" type="button" disabled={isBusy} onClick={() => void toggleSchedule(match)}>Suivre dès le coup d’envoi</button>)
  const visibleMatchRows = matchesView.slice(0, visibleMatchCount).map((match) => ({
    match,
    reason: unavailableReason(match, matchesData?.quotaRemaining, allowWithoutStatistics),
    alerted: alertMatchNames.includes(`${match.homeTeam} - ${match.awayTeam}`),
    statisticsNote: match.statisticsCoverage === null
      ? 'Couverture des statistiques non confirmée par le fournisseur.'
      : match.statisticsCoverageFallback
        ? `Couverture lue sur la saison courante (${match.statisticsCoverageSeason ?? 'année inconnue'}).`
        : undefined,
  }))
  const matchAction = ({ match, reason }, withTooltip) => (match.tracked
    ? <button className="button button-compact button-ghost" type="button" disabled={isBusy} onClick={() => void toggleMatch(match)}>Retirer</button>
    : reason
      ? <button className="button button-compact button-unavailable" type="button" aria-disabled="true" data-tooltip={withTooltip ? reason : undefined} onClick={(event) => event.preventDefault()}>Indisponible<span className="visually-hidden"> : {reason}</span></button>
      : <button className="button button-compact button-primary" type="button" disabled={isBusy} onClick={() => void toggleMatch(match)}>Suivre</button>)

  const pages = {
    overview: {
      title: 'Tableau de bord',
      description: ['Vue d’ensemble du détecteur', dashboard ? (simulation ? 'Mode simulation' : 'Mode réel') : null, oddsDriver ? (providerLabels[oddsDriver] ?? oddsDriver) : null].filter(Boolean).join(' · '),
      action: <><button className="button button-ghost" type="button" onClick={() => void loadDashboard()}><Icon name="refresh" size={16} />Actualiser</button><button className="button button-secondary" type="button" onClick={() => selectPage('matches')}>Scan ciblé</button></>,
    },
    matches: { title: 'Matchs suivis', description: 'Choisissez les rencontres à surveiller selon le flux disponible.', action: <span className="count-badge"><span className="num">{trackedMatches.length}</span> suivis</span> },
    rules: { title: 'Moteur de règles', description: 'Activez uniquement les règles documentées et configurez les poids validés.', action: <Pill tone="watch" dot={false}>{ruleProfile?.profile?.name ?? 'Profil à configurer'}</Pill> },
    tester: { title: 'Testeur manuel', description: 'Évalue un jeu de cotes fourni, sans envoyer de signal ni placer de pari.', action: <Pill tone="watch" dot={false}>Simulation uniquement</Pill> },
    journal: { title: 'Journal des décisions', description: 'Évaluations, décisions, filtres et résultats associés.' },
    statistics: { title: 'Statistiques', description: 'Indicateurs calculés à partir des alertes et résultats enregistrés.' },
    settings: { title: 'Paramètres', description: 'Modifiez les paramètres enregistrés et consultez leur historique.', action: <button className="button button-secondary" type="button" onClick={() => void runNotificationTest()} disabled={isBusy}>Envoyer un message de test</button> },
  }
  const page = pages[activePage] ?? pages.overview

  return (
    <div className="admin-shell">
      <header className="mobile-bar">
        <button ref={burgerRef} className="burger" type="button" aria-label="Ouvrir le menu" aria-expanded={mobileMenuOpen} aria-controls="admin-sidebar" onClick={() => setMobileMenuOpen(true)}><Icon name="menu" size={22} /></button>
        <Brand />
        <span className="avatar avatar-small" title={adminName} aria-label={`Connecté : ${adminName}`} role="img">{initials(adminName)}</span>
      </header>
      {mobileMenuOpen && <div className="drawer-backdrop" aria-hidden="true" onClick={() => setMobileMenuOpen(false)} />}
      <aside id="admin-sidebar" className={`sidebar ${mobileMenuOpen ? 'sidebar-open' : ''}`} aria-label="Menu principal">
        <div className="sidebar-top">
          <Brand />
          <button ref={drawerCloseRef} className="drawer-close" type="button" aria-label="Fermer le menu" onClick={() => setMobileMenuOpen(false)}><Icon name="close" size={20} /></button>
        </div>
        <nav id="main-navigation" className="navigation" aria-label="Navigation principale">
          {navigation.map((item) => (
            <button className={`nav-item ${activePage === item.id ? 'nav-item-active' : ''}`} aria-current={activePage === item.id ? 'page' : undefined} key={item.id} onClick={() => selectPage(item.id)} type="button">
              <Icon name={item.icon} size={18} /><span>{item.label}</span>
              {item.id === 'matches' && trackedMatches.length > 0 && <span className="nav-count num">{trackedMatches.length}</span>}
            </button>
          ))}
        </nav>
        <div className="sidebar-spacer" />
        <div className={`scan-card ${scanActive ? 'scan-card-active' : ''}`} role="status">
          <p className="scan-card-state"><span className="scan-dot" aria-hidden="true" />{dashboard ? (scanMode?.paused ? scanStateLabel : `${scanStateLabel} · ${scanActive ? 'en cours' : 'à l’arrêt'}`) : 'État du scan…'}</p>
          <p className="num scan-card-time">Dernier relevé {elapsedLabel(lastPassAt, now)}</p>
        </div>
        <div className="drawer-account">
          <div className="drawer-account-name"><span className="avatar" aria-hidden="true">{initials(adminName)}</span><span><strong>{adminName}</strong><small>Administrateur</small></span></div>
          <button className="button button-ghost drawer-logout" type="button" onClick={logout}><Icon name="logout" size={16} />Se déconnecter</button>
        </div>
      </aside>

      <main className="main-area">
        <div className="content">
          <header className="page-header">
            <div className="page-title">
              <h1>{page.title}</h1>
              <p>{page.description}</p>
            </div>
            <div className="page-actions">
              {page.action}
              <span className="avatar" title={adminName} aria-label={`Connecté : ${adminName}`} role="img">{initials(adminName)}</span>
              <button className="button button-ghost logout-button" type="button" onClick={logout}><Icon name="logout" size={16} /><span>Se déconnecter</span></button>
            </div>
          </header>
          {logoutError && <p className="message message-error" role="alert">{logoutError}</p>}
          {simulation && <div className="message message-warning" role="status"><Icon name="shield" size={18} /><span><strong>Mode simulation :</strong> les données affichées proviennent d’au moins un pilote fictif.</span></div>}
          {apiError && <div className="message message-error" role="alert">{apiError}</div>}
          {actionMessage && <div className="message message-success" role="status">{actionMessage}</div>}

          {activePage === 'overview' && (
            <>
              {dashboard?.quotaMode === 'exhausted' && <div className="message message-critical" role="alert"><Icon name="shield" size={18} /><strong>Quota épuisé. Le live est arrêté. Rechargez le quota.</strong></div>}
              {dashboard?.quotaMode === 'economy' && <div className="message message-warning" role="status"><Icon name="shield" size={18} /><span><strong>Mode économie du quota :</strong> seuls les matchs chauds sont scannés ; les matchs calmes attendent le retour du quota.</span></div>}

              <div className="metrics-grid">
                <MetricCard label="Matchs suivis" value={trackedMatches.length} unit="suivis" caption={competitionCount ? `${plural(competitionCount, 'championnat')} couvert${competitionCount > 1 ? 's' : ''}` : 'Aucun championnat en cours'} />
                <MetricCard label="Alertes actives" value={activeAlerts.length} tone={activeAlerts.length ? 'accent' : undefined} unit={criticalCount ? `${criticalCount} critique${criticalCount > 1 ? 's' : ''}` : null} caption={alertChannels.length ? `Envoyées sur ${alertChannels.map((channel) => channel === 'telegram' ? 'Telegram' : channel === 'log' ? 'le journal' : channel).join(', ')}` : 'Aucune alerte en cours'} />
                <MetricCard label="Quota API restant" value={quota.remaining === null ? '—' : quota.remaining.toLocaleString('fr-FR')} unit={quota.limit ? `/ ${quota.limit.toLocaleString('fr-FR')}` : null} caption={quota.percent === null ? (dashboard?.providerStatus?.odds?.message ?? 'Pas encore interrogé') : `${quota.percent} % disponible`} />
                <MetricCard label="Fréquence de scan" value={hotInterval ?? '—'} unit={hotInterval ? 'secondes' : null} caption={hotInterval ? `Matchs chauds${calmInterval ? ` · calmes : ${calmInterval} s` : ''}` : 'Paramètre non chargé'} />
              </div>

              <Section title="Alertes actives" aside={expirationMinutes ? `Expirent après ${expirationMinutes} min` : null}>
                {parsedAlerts.length ? <div className="alerts-grid">{alertCards(activeAlerts).map(({ key, alert, parsed, rules, strong }) => <AlertCard key={key} alert={alert} parsed={parsed} boxes={alertOptionBoxes(alert)} rules={rules} strong={strong} coverage={coverageView(alert.coverage)} busy={isBusy} onCoverageDecision={(id, decision) => void decideCoverage(id, decision)} competition={competitionOf(alert.match)} ruleTitle={(parsed?.rule ?? alert.rule) ? `${ruleTitles[parsed?.rule ?? alert.rule] ?? 'Règle'} (${parsed?.rule ?? alert.rule})` : null} countdown={formatCountdown(alert.expiresAt, now)} />)}</div> : <div className="panel"><EmptyState icon="bell" title="Aucune alerte active" message="Les signaux restent soumis aux règles et aux paramètres confirmés." /></div>}
              </Section>

              {dashboard?.pendingCoverages?.length > 0 && <Section title="Couvertures proposées" aside="Mi-temps 0-0 et fin de match (scores exacts). Montants réservés à l’admin ; rien n’est misé par PronoFoot.">
                <div className="alerts-grid">{dashboard.pendingCoverages.map((coverage) => <article key={coverage.id} className="alert-card alert-card-other"><h3>{coverage.match ?? 'Rencontre'}</h3><CoverageBlock view={coverageView(coverage)} decision={coverage.decision} busy={isBusy} onDecision={(decision) => void decideCoverage(coverage.id, decision)} /></article>)}</div>
              </Section>}

              <Section title="Matchs suivis" action={<button className="button button-ghost" type="button" onClick={() => selectPage('matches')}>Gérer les matchs <Icon name="arrow" size={16} /></button>}>
                <div className="panel panel-flush">
                  {trackedMatches.length ? <><div className="table-scroll hide-on-phone"><table className="data-table"><thead><tr><th scope="col">Ligue</th><th scope="col">Match</th><th scope="col">Min.</th><th scope="col">Score</th><th scope="col">Vitalité</th><th scope="col">Décision</th></tr></thead><tbody>{trackedMatches.map((match) => {
                    const decision = trackedMatchDecision(match, parsedAlerts, minimumVitality)
                    return <tr key={match.id}><td className="cell-muted">{match.competition ?? '—'}</td><td><strong>{match.homeTeam} – {match.awayTeam}</strong><small>{match.statisticsAvailable === false ? 'Sans stats · ' : ''}{match.trackingMode === 'auto' ? 'Suivi automatique · ' : ''}relevé {elapsedLabel(match.capturedAt, now)}</small></td><td className="num">{match.minute === null || match.minute === undefined ? '—' : `${match.minute}'`}</td><td className="num">{match.homeScore ?? '—'}-{match.awayScore ?? '—'}</td><td><VitalityBar value={match.vitality} minimum={minimumVitality} /></td><td><Pill tone={decision.tone}>{decision.label}</Pill></td></tr>
                  })}</tbody></table></div>
                  <ul className="match-cards show-on-phone">{trackedMatches.map((match) => {
                    const decision = trackedMatchDecision(match, parsedAlerts, minimumVitality)
                    return <li key={match.id} className="match-card">
                      <div className="match-card-top"><strong>{match.homeTeam} – {match.awayTeam}</strong><span className="num match-card-score">{match.homeScore ?? '—'}-{match.awayScore ?? '—'}</span></div>
                      <div className="match-card-meta"><span>{match.competition ?? 'Compétition inconnue'}</span><span className="num">{match.minute === null || match.minute === undefined ? '—' : `${match.minute}'`}</span></div>
                      <div className="match-card-pills"><Pill tone={decision.tone}>{decision.label}</Pill></div>
                      <div className="match-card-vitality"><span>Vitalité</span><VitalityBar value={match.vitality} minimum={minimumVitality} /></div>
                      <p className="match-card-reason">{match.statisticsAvailable === false ? 'Sans stats · ' : ''}{match.trackingMode === 'auto' ? 'Suivi automatique · ' : ''}relevé {elapsedLabel(match.capturedAt, now)}</p>
                    </li>
                  })}</ul></> : <EmptyState icon="target" title="Aucun match suivi" message="Ajoutez une rencontre avec le Scan ciblé, ou attendez un match des championnats suivis automatiquement." />}
                </div>
              </Section>

              <Section title="Fournisseurs">
                <div className="provider-grid">{[['football', 'Données des matchs'], ['odds', 'Cotes']].map(([provider, label]) => <article className="panel provider-card" key={provider}><h3>{label}</h3><p><span className="num">{dashboard?.quotas?.[provider] === null || dashboard?.quotas?.[provider] === undefined ? '—' : Number(dashboard.quotas[provider]).toLocaleString('fr-FR')}</span> requêtes restantes</p><small>{dashboard?.providerStatus?.[provider]?.message ?? 'Pas encore interrogé'}</small></article>)}</div>
              </Section>
            </>
          )}

          {activePage === 'matches' && (
            <>
              {scanModeControl}
              <div className="message message-neutral"><Icon name="clock" size={18} /><span><strong>{matchesData?.message ?? 'Le flux sera consulté à l’ouverture de cette page.'}</strong> Quota restant : <span className="num">{matchesData?.quotaRemaining ?? 'inconnu'}</span>. Aucun match ne peut être suivi si le fournisseur indique un quota nul.</span></div>
              <Section title="Rencontres disponibles" aside={simulation ? 'Données fictives (voir le bandeau).' : 'Flux du fournisseur, actualisé à l’ouverture de la page.'} action={<button className="button button-ghost" type="button" onClick={() => void loadMatches()}><Icon name="refresh" size={16} />Actualiser</button>}>
                <div className="panel panel-flush">
                  <div className="matches-toolbar">
                    <label className="field matches-search">Rechercher une équipe ou une compétition<input type="search" value={matchSearch} onChange={(event) => { setMatchSearch(event.target.value); setVisibleMatchCount(MATCHES_PAGE_SIZE) }} placeholder="Ex. Arsenal, Ligue 1…" /></label>
                    <p className="matches-count">{matchesData?.matches ? <><span className="num">{matchesView.length}</span> rencontre{matchesView.length > 1 ? 's' : ''} sur <span className="num">{matchesData.matches.length}</span>{` · ${activeLeague.key === 'tous' ? `${plural(trackedLeagueIds.length, 'championnat')} suivi${trackedLeagueIds.length > 1 ? 's' : ''}` : activeLeague.key === 'autres' ? 'autres championnats' : activeLeague.label}`}{autoOpenedOthers ? ' · aucun match en direct dans les championnats suivis, « Autres » ouvert automatiquement' : ''}</> : 'Flux non chargé'}</p>
                    <div className="league-filter" role="group" aria-label="Filtrer par championnat">
                      {leagueChips.map((chip) => <button key={chip.key} type="button" className={`league-chip ${leagueCounts[chip.key] === 0 ? 'league-chip-empty' : ''}`} aria-pressed={activeLeague.key === chip.key} onClick={() => chooseLeague(chip.key)}>{chip.label}<span className="num league-chip-count" aria-label={`${leagueCounts[chip.key]} match${leagueCounts[chip.key] > 1 ? 's' : ''} en direct`}>{leagueCounts[chip.key]}</span></button>)}
                    </div>
                  </div>
                  {matchesView.length ? <><div className="table-scroll table-scroll-sticky hide-on-phone"><table className="data-table data-table-matches"><thead><tr><th scope="col">Rencontre</th><th scope="col">Compétition</th><th scope="col">État</th><th scope="col">Score</th><th scope="col">Cotes score exact</th><th scope="col">Statistiques</th><th scope="col" className="col-tracking">Suivi</th><th scope="col">Action</th></tr></thead><tbody>{visibleMatchRows.map((row) => {
                    const { match, alerted, statisticsNote } = row
                    return <tr key={match.providerMatchId} className={match.tracked || alerted ? 'row-highlight' : undefined}><td><strong>{match.homeTeam} – {match.awayTeam}</strong><small>{match.tracked ? <span className="tracked-note">Suivi · </span> : null}{alerted ? 'Alerte active · ' : ''}{match.kickoffAt ? `Début ${formatTime(match.kickoffAt)}` : 'Horaire non disponible'}</small></td><td className="cell-muted cell-ellipsis" title={match.competition ?? undefined}>{match.competition ?? '—'}</td><td className="num cell-nowrap">{matchStatusLabel(match.status, match.minute)}</td><td className="num cell-nowrap">{match.homeScore ?? '—'}-{match.awayScore ?? '—'}</td><td>{match.exactScoreMarketAvailable ? <Pill tone="alert">Disponible</Pill> : <Pill tone="dead">Non disponible</Pill>}</td><td><span title={statisticsNote}>{match.statisticsCoverage === null ? <Pill tone="watch">Non confirmées</Pill> : match.statisticsCoverage ? <Pill tone="alert">{match.statisticsCoverageFallback ? 'Disponible*' : 'Disponible'}</Pill> : allowWithoutStatistics && match.exactScoreMarketAvailable ? <Pill tone="high">Sans stats</Pill> : <Pill tone="dead">Non disponible</Pill>}</span></td><td className="col-tracking">{match.tracked ? <Pill tone="alert">Suivi</Pill> : <Pill tone="watch">Non suivi</Pill>}</td><td className="cell-action">{matchAction(row, true)}</td></tr>
                  })}</tbody></table></div>
                  <ul className="match-cards show-on-phone">{visibleMatchRows.map((row) => {
                    const { match, alerted, reason } = row
                    return <li key={match.providerMatchId} className={`match-card ${match.tracked || alerted ? 'match-card-highlight' : ''}`}>
                      <div className="match-card-top"><strong>{match.homeTeam} – {match.awayTeam}</strong><span className="num match-card-score">{match.homeScore ?? '—'}-{match.awayScore ?? '—'}</span></div>
                      <div className="match-card-meta"><span>{match.competition ?? 'Compétition inconnue'}</span><span className="num">{matchStatusLabel(match.status, match.minute)}</span></div>
                      <div className="match-card-pills">{match.tracked && <Pill tone="alert">Suivi</Pill>}{alerted && <Pill tone="high">Alerte active</Pill>}{match.exactScoreMarketAvailable ? <Pill tone="alert">Cotes disponibles</Pill> : <Pill tone="dead">Cotes non disponibles</Pill>}{match.statisticsCoverage === null ? <Pill tone="watch">Stats non confirmées</Pill> : match.statisticsCoverage ? <Pill tone="alert">{match.statisticsCoverageFallback ? 'Stats disponibles*' : 'Stats disponibles'}</Pill> : allowWithoutStatistics && match.exactScoreMarketAvailable ? <Pill tone="high">Sans stats</Pill> : <Pill tone="dead">Stats non disponibles</Pill>}</div>
                      {reason && <p className="match-card-reason">{reason}</p>}
                      <div className="match-card-foot"><small>{match.kickoffAt ? `Début ${formatTime(match.kickoffAt)}` : 'Horaire non disponible'}</small>{matchAction(row, false)}</div>
                    </li>
                  })}</ul></> : <EmptyState icon="search" title={matchesData?.matches?.length ? 'Aucune rencontre pour ce filtre' : 'Aucune rencontre disponible'} message={matchesData?.matches?.length ? 'Modifiez la recherche ou choisissez un autre championnat (« Autres » regroupe les compétitions non suivies).' : 'Le fournisseur n’a retourné aucun match pour le moment.'} />}
                  {matchesView.length > visibleMatchCount && <div className="table-more"><button className="button button-ghost" type="button" onClick={() => setVisibleMatchCount((count) => count + MATCHES_PAGE_SIZE)}>Afficher plus <span className="num">({matchesView.length - visibleMatchCount} restante{matchesView.length - visibleMatchCount > 1 ? 's' : ''})</span></button></div>}
                  {matchesView.some((match) => match.statisticsCoverageFallback) && <p className="table-footnote">* Couverture des statistiques lue sur la saison courante.</p>}
                </div>
              </Section>
              <Section title="Matchs à venir aujourd’hui" aside={upcomingData?.cachedAt ? `Liste du jour lue à ${formatTime(upcomingData.cachedAt)}, actualisée au plus toutes les 15 minutes. Pas de cotes ni de statistiques avant le coup d’envoi.` : 'Liste du jour, actualisée au plus toutes les 15 minutes.'}>
                <div className="panel panel-flush">
                  {upcomingError && <p className="message message-error" role="alert">{upcomingError}</p>}
                  {visibleUpcoming.length ? <><div className="table-scroll hide-on-phone"><table className="data-table data-table-matches"><thead><tr><th scope="col">Heure</th><th scope="col">Compétition</th><th scope="col">Rencontre</th><th scope="col">Suivi</th><th scope="col">Action</th></tr></thead><tbody>{visibleUpcoming.map((match) => (
                    <tr key={match.providerMatchId} className={match.scheduled ? 'row-highlight' : undefined}><td className="num cell-nowrap">{match.kickoffAt ? formatTime(match.kickoffAt) : '—'}</td><td className="cell-muted cell-ellipsis" title={match.competition ?? undefined}>{match.competition ?? '—'}</td><td><strong>{match.homeTeam} – {match.awayTeam}</strong></td><td>{match.scheduled ? <Pill tone="alert">Planifié</Pill> : <Pill tone="watch">Non planifié</Pill>}</td><td className="cell-action">{scheduleButton(match)}</td></tr>
                  ))}</tbody></table></div>
                  <ul className="match-cards show-on-phone">{visibleUpcoming.map((match) => (
                    <li key={match.providerMatchId} className={`match-card ${match.scheduled ? 'match-card-highlight' : ''}`}>
                      <div className="match-card-top"><strong>{match.homeTeam} – {match.awayTeam}</strong><span className="num match-card-score">{match.kickoffAt ? formatTime(match.kickoffAt) : '—'}</span></div>
                      <div className="match-card-meta"><span>{match.competition ?? 'Compétition inconnue'}</span>{match.scheduled && <Pill tone="alert">Planifié</Pill>}</div>
                      <div className="match-card-foot"><small>Coup d’envoi {match.kickoffAt ? formatTime(match.kickoffAt) : 'non précisé'}</small>{scheduleButton(match)}</div>
                    </li>
                  ))}</ul></> : <EmptyState icon="clock" title={upcomingData ? 'Aucun match à venir pour ce filtre' : 'Liste du jour non chargée'} message={upcomingData ? 'Choisissez un autre championnat ou modifiez la recherche.' : 'Elle se charge à l’ouverture de la page.'} />}
                  {upcomingView.length > visibleUpcomingCount && <div className="table-more"><button className="button button-ghost" type="button" onClick={() => setVisibleUpcomingCount((count) => count + MATCHES_PAGE_SIZE)}>Afficher plus <span className="num">({upcomingView.length - visibleUpcomingCount} restants)</span></button></div>}
                </div>
              </Section>
              <Section title="Fiches des matchs suivis" aside="Statistiques brutes du dernier relevé, par équipe. Elles ne sont pas converties en vitalité.">
                {trackedMatches.length ? <div className="sheets-grid">{trackedMatches.map((match) => {
                  const rows = teamStatisticsRows(match.teamStatistics)
                  return <article className="panel match-sheet" key={match.id}>
                    <div className="match-sheet-top"><div><h3>{match.homeTeam} – {match.awayTeam}</h3><p className="cell-muted">{match.competition ?? 'Compétition inconnue'}</p></div><span className="num match-sheet-score">{match.homeScore ?? '—'}-{match.awayScore ?? '—'}{match.minute === null || match.minute === undefined ? '' : ` · ${match.minute}'`}</span></div>
                    {rows.length ? <div className="table-scroll"><table className="data-table data-table-compact"><thead><tr><th scope="col">Statistique</th><th scope="col">{match.homeTeam}</th><th scope="col">{match.awayTeam}</th></tr></thead><tbody>{rows.map((row) => <tr key={row.key}><td className="cell-muted">{row.label}</td><td className="num">{row.home}</td><td className="num">{row.away}</td></tr>)}</tbody></table></div> : <p className="field-help">Statistiques par équipe non disponibles.</p>}
                    <div className="match-sheet-vitality"><span>Vitalité</span>{match.vitality === null || match.vitality === undefined ? <strong>Non calculable : une statistique manque</strong> : <VitalityBar value={match.vitality} minimum={minimumVitality} />}</div>
                    <p className="field-help">Statistiques relevées : {match.statisticsCapturedAt ? formatDate(match.statisticsCapturedAt) : 'non disponible'}</p>
                  </article>
                })}</div> : <div className="panel"><EmptyState icon="target" title="Aucun match suivi" message="Suivez une rencontre pour afficher sa fiche." /></div>}
              </Section>
            </>
          )}

          {activePage === 'rules' && (
            <>
              {ruleProfile?.profile && (ruleProfile.profile.activeRules ?? []).length === 0 && <div className="message message-critical" role="alert"><Icon name="shield" size={18} /><span><strong>Le profil actif « {ruleProfile.profile.name} » n’a aucune règle cochée.</strong> Aucune alerte de règle ne peut être produite (ni mi-temps, ni écart, ni forte baisse). Cochez les règles voulues ci-dessous puis sauvegardez le profil.</span></div>}
              <div className="message message-warning"><Icon name="shield" size={18} /><span><strong>Les règles non définies ne déclenchent jamais de signal.</strong> Le score de confiance est calculé automatiquement (formules V12) avec les poids du profil ; il ne bloque aucune alerte tant que l’étape « convergence » est désactivée dans Paramètres.</span></div>
              <Section title="Règles Phase 1" aside={`${ruleDescriptions.length} règles documentées · activation limitée aux règles disponibles dans le moteur.`}>
                <div className="panel panel-flush rule-table">{ruleDescriptions.map((rule) => <article className="rule-row" key={rule.id}><span className="rule-id num">{rule.id}</span><div className="rule-info"><strong>{rule.title}</strong><p>{rule.detail}</p></div><Pill tone={rule.status === 'Disponible' ? 'alert' : rule.status === 'Partiel' ? 'high' : 'dead'}>{rule.status}</Pill></article>)}</div>
              </Section>
              <Section title="Profils de règles" aside={`Profil actif : ${ruleProfile?.profile?.name ?? 'aucun'}. Les poids laissés vides ne sont pas ajoutés au profil.`}>
                <form className="panel form-stack" onSubmit={saveRuleProfile}>
                  <div className="field-grid"><label className="field">Profil<select value={profileDraft.id ?? ''} onChange={(event) => setProfileDraft(profileToDraft(ruleProfile?.profiles?.find((profile) => profile.id === Number(event.target.value))))}>{(ruleProfile?.profiles ?? []).map((profile) => <option key={profile.id} value={profile.id}>{profile.name}{profile.isActive ? ' (actif)' : ''}</option>)}</select></label><label className="field">Nouveau profil<input type="text" maxLength="120" value={newProfileName} onChange={(event) => setNewProfileName(event.target.value)} placeholder="Nom du profil" /></label></div>
                  <div className="form-actions"><button className="button button-ghost" type="button" disabled={isBusy || newProfileName.trim() === ''} onClick={() => void createRuleProfile()}>+ Créer un nouveau profil</button><button className="button button-ghost" type="button" disabled={isBusy || !profileDraft.id || ruleProfile?.profile?.id === profileDraft.id} onClick={() => void activateRuleProfile()}>Activer ce profil</button></div>
                  <fieldset className="fieldset"><legend>1. Sélection des méthodes à combiner</legend><div className="check-grid">{(ruleProfile?.availableRules ?? []).map((rule) => <label className="check-row" key={rule}><input type="checkbox" checked={profileDraft.activeRules.includes(rule)} onChange={(event) => setProfileDraft((previous) => ({ ...previous, activeRules: event.target.checked ? [...previous.activeRules, rule] : previous.activeRules.filter((item) => item !== rule) }))} /><span className="num">{rule}</span></label>)}</div></fieldset>
                  <fieldset className="fieldset"><legend>2. Pondération (poids de chaque méthode dans le score de confiance)</legend><div className="field-grid">{(ruleProfile?.availableRules ?? []).map((rule) => <label className="field" key={rule}>Poids — {rule}<input className="num" min="0" step="0.01" type="number" value={profileDraft.methodWeights[rule] ?? ''} onChange={(event) => setProfileDraft((previous) => ({ ...previous, methodWeights: { ...previous.methodWeights, [rule]: event.target.value } }))} placeholder="À confirmer" /></label>)}</div></fieldset>
                  <label className="field">3. Seuil de validation : score de confiance supérieur à (%)<input className="num" min="0" max="100" step="0.1" type="number" value={profileDraft.validationThreshold ?? ''} onChange={(event) => setProfileDraft((previous) => ({ ...previous, validationThreshold: event.target.value }))} placeholder="75 (valeur du PRD par défaut)" /><span className="field-help">Appliqué seulement si l’étape « convergence » est activée dans Paramètres (désactivée par défaut).</span></label>
                  <p className="field-help">Test de la combinaison : le profil sauvegardé est appliqué à la situation du Testeur manuel. Les scores des règles sont calculés automatiquement (formules V12), comme pendant le scan.</p>
                  <div className="form-actions"><button className="button button-ghost" type="button" disabled={isBusy || !profileDraft.id} onClick={() => void testCombination()}>Tester la combinaison</button><button className="button button-primary" type="submit" disabled={isBusy}>Sauvegarder le profil</button></div>
                  {combinationError && <p className="message message-error" role="alert">{combinationError}</p>}
                  {combinationResult && <SimulationResult result={combinationResult} />}
                </form>
              </Section>
            </>
          )}

          {activePage === 'tester' && (
            <>
              <div className="message message-neutral"><Icon name="shield" size={18} /><span><strong>Les résultats affichés sont une simulation locale.</strong> Aucun message n’est envoyé. Une baisse de plus de 5 % de la cote du score suggéré donne une alerte critique ; une hausse bloque (complément 2 de l’annexe).</span></div>
              <div className="tester-layout">
                <Section title="Situation du match" aside="Saisissez les données du scénario à évaluer (F125).">
                  <form className="panel form-stack" onSubmit={testRules}>
                    <div className="score-row"><label className="field">Score à domicile<input className="num" min="0" max="20" type="number" value={testFields.homeScore} onChange={updateTestField('homeScore')} required /></label><span className="score-separator num" aria-hidden="true">–</span><label className="field">Score à l’extérieur<input className="num" min="0" max="20" type="number" value={testFields.awayScore} onChange={updateTestField('awayScore')} required /></label></div>
                    <label className="field">Cotes des scores exacts <span className="label-note">une ligne par score</span><textarea className="num" rows="5" spellCheck="false" value={testFields.oddsText} onChange={updateTestField('oddsText')} placeholder={'0-0 = 7,50\n1-0 = 8,60\n0-1 = 9,80'} required /></label>
                    <div className="field-grid"><label className="field">Vitalité (0–100)<input className="num" min="0" max="100" step="0.1" type="number" value={testFields.vitalityScore} onChange={updateTestField('vitalityScore')} /><span className="field-help">Vide = non calculable.</span></label><label className="field">Variation des cotes sur 2 min (%)<input className="num" step="0.01" type="number" value={testFields.oddsChangePercent} onChange={updateTestField('oddsChangePercent')} /><span className="field-help">Valeur négative = cotes en baisse. Vide = non calculable.</span></label></div>
                    <div className="field-grid"><label className="check-row check-row-boxed"><input type="checkbox" checked={testFields.halftime} onChange={(event) => setTestFields((previous) => ({ ...previous, halftime: event.target.checked }))} />Match à la mi-temps</label><label className="field">Cote Under 2.5 (total du match)<input className="num" min="0" step="0.01" type="number" value={testFields.under25Odds} onChange={updateTestField('under25Odds')} /></label></div>
                    <div className="field-grid"><label className="field">Source de tendance<select value={testFields.tendanceSource} onChange={updateTestField('tendanceSource')}><option value="cote_suggeree">Cote du score suggéré</option></select></label><label className="field">Seuil de baisse (%)<input className="num" min="0" step="0.1" type="number" value={testFields.tendanceSeuilStable} onChange={updateTestField('tendanceSeuilStable')} /></label></div>
                    <p className="field-help">Format accepté : <code>score = cote</code> ou <code>score : cote</code>. Les paramètres de tendance ne s’appliquent qu’à cette simulation.</p>
                    {testError && <div className="message message-error" role="alert">{testError}</div>}
                    <button className="button button-primary button-large" type="submit" disabled={isTesting}>{isTesting ? 'Évaluation…' : 'Évaluer la situation'} <Icon name="arrow" size={17} /></button>
                  </form>
                </Section>
                <Section title="Résultat de la simulation" aside="Analyse des règles et des filtres.">
                  <div className="panel" aria-live="polite">{testResult ? <SimulationResult result={testResult} /> : <EmptyState icon="flask" title="Prêt à tester" message="Les résultats apparaîtront ici après l’évaluation des données saisies." />}</div>
                </Section>
              </div>
            </>
          )}

          {activePage === 'journal' && (
            <>
              <form className="panel filter-toolbar" onSubmit={(event) => { event.preventDefault(); void loadJournal(journalFilters) }}><label className="field">Du<input type="date" value={journalFilters.date_from} onChange={(event) => setJournalFilters((previous) => ({ ...previous, date_from: event.target.value }))} /></label><label className="field">Au<input type="date" value={journalFilters.date_to} onChange={(event) => setJournalFilters((previous) => ({ ...previous, date_to: event.target.value }))} /></label><label className="field">ID du match<input className="num" min="1" type="number" value={journalFilters.match_id} onChange={(event) => setJournalFilters((previous) => ({ ...previous, match_id: event.target.value }))} /></label><label className="field">Règle<input value={journalFilters.rule_id} onChange={(event) => setJournalFilters((previous) => ({ ...previous, rule_id: event.target.value }))} placeholder="F121-C, Plancher, Plancher+" /></label><label className="field">État<select value={journalFilters.status} onChange={(event) => setJournalFilters((previous) => ({ ...previous, status: event.target.value }))}><option value="">Tous</option><option value="sans_alerte">Sans alerte</option><option value="queued">En attente</option><option value="sent">Envoyée</option><option value="failed">Échec</option><option value="expired">Expirée</option><option value="invalidated">Invalidée</option><option value="silent">Non envoyée (Plancher, Plancher+)</option></select></label><button className="button button-secondary" type="submit"><Icon name="search" size={16} />Filtrer</button></form>
              <Section title="Événements récents" aside={`${journalData?.pagination?.total ?? 0} événement(s)`}>
                <div className="panel panel-flush">
                  {journalData?.data?.length ? <><div className="table-scroll hide-on-phone"><table className="data-table"><thead><tr><th scope="col">Date</th><th scope="col">Rencontre</th><th scope="col">Score / minute</th><th scope="col">Règle</th><th scope="col">Décision</th><th scope="col">Justification</th></tr></thead><tbody>{journalData.data.map((log) => <Fragment key={log.id}><tr className={log.alert ? 'row-with-options' : undefined}><td className="num cell-nowrap">{formatDate(log.evaluatedAt)}{log.repeatCount > 1 && <small>{log.repeatCount} relevés identiques depuis {formatTime(log.firstEvaluatedAt)}</small>}</td><td><strong>{log.match ?? '—'}</strong></td><td className="num cell-nowrap">{log.score ?? '—'}{log.minute === null ? '' : ` · ${log.minute}'`}</td><td className="num cell-nowrap">{log.ruleId ?? '—'}</td><td><Pill tone={log.decision === 'no_alert' ? (log.eventType === 'evaluation' ? 'watch' : 'dead') : journalTones[log.decision] ?? 'watch'}>{journalDecisionLabel(log)}</Pill>{log.alert && CONFIDENCE_TIERS[log.confidenceTier] && <Pill tone={CONFIDENCE_TIERS[log.confidenceTier].tone} dot={false}>{CONFIDENCE_TIERS[log.confidenceTier].label}</Pill>}</td><td className="cell-reason">{log.plancher?.failed ? <ReasonText text={log.reason} /> : log.plancher?.mode === 'Plancher+' ? <PlancherPlusDetails summary={plancherPlusSummary(log.plancher)} /> : log.plancher ? <PlancherDetails summary={plancherSummary(log.plancher)} /> : <ReasonText text={log.reason} />}{log.confidence && <details className="journal-confidence"><summary>Score de confiance : {confidenceSummary(log.confidence, log.confidenceTier)}</summary><ConfidenceBreakdown confidence={log.confidence} /></details>}</td></tr>{log.alert && <tr className="row-options"><td colSpan={6}><span className="row-options-title">Options de l’alerte : décision et résultat</span><AlertOptionsEditor log={log} busy={isBusy} decisions={OPTION_DECISIONS} outcomes={OPTION_OUTCOMES} onOption={(id, changes) => void updateOption(id, changes)} onLegacyOutcome={(id, outcome) => void updateOutcome(id, outcome)} /></td></tr>}{log.coverage && <tr className="row-options"><td colSpan={6}><CoverageBlock view={coverageView(log.coverage)} decision={log.coverage.decision} busy={isBusy} onDecision={(decision) => void decideCoverage(log.coverage.id, decision)} /></td></tr>}</Fragment>)}</tbody></table></div>
                  <ul className="match-cards show-on-phone">{journalData.data.map((log) => (
                    <li key={log.id} className={`match-card ${log.alert ? 'match-card-highlight' : ''}`}>
                      <div className="match-card-top"><strong>{log.match ?? '—'}</strong><span className="num match-card-score">{log.score ?? '—'}{log.minute === null ? '' : ` · ${log.minute}'`}</span></div>
                      <div className="match-card-meta"><span>{formatDate(log.evaluatedAt)}</span><span className="num">{log.ruleId ?? '—'}</span></div>
                      <div className="match-card-pills"><Pill tone={log.decision === 'no_alert' ? (log.eventType === 'evaluation' ? 'watch' : 'dead') : journalTones[log.decision] ?? 'watch'}>{journalDecisionLabel(log)}</Pill>{log.alert && CONFIDENCE_TIERS[log.confidenceTier] && <Pill tone={CONFIDENCE_TIERS[log.confidenceTier].tone} dot={false}>{CONFIDENCE_TIERS[log.confidenceTier].label}</Pill>}{log.repeatCount > 1 && <Pill tone="watch" dot={false}>{log.repeatCount} relevés</Pill>}</div>
                      <div className="match-card-reason">{log.plancher?.failed ? <ReasonText text={log.reason} limit={120} /> : log.plancher?.mode === 'Plancher+' ? <PlancherPlusDetails summary={plancherPlusSummary(log.plancher)} /> : log.plancher ? <PlancherDetails summary={plancherSummary(log.plancher)} /> : <ReasonText text={log.reason} limit={120} />}{log.confidence && <details className="journal-confidence"><summary>Score de confiance : {confidenceSummary(log.confidence, log.confidenceTier)}</summary><ConfidenceBreakdown confidence={log.confidence} /></details>}</div>
                      {log.alert && <AlertOptionsEditor log={log} busy={isBusy} decisions={OPTION_DECISIONS} outcomes={OPTION_OUTCOMES} onOption={(id, changes) => void updateOption(id, changes)} onLegacyOutcome={(id, outcome) => void updateOutcome(id, outcome)} />}
                      {log.coverage && <CoverageBlock view={coverageView(log.coverage)} decision={log.coverage.decision} busy={isBusy} onDecision={(decision) => void decideCoverage(log.coverage.id, decision)} />}
                    </li>
                  ))}</ul></> : <EmptyState icon="list" title="Aucun événement" message="Aucune évaluation ne correspond aux critères choisis." />}
                </div>
                {journalData?.pagination?.lastPage > 1 && <div className="pagination"><button className="button button-ghost" type="button" disabled={journalData.pagination.currentPage <= 1} onClick={() => void loadJournal({ ...journalFilters, page: String(journalData.pagination.currentPage - 1) })}>Précédent</button><span>Page <span className="num">{journalData.pagination.currentPage} / {journalData.pagination.lastPage}</span></span><button className="button button-ghost" type="button" disabled={journalData.pagination.currentPage >= journalData.pagination.lastPage} onClick={() => void loadJournal({ ...journalFilters, page: String(journalData.pagination.currentPage + 1) })}>Suivant</button></div>}
              </Section>
            </>
          )}

          {activePage === 'statistics' && (
            <>
              <form className="panel filter-toolbar" onSubmit={(event) => { event.preventDefault(); void loadStatistics(statisticsFilters) }}><label className="field">Du<input type="date" value={statisticsFilters.date_from} onChange={(event) => setStatisticsFilters((previous) => ({ ...previous, date_from: event.target.value }))} /></label><label className="field">Au<input type="date" value={statisticsFilters.date_to} onChange={(event) => setStatisticsFilters((previous) => ({ ...previous, date_to: event.target.value }))} /></label><button className="button button-secondary" type="submit"><Icon name="search" size={16} />Appliquer</button></form>
              <div className="metrics-grid metrics-grid-wide">{[['Alertes', statistics?.alerts?.total], ['Actives', statistics?.alerts?.active], ['Gagnées', statistics?.alerts?.won], ['Perdues', statistics?.alerts?.lost], ['Annulées', statistics?.alerts?.cancelled], ['Sans résultat', statistics?.alerts?.unrated]].map(([label, value]) => <MetricCard key={label} label={label} value={value ?? '—'} />)}</div>
              <div className="metrics-grid">{[['auto', 'Taux, résultats automatiques', 'Option principale de chaque alerte, notée par PronoFoot à la fin du match.'], ['manual', 'Taux, résultats notés à la main', 'Option principale de chaque alerte, notée ou corrigée par l’administrateur.']].map(([source, label, caption]) => <MetricCard key={source} label={label} value={sourceRate(statistics?.alerts?.[source])} caption={caption} />)}</div>
              <div className="metrics-grid">{[['targeted', 'Option ciblée'], ['neutral', 'Option neutre']].map(([type, label]) => { const block = statistics?.byType?.[type]; return <MetricCard key={type} label={`${label} (automatiques)`} value={sourceRate(block?.auto)} caption={`À la main : ${sourceRate(block?.manual)} · jouées : ${sourceRate(block?.played)}`} /> })}</div>
              <Section title="Réussite par règle et par option" aside="Taux = gagnées ÷ (gagnées + perdues) ; annulées et en attente exclues. Résultats automatiques et notés à la main séparés. « Jouées » : seulement les options marquées jouées, les deux origines réunies.">
                <div className="panel panel-flush">
                  {statisticsOptionRows(statistics?.byRule).length ? <div className="table-scroll"><table className="data-table"><thead><tr><th scope="col">Règle</th><th scope="col">Option</th><th scope="col">Gagnées</th><th scope="col">Perdues</th><th scope="col">Annulées</th><th scope="col">En attente</th><th scope="col">Taux automatique</th><th scope="col">Taux à la main</th><th scope="col">Taux (jouées)</th></tr></thead><tbody>{statisticsOptionRows(statistics?.byRule).map((row) => <tr key={row.key}><td className="num"><strong>{row.rule}</strong></td><td>{row.label}</td><td className="num">{row.won}</td><td className="num">{row.lost}</td><td className="num">{row.cancelled}</td><td className="num">{row.pending}</td><td className="num">{sourceRate(row.auto)}</td><td className="num">{sourceRate(row.manual)}</td><td className="num">{row.played?.successRatePercent === null || row.played?.successRatePercent === undefined ? '—' : `${row.played.successRatePercent} %`}<small>{row.played?.options ?? 0} jouée(s)</small></td></tr>)}</tbody></table></div> : <EmptyState icon="chart" title="Pas encore de résultats par option" message="Les résultats sont calculés automatiquement à la fin de chaque match ayant une alerte." />}
                </div>
              </Section>
              <Section title="Plancher et Plancher+" aside="Une colonne par pari, résultats automatiques et notés à la main réunis. Gain net : mise de 1 par pari à sa cote réelle (gagné : cote − 1 ; perdu : −1). À comparer sur 20 à 30 matchs (annexe v3).">
                <div className="panel panel-flush">
                  {goalFloorComparisonColumns(statistics).some((column) => column.options > 0) ? <div className="table-scroll"><table className="data-table"><thead><tr><th scope="col">Mesure</th>{goalFloorComparisonColumns(statistics).map((column) => <th scope="col" key={column.type}>{column.label}</th>)}</tr></thead><tbody>{[['Paris', (column) => column.options], ['Matchs', (column) => column.matches], ['Gagnés', (column) => column.won], ['Perdus', (column) => column.lost], ['En attente', (column) => column.pending], ['Taux de réussite', (column) => sourceRate(column)], ['Taux automatique', (column) => sourceRate(column.auto)], ['Cote moyenne', (column) => column.averageOdds === null || column.averageOdds === undefined ? '—' : String(column.averageOdds).replace('.', ',')], ['Gain net (mise 1)', (column) => column.netUnits === null || column.netUnits === undefined ? '—' : `${column.netUnits > 0 ? '+' : ''}${String(column.netUnits).replace('.', ',')}`]].map(([label, value]) => <tr key={label}><th scope="row">{label}</th>{goalFloorComparisonColumns(statistics).map((column) => <td className="num" key={column.type}>{value(column)}</td>)}</tr>)}</tbody></table></div> : <EmptyState icon="chart" title="Pas encore de paris Plancher ou Plancher+" message="Les paris sont notés automatiquement à la fin de chaque match." />}
                </div>
              </Section>
              <Section title="Radar F122 : bilan" aside="Un signal = la première lecture d’une équipe à un niveau, entre deux buts. Juste : cette équipe marque le but suivant. Aucun but et en attente : hors taux. Pas de décision automatique avant 30 à 50 signaux (profil v6).">
                <div className="panel panel-flush">
                  {radarGroupRows(statistics).some((row) => row.good + row.bad > 0) ? <div className="table-scroll"><table className="data-table"><thead><tr><th scope="col">Groupe</th><th scope="col">Justes</th><th scope="col">Fausses</th><th scope="col">Taux</th></tr></thead><tbody>{radarGroupRows(statistics).map((row) => <tr key={row.label}><th scope="row">{row.label}</th><td className="num">{row.good}</td><td className="num">{row.bad}</td><td className="num">{row.rate}</td></tr>)}</tbody></table></div> : <EmptyState icon="chart" title="Pas encore de signal du radar" message="Le radar est désactivé tant que son coût en requêtes n’est pas validé (Paramètres)." />}
                </div>
              </Section>
              {radarSignalRows(statistics).length > 0 && <Section title="Radar F122 : journal" aside="Derniers signaux : baisse depuis la cote la plus haute des 20 dernières minutes, baisse continue ×n, écart, pression des 10 dernières minutes (F124) et but suivant.">
                <div className="panel panel-flush">
                  <div className="table-scroll"><table className="data-table"><thead><tr><th scope="col">Match</th><th scope="col">Minute</th><th scope="col">Équipe</th><th scope="col">Niveau</th><th scope="col">Baisse</th><th scope="col">Écart</th><th scope="col">Pression</th><th scope="col">Résultat</th></tr></thead><tbody>{radarSignalRows(statistics).map((row) => <tr key={row.key}><td>{row.match}</td><td className="num">{row.minute}</td><td>{row.team}</td><td>{row.level}</td><td className="num">{row.drop}</td><td className="num">{row.gap}</td><td>{row.pressure}</td><td>{row.result}</td></tr>)}</tbody></table></div>
                </div>
              </Section>}
              <Section title="Requêtes API par jour" aside="Toutes les requêtes envoyées à API-Football, comptées par PronoFoot, par jour UTC (le quota du fournisseur repart à zéro à minuit UTC). 14 derniers jours, ou la période filtrée.">
                <div className="panel panel-flush">
                  {apiRequestRows(statistics).length ? <div className="table-scroll"><table className="data-table"><thead><tr><th scope="col">Jour (UTC)</th><th scope="col">Requêtes</th><th scope="col">Échecs de connexion</th><th scope="col">Par type</th></tr></thead><tbody>{apiRequestRows(statistics).map((row) => <tr key={row.key}><td className="num cell-nowrap">{row.day}</td><td className="num"><strong>{row.total}</strong></td><td className="num">{row.failures}</td><td className="num">{row.detail}</td></tr>)}</tbody></table></div> : <EmptyState icon="chart" title="Aucune requête comptée" message="Le compteur démarre au déploiement du 1er décembre 2026." />}
                </div>
              </Section>
              <Section title="Couverture" aside="Couvertures proposées (prochain but, scores à la mi-temps 0-0, scores en fin de match). Gain net réel en FCFA : mise × cote − budget si une case gagne, −budget si aucune case ne gagne (aucun but, score hors liste). ROI = gain net ÷ budget engagé.">
                <div className="panel panel-flush">
                  {coverageStatisticsRows(statistics)[0].proposed > 0 ? <div className="table-scroll"><table className="data-table"><thead><tr><th scope="col">Type</th><th scope="col">Proposées</th><th scope="col">Jouées</th><th scope="col">Résultats</th><th scope="col">En attente</th><th scope="col">Taux</th><th scope="col">Gain net (toutes)</th><th scope="col">ROI</th><th scope="col">Gain net (jouées)</th></tr></thead><tbody>{coverageStatisticsRows(statistics).map((row) => <tr key={row.key}><th scope="row">{row.label}</th><td className="num">{row.proposed}</td><td className="num">{row.played}</td><td>{row.results}</td><td className="num">{row.pending}</td><td className="num">{row.rate}</td><td className="num">{row.net}</td><td className="num">{row.roi}</td><td className="num">{row.netPlayed}</td></tr>)}</tbody></table></div> : <EmptyState icon="chart" title="Pas encore de couverture" message="Une couverture est proposée avec chaque alerte ciblée qui a le marché « prochain but », et aux moments prévus (mi-temps 0-0, fin de match)." />}
                </div>
              </Section>

              <Section title="Pari ciblé à la cote réelle (prochain but)" aside="Cote du marché « prochain but » de l’équipe, relevée à la création de l’alerte depuis le 8 décembre 2026. Gain net à mise 1 sur les paris réglés dont cette cote est connue (gagné : cote − 1 ; perdu : −1). La cote du score exact, plus haute, est donnée pour comparaison : elle ne sert pas au gain.">
                <div className="panel panel-flush">
                  {targetedRealGainRows(statistics).some((row) => row.withOdds > 0) ? <div className="table-scroll"><table className="data-table"><thead><tr><th scope="col">Tranche de confiance</th><th scope="col">Paris ciblés</th><th scope="col">Avec cote prochain but</th><th scope="col">Réglés</th><th scope="col">Taux</th><th scope="col">Cote prochain but moy.</th><th scope="col">Cote du score moy.</th><th scope="col">Gain net (mise 1)</th><th scope="col">ROI</th></tr></thead><tbody>{targetedRealGainRows(statistics).map((row) => <tr key={row.key}><th scope="row">{row.label}</th><td className="num">{row.options}</td><td className="num">{row.withOdds}</td><td className="num">{row.settled}</td><td className="num">{row.rate}</td><td className="num">{row.nextGoalOdds}</td><td className="num">{row.exactScoreOdds}</td><td className="num">{row.net}</td><td className="num">{row.roi}</td></tr>)}</tbody></table></div> : <EmptyState icon="chart" title="Pas encore de cote « prochain but »" message="Elle est relevée à chaque nouvelle alerte ciblée ; le gain réel apparaîtra avec les premiers résultats." />}
                </div>
              </Section>

              <Section title="Réussite par niveau de confiance" aside="Taux des résultats automatiques. Confiance élevée : score au moins égal au seuil du profil (55 %). Seuils de la section 8 : neutre à partir de 20 %, ciblé à partir de 30 %.">
                <div className="panel panel-flush">
                  {confidenceStatisticsRows(statistics).length ? <div className="table-scroll"><table className="data-table"><thead><tr><th scope="col">Confiance</th><th scope="col">Pari ciblé</th><th scope="col">Pari neutre</th></tr></thead><tbody>{confidenceStatisticsRows(statistics).map((row) => <tr key={row.key}><td>{row.label}</td><td className="num">{sourceRate(row.targeted?.auto)}</td><td className="num">{sourceRate(row.neutral?.auto)}</td></tr>)}</tbody></table></div> : <EmptyState icon="chart" title="Pas encore de résultats par confiance" message="Les alertes enregistrent leur score de confiance ; les taux apparaîtront avec les premiers résultats." />}
                </div>
              </Section>
              <Section title="Résultats par règle">
                <div className="panel panel-flush">
                  {statistics?.byRule && Object.keys(statistics.byRule).length ? <div className="table-scroll"><table className="data-table"><thead><tr><th scope="col">Règle</th><th scope="col">Alertes</th><th scope="col">Gagnées</th><th scope="col">Perdues</th><th scope="col">Annulées</th><th scope="col">Taux automatique</th><th scope="col">Taux à la main</th></tr></thead><tbody>{Object.entries(statistics.byRule).map(([rule, data]) => <tr key={rule}><td className="num"><strong>{rule}</strong></td><td className="num">{data.alerts}</td><td className="num">{data.won}</td><td className="num">{data.lost}</td><td className="num">{data.cancelled}</td><td className="num">{sourceRate(data.auto)}</td><td className="num">{sourceRate(data.manual)}</td></tr>)}</tbody></table></div> : <EmptyState icon="chart" title="Pas encore de résultats" message="Les statistiques apparaîtront lorsque des alertes et leurs résultats seront consignés." />}
                </div>
              </Section>
              {statistics?.refusalsByFilter && Object.keys(statistics.refusalsByFilter).length > 0 && <Section title="Refus par filtre"><div className="panel">{Object.entries(statistics.refusalsByFilter).map(([filter, count]) => <div className="simulation-line" key={filter}><span>{filter}</span><strong className="num">{count}</strong></div>)}</div></Section>}
            </>
          )}

          {activePage === 'settings' && (
            <>
              {scanModeControl}
              {notificationTest && <div className={`message ${notificationTest.status === 'error' ? 'message-error' : notificationTest.status === 'warning' ? 'message-warning' : 'message-success'}`} role={notificationTest.status === 'error' ? 'alert' : 'status'}><span><strong>{notificationTest.status === 'error' ? 'Échec de l’envoi : ' : notificationTest.status === 'warning' ? 'Attention : ' : 'Message envoyé : '}</strong>{notificationTest.text}</span></div>}
              <div className="message message-warning"><Icon name="shield" size={18} /><span><strong>Les paramètres marqués « À confirmer » attendent une décision du client.</strong> Leur valeur par défaut reste prudente. Aucun pari automatique n’est effectué.</span></div>
              <Section title="Paramètres du détecteur" aside="Les champs sans valeur ne déclenchent pas de comportement supposé.">
                <form className="panel settings-form" onSubmit={saveSettings}>
                  {settings.length ? <div className="settings-list">{settings.map((setting) => <label className="setting-row" key={setting.key}><span className="setting-copy"><strong>{settingLabels[setting.key] ?? setting.key}</strong><small>{settingDescriptions[setting.key] ?? 'Paramètre utilisé par le détecteur.'}</small>{setting.needsConfirmation && <span className="setting-flag">À confirmer</span>}{PROVISIONAL_SETTINGS.includes(setting.key) && <span className="setting-flag">Provisoire</span>}</span>{setting.type === 'boolean' ? <input type="checkbox" checked={settingsDraft[setting.key] === true} onChange={(event) => setSettingsDraft((previous) => ({ ...previous, [setting.key]: event.target.checked }))} /> : setting.type === 'json' ? <textarea className="num" rows="3" value={settingsDraft[setting.key] ?? ''} onChange={(event) => setSettingsDraft((previous) => ({ ...previous, [setting.key]: event.target.value }))} placeholder="À confirmer" /> : setting.key === 'coverage.mode' ? <select value={settingsDraft[setting.key] ?? 'equilibre'} onChange={(event) => setSettingsDraft((previous) => ({ ...previous, [setting.key]: event.target.value }))}><option value="equilibre">Équilibré : même gain si l’une ou l’autre équipe marque</option><option value="pondere">Pondéré : part du budget sur l’équipe choisie</option></select>: setting.key === 'plancher_plus.bet_line' ? <select value={settingsDraft[setting.key] ?? 'central'} onChange={(event) => setSettingsDraft((previous) => ({ ...previous, [setting.key]: event.target.value }))}><option value="central">Central : Over (N − 0.5)</option><option value="prudent">Prudent : Over (N − 1.5)</option></select> : setting.key === 'results.bet_validity' ? <select value={settingsDraft[setting.key] ?? 'match'} onChange={(event) => setSettingsDraft((previous) => ({ ...previous, [setting.key]: event.target.value }))}><option value="match">Jusqu’à la fin du match</option><option value="alert">Pendant la durée de l’alerte</option></select> : setting.key === 'tendance_source' ? <select value={settingsDraft[setting.key] ?? ''} onChange={(event) => setSettingsDraft((previous) => ({ ...previous, [setting.key]: event.target.value }))}><option value="cote_suggeree">Cote du score suggéré</option></select> : <input className={setting.type === 'integer' || setting.type === 'decimal' ? 'num' : undefined} type={setting.type === 'integer' || setting.type === 'decimal' ? 'number' : 'text'} min={setting.type === 'integer' || setting.type === 'decimal' ? '0' : undefined} step={setting.type === 'decimal' ? '0.01' : undefined} value={settingsDraft[setting.key] ?? ''} onChange={(event) => setSettingsDraft((previous) => ({ ...previous, [setting.key]: event.target.value }))} placeholder={setting.needsConfirmation ? 'À confirmer' : ''} />}</label>)}</div> : <EmptyState icon="settings" title="Paramètres indisponibles" message="Aucun paramètre enregistré n’a été retourné." />}
                  <div className="form-actions form-actions-sticky"><button className="button button-primary" type="submit" disabled={isBusy || !settings.length}>Enregistrer</button><button className="button button-ghost" type="button" onClick={() => void resetSettings()} disabled={isBusy}>Réinitialiser</button></div>
                </form>
              </Section>
              <Section title="Historique des modifications" aside="Les dernières modifications de paramètres sont conservées.">
                <div className="panel panel-flush">{settingsHistory.length ? <div className="table-scroll"><table className="data-table"><thead><tr><th scope="col">Date</th><th scope="col">Paramètre</th><th scope="col">Ancienne valeur</th><th scope="col">Nouvelle valeur</th><th scope="col">Administrateur</th></tr></thead><tbody>{settingsHistory.map((change) => <tr key={change.id}><td className="num cell-nowrap">{formatDate(change.changedAt)}</td><td>{settingLabels[change.settingKey] ?? change.settingKey}</td><td className="num cell-value">{change.oldValue ?? '—'}</td><td className="num cell-value">{change.newValue ?? '—'}</td><td>{change.user}</td></tr>)}</tbody></table></div> : <EmptyState icon="list" title="Aucun changement" message="L’historique se remplira après la première modification." />}</div>
              </Section>
            </>
          )}
        </div>
        <footer className="footer"><span>PronoFoot · Phase 1 · détecteur live, aucun pari automatique</span><span>Aucun gain n’est garanti. Jeu réservé aux 18 ans et plus.</span></footer>
      </main>
    </div>
  )
}

export default App
