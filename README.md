# 🪄 Atelier IA — Multi-agents d'amélioration de textes (Agnes AI)

> **Un seul fichier `index.php`** : backend PHP + base SQLite + interface web complète (SPA vanilla JS), sans framework, sans build, sans dépendance npm/composer.

**Atelier IA** est une plateforme self-hosted qui améliore des textes très longs (du court e-mail au manuscrit de plusieurs millions de caractères) en faisant travailler **une équipe d'agents IA spécialisés** en parallèle, puis en fusionnant, vérifiant et corrigeant leurs propositions. L'objectif central : **monter en qualité sans jamais trahir le fond** (aucun fait, chiffre, nom ou citation inventé).

- 🎯 **9 types de texte** pris en charge (discours politique, poème, article de presse, roman, essai, commercial, e-mail pro, juridique, généraliste)
- 🤖 **17 agents prédéfinis** dans la bibliothèque + création d'agents sur mesure
- 🔍 **Chaîne de production 5 rôles** : Ouvriers → Synthétiseur → Vérificateur → Accélérateur (+ Superviseur périodique)
- 📊 **Diff mot à mot**, édition manuelle bloc par bloc, relance unitaire, export `.txt` / `.md`
- 🧾 **Journal complet** de chaque prompt envoyé et de chaque réponse reçue de l'IA
- ⚙️ **Console d'administration** intégrée (`#/admin`) : prompts système, bibliothèque d'agents, types de texte, paramètres
- 🔑 **Rotation multi-clés API** (jusqu'à 10 clés Agnes) avec statistiques de succès/échec par clé

---

## Table des matières

1. [Prérequis](#1-prérequis)
2. [Installation rapide](#2-installation-rapide)
3. [Configuration de l'API Agnes](#3-configuration-de-lapi-agnes)
4. [Prise en main : le workflow en 6 étapes](#4-prise-en-main-le-workflow-en-6-étapes)
5. [Concepts & architecture du pipeline](#5-concepts--architecture-du-pipeline)
6. [Les types de texte (genres)](#6-les-types-de-texte-genres)
7. [La bibliothèque d'agents](#7-la-bibliothèque-dagents)
8. [Niveaux d'intensité et de qualité](#8-niveaux-dintensité-et-de-qualité)
9. [Interface utilisateur (routes & onglets)](#9-interface-utilisateur-routes--onglets)
10. [Console d'administration](#10-console-dadministration)
11. [Structure des données (SQLite)](#11-structure-des-données-sqlite)
12. [API interne : liste des actions](#12-api-interne-liste-des-actions)
13. [Paramètres techniques & constantes](#13-paramètres-techniques--constantes)
14. [Sécurité](#14-sécurité)
15. [Limites connues & dépannage](#15-limites-connues--dépannage)
16. [Arborescence du projet](#16-arborescence-du-projet)
17. [Licence](#17-licence)

---

## 1. Prérequis

| Composant | Version minimale | Rôle |
|---|---|---|
| **PHP** | 8.0+ (`declare(strict_types=1)`, fonctions fléchées `fn()`, typage strict retourné) | Backend applicatif |
| Extension **pdo_sqlite** | incluse par défaut | Bases de données |
| Extension **curl** | — | Appels à l'API Agnes |
| Extension **mbstring** | — | Traitement UTF-8 (`mb_strlen`, `mb_substr`) |
| Extension **iconv** | — | Slugification des titres pour l'export de fichier |
| Serveur web | Apache (mod_php / php-fpm) ou Nginx + php-fpm | Distribution |
| Droits d'écriture | sur le dossier `data/` (créé automatiquement) | Persistance |
| Navigateur | récent (Chrome/Edge/Firefox/Safari) — utilise `<dialog>`, CSS Grid, `fetch` | Interface |

Aucune base MySQL/PostgreSQL, aucun Composer, aucun Node.js. Le projet tient littéralement dans un fichier de ~1640 lignes.

Vérification rapide des extensions :

```bash
php -m | grep -Ei 'sqlite|curl|mbstring|iconv'
```

---

## 2. Installation rapide

```bash
# 1. Récupérer le code
git clone <url-du-depot> atelier-ia
cd atelier-ia

# 2. Déployer sur le serveur web (le dépôt ne contient qu'index.php)
sudo cp index.php /var/www/html/atelier/

# 3. Autoriser l'écriture sur data/ (créé automatiquement au premier lancement)
sudo mkdir -p /var/www/html/atelier/data
sudo chown -R www-data:www-data /var/www/html/atelier/data
sudo chmod 775 /var/www/html/atelier/data

# 4. Protéger l'accès (l'admin est SANS mot de passe par conception)
printf 'AuthType Basic\nAuthName "Atelier IA"\nAuthUserFile /etc/apache2/.htpasswd\nRequire valid-user\n' \
  | sudo tee /var/www/html/atelier/.htaccess
sudo htpasswd -c /etc/apache2/.htpasswd admin

# 5. Ouvrir https://votre-domaine/atelier/
```

**En local, sans serveur web :**

```bash
php -S localhost:8000
# puis ouvrir http://localhost:8000/index.php
```

**Nginx + php-fpm** : rien de spécifique (pas de rewrite nécessaire, tout passe par `index.php?action=…`). Pensez simplement à porter `max_execution_time` ≥ 140 s pour que les lots de production aillent au bout.

---

## 3. Configuration de l'API Agnes

Le projet fonctionne avec l'API compatible OpenAI d'**Agnes AI**.

1. Obtenez une ou plusieurs clés API (format `sk-…`).
2. Dans l'interface, cliquez sur **🔑 Clés : 0/10** (barre supérieure).
3. Collez vos clés, **une par ligne** (10 maximum — la rotation répartit la charge et contourne les quotas).
4. Cochez éventuellement **« Mémoriser sur cet appareil »** (les clés sont alors conservées dans le `localStorage` du navigateur — à ne pas faire sur un poste partagé).
5. Cliquez sur **🧪 Tester** : chaque clé reçoit une requête « Réponds uniquement par OK » ; l'état (✓/✗) et les compteurs cumulés OK/échecs s'affichent.

Par défaut, le modèle et l'endpoint sont configurés dans `default_config()` :

```php
'model'    => 'agnes-3.0-flash',
'api_base' => 'https://apihub.agnes-ai.com/v1',
```

Ils sont modifiables depuis **Admin → 🎛 Paramètres** (section `params`, persistée dans `master.db`). L'appel utilise le standard `/chat/completions` avec `Authorization: Bearer <clé>`.

**Bonnes pratiques :**
- Plusieurs clés = production plus rapide (les ouvriers d'un même bloc utilisent des clés différentes, voir `call_ai_parallel`).
- Les statistiques par clé (`key_stats`) aident à identifier une clé épuisée/hors quota.
- En cas d'échec, `call_ai` réessaie séquentiellement sur les autres clés (jusqu'à 10 tentatives).

---

## 4. Prise en main : le workflow en 6 étapes

### Étape 1 — Créer un projet (`#/new`)
Collez votre texte (ou glissez-déposez un fichier `.txt`/`.md`). Le texte est **envoyé par morceaux de 120 000 caractères** (`project_chunk`), ce qui autorise des documents de plusieurs mégaoctets sans limite POST. Une base SQLite dédiée `data/p_<id>.db` est créée pour le projet. Statistiques en direct affichées : caractères, mots, nombre de blocs estimé.

Options initiales : titre, type de texte (**« 🔎 Détection automatique par l'IA »** par défaut), niveau de transformation, objectif en une phrase.

### Étape 2 — L'ANALYSTE diagnostique
L'agent *Analyste* lit le **début (3 500 car.), le milieu (1 500 car.) et la fin (1 500 car.)** du texte, ainsi que des statistiques objectives (mots, paragraphes, longueur moyenne de ligne, ratio de lignes courtes — indicateur de versification). Il répond en JSON strict :

```json
{
  "genre": "discours_politique",
  "langue": "fr",
  "resume": "…",
  "ton_actuel": "…", "public_cible": "…",
  "points_forts": ["…"], "points_faibles": ["…"],
  "ton_suggere": "…", "tons_suggeres": ["…"], "objectifs_suggeres": ["…"],
  "agents": [{"lib": "humaniste"}, {"nom": "…", "icone": "🎯", "prompt": "…", "temperature": 0.7}],
  "explication_equipe": "…"
}
```

Il compose une **équipe de 3 à 6 agents** (en privilégiant la bibliothèque ; un agent sur mesure n'est créé que si aucun agent existant ne couvre le besoin). Si l'analyse échoue (IA indisponible, JSON illisible), **l'équipe par défaut du genre est appliquée** et un avertissement est stocké — le flux n'est jamais bloqué.

### Étape 3 — Ajuster le brief & l'équipe (onglet **🧭 Brief & agents**)
- **Cahier des charges** : ton souhaité (avec puces de tons suggérés cliquables), public visé, objectifs d'amélioration (puces sélectionnables), niveau de transformation, longueur (conserver ±10 % / raccourcir −20 % / étoffer +20 %), éléments à préserver à l'identique (noms propres, chiffres & dates, citations, structure & titres, vers & rimes, formules signatures), consignes libres (**prioritaires sur tout le reste**), niveau de qualité, taille des blocs (0 = automatique selon le genre).
- **Équipe d'agents** : activer/désactiver (interrupteur), réordonner (↑↓), supprimer, ajouter depuis la bibliothèque ou créer un agent personnel. Chaque prompt est éditable, avec réglage de créativité (température 0 → 1,2).

### Étape 4 — Découpage & production (onglet **⚙️ Production**)
**🚀 Préparer les blocs & lancer** (`project_prepare`) découpe le texte en blocs cohérents (`split_blocks`) : découpe d'abord sur les paragraphes, puis sur les phrases si un paragraphe dépasse 1,3× la cible, en respectant la ponctuation finale (`. ! ? … »`). Les blocs sont insérés en table `blocks` avec le statut `pending`.

Ensuite, chaque appel **`step`** traite autant de blocs que le budget temps le permet :

```
Boucle while (budget restant > 25 s) :
   prendre le premier bloc pending
   → OUVRIERS EN PARALLÈLE (curl_multi, ≤ max_workers agents, une clé différente chacun)
   → SYNTHÉTISEUR : fusionne les meilleures propositions en une version unique
   → VÉRIFICATEUR : contrôle fidélité/cadre/qualité → verdict + SCORE: X/10
   → si score < seuil : ACCÉLÉRATEUR corrige les faiblesses, puis re-vérification
     (répété jusqu'à `passes` fois selon le niveau de qualité)
```

Tous les 5 blocs terminés (`supervisor_every`), le **SUPERVISEUR** produit un bilan qualité en 3 puces, versé au journal.

Deux modes de pilotage :
- **⏭ Traiter un lot** : un clic = un lot (~55 s de travail).
- **⚡ Mode auto** : boucle côté client qui enchaîne les lots jusqu'à épuisement de la file (stop après 3 échecs consécutifs).

L'onglet affiche en continu (polling toutes les 3 s) : barre de progression, compteurs total/OK/erreurs, durée du dernier lot, tableau des blocs avec score, journal live des agents, état des clés.

### Étape 5 — Résultat & retouches (onglet **📄 Résultat**)
- Vue **bloc par bloc** (paginée, 8/page) ou **texte final** complet.
- **Diff visuel mot à mot** (algorithme LCS, `ins` vert / `del` rouge) — désactivé automatiquement au-delà de 360 000 paires pour rester fluide.
- Par bloc : ✏️ **éditer manuellement**, ↩ **rétablir l'original**, 🔁 **relancer** (remet le bloc en file), ℹ️ **voir l'analyse du vérificateur** (verdict complet + scores successifs).
- Export : **⬇ .txt**, **⬇ .md** (avec titre H1), version **améliorée** ou **originale**, copie directe dans le presse-papiers. Nom de fichier slugifié, suffixe `-ameliore` / `-original`.
- Les blocs encore en erreur sont rendus avec leur texte original : **l'export est toujours complet**.

### Étape 6 — Journal IA (onglet **🧾 Journal**)
Tableau de tous les appels IA du projet (agent, bloc, durée, clé utilisée, aperçu réponse, ✅/❌), filtrable par agent. Un clic ouvre le **prompt complet** (rôles `[SYSTEM]` / `[USER]` concaténés) et la **réponse brute** — indispensable pour auditer ce qui a réellement été demandé au modèle.

---

## 5. Concepts & architecture du pipeline

### Les 5+1 rôles IA

| Rôle | Prompt système (modifiable en admin) | Température | Fonction |
|---|---|---|---|
| **Analyste** | `prompts.analyst` | 0,3 | Diagnostic (genre, points forts/faibles) + composition de l'équipe. Sortie JSON obligatoire. |
| **Ouvriers** (N en parallèle) | prompt de l'agent **+ garde-fous + brief** | propre à chaque agent | Chacun réécrit le bloc selon sa spécialité. |
| **Synthétiseur** | `prompts.synthesizer` | 0,5 | Fusionne les propositions en une version finale cohérente ; écarte ce qui trahit l'original. |
| **Vérificateur** | `prompts.verifier` | 0,2 | Compare original/nouveau : fidélité, respect du cadre, qualité, cohérence. Rend ≤4 puces, puis `FIDELITE: OK` ou `FIDELITE: ALERTE (…)`, puis **dernière ligne exacte** `SCORE: X/10`. Une alerte de fidélité plafonne le score à 5. |
| **Accélérateur** | `prompts.accelerator` | 0,5 | Seconde passe ciblant les faiblesses signalées ; rétablit tout élément déformé. |
| **Superviseur** | `prompts.supervisor` | 0,4 | Bilan macro toutes les N fins de bloc (3 derniers textes améliorés, tronqués à 900 car.). Non bloquant. |

### Les garde-fous (`prompts.guardrails`)
Injectés dans les prompts des ouvriers, du synthétiseur et de l'accélérateur — **règles absolues** :

> n'invente aucun fait, chiffre, date, nom ni citation absents du texte ; conserve le sens, les idées et la structure globale (sauf demande contraire du cadre) ; garde la langue du texte ; conserve les noms propres et les chiffres ; ne commente pas, n'ajoute ni préambule, ni notes, ni balises ; conserve les paragraphes (lignes vides) et le formatage (titres, listes, vers) ; réponds uniquement par le texte réécrit.

### Le brief (`build_brief()`)
Bloc de contexte construit à partir des préférences et de l'analyse, ajouté à **tous** les prompts de production :

```
CADRE DU PROJET
- Type de texte : Discours / texte politique
- Règles du genre : <règles du genre>
- Ton souhaité : …
- Public visé : …
- Objectifs : … ; …
- INTENSITÉ : AMÉLIORATION ÉQUILIBRÉE. Reformule librement les passages faibles…
- Longueur : Conserve une longueur proche de l'original (±10 %).
- À préserver à l'identique : noms propres, chiffres et dates, citations
- Consignes de l'utilisateur (prioritaires) : …
- Contexte du texte : <resume de l'analyste>
```

### Continuité inter-blocs
Pour éviter les ruptures de style aux jonctions, chaque ouvrier reçoit la **fin du bloc précédent** (`prev_tail()`, `context_chars` = 500 car. par défaut) avec la consigne explicite : *« pour la continuité — ne pas réécrire ni répéter »*. Le contexte prend le texte **amélioré** s'il existe, sinon l'original.

### Robustesse de sortie (`clean_output()`)
- Suppression des fences Markdown ```` ``` ```` résiduels.
- Retrait d'une éventuelle ligne d'introduction (`Voici… :`, `Texte :`, `Version :`, `Proposition :`, `Réécriture :`, `Je propose :`) quand elle précède le contenu.
- Extraction JSON tolérante (`extract_json`) : premier `{` → dernier `}`.

### Gestion des tokens
`block_tokens()` dimensionne `max_tokens` selon la taille réelle du bloc :

```php
clampi((int)ceil(mb_strlen($text) / 2.6 * 1.5), 500, 4000)
```

soit ≈ 1 token pour 2,6 caractères, majoré de 50 % de marge, borné entre 500 et 4000.

### Parallélisme & retry
- `call_ai_parallel()` : `curl_multi`, **une clé différente par requête** (offset aléatoire circulaire), timeout adaptatif.
- `_force_key` utilisé par le test de clés (pas de fallback : on veut évaluer *cette* clé).
- En cas d'échec parallèle, retry **séquentiel ciblé** via `call_ai` avec un décalage de clé différent ; si l'ouvrier échoue définitivement, sa proposition est marquée `[indisponible]` — le bloc n'est pas perdu tant qu'au moins un agent a répondu.
- Verrouillage anti-concurrence : un bloc passé en `running` dont l'`updated_at` date de plus de **300 s** est remis en `pending` en début de `step` (reprise après timeout/crash).

### Budgétisation du temps (le point critique en shared hosting)
Une requête `step` ne doit jamais dépasser le `max_execution_time` du serveur :

```
start ─────────────── batch (55 s) ────────── hard limit (85 s)
   │  no new block if remaining < 25 s          │
   │  adaptive_timeout() = min(voulu, reste−3), plancher 8 s
   │  vérification sautée si reste < 18 s ; passe accélérateur si reste < 28 s
   └─ @set_time_limit(140) + CURL_TIMEOUT 90 s
```

`session_write_close()` est appelé pour toute action sauf `set_keys`, afin de **ne pas verrouiller la session PHP pendant les longs appels IA** (le polling simultané du tab Production reste fluide).

---

## 6. Les types de texte (genres)

Chaque genre porte : un libellé, une **taille de bloc** optimale, des **règles de spécialisation** injectées dans tous les prompts, et une **équipe par défaut**.

| ID | Libellé | Bloc | Équipe par défaut | Extrait des règles |
|---|---|---|---|---|
| `discours_politique` | Discours / texte politique | 1500 | humaniste, moderne, ecologique, mobilisateur, rhetorique | Rythme oral, phrases mobilisatrices, sans démagogie ni attaque personnelle. Conserve les positions politiques de l'auteur. |
| `poeme` | Poème / texte lyrique | 2500 | rythme_poetique, imagerie, correcteur | Respecte vers, strophes, rimes, métrique. **Ne transforme jamais un poème en prose.** |
| `article_presse` | Article de presse | 1800 | journalisme, rigueur_factuelle, clarte, correcteur | Faits/chiffres/noms/citations strictement respectés, aucune information ajoutée, pyramide inversée, ton neutre. |
| `roman_nouvelle` | Roman / nouvelle / récit | 2000 | narration, imagerie, clarte, correcteur | Intrigue, personnages, point de vue et temps verbal préservés. Montrer plutôt que dire. Aucun événement changé. |
| `essai_tribune` | Essai / tribune / rapport | 1800 | argumentation, clarte, rhetorique, correcteur | Thèse claire, arguments hiérarchisés, transitions logiques. Conserve la thèse de l'auteur. |
| `texte_commercial` | Texte commercial / marketing | 1200 | persuasion_pro, concision, clarte | Orienté bénéfices, appel à l'action clair. Aucune promesse/chiffre/témoignage inventé, mentions légales inchangées. |
| `email_pro` | E-mail / courrier professionnel | 1500 | ton_pro, concision, correcteur | Courtoisie, objet clair, structure brève (contexte, demande, échéance). |
| `texte_juridique` | Texte juridique / administratif | 1200 | juridique_clair, rigueur_factuelle, correcteur | **Ne modifie jamais la portée juridique**, les références d'articles, dates ni montants. |
| `autre` | Autre / généraliste | 1500 | clarte, correcteur, concision | Respecte l'intention, le registre et la structure de l'auteur. *(non supprimable)* |

Des genres personnalisés peuvent être créés dans **Admin → 📚 Types de texte** (label, taille de bloc, règles, ids des agents par défaut).

---

## 7. La bibliothèque d'agents

17 agents prédéfinis (éditables/ajoutables/supprimables en admin, 60 max). `genres` vide = utilisable sur tous les types de texte.

| ID | Nom | Icône | Temp. | Genres ciblés | Spécialité |
|---|---|---|---|---|---|
| `correcteur` | Correcteur-réviseur | ✍️ | 0,2 | tous | Orthographe, grammaire, conjugaison, ponctuation, typographie française (espaces insécables, « ») ; supprime les répétitions involontaires. Ne touche ni style, ni sens, ni structure. |
| `clarte` | Éditeur clarté & fluidité | 💡 | 0,5 | tous | Découpe les phrases trop longues, soigne les transitions, précise le vocabulaire, lève les ambiguïtés. Garde la voix de l'auteur. |
| `concision` | Spécialiste concision | ✂️ | 0,4 | tous | Redondances, périphrases et mots vides supprimés sans perdre idée ni nuance. |
| `humaniste` | Philosophe humaniste | 🤝 | 0,7 | discours, essai | Chaleur, inclusion, dignité, fraternité. Fond politique conservé. |
| `moderne` | Expert politiques modernes | 🚀 | 0,7 | discours, essai | Numérique responsable, sobriété, institutions agiles. |
| `ecologique` | Penseur écologie intégrale | 🌱 | 0,7 | discours, essai, commercial | Harmonie avec le vivant et les générations futures, sans moralisme. |
| `mobilisateur` | Stratège populaire | 📣 | 0,7 | discours | Clair, concret, porteur d'espoir et d'action, sans démagogie. |
| `rhetorique` | Maître de rhétorique | 🎙️ | 0,8 | discours, essai | Anaphores, antithèses, rythme ternaire, formules mémorables. **≤ 1 figure marquante par paragraphe.** |
| `argumentation` | Architecte de l'argumentation | 🏛️ | 0,5 | essai, discours | Thèse nette, arguments hiérarchisés, objections anticipées. Ne change pas la thèse. |
| `rythme_poetique` | Orfèvre du rythme | 🎼 | 0,8 | poème | Musicalité, sonorités, souffle. Respecte la forme. Jamais de prose. |
| `imagerie` | Créateur d'images | 🎨 | 0,85 | poème, roman | Abstractions → images sensorielles, métaphores fraîches, détails concrets. Évite les clichés. |
| `narration` | Directeur de narration | 📖 | 0,75 | roman | Voix narrative, rythme des scènes, dialogues crédibles, cohérence du point de vue. Aucun événement ajouté/supprimé. |
| `journalisme` | Rédacteur en chef | 📰 | 0,4 | presse | Attaque forte, pyramide inversée, verbes actifs, phrases courtes, sources attribuées. |
| `rigueur_factuelle` | Gardien de la rigueur | 🔍 | 0,2 | presse, essai, juridique | Aucune info ajoutée ; neutralise le partisan/non étayé ; chiffres, dates, noms, citations à l'identique. |
| `persuasion_pro` | Copywriter orienté bénéfices | 🎯 | 0,7 | commercial, e-mail | Bénéfices mis en avant, message crédible, CTA clair. Aucune promesse inventée. |
| `ton_pro` | Expert communication pro | 💼 | 0,4 | e-mail, commercial | Courtoisie, concision, structure contexte/demande/échéance, ton assuré et respectueux. |
| `juridique_clair` | Rédacteur juridique clair | ⚖️ | 0,2 | juridique | Syntaxe clarifiée, portée juridique/références/montants intacts. |
| `accessibilite` | Spécialiste lisibilité (FALC) | 🧩 | 0,4 | tous | Phrases courtes, mots simples, une idée par phrase, exemples concrets. |

> **Cas particulier — mode « Correction uniquement »** : si l'intensité choisie est `correction`, le pipeline **ignore l'équipe** et ne conserve que l'agent `correcteur` (cherché dans l'équipe, sinon réinjecté depuis la bibliothèque). Économie maximale d'appels et zéro reformulation.

---

## 8. Niveaux d'intensité et de qualité

### Intensité (`params.intensity`) — degré de liberté accordé à l'IA

| ID | Nom | Effet |
|---|---|---|
| `correction` | Correction uniquement | Orthographe/grammaire/ponctuation/typographie. Aucune reformulation. |
| `leger` | Polissage | Conserve les phrases de l'auteur ; retouche maladresses, répétitions, lourdeurs. Style et structure inchangés. |
| `modere` | Amélioration équilibrée *(défaut)* | Reformule les passages faibles, améliore rythme et précision, garde la voix et l'ordre des idées. |
| `profond` | Réécriture profonde | Pleine réécriture stylistique, réorganisation possible phrases/paragraphes, fond et faits respectés. |

### Qualité (`params.quality`) — profondeur du contrôle

| ID | Nom | Vérification | Passes accélérateur | Seuil |
|---|---|---|---|---|
| `rapide` | ⚡ Rapide | ❌ non | 0 | — |
| `standard` | ✅ Standard | ✔️ oui | 1 | score ≥ 7 |
| `premium` | 💎 Premium | ✔️ oui | 2 | score ≥ 8 |

Coût approximatif en appels IA par bloc : **Rapide** = N agents (+1 synthèse) · **Standard** = +1 vérif (+1 accél. +1 vérif si sous le seuil) · **Premium** = jusqu'à +2 cycles de correction.

---

## 9. Interface utilisateur (routes & onglets)

SPA sans rechargement, routage par hash :

| Route | Vue |
|---|---|
| `#/` | Accueil — grille des projets (badge genre, caractères, nb de blocs, barre de progression, %, erreurs, date relative, 🗑 suppression) ; écran d'accueil illustré si aucun projet |
| `#/new` | Création : zone de collage + dropzone fichier + préférences essentielles + suivi d'étapes (création → envoi → analyse) |
| `#/p/<id>/brief` | Diagnostic de l'analyste + cahier des charges + équipe d'agents |
| `#/p/<id>/prod` | Pilotage de production, tableau des blocs, journal live |
| `#/p/<id>/result` | Comparaison original/amélioré, diff, édition, export |
| `#/p/<id>/journal` | Journal des appels IA du projet |
| `#/admin[/<section>]` | Console d'administration |

Détails d'implémentation : délégation d'événements unique (`data-act` → map `A`), échappement systématique via `esc()` (protection XSS), toasts, `setBusy()` pour l'état des boutons, `history.replaceState` pour garder l'onglet courant dans l'URL, pollings nettoyés par `clearInterval` au changement de route. Thème sombre CSS custom properties, responsive (breakpoints 950 px / 850 px).

---

## 10. Console d'administration

Accessible sur `#/admin` — **sans mot de passe, volontairement** (usage prévu : instance privée ou protégée par le serveur).

| Section | Contenu |
|---|---|
| 📝 **Prompts système** | Les 6 prompts (garde-fous, analyste, synthétiseur, vérificateur, accélérateur, superviseur), chacun documenté ; badge « modifié » si différent du défaut |
| 🤖 **Bibliothèque d'agents** | CRUD des 17+ agents : id, nom, icône, prompt système, température, genres associés |
| 📚 **Types de texte** | CRUD des genres : label, taille de bloc, règles de spécialisation, ids des agents par défaut (`autre` verrouillé) |
| 🎛 **Paramètres** | `model`, `api_base`, `block_size`, `max_workers`, `score_threshold`, `context_chars`, `supervisor_every`, `default_temperature` |
| 🧪 **Avancé** | Édition JSON brute des sections `intensity` et `quality` + bouton **« Tout réinitialiser »** |
| 🧾 **Journal IA** | Tous les appels de tous les projets, filtres agent / erreurs uniquement |
| 🔑 **Clés** | Vue masquée des clés de la session (`ab12cd…wxyz`) + statistiques OK/échecs |

Chaque section dispose d'une barre collante **💾 Enregistrer / ↺ Valeurs par défaut**. Les personnalisations sont stockées sous la clé `settings.config` et **fusionnées** avec les défauts à chaud (`cfg()`) : une section absente retombe donc toujours sur les valeurs codées en dur. Un badge « personnalisé » signale les sections modifiées.

---

## 11. Structure des données (SQLite)

Dossier `data/` (créé automatiquement, muni d'un `.htaccess` *Require all denied* + `index.html` vide). Toutes les bases sont ouvertes en **WAL** avec `busy_timeout=8000 ms` et `PDO::ERRMODE_EXCEPTION`.

### `data/master.db`

```sql
projects(id TEXT PK, title TEXT, genre TEXT, chars INTEGER, created_at TEXT, updated_at TEXT)
settings(k TEXT PK, v TEXT)                 -- v = JSON de la config personnalisée {config: ...}
key_stats(id TEXT PK, ok INTEGER, fail INTEGER)   -- compteurs cumulés par empreinte de clé
calls(id INTEGER PK AUTOINCREMENT, project_id TEXT, block_idx INTEGER, agent TEXT,
      model TEXT, prompt TEXT, response TEXT, ok INTEGER, ms INTEGER, key_id TEXT, created_at TEXT)
```

### `data/p_<id>.db` — une base par projet (`<id>` = 10 hex, regex `^[a-f0-9]{10}$`)

```sql
meta(k TEXT PK, v TEXT)        -- JSON : prefs, analysis, stage ('draft'|'analyzed'|'ready'|'finished')
parts(i INTEGER PK, t TEXT)    -- fragments du texte source, reçus dans l'ordre (chunk i=0 purge la table)
agents(id TEXT PK, name, icon, prompt, temperature REAL, enabled INTEGER, position INTEGER)
blocks(id INTEGER PK AUTOINCREMENT, idx INTEGER UNIQUE, original TEXT NOT NULL, improved TEXT,
       analysis TEXT, status TEXT DEFAULT 'pending', attempts INTEGER, created_at TEXT, updated_at TEXT)
logs(id INTEGER PK AUTOINCREMENT, block_idx INTEGER, agent TEXT, message TEXT, created_at TEXT)
```

**Cycle de vie d'un bloc** : `pending` → `running` → `done` (avec `improved` + verdict dans `analysis`) ou `error` (message d'erreur dans `analysis`, relançable). Un bloc `running` vieux de >300 s est automatiquement récupéré.

**Purge du journal** : probabilité 1/30 à chaque écriture, les `calls` au-delà des 800 plus récents sont supprimés — la base ne grossit pas indéfiniment.

**Suppression d'un projet** : `unlink` de `p_<id>.db`, `.db-wal`, `.db-shm` + nettoyage des lignes `projects` et `calls` correspondantes.

---

## 12. API interne : liste des actions

Tout transite par `index.php?action=<nom>` (GET ou POST JSON). Réponse : JSON UTF-8 (`JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE`), ou `{"error": "…"}` avec HTTP 500.

| Action | Paramètres | Retour | Description |
|---|---|---|---|
| `set_keys` | `keys[]` (array ou string `\n,;`) | `ok, count, stats, total_max` | Définit les clés de la session (unique action gardant la session ouverte) |
| `get_keys` | — | `count, masked[], stats, total_max` | État des clés (empreintes masquées) |
| `test_keys` | — | `results[{id,ok,reply}], stats` | Test de validité de chaque clé (timeout 20 s) |
| `cfg_get` | — | `config, defaults, customized[]` | Config fusionnée + défauts bruts |
| `cfg_save` | `section`, `data` | payload `cfg_get` | Sauvegarde `prompts` \| `params` \| `intensity` \| `quality` \| `genres` \| `agent_library` (avec bornage/assainissement) |
| `cfg_reset` | `section` (`all` = tout) | payload `cfg_get` | Retour aux valeurs par défaut |
| `projects_list` | — | `projects[]` (+`progress`) | Liste des projets, triés par activité |
| `project_create` | `title`, `prefs` | `ok, id` | Crée la base du projet |
| `project_chunk` | `id`, `i`, `text` | `ok, chars` | Reçoit un morceau du texte |
| `project_get` | `id` | `project` (payload complet) | Titre, chars, stage, prefs, analysis, agents, counts |
| `project_save` | `id`, `title`, `prefs`, `agents` | `project` | Persistance du brief et de l'équipe |
| `project_analyze` | `id`, `keep_agents` | `project` | Lance l'AGENT ANALYSTE |
| `project_prepare` | `id` | `project` | Découpe en blocs (`pending`), purge logs/blocs, stage `ready` |
| `project_delete` | `id` | `ok` | Supprime bases + journal |
| `status` | `id` | `counts, progress, blocks[], keys, key_stats, stage` | Avancement (scores extraits par regex `SCORE:\s*(\d+)`) |
| `step` | `id` | `ok, processed[{idx,status}], elapsed` | Traite un lot de blocs |
| `logs` | `id` | `logs[]` (200 derniers, chronologiques) | Journal des agents |
| `blocks_full` | `id`, `offset`, `limit` (1–30) | `blocks[], total, offset, limit` | Contenus complets paginés |
| `block_save` | `id`, `idx`, `improved` | `ok` | Édition manuelle (marque `(édité manuellement)`) |
| `block_retry` | `id`, `idx` ou `all_errors` | `ok` | Remet en file (`pending`) |
| `block_restore` | `id`, `idx` | `ok` | Rétablit l'original (`improved = original`) |
| `calls_list` | `project_id`, `agent`, `only_errors`, `limit` (1–300) | `calls[]` | Journal des appels IA (aperçu 140 car.) |
| `call_get` | `call_id` | `call` | Détail complet prompt/réponse |
| `export` | `id`, `which`=`improved`\|`original`, `format`=`txt`\|`md`, `inline` | **flux `text/plain`** | Téléchargement (hors JSON, `Content-Disposition` slugifié) |

**Assainissement systématique côté serveur** : longueurs bornées (`sanitize_prefs` : tone/audience 200, notes 4000, objectifs ≤12×80, preserve whitelist, block_size 400–6000), ids slugs ([a-z0-9_]), températures clampées 0–1,2, ≤12 agents par projet, ≤60 agents en bibliothèque, SQL partout en requêtes préparées.

---

## 13. Paramètres techniques & constantes

```php
const DATA_DIR           = __DIR__ . '/data';   // dossier des bases
const MASTER_DB          = DATA_DIR . '/master.db';
const MAX_KEYS           = 10;                  // clés API simultanées
const MAX_ATTEMPTS       = 10;                  // tentatives max par appel (rotation de clés)
const BATCH_MAX_DURATION = 55.0;                // s : pas de nouveau bloc au-delà
const HARD_DURATION      = 85.0;                // s : plafond dur d'un « step »
const CURL_TIMEOUT       = 90;                  // s : timeout HTTP unitaire
```

Autres valeurs notables : `@set_time_limit(140)` sur les actions, `CONNECTTIMEOUT` cURL 12 s, chunk d'upload 120 000 car., extraits analyste 3500/1500/1500 car., prompt/réponse journalisés tronqués à 14 000 car., conservation de ~800 appels, `PRAGMA busy_timeout=8000`, `journal_mode=WAL`, session `cookie_httponly` + `SameSite=Lax`, `error_reporting(E_ALL)` avec `display_errors=0`.

---

## 14. Sécurité

**Ce qui est protégé :**
- 🔒 Le dossier `data/` reçoit automatiquement un `.htaccess` interdisant tout accès HTTP (directives `mod_authz_core` et legacy) + un `index.html` vide contre le listing de répertoire.
- 🔒 Les identifiants de projet sont validés par regex stricte `^[a-f0-9]{10}$` avant tout usage → **pas de traversée de chemin** vers les fichiers `.db`.
- 🔒 Toutes les requêtes SQL utilisent des requêtes préparées.
- 🔒 L'ensemble des sorties HTML côté client passe par `esc()` (XSS) ; les entrées sont tronquées/blanchies côté serveur.
- 🔒 Les clés API ne sortent jamais en clair : seules des empreintes `substr(0,6)…substr(-4)` (ou `k_<md5[0,6]>`) sont exposées au frontend et dans le journal.
- 🔒 Cookies de session `HttpOnly` + `SameSite=Lax`.

**⚠️ Ce qui ne l'est PAS — à lire avant toute mise en ligne :**
1. **L'administration (`#/admin`) n'a aucun mot de passe** (choix assumé, documenté en tête du fichier). Toute personne atteignant l'URL peut modifier les prompts système, les modèles, l'endpoint API et lire **tout le journal des appels**, donc **les textes des utilisateurs**.
2. **Les projets sont accessibles par URL** : connaître `#/p/<id>` suffit (l'id est aléatoire mais non secret au sens cryptographique fort).
3. **Les clés API vivent dans la session PHP** (et potentiellement dans le `localStorage` si l'option est cochée).

**Recommandations de déploiement :**

```apache
# .htaccess à la racine — protection de l'ensemble par mot de passe
AuthType Basic
AuthName "Atelier IA"
AuthUserFile /etc/apache2/.htpasswd
Require valid-user
```

```bash
htpasswd -c /etc/apache2/.htpasswd admin
```

- Restreindre par IP (`Require ip 203.0.113.0/24`) ou exposer uniquement sur un VPN/Tailscale.
- Servir en **HTTPS** obligatoire (les clés transitent en en-tête `Authorization`).
- Pour un usage multi-utilisateurs authentifié, il faudrait ajouter une couche comptes/utilisateurs (non prévue dans cette version mono-poste).
- Sauvegarder `data/` (c'est l'intégralité des projets, réglages et journaux) ; exclure `data/` du dépôt Git.

---

## 15. Limites connues & dépannage

| Symptôme | Cause probable | Solution |
|---|---|---|
| « Réponse de l'analyste illisible : équipe par défaut appliquée » | Modèle sorti du format JSON | Rien à faire : repli automatique sur l'équipe du genre ; relancer « 🔄 Ré-analyser » |
| « Tous les agents ont échoué (vérifiez vos clés ou le quota) » | Clés invalides/expirées/hors quota | **🧪 Tester** les clés, en ajouter, vérifier le solde Agnes |
| « Identifiant de projet invalide » / « Projet introuvable » | Base absente, `data/` non accessible en écriture | Vérifier `chmod 775 data/` et le user PHP |
| « cURL: aucun contenu » / timeouts fréquents | Réseau lent, `max_execution_time` insuffisant | Augmenter `max_execution_time` (≥140 s) et réduire `max_workers` ou la taille de bloc |
| Progression bloquée sur un bloc `running` | Process interrompu | Automatique : remise en file après 300 s, ou **↻ Relancer les erreurs** |
| Diff absent sur un gros bloc | Seuil 360 000 paires de tokens dépassé | Normal (performance) ; basculer la case « Voir les modifications » ou comparer manuellement |
| Poème converti en prose | Genre mal détecté | Forcer **Type de texte = Poème** + cocher « Vers & rimes » dans *À préserver*, puis ré-analyser |
| Résultats effacés après un nouveau lancement | `project_prepare` recrée tous les blocs | Confirmer seulement si voulu ; exporter avant toute relance globale |
| Erreur « base verrouillée » | Accès concurrents WAL | Réessayer (busy_timeout 8 s) ; éviter deux `step` simultanés sur le même projet |
| `iconv` manquant (export) | Extension absente | Installer `php-iconv` ou laisser le titre ASCII |

**Note de conception** : certains réglages fins (`intensity`, `quality`) ne sont modifiables qu'en JSON dans Admin → 🧪 Avancé, pour garder l'UI principale simple.

---

## 16. Arborescence du projet

```
.
├── index.php          ← 100 % de l'application (backend PHP + CSS + JS embarqués)
├── README.md          ← ce fichier
└── data/              ← créé au premier lancement (à ne pas versionner)
    ├── .htaccess      ← « Require all denied » (généré)
    ├── index.html     ← anti-listing (généré)
    ├── master.db      ← projets, settings, key_stats, journal calls
    ├── master.db-wal / -shm
    └── p_a1b2c3d4e5.db  ← un fichier par projet (meta, parts, agents, blocks, logs)
```

Organisation interne de `index.php` (repérée par les séparateurs de commentaires) :

```
1. En-tête : docblock, déclarations, session, constantes
2. default_config()        → params, prompts, intensity, quality, genres, agent_library
3. Données / bases SQLite  → ensure_data_dir, open_sqlite, master, project_db, meta_get/set, log_p
4. Config fusionnée        → stored_config, cfg(), cfg_payload()
5. Session & clés          → clean_keys, get/set_keys, key_id, track_key_result, key_stats_public
6. Utils                   → body, param, extract_json, clean_output, split_blocks, text_features, block_tokens
7. Préférences / agents    → default_prefs, sanitize_prefs/agents, save/get_agents, resolve_agents
8. Appels AGNES            → ai_ctx, ai_log, _make_handle, _parse_response, call_ai, call_ai_parallel
9. Routage                 → $action → handle_action() (switch)
10. Actions                → clés, config/admin, projets, analyse, préparation
11. Production             → act_status, prev_tail, build_brief, act_step, process_block, act_logs
12. Blocs & export         → blocks_full, block_save/retry/restore, act_export
13. Journal IA             → act_calls_list, act_call_get
14. INTERFACE              → <!doctype html> : <style> thème sombre, <dialog>, <script> SPA
```

---

## 17. Licence

Projet personnel publié tel quel. Ajoutez ici le fichier `LICENSE` de votre choix (MIT/GPL recommandés si vous souhaitez le partager). Assurez-vous de respecter les conditions d'utilisation de l'API Agnes AI, et rappelez-vous que **la responsabilité du contenu produit revient à l'utilisateur final** — l'outil ne remplace pas une relecture humaine, notamment pour les textes juridiques, journalistiques ou médicaux.

---

<sub>🪄 *Atelier IA — un fichier, une équipe d'agents, zéro fait inventé.* Documenté d'après la lecture complète de `index.php` (1640 lignes).</sub>
