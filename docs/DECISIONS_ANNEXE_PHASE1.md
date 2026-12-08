# PronoFoot — Application de l’annexe Phase 1 et de ses compléments 2 et 4

Sources :

- `docs/PRONOFOOT_Annexe_Phase1_Corrigee.pdf` (« décisions figées ») : vitalité, tendance, F121-E1/E2, F121-D, quota, matchs surveillés, 10 situations.
- `docs/PRONOFOOT_Annexe_Phase1_Complement2.pdf` : ordre de priorité des règles, données complètes des 10 situations (statistiques et cotes à T−2 min), pseudo-code du moteur.
- `docs/PRONOFOOT_Annexe_Phase1_Complement4.pdf` : gestion des cotes après un but (remplace le complément 3, `docs/PRONOFOOT_Annexe_Phase1_Complement3.pdf`, conservé pour mémoire).

## Règles appliquées

| Sujet | Règle | Paramètre |
|---|---|---|
| Vitalité (F166/F167) | Totaux des deux équipes, bornes incluses. Tirs ≥ 15 : 30, ≥ 8 : 20, ≥ 3 : 10. Cadrés ≥ 6 : 30, ≥ 3 : 20, ≥ 1 : 10. Possession de l’équipe la plus haute ≥ 60 % : 20, ≥ 50 % : 10. Corners ≥ 8 : 20, ≥ 4 : 10. Une statistique manquante rend l’indice non calculable, jamais 0. | `rules.vitality_normalization_references` |
| Vitalité | ≤ 40 « match mort » : abstention. | `rules.minimum_vitality` = 41 |
| Tendance | Pour **chaque équipe** : variation sur 2 minutes de la cote du score de son prochain but (domicile h+1-a, extérieur h-a+1). | `tendance_source` |
| F162-Bis (baisse obligatoire) | Avant le premier but vu : baisse de plus de 5 % en 2 minutes, alerte Critique. Après un but : verrou (annexe v3, section 6). Pari ciblé selon la section 8. | `tendance_seuil_stable` = 5, `rules.f162_post_goal_drop_percent` = 5 |
| Hausse | Variation > 0 : abstention. Une baisse faible ou une cote stable ne bloque plus. | — |
| F121-E1 (écart négatif) | Écart = cote du prochain but − cote du score actuel. Négatif : alerte Critique. | `alerts.level_negative_gap` |
| F121-G (filtre d’abstention) | Écart > 0.50 : abstention. | `rules.abstention_gap_threshold` = 0.50 |
| Alerte Haute | 0 < écart ≤ 0.50. | `alerts.level_positive_gap` |
| F121-E2 (mi-temps) | Under 2.5 (total du match) entre 1.15 et 1.40 inclus : Over 0.5 en 2e MT. Seule alerte possible à la mi-temps. | `rules.halftime_under25_min`, `rules.halftime_under25_max` |
| F121-D (match ouvert) | Au moins 4 buts et cotes des deux scores suivants ≤ 8.00 (inclus) : Over 4.5. Confirmé par le client le 22 novembre 2026. | `rules.open_match_min_goals` = 4, `rules.upcoming_score_odds_limit` = 8.00 |
| F121-A (1.50) et règle 0-0 du CDC | N’interviennent plus dans l’ordre de décision ; conservés comme paramètres inactifs. | `rules.maximum_directional_gap`, `rules.zero_zero_*` |

## Ordre de décision appliqué (modifiable : `rules.decision_pipeline`)

1. `F121-E2` — à la mi-temps : Under 2.5 entre 1.15 et 1.40 → alerte Mi-temps ; sinon abstention (aucune autre alerte à la mi-temps).
2. `F121-D` — au moins 4 buts et cotes à venir ≤ 8.00 → pari neutre Over 4.5.
3. `vitality` — vitalité ≤ 40 ou non calculable → abstention.
4. `trend_drop` — baisse de plus de 5 % → alerte Critique (F162-Bis) ; après un but, seule l’équipe verrouillée (section 6 de l’annexe v3). Puis, pour l’alerte, la règle du pari ciblé (section 8).
5. `trend_rise` — hausse → abstention.
6. `gap_negative` — écart < 0 → alerte Critique (F121-E1).
7. `gap_too_high` — écart > 0.50 → abstention (F121-G).
8. `gap_small` — 0 < écart ≤ 0.50 → alerte Haute.
9. Sinon (écart nul) → abstention.

Étapes facultatives, désactivées par défaut :

- `minutes_remaining` (`rules.minutes_remaining_enabled`, N = `rules.minutes_remaining_min` = 10) : abstention s’il reste moins de N minutes sur 90. **Ne figure pas dans le pseudo-code du client ; à confirmer.** Insérée juste après F121-E2 quand elle est activée.
- `convergence` (`rules.convergence_enabled`, **désactivée**) : une alerte sur une équipe exige un score de confiance supérieur au seuil du profil. Désactivée, le score est seulement calculé et affiché (voir « Score de confiance automatique »).

Les étapes 1 à 3 (et les facultatives `minutes_remaining`, `convergence`) sont communes au match. Les étapes 4 à 9 sont appliquées **à chaque équipe** (voir ci-dessous).

## Règle F121 pour les deux équipes (retour du client, 20 novembre 2026)

Avant, seule l’équipe « désignée » (F121-C : plus petit écart, ou F121-C.2 si une équipe mène de deux buts) était évaluée : après un but, le moteur s’abstenait souvent (« aucune équipe désignée »). Désormais :

| Point | Application |
|---|---|
| Deux candidats à chaque relevé | Domicile : prochain but à domicile (score h+1-a). Extérieur : prochain but à l’extérieur (score h-a+1). |
| Écart de chaque équipe | Cote du score de son prochain but − cote du score actuel. |
| Tendance de chaque équipe | Variation de la cote de ce score par rapport au relevé d’il y a 2 minutes ; après un but, par rapport à la première cote après le but (complément 4, une référence par équipe). |
| Ordre de décision | Étapes 4 à 9 appliquées à chaque équipe (forte baisse, hausse, écart négatif, écart > 0.50, petit écart). Vitalité, E2 et F121-D restent communs au match. |
| Résultat du match (règle du client, 21 novembre 2026) | **Une seule équipe en signal** : deux options, la ciblée en premier — option 1 « prochain but [équipe] » (score suggéré, cote, écart, niveau), option 2 neutre « un but de plus dans le match » (Over buts actuels + 0,5 : 1-0 → Over 1.5, 2-2 → Over 4.5, avec sa cote si le marché Over/Under est disponible, sinon sans cote). **Les deux équipes en signal** : pas d’équipe désignée, option neutre seule ; les écarts des deux équipes figurent dans la justification ; niveau et règle du signal le plus grave. **Aucun signal** : abstention, aucune option. Aucune option n’est jouée automatiquement. |
| Alerte (Telegram et Journal) | Montre les options : « Option 1 (ciblée) : prochain but Sénégal — score 2-0, cote 3.50, écart +0.70 », « Option 2 (neutre) : un but de plus dans le match — Over 1.5, cote non disponible », « Aucune option n’est jouée automatiquement. ». Anti-doublon : une alerte active par match, règle et sélection (l’équipe, ou le pari neutre « Over 1.5 buts »). |
| Cote de l’option neutre | Lue dans le pari 36 (« Over/Under Line ») d’API-Football, ligne Over (buts actuels + 0,5). Demandée **une seule fois, à la création d’une alerte**, jamais à chaque relevé ; la réponse est gardée 60 secondes (plusieurs alertes créées dans la minute partagent la même requête). Marché indisponible : « cote non disponible ». |
| F121-D | Inchangée : Over 4.5, sans option ciblée. |
| F121-X (écart croisé) | \|écart domicile − écart extérieur\| < 1.00 et match ouvert (au moins 4 buts, seuil de F121-D) → pari neutre « un but de plus ». **Désactivée par défaut, à confirmer** (définition du « match ouvert » à confirmer). | `rules.f121x_enabled`, `rules.f121x_cross_gap_max` = 1.00 |
| F121-C.2 (suivre le leader) | Si une équipe mène de 2 buts ou plus, seule elle est évaluée. **Désactivée par défaut, à confirmer.** Active seulement si le paramètre est activé et la case F121-C.2 cochée dans le profil actif. | `rules.follow_leader_enabled` |
| Justification au Journal | Les deux côtés : « Domicile (2-0) : cote 3.20, écart +0.91, tendance +12 % → abstention (la cote monte) ; Extérieur (1-1) : cote 4.75, écart +2.99, tendance −8 % → … ». Le message « aucune équipe désignée (F121-C est inactive) » n’existe plus. |
| F121-C et F121-C.2 | Comme les autres règles, elles respectent la case du profil actif : l’alerte Haute (petit écart, y compris au premier relevé après un but) exige F121-C cochée ; le suivi du leader exige le paramètre **et** la case F121-C.2. |

Le Testeur manuel n’a qu’un champ de variation : il s’applique à l’équipe à l’écart le plus faible (comme avant) ; l’autre équipe a une tendance non calculable, donc s’abstient.

Tests : `tests/Unit/TwoSidedRuleTest.php` (Arsenal – Everton, Sénégal – Soudan, Grimsby – Cheltenham, Crewe – Wigan, 2-0 puis 3-0 avec baisse du score extérieur, deux équipes en signal) et `tests/Feature/TwoSidedScanTest.php` (scan complet).

## Écarts avec le pseudo-code du client (complément 2, section 4) — à confirmer

| # | Pseudo-code du client | Ordre appliqué | Pourquoi |
|---|---|---|---|
| 1 | Pas d’étape mi-temps : la vitalité est calculée d’abord. | F121-E2 en premier. | La situation 1 (mi-temps) n’a pas de statistiques ; l’annexe fait d’E2 la seule alerte possible à la mi-temps. |
| 2 | F121-D en 7e position, après les écarts. | F121-D en 2e position. | Avec l’ordre du client, la situation 9 donnerait une alerte Critique (baisse −7.6 %) et la situation 10 une abstention (écart 3.25 − 2.448 = +0.80 > 0.50), au lieu du pari neutre attendu. |
| 3 | « toutes_cotes_scores <= 8.00 », sans définir le score concerné. | Score d’au moins 4 buts (paramètre), cotes des deux scores suivants ≤ 8.00. | Le CDC cite 2-3 et 3-2 ; la situation 9 est à 2-2 (4 buts). Le seuil de 4 buts est à confirmer. |
| 4 | Pas d’étape « hausse ». | Hausse → abstention, avant l’écart. | Sans elle, la situation 5 (écart −2.07, hausse +1.5 %) donnerait une alerte Critique au lieu de l’abstention attendue. |
| 5 | « prochain_but » non défini. | Score suivant de l’équipe désignée (F121-C / C.2). | Nécessaire pour la situation 4 (but de Villarreal, équipe à l’extérieur). |
| 6 | Situation 7 expliquée par F121-G (écart +0.86 > 0.50). | Abstention à l’étape « hausse » (+1.6 %), avant F121-G. | Même décision, motif différent dans le Journal. |
| 7 | Écart nul : passe à F121-D puis abstention. | Abstention en fin d’ordre. | Même décision (situation 8). |
| 8 | Tendance supposée toujours disponible. | Tendance non calculable (pas d’instantané à −2 min) → abstention. | Comportement prudent, à confirmer. |
| 9 | Pas de règle de fin de match. | Règle facultative des minutes restantes, désactivée. | Demandée hors pseudo-code ; N = 10 à confirmer. |

Autres points à confirmer :

- Une baisse de **exactement** 5 % n’est pas « plus de 5 % » : pas de F162-Bis, le moteur passe à l’écart.
- F162-Bis et écart supérieur à 0.50 : depuis le 28 novembre 2026, pari neutre seul (section 8 de l’annexe v3).
- **Tendance après un but** : voir la section « Gestion des cotes après un but (complément 4) ». La baisse mécanique de −26 % constatée en réel (2-0 de 9.60 avant le but à 7.10 après) ne compte plus : seules les cotes prises après le but servent.
- **Journal « pas de scan » (à confirmer)** : une seule ligne quand un match passe en « pas de scan » (écart supérieur à 2.00), et une autre quand il en sort ; rien entre les deux.

## Couverture du prochain but (8 décembre 2026)

Source : `docs/PRONOFOOT_Quoi_coder_Couverture_prochain_but_v2.pdf` (règles du client du 7 décembre).

**Ce que c'est.** Un budget réparti sur plusieurs issues en même temps. Ce n'est pas un pari sûr : si aucune case ne gagne (aucun but, score hors liste), tout le budget est perdu. L'application n'écrit jamais « sûr » ni « garanti », et affiche toujours la ligne « perte si aucune case ne gagne ».

**Formules.** Les fonctions du document sont dans `AppRulesCoverage` : `calculerCouverture`, `scoresPourTotal`, `couvertureScores`.
- Les arrondis suivent ceux de Python (au pair le plus proche), pour retrouver les chiffres exacts du document.
- Les quatre exemples sont reproduits en tests au franc près :
  - Al Hilal – Al Ain : 7 800 / 2 200, +2 285 / +2 430 ;
  - Anderlecht : 6 650 / 3 350, +16 600 ;
  - Chicago : 5 350 / 4 650, score final hors liste ;
  - Huesca : 5 800 / 4 200, +13 200 / +13 100.

**Quand une couverture est proposée.**

| Type | Condition | Cases |
|---|---|---|
| Prochain but (cas normal) | Alerte ciblée, et marché « prochain but » disponible | Équipe désignée (A) et autre équipe (B). « Pas de but » est affiché pour le risque. Sans marché : pas de couverture, pas de repli sur le score exact. |
| Scores, mi-temps 0-0 | Scan Plancher+ de la pause, score 0-0, total N du Plancher+ entre 1 et 2 (`coverage.halftime_max_total`) | Scores exacts ≤ 8.00 de total N, au moins 2 |
| Scores, fin de match | Alerte F121-D, ou buts marqués = plafond Plancher+ − 1 | Scores exacts ≤ 8.00 du total buts + 1, au moins 2. Une seule couverture par match et par total. |

**Lecture du marché.** Une seule requête `odds/live?fixture=ID`, la même que pour la cote « prochain but », lit les cotes équipe 1, équipe 2 et « Pas de but ».

**Réglages.**

| Paramètre | Valeur | Statut |
|---|---|---|
| `coverage.enabled` | 1 | |
| `coverage.budget` | 10 000 F | saisi par l'admin |
| `coverage.rounding` | 50 F | provisoire, point ouvert 2 |
| `coverage.mode` | `equilibre` (`pondere` en option) | provisoire, point ouvert 1 |
| `coverage.weighted_share` | 0,70 | provisoire |
| `coverage.halftime_max_total` | 2 | provisoire, point ouvert 4 |
| `coverage.end_of_match_enabled` | 1 | provisoire, point ouvert 3 |

**Résultat**, à la fin du match :

| Type | Règle |
|---|---|
| Prochain but | D'après l'option ciblée de l'alerte (automatique ou corrigée) : gagnée → case de l'équipe désignée ; perdue avec un but ensuite → case de l'autre équipe ; perdue sans but → « aucun but » |
| Scores | Score final dans une case → cette case, sinon « score hors liste » |

Gain net réel : mise × cote − budget si une case gagne, −budget sinon, 0 si le match est annulé.

**Affichage.**
- Cockpit : un bloc sous l'alerte ciblée, et une section « Couvertures proposées » pour la mi-temps et le plafond.
- Journal : mode, cotes, mises, minute, résultat et gain net réel.
- Statistiques : section « Couverture » par type.
- Boutons Joué / Ignoré, avec confirmation avant « Joué ». Aucun portefeuille : le Compte Trader est en Phase 2.

## Cote « prochain but » du pari ciblé (8 décembre 2026)

Le client confirme que la cote affichée sur une alerte ciblée était celle du **score exact** suivant, et non celle du marché « prochain but » de l'équipe.

**Le marché dans l'API.** API-Football n'a pas de marché « prochain but » unique. Il y a un marché par rang de but : « Which team will score the Nth goal? », avec N = buts marqués + 1. Les identifiants sont 73 pour le 1er but, 84/85 pour le 2e, 92 pour le 3e, 109 pour le 4e, 112 pour le 5e, etc. Chaque marché a trois valeurs : 1 (domicile), 2 (extérieur), « No goal ».

Vérifié en direct le 7 décembre 2026 :
- présent sur les 26 matchs en direct ;
- Al-Hilal – Al Ain, 0-0 : domicile 1,363, extérieur 4,00, pas de but 7,50 ;
- Venezia – Sassuolo, 1-1 : domicile 1,533, extérieur 5,00, pas de but 4,00.

**Lecture et coût.** Une requête `odds/live?fixture=ID` (tous les marchés du match, 30 à 50 Ko) est faite seulement à la création d'une alerte ciblée, et gardée 30 s.
- Le rang N change selon le match, donc ce marché ne peut pas être ajouté à la requête du score exact (`bet=23`).
- La requête `odds/live` sans filtre (environ 500 Ko à chaque passage) a été écartée.
- Coût : environ 2 à 4 alertes ciblées par match suivi et par jour (relevé du 30 novembre au 7 décembre), soit **+15 à +40 requêtes par jour pour 10 matchs**.

**Enregistrement.** La cote de l'équipe désignée est gardée dans `alert_options.next_goal_odds`. La cote du score exact reste dans `odds`, car c'est celle des règles. Sans marché, l'alerte part quand même, avec « cote prochain but non disponible ».

**Affichage.**
- Telegram : « prochain but X — cote prochain but 2.05 ; score 2-1, cote du score 3.10 ».
- Journal : les deux cotes.
- Statistiques : section « Pari ciblé à la cote réelle (prochain but) », par tranche de confiance. Elle donne le taux, la cote moyenne, la cote du score pour comparaison, et le gain net et le ROI à mise 1.

Ce gain réel ne porte que sur les alertes créées à partir du déploiement : les alertes plus anciennes n'ont pas cette cote.

## Profil V11.9 v6.1 (7 décembre 2026)

Source : `docs/PRONOFOOT_Formules_profil_V11-9_v6_1.pdf`.

**Quatre niveaux du score de confiance.** Ils sont affichés dans le Journal (une pastille) et dans Telegram :

| Niveau | Score de confiance | Paramètre |
|---|---|---|
| Abstention | moins de 20 % | `rules.neutral_min_confidence` = 20 |
| Neutre seul | 20 à 30 % | `rules.targeted_min_confidence` = 30 |
| Neutre + ciblé | 30 à 55 % | |
| Alerte forte | 55 % et plus | `rules.strong_alert_min_confidence` = 55 (nouveau) |

- Les bornes basses sont incluses.
- Une alerte forte est annoncée en première ligne du message : « >>> ALERTE FORTE · confiance 69 % (seuil 55 %) <<< ».
- Le niveau est enregistré avec chaque nouvelle alerte. Pour les alertes plus anciennes, le Journal le recalcule avec les seuils actuels.
- Le niveau ne change pas les options proposées. Une alerte forte dont le pari ciblé est retiré (carton rouge, F121-K, écart F121-G) l'indique avec son motif.
- L'étiquette « confiance élevée / faible » (seuil du profil) reste dans Statistiques.

**Carton rouge étendu.** Une équipe à dix n'est jamais la cible ; le pari neutre reste proposé.

| Cas | Avant le 7 décembre | Depuis |
|---|---|---|
| Pari ciblé | Déjà couvert : retiré si l'équipe désignée a un carton rouge, neutre seul | Inchangé |
| Deux équipes à dix | Déjà couvert dans les faits : toute équipe désignée a un rouge, donc ciblé retiré | Inchangé, test ajouté |
| Verrou F162-Bis | Pouvait verrouiller une équipe à dix (le ciblé était ensuite retiré) | Jamais posé sur une équipe à dix. Sa baisse ne compte pas. Un verrou déjà posé est levé dès que le carton est connu (« verrou levé ») ; l'autre équipe peut alors être verrouillée. |
| Radar F122 (signal, renfort) | Non couvert | Aucun signal radar pour une équipe à dix |
| Contre-verrou | Non couvert : une équipe à dix pouvait retirer l'équipe verrouillée | Une équipe à dix n'est jamais contre-verrou |

Si une seule équipe est à dix et que les deux équipes donnent un signal, l'alerte reste « neutre seul ». L'équipe à onze n'est pas désignée à la place.

Délai du carton rouge : il est lu dans les événements de la liste des matchs en direct, à chaque passage (30 à 80 s).

**Analyse demandée (point 2b du document), 7 décembre 2026.**

Périmètre :
- 842 alertes avec score de confiance, du 22 novembre au 7 décembre 2026, sur 138 matchs ;
- options réglées : résultats automatiques et corrigés à la main réunis ;
- avant / après 60' : selon la minute de l'alerte ;
- gain net à mise 1 : (cote − 1) si gagné, −1 si perdu.

| Tranche | Alertes | Matchs | Ciblé : taux (n) | Ciblé avant / après 60' | Neutre : taux (n) | Neutre avant / après 60' | Neutre : cote moyenne (n avec cote) | Neutre : gain net (ROI) |
|---|---|---|---|---|---|---|---|---|
| 0–20 | 62 | 35 | 51,2 % (41) | 56,3 % (32) / 33,3 % (9) | 69,6 % (46) | 77,8 % (36) / 40,0 % (10) | 1,33 (12) | −4,18 (−34,8 %) |
| 20–30 | 83 | 54 | 44,7 % (47) | 42,5 % (40) / 57,1 % (7) | 80,5 % (82) | 81,3 % (64) / 77,8 % (18) | 1,29 (44) | +0,34 (+0,8 %) |
| 30–40 | 225 | 101 | 54,7 % (137) | 55,2 % (116) / 52,4 % (21) | 88,5 % (156) | 90,6 % (138) / 72,2 % (18) | 1,20 (75) | +4,12 (+5,5 %) |
| 40–55 | 238 | 98 | 53,8 % (182) | 54,4 % (160) / 50,0 % (22) | 87,5 % (168) | 89,3 % (149) / 73,7 % (19) | 1,21 (81) | +0,80 (+1,0 %) |
| **55 et plus** | **234** | **86** | **51,7 % (151)** | **49,3 % (138) / 76,9 % (13)** | **91,9 % (173)** | **92,5 % (160) / 84,6 % (13)** | **1,11 (76)** | **+6,94 (+9,1 %)** |
| Toutes | 842 | 138 | 52,5 % (558) | 52,3 % (486) / 54,2 % (72) | 86,7 % (625) | 88,8 % (547) / 71,8 % (78) | 1,20 (288) | +8,02 (+2,8 %) |

Limites :
- **Gain du ciblé non calculable à la cote réelle.** La cote enregistrée est celle du **score exact** suivant (en moyenne 4,4 à 4,9), alors que le pari est réglé comme « prochain but de l'équipe », un autre marché à une cote plus basse que PronoFoot ne lit pas. Un gain calculé avec la cote du score exact (environ +144 %) serait faux.
- **Les alertes ne sont pas indépendantes** : 234 alertes à 55 % et plus viennent de 86 matchs, soit 2,7 par match.
- **La cote du neutre** n'est connue que pour 288 options sur 625.
- **Après 60'**, les effectifs sont petits (13 en tranche 55 et plus).

## Formules du profil V11.9 v6 (3 décembre 2026)

Source : `PRONOFOOT_Formules_profil_V11-9_v6.pdf`. Décisions du client : seuils du pari neutre et du pari ciblé inchangés (20 % / 30 %, la section 1 « 55 % » n’est pas appliquée) ; « minutes restantes » passe de 10 à 5 minutes.

**Minutes restantes** (`rules.minutes_remaining_min` = 5, activée en production depuis le 20 novembre) : abstention dès qu’il reste 5 minutes ou moins sur 90, donc à partir de 85’ (inclus). Avant : moins de 10 minutes, donc à partir de 81’.

**F121-D corrigée (pari neutre Over buts + 0.5).** Cas du client : après un Over 4.5 gagné à 3-2, l’alerte suivante à 4-2 proposait encore « Over 4.5 ». La règle en cause est **F121-D** (match ouvert), pas l’option neutre : son pari était une constante « Over 4.5 », donc déjà acquis dès 5 buts. En production, 25 alertes F121-D sur 68 (du 20 novembre au 2 décembre) ont été posées à 5 buts ou plus et comptées « gagnées » d’avance. Désormais :

- F121-D propose Over (buts marqués + 0.5), comme l’option neutre (F121-X) ;
- un pari Over (F121-D ou neutre) n’est jamais proposé pour une ligne déjà acquise, ni pour une ligne déjà posée sur ce match (alerte, Plancher ou Plancher+ précédents) ; la cote n’est pas demandée dans ce cas ;
- sans cote pour la ligne exacte, pas de pari F121-D (et pas d’alerte F121-D) ; pour le neutre, la règle de la section 8 reste : non affiché sans cote ;
- l’option F121-D garde son type `over45` (historique), avec la vraie ligne ; elle est notée sur le total final, comme avant (anciennes options sans ligne : Over 4.5).

L’API donne la ligne : au relevé du 3 décembre (19 h 44 UTC), les 16 matchs en direct du marché Over/Under (paris 36 et 25 réunis) avaient la ligne « buts + 0.5 », dont les 4 matchs à 5 buts ou plus (5.5, et 6.5 pour deux d’entre eux). Sur une capture plus ancienne du seul pari 36, il manquait parfois.

**F121-K, fausse favori** (`rules.f121k_enabled`, activé ; `rules.f121k_cross_gap_min` = 1.00) : écart croisé = |cote prochain but domicile − cote prochain but extérieur|. Sous 1.00 : piège, le pari ciblé est retiré et le neutre reste proposé (s’il a sa cote). Pari inversé non activé. L’écart croisé et la décision sont inscrits au Journal (règle « F121-K ») à chaque évaluation. Exemples du document en tests (match A 0.75 → neutre Over 0.5 ; match B 7.00 → E1 critique domicile).

**F122, radar de baisse** (`radar.enabled` et `radar.alerts_enabled`, **désactivés** : coût à valider par le client). Traduction du code testé `radar.py` :

- référence = cote « prochain but » la plus haute des 20 dernières minutes (`radar.window_minutes`, à tester), lecture courante non comprise ; remise à zéro à chaque but (la première cote après la réouverture devient la référence) ;
- niveaux : surveillance (< 5 %), alerte haute (5 % inclus à 10 %), alerte critique (plus de 10 %), très forte (30 % ou plus) ;
- baisse continue ×n : n lectures de suite qui baissent chacune d’au moins 1 % sur la précédente. **Une seule fonction** (`DropStreak`) sert à la confirmation ×n du verrou F162-Bis et à la baisse continue du radar ;
- quand le radar agit sur les alertes : signal F122 dès l’alerte haute (sans verrou) ; après un verrou F162-Bis, l’équipe verrouillée qui continue de baisser renforce l’alerte, et l’adversaire qui baisse de 30 % ou plus, ou continue de baisser (×2) avec la pression de son côté, devient un contre-verrou (l’alerte le désigne, l’équipe verrouillée n’est plus désignée) ;
- pari ciblé avec un écart supérieur à 0.50 : autorisé seulement si le radar de l’équipe est « très forte » ou en « baisse continue ×2 », et le seuil du pari ciblé (30 %) s’applique toujours ;
- « pression de son côté » (définition provisoire, reprise du bilan F162-Bis) : plus de tirs + corners que l’adversaire sur les 10 dernières minutes ;
- Radar Flash (20 % en 30 secondes) : non codé, à confirmer.

Coût du radar (aucun nouveau marché : il lit la cote de score exact déjà relevée) : le seul coût vient de la cadence. Avec le radar actif et un match chaud suivi, les passages et la relecture des cotes se font toutes les 30 s (`radar.hot_odds_interval_seconds`) au lieu de 80 s ; les statistiques restent à une requête par minute et par match au plus. Estimation à partir du 2 décembre (10 matchs, 2 060 requêtes) : environ +1 300 requêtes par jour, soit 3 400 à 3 600 sur 7 500 ; pour 18 matchs, environ +2 300, soit près de 5 500. Garde-fous codés : 30 s seulement avec un match chaud, retour à l’intervalle normal à 80 % du quota du jour (6 000), mode économie inchangé à 10 % restants.

**F124, indice de pression** (journal seulement, nouveau numéro à attribuer) : tirs, tirs cadrés, corners et possession des 10 dernières minutes par équipe, calculés à partir des statistiques déjà relevées (aucune requête ; possession déduite des possessions cumulées). Inscrits au Journal (règle « F124 ») à chaque évaluation, et dans le journal du radar.

**Journal du radar et bilan (section 7)** : une ligne par équipe et par lecture (`radar_readings`), les buts viennent du journal F162-Bis. Statistiques, « Radar F122 : bilan » et commande `php artisan radar:bilan` : un signal = la première lecture d’une équipe à un niveau entre deux buts ; juste si elle marque le but suivant ; groupes par niveau, avec ou sans baisse continue, avec ou sans pression, écart ≤ 0.50 ou plus.

## Annexe « Quoi coder v3 », sections 6 à 9 (28 novembre 2026)

Le module Plancher+ (sections 1 à 5) est codé depuis le 29 novembre 2026 : voir « Module Plancher+ » plus bas.

**Section 8 : pari ciblé ou neutre** (`rules.targeted_requires_gap_and_confidence`, activé ; remplace le réglage du 25 novembre). **Seuils modifiés par le client le 28 novembre 2026** (le seuil du profil ne sert plus ici) :

| Score de confiance (une ou deux équipes en signal) | Paris |
|---|---|
| Sous le seuil du pari neutre (`rules.neutral_min_confidence` = 20 %) ou non calculé | abstention, motif « score de confiance 18,0 % inférieur à 20,0 % (seuil du pari neutre) » |
| De 20 % (inclus) au seuil du pari ciblé (`rules.targeted_min_confidence` = 30 %) | neutre seul |
| 30 % et plus (inclus) | ciblé si écart ≤ 0.50 et équipe sans carton rouge ; sinon neutre seul ; + neutre |

Le motif du retrait du pari ciblé est au Journal et dans le message Telegram (« Pari ciblé retiré : … »). Le seuil du profil (55 %, remis sur v11 et V11.9) ne sert plus qu’à l’étiquette **« confiance élevée »** (score ≥ 55 %) ou **« confiance faible »**, affichée avec le score dans le Journal et Telegram, et comparée dans Statistiques (par niveau et par tranche : 0-20, 20-30, 30-40, 40-55, 55 et plus). Pas d’exception « baisse très forte » : elle n’était pas codée.

**Carton rouge** : une équipe qui a reçu un carton rouge (rouge direct ou second jaune) n’est jamais la cible du pari ciblé, même avec la règle de la section 8 désactivée ; l’alerte garde le pari neutre. Les cartons sont lus dans les événements du flux en direct (`fixtures?live=all`), sans requête de plus.

**Analyse du 28 novembre 2026** (492 alertes avec score, toutes origines) : pari ciblé 51,2 % (0-20), 44,7 % (20-30), 51,7 % (30-40), 52,3 % (40-55), 48,1 % (55+) ; pari neutre 69,6 %, 78,8 %, 89,4 %, 88,4 %, 89,8 %. Le score trie le pari neutre, pas le pari ciblé.

Règle d’origine de la section 8 (remplacée) :

| Cas (une seule équipe en signal) | Options |
|---|---|
| Écart ≤ 0.50 (seuil F121-G) **et** score de confiance ≥ seuil du profil (55 %, inclus) | ciblée + neutre |
| Sinon | neutre seule ; motif au Journal : « Pari ciblé retiré : écart +1.20 supérieur à 0.50 (F121-G) » et/ou « score de confiance 37,0 % inférieur à 55,0 % » (ou « non calculé ») |
| Pari neutre sans cote (demandée au moment de l’alerte, marchés 36 et 25) | non affiché ; sans pari ciblé : **abstention**, motif « aucun pari à proposer, pari neutre Over 2.5 sans cote » |

Deux équipes en signal : neutre seul, comme avant. Alertes de match (F121-D, F121-E2) : inchangées. Le seuil est celui du profil (Moteur de règles), comparé en « supérieur ou égal » ; l’étape facultative « convergence », désactivée, garde son « strictement supérieur ». La cote du neutre est désormais cherchée dans les marchés 36 et 25 (une requête de chaque au plus par minute, seulement au moment d’une alerte).

**Section 6 : verrou F162-Bis après un but** (`rules.f162_post_goal_drop_percent` = 5, inclus). Base = première cote « prochain but » de chaque équipe après la réouverture. À chaque lecture évaluée jusqu’au but suivant, quelle que soit l’heure :

- pas encore de verrou : une équipe baisse d’au moins 5 % depuis la base → **première suggestion** (les deux : la plus forte ; aucune ou identiques : abstention) ;
- verrou posé : l’équipe verrouillée baisse encore → **confirmation ×2, ×3** ; l’autre équipe baisse → **opposition**, notée, jamais de remplacement ; sinon stable ;
- but (ou score corrigé) : tout est remis à zéro.

**Articulation avec E1 et F121-C** : le verrou ne remplace que l’étape « forte baisse » (F162-Bis). Au premier relevé après un but, la règle du complément 4 reste : écart négatif → F121-E1, écart de 0 à 0.50 → F121-C, sinon attente. Pendant la fenêtre de 2 minutes, seul le verrou peut donner une alerte (avant : baisse de plus de 5 % depuis la première cote). Après la fenêtre, l’ordre normal reprend (hausse, écart négatif F121-E1, F121-G, petit écart F121-C), mais l’étape F162-Bis n’écoute plus la tendance sur 2 minutes : seulement le verrou. Avant le premier but vu, la règle existante ne change pas.

**Écarts avec le code du document** : une confirmation exige une nouvelle cote plus basse que celle de la suggestion ou de la confirmation précédente (le code du document compte chaque lecture sous −5 %, soit une confirmation toutes les 15 à 30 secondes) ; même résultat sur les deux séries du document. La phrase « plus de 10 % = alerte critique, 5 à 10 % = alerte haute » (règle existante avant un but) ne correspond pas au code en place : F162-Bis donne toujours une alerte Critique ; non modifié. Les variations du tableau du document semblent être les tendances sur 2 minutes du Journal ; le code les calcule depuis la base, comme le dit le texte.

**Section 9 : journal F162-Bis** (table `f162_readings`) : une ligne par lecture après un but (minute, score, cote, variation et écart de chaque équipe, état, équipe verrouillée, confirmations, tirs, tirs cadrés et corners des 10 dernières minutes par équipe, calculés à partir des statistiques déjà relevées) et une par but (minute, équipe). Bilan : `php artisan f162:bilan` (première suggestion juste ou fausse ; avec ou sans confirmation ; avec ou sans pression, définition provisoire : plus de tirs + corners que l’adversaire sur les 10 minutes ; par tranche d’écart).

**Mesure (alertes d’équipe du 22/11 19 h au 28/11, 417 alertes)** : voir le rapport du 28 novembre 2026. Pari ciblé gardé dans 55 cas sur 296 (46,3 % de réussite, contre 45,4 % pour l’ensemble) ; 284 alertes deviendraient des abstentions, surtout faute de cote pour le pari neutre (cote connue pour 82 neutres sur 417).

## F162-Bis exige un écart (décision du 25 novembre 2026, remplacée le 28 novembre)

Réglage « F162-Bis exige un écart <= seuil F121-G » (`rules.strong_drop_requires_gap`), **activé par défaut**. Quand **une seule équipe** est en signal et que ce signal est une baisse de cote (F162-Bis), l’écart de cette équipe doit être inférieur ou égal au seuil F121-G (`rules.abstention_gap_threshold` = 0.50, inclus). Sinon : abstention, motif au Journal « baisse de cote seule (F162-Bis), mais écart +4.13 supérieur à 0.50 (F121-G) : pas d’alerte » (étape `strong_drop_gap`). Le Testeur applique le même réglage.

- **Deux équipes en signal** : inchangé, alerte neutre seule (« un but de plus »).
- **2 minutes après un but** (complément 4) : inchangé, une baisse depuis la première cote après le but suffit.
- Écart négatif (F121-E1), petit écart (F121-C), F121-D et mode Plancher : inchangés.

**Origine** : 204 alertes où F162-Bis intervient, en production du 20 au 25 novembre 2026. Les 46 alertes à une seule équipe, hors but, avec un écart supérieur à 0.50 ont gagné 14 fois et perdu 24 fois (8 sans résultat). Les 70 alertes neutres (deux équipes en signal) que le réglage aurait transformées en paris ciblés ont gagné 48 fois sur 56 : elles sont gardées.

**Exemple testé** : RB Leipzig – Lens, 75e, 2-1 (alerte #2807, perdue) : extérieur 2-2 à 6.50, écart +4.13, baisse −7.1 % ; domicile en hausse (+4.6 %) → abstention.

**À valider par le client** : l’exemple Sénégal – Soudan qu’il avait transmis (2-0 de 4.00 à 3.50, écart +0.70, baisse −12.5 %, alerte Critique) devient une abstention avec ce réglage. Les 10 situations de l’annexe restent toutes conformes.

## Cote Under 2.5 réelle (pari 36)

Branchée d’après la capture réelle `backend/database/fixtures/api-football/odds-live-bet36.json` (13 novembre 2026, 43 matchs). Le pari 36 « Over/Under Line » donne des valeurs `Over`/`Under` avec un `handicap` texte égal au total de buts du match. Seule une valeur `Under` 2.5 unique et non suspendue est retenue ; la ligne 2.5 n’est pas toujours proposée (11 matchs sur 43). Le pari 36 n’est demandé que si un match suivi est à la mi-temps.

## Gestion des cotes après un but (complément 4, validé par le client)

Source : `docs/PRONOFOOT_Annexe_Phase1_Complement4.pdf`. Il **remplace le complément 3** : l’historique n’est jamais supprimé et on n’attend pas 2 minutes avant de recalculer.

| Moment | Règle appliquée |
|---|---|
| Relevé où le but est détecté | Alerte précédente du match invalidée, nouvelle fenêtre de 2 minutes, scan toutes les 15 s. Aucune décision : on attend la première cote après le but (le bookmaker rouvre ses cotes). |
| **Premier relevé après le but** (une seule fois par but) | Écart < 0 → **Alerte Critique** (F121-E1). 0 ≤ écart ≤ 0.50 (0 inclus) → **Alerte Haute**. Écart > 0.50 → attente, aucune alerte. La cote du score suggéré devient le **point de départ**. |
| Relevés suivants pendant la fenêtre (2 minutes) | Seule une baisse de plus de 5 % par rapport au point de départ donne une **Alerte Critique** (F162-Bis). Sinon abstention. Les règles d’écart ne redéclenchent pas d’alerte. |
| Après la fenêtre | Retour à l’ordre de décision normal (tendance sur 2 minutes), avec des cotes prises après le but uniquement. |
| Nouveau but pendant la fenêtre | Nouvelle fenêtre et nouveau point de départ à partir de ce but. |

Toujours appliqués : l’historique des cotes est conservé en entier (rien n’est supprimé) ; une seule alerte active par match, règle et sélection.

À confirmer :

- **Vitalité ≤ 40 prioritaire** : un match « mort » reste en abstention, y compris au premier relevé après un but. Le pseudo-code du complément 4 ne regarde pas la vitalité.
- E2 (mi-temps) et F121-D (match ouvert) restent vérifiés avant la règle après but.
- Si la cote du score suggéré n’est pas encore disponible au premier relevé (bookmaker fermé), le relevé suivant reste le « premier relevé ».
- Chaque équipe a son propre point de départ : la cote du score de son prochain but au premier relevé où elle est disponible.
- Le relevé de la détection du but n’est pas évalué, comme dans le pseudo-code (« attente première cote »).

Tests : `test_post_goal_window_follows_the_complement_4` et `test_after_the_post_goal_window_the_normal_order_resumes_with_post_goal_odds` (scan), `test_first_reading_after_a_goal_alerts_immediately_on_a_favourable_gap` et `test_later_readings_in_the_post_goal_window_only_alert_on_a_strong_drop` (moteur).

## Quota et matchs surveillés (annexe, sections 5 et 6)

| Sujet | Application | Paramètre |
|---|---|---|
| Quota | Lu à chaque appel dans les en-têtes `x-ratelimit-requests-limit` (quota du jour) et `x-ratelimit-requests-remaining` (restant). Le plan API-Football Pro donne 7 500 requêtes par jour ; le compte de test actuel en donne 100. | — |
| Seuil d’alerte | 10 % du quota journalier lu dans l’en-tête (750 requêtes avec le plan Pro) ; alerte unique par le canal de notification. E-mail hors périmètre sans adresse fournie. | `scan.quota_economy_percent` |
| Fréquences (en permanence) | Matchs chauds toutes les 30 s, calmes toutes les 2 min, écart > 2.00 jamais scannés. Chaud = écart < 1.50 ou baisse de la cote suggérée de plus de 5 %. | `scan.hot_interval_seconds`, `scan.calm_interval_seconds`, `scan.hot_gap_threshold`, `scan.no_scan_gap_threshold` |
| Mode économie | Seuls les matchs chauds sont scannés. | — |
| Pas de scan | Écart > 2.00 : match non scanné ; une ligne au Journal à l’entrée dans cet état et une à la sortie (à confirmer). | `scan.no_scan_gap_threshold` |
| Quota nul | « Quota épuisé. Le live est arrêté. Rechargez le quota. » | — |
| Suivi automatique | Ligues 39, 140, 135, 78, 61, 2, 3 ; seulement avec cotes de score exact et statistiques. | `scan.auto_mode`, `scan.auto_league_ids` |
| Suivi sans statistiques (21 novembre 2026) | Un match dont la ligue ne couvre pas les statistiques peut être suivi si ses cotes de score exact sont disponibles (badge « Sans stats »). Aucun appel de statistiques, vitalité « non disponible », **filtre vitalité ≤ 40 non appliqué** ; écart, tendance, mi-temps, F121-D et pari neutre s’appliquent normalement. Alertes et Journal portent la mention « Vitalité non disponible (statistiques non couvertes) ». **Dérogation à la règle du CDC « aucune alerte si un des 3 filtres n’est pas validé » : à confirmer.** Sans cotes de score exact, le match reste non suivable. Le suivi automatique exige toujours les statistiques. | `scan.allow_tracking_without_statistics` = activé |
| Matchs à venir aujourd’hui (21 novembre 2026) | Page Matchs suivis : une requête `fixtures?date=` (date du jour, UTC) pour toutes les compétitions, gardée 15 minutes en cache côté serveur, jamais à chaque chargement de page ; seuls les matchs non commencés (NS, TBD) sont listés. Même filtre par championnat et même recherche que les matchs en direct. « Suivre dès le coup d’envoi » enregistre un suivi planifié sans appel API ; avant l’heure du coup d’envoi, aucun appel ; ensuite, le flux en direct est lu et le suivi s’active dès que le match est en jeu (un événement « Match planifié passé en direct : suivi activé »), puis le match est scanné normalement au tour suivant. Pas de cotes pré-match ni de statistiques avant le coup d’envoi. Un match planifié jamais passé en direct est retiré 4 h 30 après l’heure prévue. | `scan.max_match_duration_minutes` |
| Mode de scan (21 novembre 2026) | Automatique : 7 championnats suivis et matchs ajoutés à la main. Manuel : seulement les matchs ajoutés à la main. Pause : aucun appel API. Enregistré en base, relu par `scan:run` à chaque tour (sans redémarrer Supervisor) ; chaque changement est conservé dans l’historique des paramètres (administrateur, date, ancienne et nouvelle valeur). | `scan.auto_mode`, `scan.paused` |
| Fin de match (retour du client, 20 novembre 2026) | Statut API-Football FT, AET, PEN, PST, CANC, ABD, AWD ou WO : match retiré du suivi (statut « Terminé »), alertes actives expirées, plus aucun appel (statistiques, cotes), un seul événement « Match terminé : suivi arrêté ». Jamais d’après la minute : 1H, HT, 2H, ET, BT, P, SUSP, INT, LIVE ne terminent pas le match ; les tirs au but (P) ne sont pas analysés. | — |
| Filets de sécurité | Absent du flux en direct pendant 4 relevés consécutifs (environ 2 minutes) : terminé. Coup d’envoi il y a plus de 4 h 30 : retiré sans appel. | `scan.missing_readings_before_end` = 4, `scan.max_match_duration_minutes` = 270 |
| Veille | Aucun match suivi et aucun match des championnats suivis en direct : ni statistiques ni cotes, et le flux en direct n’est relu qu’après une pause. **Durée à confirmer.** | `scan.idle_interval_seconds` = 300 |
| Journal sans doublons | Un relevé dont la décision et la justification sont identiques au précédent pour le même match met à jour la ligne existante (horodatage, nombre de relevés) au lieu d’en créer une. | — |

À confirmer : écart entre 1.50 et 2.00 traité comme « calme » ; définition d’un match chaud ; seuil de 10 % inclus ; classement chaud / calme sur le dernier instantané (au plus 30 s de retard) ; pronostics pré-match absents en Phase 1.

## Mode Plancher (annexe client « Quoi coder v2 », 23 novembre 2026)

Seul le mode **Plancher** est codé (`plancher()`, `proposer()`, `scan_du_moment()`), pas le mode Complet (festival, fourchette). Classe pure `GoalFloor`, appelée par le scan réel (`GoalFloorScanService`). Le pari ciblé (E1, F162-Bis…) reste en dehors de ce module.

| Étape | Règle appliquée | Paramètre |
|---|---|---|
| Liste | Scores exacts **atteignables** (h ≥ buts domicile et a ≥ buts extérieur), score actuel compris, cote ≤ 8.00 (**8.00 inclus**). Cotes absentes, suspendues ou verrouillées (≤ 1.001) ignorées. | `plancher.score_odds_limit` = 8.00 |
| total_max / plancher | total_max = plus grand total de la liste ; plancher = total_max − buts actuels ; **plancher < 1 : aucun pari**. | — |
| Paris | **Central** = Over (total_max − 0.5) ; **prudent** = Over (total_max − 1.5), seulement si plancher ≥ 2. Lignes sur le **total du match**. Cote < 1.25 : « valeur faible », sans bloquer. | `plancher.low_value_odds` = 1.25 |
| Doublons | Ligne déjà acquise (buts ≥ ligne) ou déjà posée pour ce match : non proposée. « Déjà posée » = paris Plancher précédents, **option neutre des alertes** et Over 4.5 de F121-D, **si elle l’est vraiment** (25 novembre 2026) : une option « Jouée » compte toujours ; sinon elle ne compte pas si elle est « Ignorée », si l’envoi de l’alerte a échoué, ou si l’alerte (hors Plancher) partait d’un score annulé depuis. Ligne sans cote : non proposée. | — |
| Scans | Trois par match, **jamais à chaque but** (ni au relevé où un but est détecté) : **départ** (1re mi-temps, minute 3 à 11), **pause** (statut mi-temps), **soixante** (2e mi-temps, minute 60 à 65). Premier relevé dans la fenêtre, une seule fois chacun. Chaque scan s’active séparément. | `plancher.scan_*_enabled`, `plancher.depart_minute_from/to`, `plancher.soixante_minute_from/to` |
| Pause = scan E2 | Le scan de la pause n’a lieu que si **F121-E2 est cochée dans le profil actif**. Le signal E2 d’origine (Under 2.5 entre 1.15 et 1.40) est **journalisé sans décider** : à la mi-temps, le moteur n’envoie plus l’alerte « Over 0.5 2e MT » (il la renvoie si le scan de la pause est désactivé). Le score de confiance de F121-E2 est inchangé. | `plancher.scan_pause_enabled` |
| Telegram | Une alerte par scan qui propose au moins un pari (titre « PLANCHER · scan … »), activable par scan. Désactivée : la ligne du Journal et les paris (notés en fin de match) restent. | `plancher.notify_depart/pause/soixante` |
| Journal | Ligne « Plancher » par scan : minute, score, liste ≤ 8.00, total_max, plancher, paris et cotes, « valeur faible », paris écartés et raison, scan, mode = Plancher, Under 2.5, Under de la ligne total_max + 0.5, signal E2 d’origine (pause). | colonne `opportunity_logs.plancher` |
| Résultat | Chaque pari est une option (`plancher_central`, `plancher_prudent`) notée à la fin du match : **gagnée si le total final dépasse la ligne**, sinon perdue (prolongation selon `results.count_extra_time`, tirs au but jamais). Pas d’expiration à 15 minutes, pas d’invalidation par un but. Statistiques par type. | — |

**Données lues.** Les scores exacts viennent du relevé déjà fait à chaque passage (bet 23). Les lignes Over/Under du total du match ne sont demandées que quand un scan Plancher est dû : bet 25 (« Match Goals », lignes .5) puis bet 36 (« Over/Under Line »), réunis, bet 25 d’abord. Coût : 2 requêtes par passage où un scan est dû (une à la mi-temps, où bet 36 est déjà lu), communes à tous les matchs.

**Constat en direct (API réelle, 23 novembre 2026, 14 h UTC, 8 matchs à la mi-temps).** Les cotes live existent pendant la pause : statut `stopped` = vrai, bet 23 avec 14 à 20 scores ouverts (les scores lointains suspendus), bet 36 et bet 25 ouverts. Mais pour 7 matchs sur 8, chaque marché ne donne qu’**une seule ligne** (la ligne principale, parfois un quart de ligne 1.25 ou 2.25 dans bet 36) ; un seul match avait toute l’échelle (3.5 à 7.5). Conséquence : la ligne du pari prudent (la plus basse) manque souvent ; le pari est alors écarté (« cote absente ou verrouillée ») et le Journal le dit.

**Tests.** Les 6 matchs réels du document (Getafe, Atalanta–Inter, Marseille–Le Mans, Chicago–Charlotte, Anderlecht–OHL, Paris FC–Angers) donnent exactement la liste, le total_max, le plancher et les paris du tableau ; Getafe avec la ligne 3.5 déjà posée ne propose que Over 2.5 ; Chicago à 2-1 ne propose rien.

## Module Plancher+ (annexe client « Quoi coder v3 », sections 1 à 5, 29 novembre 2026)

### Mise à jour « Quoi coder v5 » (2 décembre 2026, sections 2 à 5 et 8)

Document : [`PRONOFOOT_Quoi_coder_v5_Plancher_plus_Regimes_Plafond.pdf`](./PRONOFOOT_Quoi_coder_v5_Plancher_plus_Regimes_Plafond.pdf). Ces règles **remplacent** celles du tableau v3 ci-dessous pour T_P, T_U et N ; l’ancienne échelle A et l’ajustement « T_U ignoré à partir de 3 buts » sont retirés (le plafond le remplace). Tous les seuils sont des réglages **provisoires** dans Paramètres.

| Élément | Règle appliquée | Réglage |
|---|---|---|
| Régime | Over 2.5 au scan de départ, **à 0-0 seulement** (jamais à la pause) : festival < 1.40 ; maîtrisé 1.40 à 1.60 inclus ; zone grise de 1.60 à 1.70 ; fermé > 1.70. Il ne pose aucun pari : il fixe le plafond. Consigne du régime écrite au Journal. | `plancher_plus.regime_festival_below`, `regime_controlled_up_to`, `regime_closed_above` |
| Plafond | Fixé au départ, **mémorisé**, jamais recalculé. Ligne Under validée si 1/cote ≥ 80 %. Maîtrisé : Under 4.5 validé → 4, sinon Under 5.5 validé → 5. Fermé : Under 3.5 validé → 3, sinon Under 4.5 validé → 4. Festival, zone grise : aucun. | `plancher_plus.ceiling_validated_percent` |
| Totaux d’équipe | Au départ, à 0-0, tous régimes : somme des buts max des deux équipes d’après leur Under 2.5 (table : moins de 1.40 → 1 ; 1.40 à 1.59 → 2 ; 1.60 à 1.99 → 3 ; 2.00 et plus → 4). Le plafond garde le plus bas des deux sources (source nommée au Journal). Cote d’une équipe absente : contrôle ignoré, noté au Journal. | `plancher_plus.team_totals_enabled`, `plancher_plus.team_total_scale` |
| T_P | Plus grand total soutenu par **au moins 2 scores** atteignables de cote ≤ 8.00. Le plus grand total soutenu par un seul score = « but possible, 50 % » : noté, jamais parié. | `plancher_plus.tp_min_scores` |
| T_U | À 0-0 : **premier chiffre** de l’Under 2.5 (1.98 → 1 ; 3.545 → 3), minimum 1. Avec au moins un but : buts + échelle B sur l’Under 4.5. | `plancher_plus.under45_scale` |
| N et pari | N = min(T_P, T_U, plafond) ; « plafonné » au Journal si le plafond coupe. Pari Over (N − 0.5) (prudent en réglage). | `plancher_plus.bet_line` |
| Scans | Départ (3e à 11e minute) et pause seulement ; suivi toutes les 5 minutes désactivé. Pause, dans l’ordre : plafond atteint → **rien** ; buts ≥ N du départ → un but de plus s’il en reste, sinon rien ; même N → confirmer ; restant < 1 → rien ; sinon nouvelle suggestion. | — |
| Journal (section 8) | Régime et Over 2.5, plafond et sa source, Totaux d’équipe (buts max de chaque équipe ou raison de l’absence), Under 3.5 / 4.5 / 5.5 et leur pourcentage, T_P et le nombre de scores qui le soutiennent, but possible, T_U et la cote, N, plafonné, confiance faible, lecture unique, action, pari et cote réelle. Colonnes de test sans décider : Plancher élargi (9.00), répartition des buts restants, ancienne échelle A, hypothèse « 0-0 ≤ 8.00 ». | — |

**Totaux d’équipe chez API-Football (vérifié le 2 décembre 2026, 3 requêtes).** En direct : paris live **58 « Home Team Goals »** et **39 « Away Team Goals »**, lignes Over/Under par équipe (Under 2.5 souvent présent ; sur 29 matchs en direct, 12 avaient l’Under 2.5 des deux équipes). Avant match : paris **16 « Total - Home »** et **17 « Total - Away »** du point `odds` (1 requête par match, non utilisé : PronoFoot ne lit pas les cotes d’avant-match). Coût retenu : **2 requêtes au passage du scan de départ** (communes à tous les matchs du passage), jamais à la pause. L’hypothèse « 0-0 ≤ 8.00 avant le match » est donc relevée **au scan de départ**, pas avant le match.

**Coût par match** (suivi désactivé) : départ = 2 requêtes de lignes Over/Under + 2 de Totaux d’équipe ; pause = 2 ; **6 requêtes au plus**, partagées avec le Plancher et les autres matchs du même passage.

**Section 11 non appliquée** : le pari ciblé reste soumis aux seuils 30 % (ciblé) et 20 % (neutre) du 28 novembre, en attendant la réponse du client.

**Tests.** Les 13 exemples réels de la section 6, le plafond des 10 matchs de la section 7, les pas à pas (Venezia–Bologna, Brest–Paris FC, Man City–Napoli, Huesca–Gérone, Marseille–Le Mans), les trois cas construits et les cinq cas de la pause sont testés ; le scan réel vérifie le régime et le plafond mémorisés au départ et relus à la pause, et la lecture des Totaux d’équipe sur les vraies réponses des paris 58 et 39.

### Scans qui ne peuvent pas se faire : réessai espacé (3 décembre 2026)

Constat du 2 décembre : 122 requêtes `odds/live?bet=25` pour 23 passages qui ont vraiment scanné. Cause : un scan Plancher ou Plancher+ dû restait dû tant qu’il n’avait pas pu se faire (pas de cotes de score exact, par exemple 8 relevés de la mi-temps de Hull – Forest ; cotes suspendues hors pause ; lignes indisponibles), et chaque relecture des cotes (30 s, 15 s après un but) redemandait les lignes Over/Under (bet 25 et 36), et les Totaux d’équipe au départ du Plancher+.

Règle appliquée (Plancher : départ, pause, soixante ; Plancher+ : départ, pause, suivi) :

- un scan qui n’a pas pu se faire n’est retenté qu’après **2 minutes** (`scan.goal_lines_retry_seconds`), **3 essais au plus** (`scan.goal_lines_max_attempts`) ; au dernier, il est marqué fait et une ligne du Journal dit « tenté 3 fois sans résultat (dernier motif : …) ; aucun pari » ; un départ Plancher+ abandonné n’a ni régime ni plafond ;
- les lignes Over/Under et les Totaux d’équipe ne sont demandés que pour un scan prêt à être tenté, et **seulement si son match a des cotes de score exact** dans le relevé du passage (sinon, aucune requête et l’essai est compté) ; le Plancher+ ne scanne plus un match sans cotes de score exact ;
- motifs : pas de cotes de score exact, lignes Over/Under indisponibles, Totaux d’équipe non lus, cotes suspendues, relevé du match inexploitable ;
- la logique des paris ne change pas.

Mesure sur les mêmes scénarios (tests) : pause sans cotes de score exact pendant 6 minutes, `bet=25` 13 → 0 ; départ avec cotes suspendues pendant 5 minutes, `bet=25`, `bet=36` et `bet=58` 11 → 3 chacun. Le `bet=36` lu à chaque passage de la mi-temps pour F121-E2 ne change pas.

### Version v3 (29 novembre 2026), remplacée en partie par la v5

Module **séparé** du Plancher, qui reste inchangé : deux étiquettes, deux lignes de Journal, deux types d’option. Classe pure `GoalFloorPlus`, appelée par le scan réel (`GoalFloorPlusScanService`). Choix du client du 29 novembre 2026 : **lecture unique** (comme le document) et **scan de suivi toutes les 5 minutes** (au lieu du seul scan vers 5').

| Élément | Règle appliquée | Réglage |
|---|---|---|
| T_P | Même calcul que le Plancher : plus grand total des scores atteignables de cote ≤ 8.00 (inclus). Liste vide : T_P absent. | `plancher_plus.score_odds_limit` |
| T_U | À 0-0 : Under 2.5 → buts (échelle A). Avec au moins un but : Under 4.5 → buts de plus (échelle B) + buts marqués. Cote absente ou verrouillée : T_U absent. | `plancher_plus.under25_scale`, `plancher_plus.under45_scale` (**provisoires**) |
| Échelle A | moins de 1.40 → 1 ; 1.40 à 2.49 → 2 ; 2.50 à 3.49 → 3 ; 3.50 à 4.49 → 4 ; 4.50 et plus → 5. Réglage : liste des bornes `[1.4, 2.5, 3.5, 4.5]`, borne incluse dans le palier supérieur. | idem |
| Échelle B | moins de 1.35 → 1 ; 1.35 à 1.99 → 2 ; 2.00 à 2.99 → 3 ; 3.00 et plus → 4. Réglage : `[1.35, 2, 3]`. | idem |
| N | min(T_P, T_U). Une seule lecture : on la prend, « lecture unique » au Journal avec la source manquante. Aucune : rien. \|T_P − T_U\| > 1 : « confiance faible » (affiché, pas bloqué). | `plancher_plus.reading_gap_max` |
| Pari | **Central** Over (N − 0.5) ou **prudent** Over (N − 1.5), un seul selon le réglage (point ouvert 6, **provisoire**, central par défaut). Ligne déjà acquise, déjà posée par le Plancher+ sur ce match ou sans cote : écartée, raison au Journal. Cote < 1.25 : « valeur faible ». | `plancher_plus.bet_line`, `plancher_plus.low_value_odds` |
| Scans | **Départ** : 1re mi-temps, minute 3 à 11. **Suivi** : toutes les 5 minutes de jeu après le scan précédent, en 1re et 2e mi-temps (premier scan d’un match suivi après la 11e). **Pause** : statut mi-temps, indépendant de F121-E2. Jamais au relevé d’un but. | `plancher_plus.depart_minute_from/to`, `plancher_plus.scan_suivi_enabled`, `plancher_plus.suivi_interval_minutes`, `plancher_plus.scan_pause_enabled` |
| Suivi et pause | Logique de `scan_pause()` avec N de référence = dernier N calculé : buts ≥ N de référence → un but de plus Over (g + 0.5) s’il reste au moins un but, sinon rien ; même N → confirmer (pari reposé seulement s’il n’a jamais été posé, par exemple faute de cote) ; restant < 1 → rien ; sinon nouvelle suggestion. | — |
| Telegram | Titre « PLANCHER+ · scan … » : T_P, T_U (cote Under lue), N, action, pari et cote, lecture unique, confiance faible. Désactivable : Journal seulement. | `plancher_plus.notify` |
| Journal | Ligne « Plancher+ » par scan : minute, score, T_P et nombre de scores à ce total, T_U, cote et échelle, N, N de référence, confiance faible, lecture unique, action, pari et cote ou pari écarté. Colonnes de test sans décider : Plancher élargi (scores ≤ 9.00) et buts de plus selon l’Under (1/cote de chaque ligne, par différence). | `plancher_plus.wide_score_odds_limit` |
| Résultat | Option `plancher_plus_central` ou `plancher_plus_prudent`, notée à la fin du match comme le Plancher (gagnée si le total final dépasse la ligne), valable jusqu’à la fin du match, jamais invalidée par un but. | — |
| Statistiques | Tableau « Plancher et Plancher+ » : une colonne par pari (Plancher central, prudent ; Plancher+), avec paris, matchs, gagnés, perdus, taux, cote moyenne et **gain net pour une mise de 1** à la cote réelle. | — |

**Ajustements du 1er décembre 2026** (en attendant la réponse du client, après l’analyse des paris du 30 novembre ; « T_U ignoré » retiré le 2 décembre par la v5) :

- **T_U ignoré à partir de 3 buts** (`plancher_plus.under_ignored_from_goals` = 3, **provisoire**) : l’échelle B lit l’Under 4.5 comme des « buts de plus » sans tenir compte des buts marqués ; à 4-0, l’Under 4.5 veut dire « plus aucun but » (Benfica – Famalicão, 82e : Under 4.5 à 1.615 converti en +2 buts). À partir du seuil, T_U est calculé et écrit au Journal (« T_U ignoré (3 buts ou plus) ») mais **N = T_P seul** ; ni « lecture unique » ni « confiance faible ». T_P absent : rien.
- **Suivi toutes les 5 minutes désactivé** par défaut et en production (`plancher_plus.scan_suivi_enabled` = 0, réglage conservé) : il reste le scan de départ et le scan de la pause, comme le document. Coût : 4 requêtes par match au plus, souvent partagées avec le Plancher.

**Pas de doublon.** Le Plancher+ ne repose jamais une ligne qu’il a déjà posée sur ce match, quelle que soit la décision notée. Il ne tient pas compte des lignes du Plancher ni de l’option neutre : les deux modules proposent chacun leur pari pour pouvoir les comparer.

**Coût en requêtes.** Les lignes Over/Under viennent des mêmes appels que le Plancher : `odds/live?bet=25` et `bet=36`, 2 requêtes par passage où un scan est dû, communes à tous les matchs suivis et au Plancher. Pour un match seul : départ, environ 8 suivis en 1re mi-temps, la pause, environ 9 suivis en 2e mi-temps (temps additionnel compris), soit environ 19 scans et **jusqu’à 40 requêtes par match** (moins quand deux matchs ou le Plancher scannent au même passage). Les scores exacts (bet 23) sont lus de toute façon. Avec le suivi désactivé : départ et pause, 4 requêtes au plus.

**Compteur de requêtes API (1er décembre 2026).** Toutes les requêtes envoyées à API-Football sont comptées par jour (UTC, comme la remise à zéro du quota) et par type (`fixtures (live)`, `fixtures/statistics`, `odds/live bet=23`…), quel que soit l’appelant, à partir des événements du client HTTP. Un échec de connexion est compté à part. Table `api_request_counts` ; affichage dans **Statistiques**, section « Requêtes API par jour » (14 derniers jours ou période filtrée). Le compteur ne bloque jamais un scan.

**Tests.** Les 10 exemples réels du document (Arsenal–Dortmund à Konyaspor–Besiktas) donnent exactement T_P, T_U, N et le pari du tableau ; les quatre cas de la pause (Pachuca, Anderlecht, Marseille, rien) sont testés, ainsi que le scan réel (départ, suivi, but, nouvelle suggestion), le partage des requêtes avec le Plancher, la lecture unique, le résultat et la comparaison.

## Score de confiance automatique (document client V12, 22 novembre 2026)

Un score de 0 à 100 par règle, puis la moyenne pondérée par les poids du profil actif (v11 et V11.9 : E1 25, C 20, F162-Bis 20, D 15, E2 10, C.2 10). Classe pure `ConfidenceScorer`, appelée par le moteur : le scan réel et le Testeur utilisent la même fonction. Le score et le détail par règle (score, poids, contribution, explication) sont conservés avec chaque évaluation (`opportunity_logs.confidence`) et affichés dans le Journal et le Testeur. **Il ne bloque aucune alerte** : l’étape « convergence » reste désactivée. Seuil de validation des profils « v11 » et « V11.9 » : **55 %** (score strictement supérieur, comme l’étape existante).

| Règle | Formule appliquée | Exemple vérifié par un test |
|---|---|---|
| F121-E1 | Écart le plus négatif des deux équipes ; (\|écart\| / 0.50) × 95, plafonné à 95 ; 0 si l’écart est >= 0 | −0.09 → 17.1 (17 dans le document, arrondi au dixième) ; −0.66 → 95 ; +0.18 → 0 |
| F121-C | Équipe désignée = celle qui a le **plus petit écart** ; 90 si une équipe est désignée et que le score n’est pas à égalité, 0 sinon (égalité au score, écarts égaux ou non calculables). Que l’équipe désignée mène ou soit derrière n’y change rien ; le score « 20 » du document n’est pas appliqué. **Interprétation retenue, exemple Espagne-Angleterre, à valider par le client.** | Espagne derrière (−0.29 contre +1.21) → 90 ; Arsenal (+0.18 contre +5.58) → 90 ; 1-1 → 0 |
| F162-Bis | Plus forte baisse des cotes du prochain but des deux équipes, sur la même fenêtre de tendance que le moteur (2 minutes ; après un but, variation depuis la première cote) ; baisse > 10 % = 95 ; 5 à 10 % (5 et 10 inclus) = 75 ; sinon 0 | −17 % → 95 ; −6.25 % → 75 ; +1.5 % → 0 |
| F121-D | Au moins 4 buts (`rules.open_match_min_goals`) ; deux scores suivants (h+1-a et h-a+1, par exemple 3-2 et 2-3 pour 2-2) ; 80 si les deux cotes sont <= 8.00 (inclus) ; sinon 0. **Confirmé par le client (22 novembre 2026).** Rennes-Racing (2-0) donne donc 0 | 3-2 à 6.00 et 2-3 à 8.00 → 80 |
| F121-E2 | Seulement à la mi-temps ; Under 2.5 dans la plage du moteur (1.15 à 1.40 inclus) = 85 ; < 1.15 = 30 ; > 1.40 = 0 ; hors mi-temps = 0 | 1.36 → 85 ; 1.40 → 85 ; 1.10 → 30 |
| F121-C.2 | Une équipe mène de 2 buts ou plus = 90 ; sinon 0 | 2-0 → 90 |

- **Exemple complet Arsenal-Everton (64e)** : 1-0 à 2.92, 2-0 à 3.10, 1-1 à 8.50, baisse de 17 % : E1 0, C 90 (18.0), F162-Bis 95 (19.0), D 0, E2 0, C.2 0 : **37.0 %** < 55 % (test unitaire). L’alerte F162-Bis reste envoyée, le score étant indicatif.
- Scores arrondis au dixième ; score final non calculé si le profil n’a aucun poids, ou s’il pondère une règle sans formule.
- Testeur : avec un profil choisi (test de combinaison), ses poids et son seuil ; sans profil, ceux du profil actif. Les scores ne se saisissent plus à la main.
- **Double Suggestion (F121-C + F121-X, section 7 du document)** : non modifiée, en attente des précisions du client.

## Résultat automatique des alertes, par option (21 novembre 2026)

Chaque alerte enregistre ses options (table `alert_options`) : **ciblée** « Prochain but [équipe] » (avec la cote du score suggéré), **neutre** « Un but de plus dans le match » (Over N), **Over 4.5** (F121-D) et **Over 0.5 en 2e mi-temps** (F121-E2). Pour chacune : décision de l’administrateur (jouée / ignorée / non renseignée), résultat (gagnée / perdue / annulée / en attente) et origine du résultat (automatique ou manuel).

| Option | Gagnée si… | Perdue si… |
|---|---|---|
| Ciblée | l’équipe désignée marque le **prochain but** après l’alerte | l’autre équipe marque d’abord, ou aucun but avant la fin de validité |
| Neutre | le **total final dépasse sa ligne** (Over = buts au moment de l’alerte + 0.5 ; corrigé le 25 novembre 2026) | sinon |
| Over 4.5 (F121-D) | le total final est de 5 buts ou plus | moins de 5 buts |
| Plancher central / prudent (Over N.5) | le total final dépasse la ligne | sinon |
| Over 0.5 2e MT (F121-E2) | au moins un but après l’alerte (donnée à la mi-temps), jusqu’à la fin du temps réglementaire (temps additionnel compris, prolongation exclue) | aucun but en 2e mi-temps |

- **Calcul** : à la fin du match (FT, AET, PEN, ou fin par absence du flux), à partir des scores déjà enregistrés à chaque relevé et du score final. Un but contre son camp compte pour l’équipe qui en profite (le score l’indique déjà). Quand le score redescend (but annulé), le dernier but de cette équipe est retiré : il ne compte ni pour la ciblée ni pour le total.
- **Match arrêté, abandonné, reporté ou annulé** (ABD, CANC, PST, AWD, WO) : toutes les options sont **annulées** et exclues des statistiques.
- **Deux buts des deux équipes entre deux relevés** (ordre incertain, seulement pour une option ciblée en attente) : **une seule** requête `/fixtures/events` du match terminé, uniquement pour un match ayant une alerte. Les penalties manqués et la séance de tirs au but (événements « Penalty Shootout ») sont ignorés, et les buts sont remis dans l’ordre des minutes. Pour un but contre son camp, API-Football indique l’équipe qui en profite : elle est reprise telle quelle (vérifié sur une réponse réelle : Canada–Maroc, Coupe du monde 2022, CSC de N. Aguerd attribué au Canada). Si la requête échoue, l’option reste « en attente », à noter à la main.
- **Consommation de quota** : 1 requête `fixtures?ids=` par match terminé **par absence du flux** (presque tous) ou par le plafond de 4 h 30, ayant des options à noter ; 0 si le flux donne le statut de fin ; 1 requête d’événements de plus dans le cas rare ci-dessus.
- **Correction manuelle** : l’administrateur peut corriger un résultat dans le Journal ; l’origine passe à « manuel » et le calcul automatique ne le remplace plus. Remettre « En attente » efface l’origine.
- **Alertes existantes** (migration) : une option est créée d’après la règle et la sélection de l’alerte (et l’option neutre si le message la mentionne). Le résultat déjà noté devient celui de l’option principale, origine « manuel ».
- **Statistiques** : taux = gagnées ÷ (gagnées + perdues), annulées et en attente exclues ; par règle et par type d’option, **séparément pour les résultats automatiques et les résultats notés à la main** (25 novembre 2026), et sur les seules options marquées « jouées ». Filtre par dates conservé (date de l’alerte).
- **Baisse de score suivie d’une remontée** : but annulé, ou erreur passagère du flux (Chicago – Charlotte : 1-1 affiché 0-1 à la 90e, final 1-2). Si les deux lectures donnent un résultat différent pour l’option ciblée, les événements du match départagent (1 requête) ; s’ils manquent ou ne correspondent pas au score final, l’option reste en attente (ou inchangée au recalcul). Over 0.5 en 2e mi-temps : en attente en cas de doute.
- **Score final officiel (25 novembre 2026)** : un match disparu du flux est évalué avec son score final demandé au fournisseur (2 matchs sur 53 avaient un dernier relevé différent : Chicago – Charlotte 0-1 au lieu de 1-2, RB Leipzig – Lens 2-1 au lieu de 3-1). S’il est indisponible ou si le match n’est pas terminé, le dernier relevé sert, comme avant.
- **Recalcul** : `php artisan results:recalculate` simule ; `--apply` écrit. Seuls les résultats automatiques gagnés ou perdus sont recalculés, jamais les manuels, en attente ou annulés ; un match sans score officiel est laissé inchangé. Sauvegarder la base avant.
- **Cas testé** : Neftchi – Al-Hilal, alerte à 2-2 (59e), but annulé (1-2), final 2-2 : Over 4.5 perdu.

- **Tirs au but** : jamais comptés. Le score relevé (champ `goals` d’API-Football) reste celui de la fin de la prolongation pendant et après la séance (vérifié : finale de la Coupe du monde 2022, `goals` 3-3, `score.penalty` 4-2) ; les événements de la séance sont exclus.

| Point confirmé par le client (21 novembre 2026) | Valeur | Paramètre |
|---|---|---|
| But contre son camp | Compte pour l’équipe adverse (celle qui en profite) | — |
| Validité du pari (options ciblée et neutre) | Jusqu’à la fin du match ; les 15 minutes ne concernent que l’expiration de l’alerte. Autre choix possible : pendant la durée de l’alerte | `results.bet_validity` = `match` |
| Prolongation | Comptée comme le temps réglementaire (sauf pour Over 0.5 en 2e mi-temps) | `results.count_extra_time` = activé |

## Les 10 situations (annexe section 7 et complément 2)

Tests : `backend/tests/Unit/AnnexSituationsTest.php`. Vitalité recalculée depuis les statistiques, tendance recalculée depuis la cote à T−2 min. **Les 10 passent.**

| N° | Match | Données clés | Décision obtenue | Attendu |
|---|---|---|---|---|
| 1 | Como – Man U, 45e | Mi-temps, Under 2.5 = 1.36 | Alerte Mi-temps (F121-E2) | ✓ |
| 2 | Real Madrid – Allemagne, 22e | Vitalité 50, tendance −3.2 %, écart −0.66 | Alerte Critique, Real (F121-E1) | ✓ |
| 3 | Grimsby – Cheltenham, 68e | Vitalité 70, tendance 0 %, écart −0.09 | Alerte Critique, Grimsby (F121-E1) | ✓ |
| 4 | Vallecano – Villarreal, 62e | Vitalité 80, tendance −4.4 %, écart +0.06 (Villarreal) | Alerte Haute, Villarreal | ✓ |
| 5 | Arsenal – Everton, 27e | Vitalité 70, tendance +1.6 % | Abstention (hausse) | ✓ |
| 6 | Arsenal – Everton, 64e | Vitalité 100, tendance −17.3 %, écart +0.18 | Alerte Critique, Arsenal (F162-Bis) | ✓ |
| 7 | Crewe – Wigan, 71e | Vitalité 60, tendance +1.6 %, écart +0.86 | Abstention (hausse) | ✓ |
| 8 | Rennes – Racing, 51e | 2 buts, vitalité 70, tendance 0 %, écart 0.00 | Abstention (écart nul) | ✓ |
| 9 | Atalanta – Frosinone, 43e | 2-2 (4 buts), 3-2 = 6.00, 2-3 = 8.00 | Pari neutre Over 4.5 (F121-D) | ✓ |
| 10 | Zagreb – NEC, 73e | 2-3 (5 buts), 3-3 = 3.25, 2-4 = 7.00 | Pari neutre Over 4.5 (F121-D) | ✓ |
