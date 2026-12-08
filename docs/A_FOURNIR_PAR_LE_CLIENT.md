# Informations à fournir avant la mise en réel

Dernière mise à jour : 20 novembre 2026, d’après `PRONOFOOT_Annexe_Phase1_Corrigee.pdf`.

## Décisions reçues dans l’annexe (appliquées)

Ces points ne sont plus à fournir : vitalité (barème, bornes incluses, minimum 41), tendance (cote du score suggéré, baisse de plus de 5 %), F121-E remplacée par F121-E1 (écart négatif → alerte Critique) et F121-E2 (Under 2.5 entre 1.15 et 1.40 à la mi-temps), F121-D à 8.00 inclus avec Over 4.5, seuil d’alerte du quota à 10 %, mode économie, arrêt à quota nul, suivi automatique des championnats majeurs. Le détail est dans [`DECISIONS_ANNEXE_PHASE1.md`](./DECISIONS_ANNEXE_PHASE1.md).

## Règles et décisions métier encore à confirmer

- **Mode Plancher (23 novembre 2026)** :
  - Scan de la pause = scan E2 : appliqué ainsi, l’alerte F121-E2 d’origine n’est plus envoyée à la mi-temps (signal journalisé sans décider). À confirmer.
  - Scan de départ à 3 minutes jamais testé, scan de la 60e « logique à confirmer » (points ouverts 1 et 2 du document).
  - Cotes en direct : la plupart des matchs n’ont qu’une ligne Over/Under ; le pari prudent sera souvent écarté faute de cote. Faut-il une autre source pour les lignes basses ?

- **Plancher+ (v5, 2 décembre 2026)** :
  - Points ouverts du document : « 12bis » du régime fermé, zone 1.60 à 1.70, seuil de 80 % pour l’Under 5.5, table des Totaux d’équipe, échelle B ; tous en réglages provisoires.
  - Les Totaux d’équipe sont lus en direct au scan de départ (paris 58 et 39) : il manque souvent l’Under 2.5 d’une équipe (12 matchs sur 29 l’avaient pour les deux, le 2 décembre). Faut-il lire aussi les cotes d’avant-match (paris 16 et 17, 1 requête par match) ?
  - Hypothèse « 0-0 ≤ 8.00 avant le match » : relevée au scan de départ (pas de cotes d’avant-match). À confirmer.
  - Section 11 (ciblé seulement si confiance ≥ 55 %) : pas appliquée, les seuils 30 % / 20 % restent en place.
  - Pari central (N − 0.5) ou prudent (N − 1.5) : central par défaut, à décider avec les premiers chiffres.
  - Suivi toutes les 5 minutes : désactivé le 1er décembre 2026 (départ et pause seulement, 4 requêtes au plus par match). Le réactiver coûte jusqu’à 40 requêtes par match seul.
  - Échelle B : elle ignore les buts déjà marqués (à 4-0, l’Under 4.5 veut dire « plus aucun but »). Depuis la v5, c’est le plafond qui protège ; l’ajustement « T_U ignoré à partir de 3 buts » est retiré.
  - T_P prend le total le plus haut des scores ≤ 8.00 : à la pause du 30 novembre, le pari central demandait souvent 2 buts de plus, à une cote de 1.80 à 1.90 (environ une chance sur deux). Est-ce bien le « plancher » voulu ?
  - Le Plancher+ ne tient pas compte des lignes posées par le Plancher : le même Over peut arriver deux fois, une par module.

- **Couverture du prochain but (8 décembre 2026)** : points ouverts du document v2, appliqués provisoirement.
  1. Mode par défaut : équilibré ; pondéré (70 % sur l'équipe choisie) en option. Le document propose « pondéré à 55 % de confiance et plus » : pas automatique, à confirmer.
  2. Arrondi : 50 F (réglable).
  3. Fin de match : F121-D déclenchée, ou buts marqués = plafond Plancher+ − 1 (proposition du document).
  4. Mi-temps : 0-0 et total Plancher+ de 1 ou 2 ; pas de couverture à partir de 3.
  5. Résultat final d'Al Hilal – Al Ain : à envoyer pour le journal.
  - Mise minimale du Smart Money Manager (5 000 F) : sans objet tant que le budget est saisi par l'admin.
- **Profil V11.9 v6.1 (7 décembre 2026)** :
  - Alerte forte (55 % et plus) : le neutre gagne 91,9 % (173 options), contre 86,7 % toutes tranches, avec une cote moyenne de 1,11. Le ciblé gagne 51,7 % (151), comme partout ailleurs. Le niveau ne rend donc pas le ciblé plus sûr. Détail dans `DECISIONS_ANNEXE_PHASE1.md`.
  - Gain du ciblé : depuis le 8 décembre 2026, la cote du marché « prochain but » est relevée à chaque alerte ciblée (+15 à +40 requêtes par jour pour 10 matchs). Le gain réel s'affiche dans Statistiques ; les alertes antérieures n'ont pas cette cote.
  - Une seule équipe à dix et les deux équipes en signal : neutre seul (l'équipe à onze n'est pas désignée à la place). À confirmer.
  - Verrou posé puis carton rouge pour l'équipe verrouillée : le verrou est levé et l'autre équipe peut être verrouillée. À confirmer.
- **Profil V11.9 v6 (3 décembre 2026)** :
  - Radar F122 : activer ? Coût estimé +1 300 requêtes par jour (10 matchs) à +2 300 (18 matchs), plafond à 80 % du quota. Économie possible : aux passages de 30 s, lire le score et la minute dans la réponse des cotes au lieu de la liste des matchs en direct (environ la moitié du surcoût).
  - Radar : faut-il le laisser agir sur les alertes tout de suite, ou d’abord 30 à 50 signaux au journal (recommandation du document) ? Radar Flash (20 % en 30 s) : à confirmer.
  - « Pression de son côté » : définition provisoire (plus de tirs + corners sur 10 minutes). Numéro de l’indice de pression (F124 est pris). Visibilité pour les abonnés Pro.
  - F121-D : 25 alertes passées étaient posées à 5 buts ou plus et comptées gagnées d’avance (Over 4.5 déjà acquis) : les statistiques F121-D d’avant le 3 décembre sont trop flatteuses.
  - Noms réels des matchs A et B de F121-K.

- **Ordre de décision** : le complément 2 donne les données complètes des 10 situations (toutes passent) et un pseudo-code. L’ordre appliqué s’en écarte sur neuf points (F121-E2 en premier, F121-D avant les écarts, étape « hausse », équipe désignée, tendance non calculable…) : voir le tableau de [`DECISIONS_ANNEXE_PHASE1.md`](./DECISIONS_ANNEXE_PHASE1.md). À confirmer.
- **Section 8 (annexe v3)** : la cote du pari neutre n’était connue que pour 82 alertes sur 417 ; avec « neutre seulement si sa cote existe », 284 alertes deviennent des abstentions. Faut-il afficher le neutre sans cote ?
- **Score de confiance** : sur 492 alertes, le pari ciblé gagne entre 45 et 52 % dans toutes les tranches ; le seuil de 30 % du pari ciblé ne le rend donc pas plus sûr. Le pari neutre passe de 70 % (sous 20 %) à 89 % (30 % et plus).
- **Verrou F162-Bis** : « plus de 10 % = critique, 5 à 10 % = haute » n’existe pas dans le code avant un but (toujours Critique) ; à préciser.
- **Règle des minutes restantes** (hors pseudo-code) : abstention s’il reste moins de 10 minutes ? Désactivée par défaut.
- **Convergence** : l’annexe ne la mentionne pas ; elle est calculée mais ne bloque plus les alertes. Faut-il la remettre dans l’ordre de décision ?
- **Baisse exactement égale à 5 %** : pas « plus de 5 % », donc pas de F162-Bis ; le moteur passe à l’écart.
- **Mode économie** :
  - un écart entre 1.50 et 2.00 est-il bien « calme » ?
  - un match est-il bien chaud dès que l’écart est < 1.50 ou que la cote baisse de plus de 5 % ?
  - l’alerte se déclenche-t-elle à 10 % inclus ?
  - en permanence, un match dont l’écart dépasse 2.00 n’est jamais scanné : est-ce voulu hors mode économie ?
- **Après un but (complément 4 appliqué)** : à confirmer — la vitalité ≤ 40 reste prioritaire au premier relevé après un but ; E2 et F121-D restent vérifiés avant ; si la cote n’est pas disponible au premier relevé, on attend le relevé suivant.
- **Module 3.6 — poids et scores des méthodes** : le CDC montre des poids 60 / 30 / 10 % pour « Écart directionnel / Vitalité / Tendance », qui ne sont pas des méthodes à score dans le moteur, et dit que « chaque méthode donne un score » sans formule. Fournir les méthodes à pondérer, leurs poids et la façon de calculer chaque score (0–100). En attendant, les poids restent vides et l’étape convergence reste désactivée.
- **Activation de la convergence** : faut-il l’ajouter à l’ordre de décision une fois les poids fournis ? Seuil de validation : 75 % (PRD) ou une autre valeur par profil ?
- **Matchs à écart > 2.00** : non scannés selon l’annexe ; le Journal note désormais une ligne à l’entrée dans cet état et une à la sortie. Cela suffit-il ?
- **Adresse e-mail** pour les alertes de quota : l’annexe cite l’e-mail, il faut une adresse. En attendant, les alertes de quota passent par le canal de notification (Telegram).
- Les formules de F121-K, F121-T, F121-X, F122, F124 et F126 : ces règles restent « non définies ».
- Confirmer les cadences de relance après but du TRD (15 secondes pendant 120 secondes).

Sans confirmation d’un paramètre nécessaire, le comportement reste l’abstention : aucune alerte n’est créée.

## Sources et pilotes réels

- **API-Football :** clé fournie et conservée dans `.env`. Liste live, statistiques par équipe et cotes de score exact (bet 23) sont mappées sur de vraies réponses. Un scan réel a été effectué le 13 novembre 2026 (voir `AVANCEMENT_PHASE1.md`).
- **Cote Under 2.5 (pari 36 « Over/Under Line »)** : capturée le 13 novembre 2026 et branchée pour F121-E2. Elle n’est demandée que lorsqu’un match suivi est à la mi-temps.
- **The Odds API :** le catalogue officiel des marchés ne documente pas les scores exacts en direct ; le pilote réel refuse de l’inventer. API-Football (`ODDS_DRIVER=api_football`) le remplace.
- Fournir un compte et un destinataire WhatsApp Business autorisés, ainsi qu’un modèle de message approuvé si nécessaire.
- **Telegram (branché)** : fournir le jeton d’un robot créé avec @BotFather et l’identifiant de la conversation de l’administrateur, à placer uniquement dans `.env` (`TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID`). Confirmer le format des messages (exemple de la section 5 du CDC) et l’envoi des messages « alerte expirée » et « but marqué ».
- **Abstention** : le message existe, mais il n’est pas envoyé automatiquement (un match peut s’abstenir toutes les 30 secondes). Faut-il l’envoyer, et dans quels cas ?
- WhatsApp reste `NON VÉRIFIÉ` : aucun appel ni format réel n’est branché.
- Confirmer l’offre API-Football retenue : le plan Pro donne 7 500 requêtes par jour ; le compte de test actuel en donne 100, ce qui ne permet pas de suivre 30 à 50 matchs en continu. Le quota n’est pas à configurer : PronoFoot le lit à chaque appel dans les en-têtes `x-ratelimit-requests-limit` et `x-ratelimit-requests-remaining`.
- **Déploiement (fait le 20 novembre 2026)** : PronoFoot tourne sur le VPS fourni, livré par une clé de déploiement GitHub. Restent à fournir : un **nom de domaine** pointant vers le serveur, pour activer HTTPS, et la durée de conservation des sauvegardes de la base et des instantanés.

Les clés API, jetons et identifiants doivent être remis et configurés exclusivement dans `.env`. Ne pas les envoyer dans un dépôt Git, un journal ou un rapport. Les captures sont enregistrées localement dans `backend/storage/feasibility/`, dossier ignoré par Git.
