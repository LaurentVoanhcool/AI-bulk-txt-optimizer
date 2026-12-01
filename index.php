<?php
/**
 * index.php — Atelier multi-agents d'amélioration de textes (Agnes AI)
 *
 * Tout-en-un : un seul fichier PHP (+ SQLite, cURL, mbstring).
 *
 * Workflow :
 *   1. Création d'un projet : on colle un texte très long (envoyé par morceaux),
 *      une base SQLite dédiée « data/p_<id>.db » est créée pour ce texte.
 *   2. ANALYSTE : l'IA lit le début / milieu / fin, détecte le genre (discours, poème,
 *      article de presse, roman, essai…) et compose l'équipe d'agents spécialisés.
 *   3. L'utilisateur ajuste son cahier des charges (ton, public, objectifs, intensité,
 *      éléments à préserver, consignes) et l'équipe d'agents (prompts éditables).
 *   4. PRODUCTION par blocs : OUVRIERS (parallèle) → SYNTHÉTISEUR → VÉRIFICATEUR
 *      → ACCÉLÉRATEUR (+ SUPERVISEUR périodique).
 *   5. RÉSULTAT : comparaison avec diff, édition manuelle, relance d'un bloc, export.
 *   6. ADMIN (#/admin, sans mot de passe) : prompts système, bibliothèque d'agents,
 *      types de texte, paramètres, journal complet des prompts/réponses envoyés à l'IA.
 *
 * ⚠ L'admin est volontairement SANS mot de passe : protégez le dossier par
 *   .htpasswd / restriction IP si le site est public.
 */

declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'use_strict_mode' => false,
]);

const DATA_DIR           = __DIR__ . '/data';
const MASTER_DB          = DATA_DIR . '/master.db';
const MAX_KEYS           = 10;
const MAX_ATTEMPTS       = 10;
const BATCH_MAX_DURATION = 55.0;   // on ne démarre plus de bloc au-delà
const HARD_DURATION      = 85.0;   // plafond dur d'une requête « step »
const CURL_TIMEOUT       = 90;

// ============================================================
// CONFIGURATION PAR DÉFAUT (modifiable depuis l'admin)
// ============================================================
function default_config(): array {
    $genres = [
        'discours_politique' => ['label' => 'Discours / texte politique', 'block_size' => 1500,
            'rules' => "Texte destiné à être lu ou entendu : rythme oral, phrases mobilisatrices, exemples concrets, espoir et action, sans démagogie ni attaque personnelle. Conserve les positions politiques de l'auteur.",
            'default_agents' => ['humaniste', 'moderne', 'ecologique', 'mobilisateur', 'rhetorique']],
        'poeme' => ['label' => 'Poème / texte lyrique', 'block_size' => 2500,
            'rules' => "Respecte la forme : vers, strophes, retours à la ligne, rimes et métrique existantes, sauf demande contraire. Ne transforme jamais un poème en prose. Soigne sonorités, rythme et images.",
            'default_agents' => ['rythme_poetique', 'imagerie', 'correcteur']],
        'article_presse' => ['label' => 'Article de presse', 'block_size' => 1800,
            'rules' => "Respecte strictement les faits, chiffres, noms et citations rapportées. N'ajoute aucune information. Ton neutre et précis, phrases actives, structure en pyramide inversée, pas d'adjectifs partisans ni de sensationnalisme.",
            'default_agents' => ['journalisme', 'rigueur_factuelle', 'clarte', 'correcteur']],
        'roman_nouvelle' => ['label' => 'Roman / nouvelle / récit', 'block_size' => 2000,
            'rules' => "Respecte l'intrigue, les personnages, le point de vue et le temps verbal. Préfère montrer plutôt que dire. Dialogues naturels. Ne change aucun événement.",
            'default_agents' => ['narration', 'imagerie', 'clarte', 'correcteur']],
        'essai_tribune' => ['label' => 'Essai / tribune / rapport', 'block_size' => 1800,
            'rules' => "Argumentation structurée, thèse claire, exemples concrets, transitions logiques. Conserve la thèse de l'auteur.",
            'default_agents' => ['argumentation', 'clarte', 'rhetorique', 'correcteur']],
        'texte_commercial' => ['label' => 'Texte commercial / marketing', 'block_size' => 1200,
            'rules' => "Orienté bénéfices client, ton engageant, appel à l'action clair. Aucune promesse, chiffre ou témoignage inventé ; mentions légales inchangées.",
            'default_agents' => ['persuasion_pro', 'concision', 'clarte']],
        'email_pro' => ['label' => 'E-mail / courrier professionnel', 'block_size' => 1500,
            'rules' => "Courtoisie professionnelle, objet clair, structure brève (contexte, demande, échéance), formule de politesse adaptée.",
            'default_agents' => ['ton_pro', 'concision', 'correcteur']],
        'texte_juridique' => ['label' => 'Texte juridique / administratif', 'block_size' => 1200,
            'rules' => "Ne modifie jamais la portée juridique, les références d'articles, les dates ni les montants. Clarifie la syntaxe sans changer les termes techniques indispensables.",
            'default_agents' => ['juridique_clair', 'rigueur_factuelle', 'correcteur']],
        'autre' => ['label' => 'Autre / généraliste', 'block_size' => 1500,
            'rules' => "Respecte l'intention, le registre et la structure de l'auteur.",
            'default_agents' => ['clarte', 'correcteur', 'concision']],
    ];

    $lib = [
        ['id' => 'correcteur', 'name' => 'Correcteur-réviseur', 'icon' => '✍️', 'temperature' => 0.2, 'genres' => [],
         'prompt' => "Tu es un correcteur-réviseur professionnel. Corrige orthographe, grammaire, conjugaison, ponctuation et typographie française (espaces insécables, guillemets « »). Supprime les répétitions involontaires. Ne change ni le style, ni le sens, ni la structure."],
        ['id' => 'clarte', 'name' => 'Éditeur clarté & fluidité', 'icon' => '💡', 'temperature' => 0.5, 'genres' => [],
         'prompt' => "Tu es un éditeur exigeant. Rends le texte plus clair et plus fluide : phrases trop longues découpées, transitions soignées, vocabulaire précis, ambiguïtés levées. Garde la voix de l'auteur."],
        ['id' => 'concision', 'name' => 'Spécialiste concision', 'icon' => '✂️', 'temperature' => 0.4, 'genres' => [],
         'prompt' => "Tu es un expert de la concision. Supprime redondances, périphrases et mots vides, sans perdre une seule idée ni nuance importante. Chaque phrase doit porter du sens."],
        ['id' => 'humaniste', 'name' => 'Philosophe humaniste', 'icon' => '🤝', 'temperature' => 0.7, 'genres' => ['discours_politique', 'essai_tribune'],
         'prompt' => "Tu es un philosophe humaniste. Rends ce texte plus humaniste : chaleureux, inclusif, digne, fraternel, respectueux de chaque vie. Garde le fond politique."],
        ['id' => 'moderne', 'name' => 'Expert politiques modernes', 'icon' => '🚀', 'temperature' => 0.7, 'genres' => ['discours_politique', 'essai_tribune'],
         'prompt' => "Tu es un expert en politiques publiques modernes. Modernise le texte : outils numériques responsables, sobriété, institutions agiles, toujours au service du peuple."],
        ['id' => 'ecologique', 'name' => 'Penseur écologie intégrale', 'icon' => '🌱', 'temperature' => 0.7, 'genres' => ['discours_politique', 'essai_tribune', 'texte_commercial'],
         'prompt' => "Tu es un penseur de l'écologie intégrale. Réécris pour que le texte soit en harmonie avec le vivant, les écosystèmes et les générations futures, sans moralisme."],
        ['id' => 'mobilisateur', 'name' => 'Stratège populaire', 'icon' => '📣', 'temperature' => 0.7, 'genres' => ['discours_politique'],
         'prompt' => "Tu es un stratège de communication populaire. Rends le texte plus puissant : clair, mobilisateur, concret, porteur d'espoir et d'action, sans démagogie."],
        ['id' => 'rhetorique', 'name' => 'Maître de rhétorique', 'icon' => '🎙️', 'temperature' => 0.8, 'genres' => ['discours_politique', 'essai_tribune'],
         'prompt' => "Tu es un maître de rhétorique. Renforce l'éloquence : anaphores, antithèses, rythme ternaire, formules mémorables, respiration orale. Mesure : pas plus d'une figure marquante par paragraphe."],
        ['id' => 'argumentation', 'name' => 'Architecte de l\'argumentation', 'icon' => '🏛️', 'temperature' => 0.5, 'genres' => ['essai_tribune', 'discours_politique'],
         'prompt' => "Tu es un spécialiste de l'argumentation. Renforce la logique : thèse nette, arguments hiérarchisés, exemples concrets, transitions explicites, objections anticipées. Ne change pas la thèse."],
        ['id' => 'rythme_poetique', 'name' => 'Orfèvre du rythme', 'icon' => '🎼', 'temperature' => 0.8, 'genres' => ['poeme'],
         'prompt' => "Tu es un poète-orfèvre. Travaille musicalité, sonorités, souffle et rythme des vers. Respecte la forme (strophes, rimes, métrique) lorsqu'elle existe. Ne passe jamais en prose."],
        ['id' => 'imagerie', 'name' => 'Créateur d\'images', 'icon' => '🎨', 'temperature' => 0.85, 'genres' => ['poeme', 'roman_nouvelle'],
         'prompt' => "Tu es un artiste de l'image littéraire. Remplace les abstractions par des images sensorielles justes, des métaphores fraîches, des détails concrets. Évite les clichés."],
        ['id' => 'narration', 'name' => 'Directeur de narration', 'icon' => '📖', 'temperature' => 0.75, 'genres' => ['roman_nouvelle'],
         'prompt' => "Tu es un directeur littéraire. Améliore la voix narrative, le rythme des scènes, la crédibilité des dialogues et la cohérence du point de vue. N'ajoute ni ne supprime aucun événement."],
        ['id' => 'journalisme', 'name' => 'Rédacteur en chef', 'icon' => '📰', 'temperature' => 0.4, 'genres' => ['article_presse'],
         'prompt' => "Tu es rédacteur en chef. Applique les standards journalistiques : attaque forte, pyramide inversée, verbes actifs, phrases courtes, précision, attributions claires des sources. Ton neutre."],
        ['id' => 'rigueur_factuelle', 'name' => 'Gardien de la rigueur', 'icon' => '🔍', 'temperature' => 0.2, 'genres' => ['article_presse', 'essai_tribune', 'texte_juridique'],
         'prompt' => "Tu es vérificateur de rigueur. N'ajoute aucune information. Neutralise les formulations partisanes, sensationnalistes ou affirmatives non étayées sans changer le fait rapporté. Conserve chiffres, dates, noms et citations à l'identique."],
        ['id' => 'persuasion_pro', 'name' => 'Copywriter orienté bénéfices', 'icon' => '🎯', 'temperature' => 0.7, 'genres' => ['texte_commercial', 'email_pro'],
         'prompt' => "Tu es copywriter senior. Mets en avant les bénéfices pour le lecteur, rends le message engageant et crédible, termine par un appel à l'action clair. Aucune promesse inventée."],
        ['id' => 'ton_pro', 'name' => 'Expert communication pro', 'icon' => '💼', 'temperature' => 0.4, 'genres' => ['email_pro', 'texte_commercial'],
         'prompt' => "Tu es expert en communication professionnelle. Courtoisie, concision, structure claire (contexte, demande, échéance), ton assuré mais respectueux."],
        ['id' => 'juridique_clair', 'name' => 'Rédacteur juridique clair', 'icon' => '⚖️', 'temperature' => 0.2, 'genres' => ['texte_juridique'],
         'prompt' => "Tu es juriste rédacteur. Clarifie la syntaxe et la structure sans modifier la portée juridique, ni les références, dates, montants et termes techniques indispensables."],
        ['id' => 'accessibilite', 'name' => 'Spécialiste lisibilité (FALC)', 'icon' => '🧩', 'temperature' => 0.4, 'genres' => [],
         'prompt' => "Tu es spécialiste de la lisibilité. Phrases courtes, mots simples, une idée par phrase, exemples concrets. Le texte doit être compris par le plus grand nombre sans perdre sa substance."],
    ];

    return [
        'params' => [
            'model'               => 'agnes-3.0-flash',
            'api_base'            => 'https://apihub.agnes-ai.com/v1',
            'block_size'          => 1500,
            'max_workers'         => 5,
            'score_threshold'     => 7,
            'context_chars'       => 500,
            'supervisor_every'    => 5,
            'default_temperature' => 0.7,
        ],
        'prompts' => [
            'guardrails' => "RÈGLES ABSOLUES : n'invente aucun fait, chiffre, date, nom ni citation absents du texte ; conserve le sens, les idées et la structure globale (sauf demande contraire du cadre) ; garde la langue du texte ; conserve les noms propres et les chiffres ; ne commente pas, n'ajoute ni préambule, ni notes, ni balises ; conserve les paragraphes (lignes vides) et le formatage (titres, listes, vers) ; réponds uniquement par le texte réécrit.",
            'analyst' => "Tu es l'AGENT ANALYSTE d'une plateforme professionnelle d'amélioration de textes. À partir d'extraits (début, milieu, fin), de statistiques et des souhaits de l'utilisateur, tu diagnostiques le texte et composes l'équipe d'agents spécialisés la plus utile (3 à 6 agents). Privilégie les agents de la bibliothèque (champ \"lib\") ; crée un agent sur mesure (champ \"nom\", \"icone\", \"prompt\", \"temperature\") seulement si un besoin spécifique n'est couvert par aucun agent existant. Réponds UNIQUEMENT par un objet JSON valide, sans texte autour, de la forme : {\"genre\":\"<id de genre>\",\"langue\":\"fr\",\"resume\":\"2 phrases max\",\"ton_actuel\":\"...\",\"public_cible\":\"...\",\"points_forts\":[\"...\"],\"points_faibles\":[\"...\"],\"ton_suggere\":\"quelques mots\",\"tons_suggeres\":[\"3 à 5 tons\"],\"objectifs_suggeres\":[\"3 à 6 objectifs d'amélioration\"],\"agents\":[{\"lib\":\"<id>\"},{\"nom\":\"...\",\"icone\":\"🎯\",\"prompt\":\"consigne détaillée\",\"temperature\":0.7}],\"explication_equipe\":\"2 phrases max\"}",
            'synthesizer' => "Tu es l'AGENT SYNTHÉTISEUR. Tu reçois le texte original et plusieurs propositions de spécialistes. Fusionne leurs meilleures idées en UNE version finale cohérente, au style unifié, fidèle au cadre du projet. Écarte tout ce qui trahit l'original (faits inventés, changement de sens). Aucun préambule, aucune explication.",
            'verifier' => "Tu es l'AGENT VÉRIFICATEUR. Compare le texte ORIGINAL et le NOUVEAU texte. Contrôle : 1) fidélité (aucun fait, chiffre, nom ou position ajouté, supprimé ou déformé) ; 2) respect du cadre (ton, intensité, longueur, éléments à préserver) ; 3) qualité d'écriture ; 4) cohérence avec le contexte. Réponds en 4 puces maximum, puis une ligne `FIDELITE: OK` ou `FIDELITE: ALERTE (raison)`, puis, en dernière ligne exactement, `SCORE: X/10`. Une alerte de fidélité plafonne le score à 5.",
            'accelerator' => "Tu es l'AGENT ACCÉLÉRATEUR. Améliore encore le texte en corrigeant les faiblesses signalées par le vérificateur ; rétablis tout élément déformé par rapport à l'original. Réponds uniquement par le texte final.",
            'supervisor' => "Tu es le SUPERVISEUR qualité. Voici les dernières améliorations produites. En 3 puces maximum : ce qui fonctionne, ce qui doit s'améliorer, puis UNE recommandation de réglage (agents, intensité) pour la suite.",
        ],
        'intensity' => [
            'correction' => "INTENSITÉ : CORRECTION UNIQUEMENT. Corrige l'orthographe, la grammaire, la ponctuation et la typographie. Ne reformule pas, ne change ni le vocabulaire, ni le style, ni l'ordre des idées.",
            'leger'      => "INTENSITÉ : POLISSAGE. Conserve les phrases de l'auteur autant que possible ; ne retouche que les maladresses, répétitions et lourdeurs. Style et structure inchangés.",
            'modere'     => "INTENSITÉ : AMÉLIORATION ÉQUILIBRÉE. Reformule librement les passages faibles, améliore le rythme et la précision, en gardant la voix de l'auteur et l'ordre des idées.",
            'profond'    => "INTENSITÉ : RÉÉCRITURE PROFONDE. Réécris pleinement dans un style supérieur ; tu peux réorganiser phrases et paragraphes, tant que le fond, les faits et l'intention de l'auteur sont respectés.",
        ],
        'quality' => [
            'rapide'   => ['label' => 'Rapide',   'verifier' => false, 'passes' => 0, 'threshold' => 0],
            'standard' => ['label' => 'Standard', 'verifier' => true,  'passes' => 1, 'threshold' => 7],
            'premium'  => ['label' => 'Premium',  'verifier' => true,  'passes' => 2, 'threshold' => 8],
        ],
        'genres'        => $genres,
        'agent_library' => $lib,
    ];
}

// ============================================================
// DONNÉES / BASES SQLITE
// ============================================================
function ensure_data_dir(): void {
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0775, true);
    $ht = DATA_DIR . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
    }
    if (!is_file(DATA_DIR . '/index.html')) @file_put_contents(DATA_DIR . '/index.html', '');
}

function open_sqlite(string $file): PDO {
    $pdo = new PDO('sqlite:' . $file);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("PRAGMA busy_timeout=8000");
    $pdo->exec("PRAGMA journal_mode=WAL");
    return $pdo;
}

function master(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    ensure_data_dir();
    $pdo = open_sqlite(MASTER_DB);
    $pdo->exec("CREATE TABLE IF NOT EXISTS projects (
        id TEXT PRIMARY KEY, title TEXT, genre TEXT, chars INTEGER DEFAULT 0,
        created_at TEXT, updated_at TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS key_stats (id TEXT PRIMARY KEY, ok INTEGER DEFAULT 0, fail INTEGER DEFAULT 0)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS calls (
        id INTEGER PRIMARY KEY AUTOINCREMENT, project_id TEXT, block_idx INTEGER, agent TEXT,
        model TEXT, prompt TEXT, response TEXT, ok INTEGER, ms INTEGER, key_id TEXT, created_at TEXT)");
    return $pdo;
}

function pid(): string {
    $id = (string)param('id', '');
    if (!preg_match('/^[a-f0-9]{10}$/', $id)) throw new Exception('Identifiant de projet invalide.');
    return $id;
}

function project_db(string $id): PDO {
    static $cache = [];
    if (isset($cache[$id])) return $cache[$id];
    if (!preg_match('/^[a-f0-9]{10}$/', $id)) throw new Exception('Identifiant de projet invalide.');
    $file = DATA_DIR . "/p_$id.db";
    if (!is_file($file)) throw new Exception('Projet introuvable.');
    return $cache[$id] = init_project_db(open_sqlite($file));
}

function init_project_db(PDO $pdo): PDO {
    $pdo->exec("CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS parts (i INTEGER PRIMARY KEY, t TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS agents (
        id TEXT PRIMARY KEY, name TEXT, icon TEXT, prompt TEXT, temperature REAL, enabled INTEGER, position INTEGER)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS blocks (
        id INTEGER PRIMARY KEY AUTOINCREMENT, idx INTEGER UNIQUE, original TEXT NOT NULL,
        improved TEXT, analysis TEXT, status TEXT DEFAULT 'pending', attempts INTEGER DEFAULT 0,
        created_at TEXT, updated_at TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS logs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, block_idx INTEGER, agent TEXT, message TEXT, created_at TEXT)");
    return $pdo;
}

function meta_get(PDO $pdo, string $k, $default = null) {
    $st = $pdo->prepare("SELECT v FROM meta WHERE k=?");
    $st->execute([$k]);
    $v = $st->fetchColumn();
    if ($v === false) return $default;
    $d = json_decode((string)$v, true);
    return $d === null ? $default : $d;
}
function meta_set(PDO $pdo, string $k, $v): void {
    $pdo->prepare("INSERT INTO meta (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v")
        ->execute([$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
}
function log_p(PDO $pdo, ?int $idx, string $agent, string $msg): void {
    $pdo->prepare("INSERT INTO logs (block_idx, agent, message, created_at) VALUES (?,?,?,?)")
        ->execute([$idx, $agent, $msg, date('c')]);
}
function touch_project(string $id, ?string $genre = null): void {
    $m = master();
    if ($genre !== null) $m->prepare("UPDATE projects SET updated_at=?, genre=? WHERE id=?")->execute([date('c'), $genre, $id]);
    else $m->prepare("UPDATE projects SET updated_at=? WHERE id=?")->execute([date('c'), $id]);
}

// ============================================================
// CONFIG FUSIONNÉE (défauts + personnalisations admin)
// ============================================================
function stored_config(): array {
    $v = master()->query("SELECT v FROM settings WHERE k='config'")->fetchColumn();
    $d = $v ? json_decode((string)$v, true) : [];
    return is_array($d) ? $d : [];
}
function save_stored_config(array $s): void {
    master()->prepare("INSERT INTO settings (k,v) VALUES ('config',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v")
        ->execute([json_encode($s, JSON_UNESCAPED_UNICODE)]);
}
function cfg(bool $fresh = false): array {
    static $c = null;
    if ($c !== null && !$fresh) return $c;
    $d = default_config();
    $s = stored_config();
    $c = $d;
    foreach (['params', 'prompts', 'intensity', 'quality'] as $sec) {
        if (isset($s[$sec]) && is_array($s[$sec])) $c[$sec] = array_replace($d[$sec], $s[$sec]);
    }
    if (isset($s['genres']) && is_array($s['genres'])) {
        foreach ($s['genres'] as $g => $gv) {
            if (is_array($gv)) $c['genres'][$g] = array_replace($d['genres'][$g] ?? ['label' => $g, 'block_size' => 1500, 'rules' => '', 'default_agents' => []], $gv);
        }
    }
    if (isset($s['agent_library']) && is_array($s['agent_library']) && count($s['agent_library'])) {
        $c['agent_library'] = array_values($s['agent_library']);
    }
    return $c;
}
function cfg_payload(): array {
    return ['config' => cfg(true), 'defaults' => default_config(), 'customized' => array_keys(stored_config())];
}

function slug_id(string $s): string { return (string)preg_replace('/[^a-z0-9_]/', '', strtolower($s)); }
function clampf($v, float $min, float $max): float { return max($min, min($max, (float)$v)); }
function clampi($v, int $min, int $max): int { return (int)max($min, min($max, (int)$v)); }

// ============================================================
// SESSION : CLÉS AGNES + STATS (en base)
// ============================================================
function clean_keys(array $keys): array {
    $clean = [];
    foreach ($keys as $k) { $k = trim((string)$k); if ($k !== '' && strlen($k) > 10) $clean[] = $k; }
    return array_slice(array_values(array_unique($clean)), 0, MAX_KEYS);
}
function get_keys(): array { return clean_keys((array)($_SESSION['agnes_keys'] ?? [])); }
function set_keys(array $keys): int { $_SESSION['agnes_keys'] = clean_keys($keys); return count($_SESSION['agnes_keys']); }
function key_id(string $key): string {
    return strlen($key) > 14 ? substr($key, 0, 6) . '…' . substr($key, -4) : 'k_' . substr(md5($key), 0, 6);
}
function track_key_result(string $key, bool $ok): void {
    try {
        $col = $ok ? 'ok' : 'fail';
        master()->prepare("INSERT INTO key_stats (id, $col) VALUES (?,1) ON CONFLICT(id) DO UPDATE SET $col = $col + 1")
            ->execute([key_id($key)]);
    } catch (Throwable $e) {}
}
function key_stats_public(): array {
    $ids = array_map('key_id', get_keys());
    $out = [];
    foreach (master()->query("SELECT id, ok, fail FROM key_stats")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (in_array($r['id'], $ids, true)) $out[] = ['id' => $r['id'], 'ok' => (int)$r['ok'], 'fail' => (int)$r['fail']];
    }
    return $out;
}

// ============================================================
// UTILS
// ============================================================
function remaining_budget(float $deadline): float { return max(0.0, $deadline - microtime(true)); }
function adaptive_timeout(float $deadline, float $wanted): int {
    return (int)max(8, min($wanted, remaining_budget($deadline) - 3));
}
function body(): array {
    static $b = null;
    if ($b === null) {
        $raw = file_get_contents('php://input');
        $b = json_decode($raw ?: '[]', true);
        if (!is_array($b)) $b = [];
    }
    return $b;
}
function param(string $k, $d = null) { $b = body(); return $b[$k] ?? $_GET[$k] ?? $_POST[$k] ?? $d; }

function extract_json(string $s): ?array {
    $a = strpos($s, '{'); $b = strrpos($s, '}');
    if ($a === false || $b === false || $b < $a) return null;
    $j = json_decode(substr($s, $a, $b - $a + 1), true);
    return is_array($j) ? $j : null;
}

function clean_output(string $s): string {
    $s = trim($s);
    $s = preg_replace('/^```[a-zA-Z]*\s*\n?|\n?```$/u', '', $s) ?? $s;
    $lines = explode("\n", $s, 2);
    if (count($lines) === 2 && mb_strlen($lines[0]) <= 120
        && preg_match('/^(voici|texte|version|proposition|réécriture|je propose)\b.*:\s*$/iu', trim($lines[0]))) {
        $s = $lines[1];
    }
    return trim($s);
}

function split_blocks(string $txt, int $target): array {
    $txt = str_replace(["\r\n", "\r"], "\n", $txt);
    $units = [];
    foreach (preg_split('/\n\s*\n/u', $txt) ?: [] as $p) {
        $p = trim($p);
        if ($p === '') continue;
        if (mb_strlen($p) > $target * 1.3) {
            $cur = '';
            foreach (preg_split('/(?<=[\.\!\?…»])\s+/u', $p) ?: [$p] as $s) {
                if ($cur !== '' && mb_strlen($cur) + mb_strlen($s) + 1 > $target) { $units[] = $cur; $cur = $s; }
                else $cur .= ($cur === '' ? '' : ' ') . $s;
            }
            if ($cur !== '') $units[] = $cur;
        } else $units[] = $p;
    }
    $out = []; $cur = '';
    foreach ($units as $p) {
        if ($cur === '' || mb_strlen($cur) + mb_strlen($p) + 2 <= $target) $cur .= ($cur === '' ? '' : "\n\n") . $p;
        else { $out[] = $cur; $cur = $p; }
    }
    if ($cur !== '') $out[] = $cur;
    return $out;
}

function text_features(string $t): array {
    $lines = array_values(array_filter(array_map('trim', explode("\n", $t)), fn($l) => $l !== ''));
    $short = count(array_filter($lines, fn($l) => mb_strlen($l) <= 55));
    $words = preg_match_all('/\p{L}+/u', $t);
    $paras = count(array_filter(preg_split('/\n\s*\n/u', $t) ?: [], fn($p) => trim($p) !== ''));
    return [
        'chars' => mb_strlen($t), 'words' => (int)$words, 'paragraphs' => $paras,
        'avg_line' => $lines ? (int)round(array_sum(array_map('mb_strlen', $lines)) / count($lines)) : 0,
        'short_line_ratio' => $lines ? round($short / count($lines), 2) : 0,
    ];
}

function block_tokens(string $text): int {
    return clampi((int)ceil(mb_strlen($text) / 2.6 * 1.5), 500, 4000);
}

// ============================================================
// PRÉFÉRENCES / AGENTS
// ============================================================
function default_prefs(): array {
    return ['genre' => 'auto', 'tone' => '', 'audience' => '', 'objectives' => [], 'intensity' => 'modere',
            'length' => 'conserver', 'preserve' => ['noms_propres', 'chiffres', 'citations'],
            'notes' => '', 'quality' => 'standard', 'block_size' => 0];
}
function sanitize_prefs(array $in, array $base): array {
    $cfg = cfg(); $p = $base;
    if (isset($in['genre'])) { $g = (string)$in['genre']; $p['genre'] = ($g === 'auto' || isset($cfg['genres'][$g])) ? $g : $p['genre']; }
    if (isset($in['intensity']) && isset($cfg['intensity'][$in['intensity']])) $p['intensity'] = (string)$in['intensity'];
    if (isset($in['quality']) && isset($cfg['quality'][$in['quality']])) $p['quality'] = (string)$in['quality'];
    if (isset($in['length']) && in_array($in['length'], ['conserver', 'raccourcir', 'etoffer'], true)) $p['length'] = (string)$in['length'];
    foreach (['tone' => 200, 'audience' => 200, 'notes' => 4000] as $k => $max) {
        if (isset($in[$k])) $p[$k] = trim(mb_substr((string)$in[$k], 0, $max));
    }
    if (isset($in['objectives']) && is_array($in['objectives'])) {
        $p['objectives'] = array_values(array_slice(array_filter(array_map(fn($o) => trim(mb_substr((string)$o, 0, 80)), $in['objectives'])), 0, 12));
    }
    if (isset($in['preserve']) && is_array($in['preserve'])) {
        $p['preserve'] = array_values(array_intersect(array_map('strval', $in['preserve']), ['noms_propres', 'chiffres', 'citations', 'structure', 'vers', 'formules']));
    }
    if (isset($in['block_size'])) { $b = (int)$in['block_size']; $p['block_size'] = $b === 0 ? 0 : clampi($b, 400, 6000); }
    return $p;
}
function sanitize_agents(array $in): array {
    $out = []; $seen = [];
    foreach (array_slice($in, 0, 12) as $i => $a) {
        if (!is_array($a)) continue;
        $name = trim(mb_substr((string)($a['name'] ?? ''), 0, 60));
        $prompt = trim(mb_substr((string)($a['prompt'] ?? ''), 0, 4000));
        if ($name === '' || $prompt === '') continue;
        $id = slug_id((string)($a['id'] ?? ''));
        if ($id === '' || isset($seen[$id])) $id = 'a' . substr(md5($name . $i . microtime()), 0, 6);
        $seen[$id] = true;
        $out[] = ['id' => $id, 'name' => $name, 'icon' => mb_substr(trim((string)($a['icon'] ?? '🤖')) ?: '🤖', 0, 4),
                  'prompt' => $prompt, 'temperature' => clampf($a['temperature'] ?? 0.7, 0, 1.2),
                  'enabled' => !empty($a['enabled']) ? 1 : 0];
    }
    return $out;
}
function save_agents(PDO $pdo, array $agents): void {
    $pdo->beginTransaction();
    $pdo->exec("DELETE FROM agents");
    $st = $pdo->prepare("INSERT INTO agents (id,name,icon,prompt,temperature,enabled,position) VALUES (?,?,?,?,?,?,?)");
    foreach (array_values($agents) as $pos => $a) {
        $st->execute([$a['id'], $a['name'], $a['icon'], $a['prompt'], $a['temperature'], $a['enabled'], $pos]);
    }
    $pdo->commit();
}
function get_agents(PDO $pdo): array {
    $rows = $pdo->query("SELECT id,name,icon,prompt,temperature,enabled FROM agents ORDER BY position")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $r['temperature'] = (float)$r['temperature']; $r['enabled'] = (int)$r['enabled']; }
    return $rows;
}
function agent_from_lib(array $a): array {
    return ['id' => $a['id'], 'name' => $a['name'], 'icon' => $a['icon'] ?? '🤖', 'prompt' => $a['prompt'],
            'temperature' => (float)($a['temperature'] ?? 0.7), 'enabled' => 1];
}
function resolve_agents(array $list, array $cfg, string $genre): array {
    $lib = [];
    foreach ($cfg['agent_library'] as $a) $lib[$a['id']] = $a;
    $out = [];
    foreach ($list as $x) {
        if (!is_array($x)) continue;
        if (!empty($x['lib']) && isset($lib[$x['lib']])) $out[$x['lib']] = agent_from_lib($lib[$x['lib']]);
        elseif (!empty($x['prompt']) && !empty($x['nom'])) {
            $id = 'c_' . substr(md5((string)$x['nom']), 0, 6);
            $out[$id] = ['id' => $id, 'name' => mb_substr((string)$x['nom'], 0, 60), 'icon' => mb_substr((string)($x['icone'] ?? '🎯'), 0, 4),
                         'prompt' => mb_substr((string)$x['prompt'], 0, 4000), 'temperature' => clampf($x['temperature'] ?? 0.7, 0, 1.2), 'enabled' => 1];
        }
    }
    if (count($out) < 2) {
        foreach ($cfg['genres'][$genre]['default_agents'] ?? [] as $id) {
            if (isset($lib[$id]) && !isset($out[$id])) $out[$id] = agent_from_lib($lib[$id]);
        }
    }
    return array_values(array_slice($out, 0, 6));
}

// ============================================================
// APPELS AGNES (simple + parallèle) avec journal complet
// ============================================================
function ai_ctx(?array $set = null): array {
    static $c = ['project' => null, 'block' => null];
    if ($set !== null) $c = $set;
    return $c;
}

function ai_log(string $agent, array $messages, string $response, bool $ok, int $ms, string $key): void {
    try {
        $ctx = ai_ctx(); $prompt = '';
        foreach ($messages as $m) $prompt .= '[' . strtoupper((string)$m['role']) . "]\n" . $m['content'] . "\n\n";
        master()->prepare("INSERT INTO calls (project_id, block_idx, agent, model, prompt, response, ok, ms, key_id, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([$ctx['project'], $ctx['block'], $agent, cfg()['params']['model'],
                       mb_substr($prompt, 0, 14000), mb_substr($response, 0, 14000), $ok ? 1 : 0, $ms, key_id($key), date('c')]);
        if (mt_rand(1, 30) === 1) master()->exec("DELETE FROM calls WHERE id < (SELECT MAX(id) - 800 FROM calls)");
    } catch (Throwable $e) {}
}

function _make_handle(string $key, array $messages, int $maxTok, int $timeout, float $temp) {
    $p = cfg()['params'];
    $ch = curl_init(rtrim((string)$p['api_base'], '/') . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
        CURLOPT_POSTFIELDS     => json_encode(['model' => $p['model'], 'messages' => $messages,
                                               'max_tokens' => $maxTok, 'temperature' => $temp], JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 12,
    ]);
    return $ch;
}

function _parse_response($body): string {
    if ($body === false || $body === null || $body === '') throw new Exception('cURL: aucun contenu');
    $d = json_decode((string)$body, true);
    if (!is_array($d)) throw new Exception('Réponse non-JSON');
    if (isset($d['error'])) throw new Exception('IA: ' . (is_array($d['error']) ? ($d['error']['message'] ?? 'erreur') : (string)$d['error']));
    $txt = $d['choices'][0]['message']['content'] ?? '';
    if (trim((string)$txt) === '') throw new Exception('Réponse IA vide');
    return (string)$txt;
}

function call_ai(array $messages, int $maxTok = 900, int $timeout = CURL_TIMEOUT, string $agent = 'ia',
                 float $temp = -1.0, int $keyOffset = -1): string {
    $keys = get_keys();
    if (!$keys) throw new Exception('Aucune clé Agnes.');
    if ($temp < 0) $temp = (float)cfg()['params']['default_temperature'];
    $n = count($keys);
    if ($keyOffset < 0) $keyOffset = mt_rand(0, $n - 1);
    $lastErr = null;
    for ($a = 0, $max = min(MAX_ATTEMPTS, $n); $a < $max; $a++) {
        $key = $keys[($keyOffset + $a) % $n];
        $t0 = microtime(true);
        $ch = _make_handle($key, $messages, $maxTok, $timeout, $temp);
        $resp = curl_exec($ch); $err = curl_error($ch);
        curl_close($ch);
        $ms = (int)((microtime(true) - $t0) * 1000);
        try {
            if ($resp === false) throw new Exception('cURL: ' . $err);
            $out = _parse_response($resp);
            track_key_result($key, true);
            ai_log($agent, $messages, $out, true, $ms, $key);
            return $out;
        } catch (Throwable $e) {
            $lastErr = $e;
            track_key_result($key, false);
            ai_log($agent, $messages, 'ERREUR: ' . $e->getMessage(), false, $ms, $key);
        }
    }
    throw $lastErr ?? new Exception('Échec de tous les appels IA.');
}

/** Appels parallèles (curl_multi), une clé différente par requête, retry séquentiel ciblé. */
function call_ai_parallel(array $reqs, int $timeout = CURL_TIMEOUT): array {
    $keys = get_keys();
    if (!$keys) throw new Exception('Aucune clé Agnes.');
    $n = count($keys); $off = mt_rand(0, $n - 1);
    $results = []; $failed = [];
    $mh = curl_multi_init(); $handles = []; $hkey = [];
    foreach ($reqs as $i => $r) {
        $key = $r['_force_key'] ?? $keys[($off + $i) % $n];
        $ch = _make_handle($key, $r['messages'], (int)($r['max_tokens'] ?? 650), $timeout, (float)($r['temperature'] ?? 0.7));
        curl_multi_add_handle($mh, $ch);
        $handles[$i] = $ch; $hkey[$i] = $key;
    }
    $running = null;
    do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.5); } while ($running > 0);

    foreach ($handles as $i => $ch) {
        $body = curl_multi_getcontent($ch);
        $ms = (int)(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
        $r = $reqs[$i];
        try {
            $out = _parse_response($body);
            $results[$r['name']] = $out;
            track_key_result($hkey[$i], true);
            ai_log($r['agent'] ?? $r['name'], $r['messages'], $out, true, $ms, $hkey[$i]);
        } catch (Throwable $e) {
            track_key_result($hkey[$i], false);
            ai_log($r['agent'] ?? $r['name'], $r['messages'], 'ERREUR: ' . $e->getMessage(), false, $ms, $hkey[$i]);
            $failed[] = $i;
        }
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);

    foreach ($failed as $i) {
        $r = $reqs[$i];
        if (isset($r['_force_key'])) { $results[$r['name']] = ''; continue; }
        try {
            $results[$r['name']] = call_ai($r['messages'], (int)($r['max_tokens'] ?? 650), CURL_TIMEOUT,
                                           ($r['agent'] ?? $r['name']) . ' (retry)', (float)($r['temperature'] ?? 0.7), $i + 1);
        } catch (Throwable $e) { $results[$r['name']] = ''; }
    }
    return $results;
}

// ============================================================
// ROUTAGE
// ============================================================
$action = $_GET['action'] ?? $_POST['action'] ?? null;
if ($action !== null) {
    if ($action !== 'set_keys') session_write_close();   // évite le verrou de session pendant les longs appels IA
    @set_time_limit(140);
    if ($action === 'export') {
        try { act_export(); }
        catch (Throwable $e) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo $e->getMessage(); }
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    try { echo json_encode(handle_action((string)$action), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); }
    catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

function handle_action(string $a): array {
    switch ($a) {
        case 'set_keys':        return act_set_keys();
        case 'get_keys':        return act_get_keys();
        case 'test_keys':       return act_test_keys();
        case 'cfg_get':         return cfg_payload();
        case 'cfg_save':        return act_cfg_save();
        case 'cfg_reset':       return act_cfg_reset();
        case 'projects_list':   return act_projects_list();
        case 'project_create':  return act_project_create();
        case 'project_chunk':   return act_project_chunk();
        case 'project_get':     return ['project' => project_payload(pid())];
        case 'project_save':    return act_project_save();
        case 'project_analyze': return act_analyze();
        case 'project_prepare': return act_prepare();
        case 'project_delete':  return act_project_delete();
        case 'status':          return act_status();
        case 'step':            return act_step();
        case 'logs':            return act_logs();
        case 'blocks_full':     return act_blocks_full();
        case 'block_save':      return act_block_save();
        case 'block_retry':     return act_block_retry();
        case 'block_restore':   return act_block_restore();
        case 'calls_list':      return act_calls_list();
        case 'call_get':        return act_call_get();
        default: throw new Exception("Action inconnue: $a");
    }
}

// ============================================================
// ACTIONS : CLÉS
// ============================================================
function act_set_keys(): array {
    $keys = param('keys', []);
    if (is_string($keys)) $keys = preg_split('/[\r\n,;]+/', $keys);
    $n = set_keys((array)$keys);
    return ['ok' => true, 'count' => $n, 'stats' => key_stats_public(), 'total_max' => MAX_KEYS];
}
function act_get_keys(): array {
    $keys = get_keys();
    return ['count' => count($keys), 'masked' => array_map('key_id', $keys), 'stats' => key_stats_public(), 'total_max' => MAX_KEYS];
}
function act_test_keys(): array {
    $keys = get_keys();
    if (!$keys) throw new Exception('Aucune clé à tester.');
    $reqs = [];
    foreach ($keys as $i => $k) {
        $reqs[] = ['name' => "t$i", 'agent' => 'test_cle', 'max_tokens' => 8, 'temperature' => 0, '_force_key' => $k,
                   'messages' => [['role' => 'user', 'content' => 'Réponds uniquement par le mot OK.']]];
    }
    $outs = call_ai_parallel($reqs, 20);
    $res = [];
    foreach ($keys as $i => $k) {
        $got = trim($outs["t$i"] ?? '');
        $res[] = ['id' => key_id($k), 'ok' => $got !== '', 'reply' => mb_substr($got, 0, 40)];
    }
    return ['results' => $res, 'stats' => key_stats_public()];
}

// ============================================================
// ACTIONS : CONFIG / ADMIN
// ============================================================
function act_cfg_save(): array {
    $sec = (string)param('section', ''); $data = param('data');
    if (!is_array($data)) throw new Exception('Données invalides.');
    $def = default_config(); $s = stored_config();
    switch ($sec) {
        case 'prompts':
            $o = [];
            foreach ($def['prompts'] as $k => $_) if (isset($data[$k]) && trim((string)$data[$k]) !== '') $o[$k] = mb_substr(trim((string)$data[$k]), 0, 20000);
            $s['prompts'] = $o; break;
        case 'params':
            $o = [];
            $o['model'] = trim((string)($data['model'] ?? '')) ?: $def['params']['model'];
            $o['api_base'] = trim((string)($data['api_base'] ?? '')) ?: $def['params']['api_base'];
            $o['block_size'] = clampi($data['block_size'] ?? 1500, 400, 6000);
            $o['max_workers'] = clampi($data['max_workers'] ?? 5, 1, 8);
            $o['score_threshold'] = clampi($data['score_threshold'] ?? 7, 1, 10);
            $o['context_chars'] = clampi($data['context_chars'] ?? 500, 0, 3000);
            $o['supervisor_every'] = clampi($data['supervisor_every'] ?? 5, 0, 100);
            $o['default_temperature'] = clampf($data['default_temperature'] ?? 0.7, 0, 1.5);
            $s['params'] = $o; break;
        case 'intensity':
            $o = [];
            foreach ($def['intensity'] as $k => $_) if (isset($data[$k]) && trim((string)$data[$k]) !== '') $o[$k] = mb_substr(trim((string)$data[$k]), 0, 2000);
            $s['intensity'] = $o; break;
        case 'quality':
            $o = [];
            foreach ($def['quality'] as $k => $dv) {
                $q = $data[$k] ?? [];
                $o[$k] = ['label' => mb_substr((string)($q['label'] ?? $dv['label']), 0, 30), 'verifier' => !empty($q['verifier']),
                          'passes' => clampi($q['passes'] ?? $dv['passes'], 0, 3), 'threshold' => clampi($q['threshold'] ?? $dv['threshold'], 0, 10)];
            }
            $s['quality'] = $o; break;
        case 'genres':
            $o = [];
            foreach ($data as $g => $gv) {
                $g = slug_id((string)$g);
                if ($g === '' || !is_array($gv)) continue;
                $da = $gv['default_agents'] ?? [];
                if (is_string($da)) $da = preg_split('/[\s,;]+/', $da);
                $o[$g] = ['label' => mb_substr(trim((string)($gv['label'] ?? $g)), 0, 80) ?: $g,
                          'block_size' => clampi($gv['block_size'] ?? 1500, 400, 6000),
                          'rules' => mb_substr(trim((string)($gv['rules'] ?? '')), 0, 3000),
                          'default_agents' => array_values(array_filter(array_map('slug_id', (array)$da)))];
            }
            if (!isset($o['autre'])) $o['autre'] = $def['genres']['autre'];
            $s['genres'] = $o; break;
        case 'agent_library':
            $o = [];
            foreach (array_slice($data, 0, 60) as $a) {
                if (!is_array($a)) continue;
                $name = trim(mb_substr((string)($a['name'] ?? ''), 0, 60)); $prompt = trim(mb_substr((string)($a['prompt'] ?? ''), 0, 4000));
                $id = slug_id((string)($a['id'] ?? ''));
                if ($name === '' || $prompt === '') continue;
                if ($id === '' || isset($o[$id])) $id = 'a' . substr(md5($name . microtime() . count($o)), 0, 6);
                $g = $a['genres'] ?? [];
                if (is_string($g)) $g = preg_split('/[\s,;]+/', $g);
                $o[$id] = ['id' => $id, 'name' => $name, 'icon' => mb_substr(trim((string)($a['icon'] ?? '🤖')) ?: '🤖', 0, 4),
                           'prompt' => $prompt, 'temperature' => clampf($a['temperature'] ?? 0.7, 0, 1.2),
                           'genres' => array_values(array_filter(array_map('slug_id', (array)$g)))];
            }
            if (!$o) throw new Exception('La bibliothèque ne peut pas être vide.');
            $s['agent_library'] = array_values($o); break;
        default: throw new Exception('Section inconnue.');
    }
    save_stored_config($s);
    return cfg_payload();
}
function act_cfg_reset(): array {
    $sec = (string)param('section', ''); $s = stored_config();
    if ($sec === 'all') $s = []; else unset($s[$sec]);
    save_stored_config($s);
    return cfg_payload();
}

// ============================================================
// ACTIONS : PROJETS
// ============================================================
function block_counts(PDO $pdo): array {
    $c = ['pending' => 0, 'running' => 0, 'done' => 0, 'error' => 0];
    foreach ($pdo->query("SELECT status, COUNT(*) n FROM blocks GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $r) $c[$r['status']] = (int)$r['n'];
    $c['total'] = array_sum($c);
    return $c;
}

function project_payload(string $id): array {
    $pdo = project_db($id);
    $st = master()->prepare("SELECT * FROM projects WHERE id=?"); $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new Exception('Projet introuvable.');
    return ['id' => $id, 'title' => $row['title'], 'chars' => (int)$row['chars'], 'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'], 'stage' => meta_get($pdo, 'stage', 'draft'),
            'prefs' => array_replace(default_prefs(), (array)meta_get($pdo, 'prefs', [])),
            'analysis' => meta_get($pdo, 'analysis', null), 'agents' => get_agents($pdo), 'counts' => block_counts($pdo)];
}

function act_projects_list(): array {
    $out = [];
    foreach (master()->query("SELECT * FROM projects ORDER BY updated_at DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        try {
            $pdo = project_db($r['id']);
            $c = block_counts($pdo);
            $out[] = ['id' => $r['id'], 'title' => $r['title'], 'genre' => $r['genre'], 'chars' => (int)$r['chars'],
                      'updated_at' => $r['updated_at'], 'stage' => meta_get($pdo, 'stage', 'draft'), 'counts' => $c,
                      'progress' => $c['total'] ? round(100 * ($c['done'] + $c['error']) / $c['total'], 1) : 0];
        } catch (Throwable $e) { /* base manquante : ignorée */ }
    }
    return ['projects' => $out];
}

function act_project_create(): array {
    $title = trim(mb_substr((string)param('title', ''), 0, 120)) ?: 'Texte sans titre';
    $id = bin2hex(random_bytes(5));
    ensure_data_dir();
    $pdo = init_project_db(open_sqlite(DATA_DIR . "/p_$id.db"));
    $prefs = sanitize_prefs((array)param('prefs', []), default_prefs());
    meta_set($pdo, 'prefs', $prefs);
    meta_set($pdo, 'stage', 'draft');
    $now = date('c');
    master()->prepare("INSERT INTO projects (id,title,genre,chars,created_at,updated_at) VALUES (?,?,?,?,?,?)")
        ->execute([$id, $title, $prefs['genre'], 0, $now, $now]);
    return ['ok' => true, 'id' => $id];
}

function act_project_chunk(): array {
    $id = pid(); $pdo = project_db($id);
    $i = (int)param('i', 0); $t = (string)param('text', '');
    if ($i === 0) $pdo->exec("DELETE FROM parts");
    $pdo->prepare("INSERT OR REPLACE INTO parts (i,t) VALUES (?,?)")->execute([$i, $t]);
    $chars = (int)$pdo->query("SELECT COALESCE(SUM(length(t)),0) FROM parts")->fetchColumn();
    master()->prepare("UPDATE projects SET chars=?, updated_at=? WHERE id=?")->execute([$chars, date('c'), $id]);
    return ['ok' => true, 'chars' => $chars];
}

function project_source(PDO $pdo): string {
    return implode('', $pdo->query("SELECT t FROM parts ORDER BY i")->fetchAll(PDO::FETCH_COLUMN));
}

function act_project_save(): array {
    $id = pid(); $pdo = project_db($id);
    $title = trim(mb_substr((string)param('title', ''), 0, 120));
    if ($title !== '') master()->prepare("UPDATE projects SET title=? WHERE id=?")->execute([$title, $id]);
    $cur = array_replace(default_prefs(), (array)meta_get($pdo, 'prefs', []));
    $prefs = sanitize_prefs((array)param('prefs', []), $cur);
    meta_set($pdo, 'prefs', $prefs);
    if (is_array(param('agents'))) save_agents($pdo, sanitize_agents((array)param('agents')));
    touch_project($id, $prefs['genre']);
    return ['project' => project_payload($id)];
}

function act_project_delete(): array {
    $id = pid(); project_db($id);
    foreach (['', '-wal', '-shm'] as $ext) @unlink(DATA_DIR . "/p_$id.db$ext");
    master()->prepare("DELETE FROM projects WHERE id=?")->execute([$id]);
    master()->prepare("DELETE FROM calls WHERE project_id=?")->execute([$id]);
    return ['ok' => true];
}

// ------------------------------------------------------------
// ANALYSTE : diagnostic + composition de l'équipe d'agents
// ------------------------------------------------------------
function act_analyze(): array {
    $id = pid(); $pdo = project_db($id);
    if (!get_keys()) throw new Exception('Collez au moins 1 clé Agnes avant d\'analyser.');
    $cfg = cfg();
    $src = project_source($pdo);
    if (trim($src) === '') throw new Exception('Le texte du projet est vide.');
    $prefs = array_replace(default_prefs(), (array)meta_get($pdo, 'prefs', []));
    $keepAgents = !empty(param('keep_agents', false));
    $feat = text_features($src);
    $len = mb_strlen($src);
    $head = mb_substr($src, 0, 3500);
    $mid  = $len > 9000 ? mb_substr($src, (int)($len / 2) - 750, 1500) : '';
    $tail = $len > 5000 ? mb_substr($src, -1500) : '';

    $gl = []; foreach ($cfg['genres'] as $g => $gv) $gl[] = "- $g : {$gv['label']}";
    $ll = []; foreach ($cfg['agent_library'] as $a) $ll[] = "- {$a['id']} : {$a['name']} — " . mb_substr($a['prompt'], 0, 110) . '…';
    $wish = [];
    if ($prefs['genre'] !== 'auto') $wish[] = 'Genre imposé par l\'utilisateur : ' . $prefs['genre'];
    if ($prefs['notes'] !== '') $wish[] = 'Consignes de l\'utilisateur : ' . $prefs['notes'];
    if ($prefs['tone'] !== '') $wish[] = 'Ton souhaité : ' . $prefs['tone'];
    if ($prefs['objectives']) $wish[] = 'Objectifs : ' . implode(', ', $prefs['objectives']);

    $user = "GENRES POSSIBLES :\n" . implode("\n", $gl) . "\n\nBIBLIOTHÈQUE D'AGENTS :\n" . implode("\n", $ll)
          . "\n\nSTATISTIQUES : " . json_encode($feat, JSON_UNESCAPED_UNICODE)
          . "\n\nSOUHAITS DE L'UTILISATEUR :\n" . ($wish ? implode("\n", $wish) : '(aucun)')
          . "\n\nDÉBUT DU TEXTE :\n$head"
          . ($mid !== '' ? "\n\nEXTRAIT DU MILIEU :\n$mid" : '')
          . ($tail !== '' ? "\n\nFIN DU TEXTE :\n$tail" : '');

    $err = null; $j = null;
    try {
        ai_ctx(['project' => $id, 'block' => null]);
        $raw = call_ai([['role' => 'system', 'content' => $cfg['prompts']['analyst']], ['role' => 'user', 'content' => $user]],
                       1600, 80, 'analyste', 0.3);
        $j = extract_json($raw);
        if ($j === null) $err = 'Réponse de l\'analyste illisible : équipe par défaut appliquée.';
    } catch (Throwable $e) { $err = 'Analyse IA indisponible (' . $e->getMessage() . ') : équipe par défaut appliquée.'; }

    $j = $j ?? [];
    $genre = $prefs['genre'] !== 'auto' ? $prefs['genre'] : (string)($j['genre'] ?? 'autre');
    if (!isset($cfg['genres'][$genre])) $genre = 'autre';
    $arr = fn($k) => array_values(array_slice(array_map(fn($x) => mb_substr((string)$x, 0, 200), (array)($j[$k] ?? [])), 0, 8));
    $analysis = [
        'genre' => $genre, 'langue' => mb_substr((string)($j['langue'] ?? 'fr'), 0, 10),
        'resume' => mb_substr((string)($j['resume'] ?? ''), 0, 600), 'ton_actuel' => mb_substr((string)($j['ton_actuel'] ?? ''), 0, 200),
        'public_cible' => mb_substr((string)($j['public_cible'] ?? ''), 0, 200),
        'points_forts' => $arr('points_forts'), 'points_faibles' => $arr('points_faibles'),
        'ton_suggere' => mb_substr((string)($j['ton_suggere'] ?? ''), 0, 120), 'tons_suggeres' => $arr('tons_suggeres'),
        'objectifs_suggeres' => $arr('objectifs_suggeres'),
        'explication_equipe' => mb_substr((string)($j['explication_equipe'] ?? ''), 0, 500),
        'features' => $feat, 'analyzed_at' => date('c'), 'warning' => $err,
    ];
    meta_set($pdo, 'analysis', $analysis);

    $prefs['genre'] = $genre;
    if ($prefs['tone'] === '' && $analysis['ton_suggere'] !== '') $prefs['tone'] = $analysis['ton_suggere'];
    if ($prefs['audience'] === '' && $analysis['public_cible'] !== '') $prefs['audience'] = $analysis['public_cible'];
    if (!$prefs['objectives']) $prefs['objectives'] = array_slice($analysis['objectifs_suggeres'], 0, 3);
    meta_set($pdo, 'prefs', $prefs);

    if (!$keepAgents || !get_agents($pdo)) {
        $team = resolve_agents((array)($j['agents'] ?? []), $cfg, $genre);
        if ($team) save_agents($pdo, $team);
    }
    if (meta_get($pdo, 'stage', 'draft') === 'draft') meta_set($pdo, 'stage', 'analyzed');
    log_p($pdo, null, 'analyste', 'Genre : ' . $cfg['genres'][$genre]['label'] . ' — ' . ($analysis['resume'] ?: 'équipe par défaut'));
    touch_project($id, $genre);
    return ['project' => project_payload($id)];
}

function act_prepare(): array {
    $id = pid(); $pdo = project_db($id); $cfg = cfg();
    $src = project_source($pdo);
    if (trim($src) === '') throw new Exception('Le texte du projet est vide.');
    if (!array_filter(get_agents($pdo), fn($a) => $a['enabled'])) throw new Exception('Activez au moins un agent.');
    $prefs = array_replace(default_prefs(), (array)meta_get($pdo, 'prefs', []));
    $size = $prefs['block_size'] ?: ($cfg['genres'][$prefs['genre']]['block_size'] ?? $cfg['params']['block_size']);
    $blocks = split_blocks($src, (int)$size);
    $pdo->beginTransaction();
    $pdo->exec("DELETE FROM blocks"); $pdo->exec("DELETE FROM logs");
    $ins = $pdo->prepare("INSERT INTO blocks (idx, original, status, created_at, updated_at) VALUES (?,?,?,?,?)");
    $now = date('c');
    foreach ($blocks as $i => $b) $ins->execute([$i, $b, 'pending', $now, $now]);
    $pdo->commit();
    meta_set($pdo, 'stage', 'ready');
    log_p($pdo, null, 'dispatcheur', count($blocks) . " blocs préparés (≈ $size caractères)");
    touch_project($id);
    return ['project' => project_payload($id)];
}

// ============================================================
// PRODUCTION
// ============================================================
function act_status(): array {
    $id = pid(); $pdo = project_db($id);
    $rows = $pdo->query("SELECT idx, status, attempts, length(original) AS lo, length(improved) AS li, updated_at, substr(analysis,-300) AS tail
                         FROM blocks ORDER BY idx")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['score'] = preg_match_all('/SCORE:\s*(\d+)/i', (string)$r['tail'], $m) ? (int)end($m[1]) : null;
        unset($r['tail']);
    }
    $c = block_counts($pdo);
    $fin = $c['done'] + $c['error'];
    return ['counts' => $c, 'progress' => $c['total'] ? round(100 * $fin / $c['total'], 1) : 0, 'blocks' => $rows,
            'keys' => count(get_keys()), 'key_stats' => key_stats_public(), 'stage' => meta_get($pdo, 'stage', 'draft')];
}

function prev_tail(PDO $pdo, int $idx, int $n): string {
    if ($n <= 0 || $idx <= 0) return '';
    $st = $pdo->prepare("SELECT COALESCE(NULLIF(improved,''), original) FROM blocks WHERE idx=?");
    $st->execute([$idx - 1]);
    $t = (string)$st->fetchColumn();
    return $t === '' ? '' : mb_substr($t, -$n);
}

function build_brief(array $prefs, ?array $analysis, array $cfg): string {
    $g = $cfg['genres'][$prefs['genre']] ?? $cfg['genres']['autre'];
    $L = ["CADRE DU PROJET", "- Type de texte : {$g['label']}"];
    if (trim((string)$g['rules']) !== '') $L[] = "- Règles du genre : {$g['rules']}";
    if ($prefs['tone'] !== '') $L[] = "- Ton souhaité : {$prefs['tone']}";
    if ($prefs['audience'] !== '') $L[] = "- Public visé : {$prefs['audience']}";
    if ($prefs['objectives']) $L[] = '- Objectifs : ' . implode(' ; ', $prefs['objectives']);
    $L[] = '- ' . ($cfg['intensity'][$prefs['intensity']] ?? $cfg['intensity']['modere']);
    $lenMap = ['conserver' => "Conserve une longueur proche de l'original (±10 %).",
               'raccourcir' => "Raccourcis d'environ 20 % en supprimant le superflu.",
               'etoffer' => "Étoffe légèrement (+20 % maximum) avec des précisions tirées du texte, sans inventer de faits."];
    $L[] = '- Longueur : ' . $lenMap[$prefs['length']];
    $pl = ['noms_propres' => 'noms propres', 'chiffres' => 'chiffres et dates', 'citations' => 'citations',
           'structure' => 'structure et titres', 'vers' => 'vers, rimes et strophes', 'formules' => 'formules signatures de l\'auteur'];
    if ($prefs['preserve']) $L[] = '- À préserver à l\'identique : ' . implode(', ', array_map(fn($k) => $pl[$k], $prefs['preserve']));
    if ($prefs['notes'] !== '') $L[] = "- Consignes de l'utilisateur (prioritaires) : {$prefs['notes']}";
    if ($analysis && !empty($analysis['resume'])) $L[] = "- Contexte du texte : {$analysis['resume']}";
    return implode("\n", $L);
}

function act_step(): array {
    $id = pid(); $pdo = project_db($id);
    if (!get_keys()) throw new Exception('Aucune clé Agnes.');
    $cfg = cfg();
    $prefs = array_replace(default_prefs(), (array)meta_get($pdo, 'prefs', []));
    $analysis = meta_get($pdo, 'analysis', null);
    $agents = array_values(array_filter(get_agents($pdo), fn($a) => $a['enabled']));
    if (!$agents) throw new Exception('Aucun agent activé : activez au moins un agent.');

    $start = microtime(true); $batch = $start + BATCH_MAX_DURATION; $hard = $start + HARD_DURATION;
    $processed = [];
    $pdo->exec("UPDATE blocks SET status='pending' WHERE status='running'
                AND (strftime('%s','now') - strftime('%s', updated_at)) > 300");

    while (remaining_budget($batch) > 25) {
        $blk = $pdo->query("SELECT * FROM blocks WHERE status='pending' ORDER BY idx LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!$blk) break;
        $idx = (int)$blk['idx'];
        $pdo->prepare("UPDATE blocks SET status='running', attempts=attempts+1, updated_at=? WHERE id=?")->execute([date('c'), $blk['id']]);
        log_p($pdo, $idx, 'dispatcheur', "Bloc #$idx → " . count($agents) . ' agent(s)');
        ai_ctx(['project' => $id, 'block' => $idx]);
        try {
            [$improved, $verdict] = process_block($pdo, $blk, $prefs, $analysis, $agents, $cfg, $hard);
            $pdo->prepare("UPDATE blocks SET status='done', improved=?, analysis=?, updated_at=? WHERE id=?")
                ->execute([$improved, $verdict, date('c'), $blk['id']]);
            log_p($pdo, $idx, 'verificateur', 'OK — ' . mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($verdict))), 0, 220));
            $processed[] = ['idx' => $idx, 'status' => 'done'];
        } catch (Throwable $e) {
            $pdo->prepare("UPDATE blocks SET status='error', analysis=?, updated_at=? WHERE id=?")
                ->execute(['ERREUR: ' . $e->getMessage(), date('c'), $blk['id']]);
            log_p($pdo, $idx, 'erreur', $e->getMessage());
            $processed[] = ['idx' => $idx, 'status' => 'error'];
        }
    }
    ai_ctx(['project' => $id, 'block' => null]);

    $every = (int)$cfg['params']['supervisor_every'];
    $done = (int)$pdo->query("SELECT COUNT(*) FROM blocks WHERE status='done'")->fetchColumn();
    if ($every > 0 && $processed && $done > 0 && $done % $every === 0 && remaining_budget($hard) > 20) {
        $last = $pdo->query("SELECT improved FROM blocks WHERE status='done' ORDER BY idx DESC LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
        try {
            $sup = call_ai([['role' => 'system', 'content' => $cfg['prompts']['supervisor'] . "\n\n" . build_brief($prefs, $analysis, $cfg)],
                            ['role' => 'user', 'content' => implode("\n---\n", array_map(fn($x) => mb_substr((string)$x, 0, 900), $last))]],
                           300, adaptive_timeout($hard, 25), 'superviseur', 0.4);
            if ($sup) log_p($pdo, null, 'superviseur', $sup);
        } catch (Throwable $e) { /* silencieux */ }
    }

    if (!$pdo->query("SELECT 1 FROM blocks WHERE status IN ('pending','running') LIMIT 1")->fetchColumn()) {
        meta_set($pdo, 'stage', 'finished');
    }
    touch_project($id);
    return ['ok' => true, 'processed' => $processed, 'elapsed' => round(microtime(true) - $start, 2)];
}

function process_block(PDO $pdo, array $blk, array $prefs, ?array $analysis, array $agents, array $cfg, float $hard): array {
    $original = (string)$blk['original'];
    $idx = (int)$blk['idx'];
    $q = $cfg['quality'][$prefs['quality']] ?? $cfg['quality']['standard'];
    $brief = build_brief($prefs, $analysis, $cfg);
    $gr = $cfg['prompts']['guardrails'];
    $maxTok = block_tokens($original);
    $ctx = prev_tail($pdo, $idx, (int)$cfg['params']['context_chars']);

    // Mode « correction » : seul le correcteur travaille
    if ($prefs['intensity'] === 'correction') {
        $cor = array_values(array_filter($agents, fn($a) => $a['id'] === 'correcteur'));
        if (!$cor) foreach ($cfg['agent_library'] as $a) if ($a['id'] === 'correcteur') $cor = [agent_from_lib($a)];
        if ($cor) $agents = $cor;
    }
    $agents = array_slice($agents, 0, (int)$cfg['params']['max_workers']);

    $userMsg = ($ctx !== '' ? "CONTEXTE (fin du bloc précédent, pour la continuité — ne pas réécrire ni répéter) :\n$ctx\n\n" : '')
             . "TEXTE À RÉÉCRIRE :\n$original\n\nRéponds uniquement par le texte réécrit.";
    $reqs = [];
    foreach ($agents as $a) {
        $reqs[] = ['name' => $a['id'], 'agent' => 'ouvrier:' . $a['id'], 'max_tokens' => $maxTok, 'temperature' => $a['temperature'],
                   'messages' => [['role' => 'system', 'content' => $a['prompt'] . "\n\n" . $gr . "\n\n" . $brief],
                                  ['role' => 'user', 'content' => $userMsg]]];
    }
    $outs = call_ai_parallel($reqs, adaptive_timeout($hard, CURL_TIMEOUT));

    $props = []; $joined = '';
    foreach ($agents as $a) {
        $v = clean_output((string)($outs[$a['id']] ?? ''));
        if ($v !== '') $props[$a['id']] = $v;
        $joined .= "### Proposition « {$a['name']} »\n" . ($v !== '' ? $v : '[indisponible]') . "\n\n";
    }
    if (!$props) throw new Exception('Tous les agents ont échoué (vérifiez vos clés ou le quota).');

    if (count($props) === 1) {
        $improved = (string)reset($props);
    } else {
        $improved = clean_output(call_ai([
            ['role' => 'system', 'content' => $cfg['prompts']['synthesizer'] . "\n\n" . $gr . "\n\n" . $brief],
            ['role' => 'user', 'content' => "TEXTE ORIGINAL :\n$original\n\nPROPOSITIONS :\n$joined\nProduis la version finale unique."],
        ], $maxTok, adaptive_timeout($hard, CURL_TIMEOUT), 'synthetiseur', 0.5));
    }

    $verdict = 'Vérification désactivée (qualité « ' . ($q['label'] ?? 'Rapide') . ' »).';
    if (!empty($q['verifier']) && remaining_budget($hard) > 18) {
        $verify = function (string $new) use ($original, $brief, $cfg, $hard): string {
            $ratio = round(mb_strlen($new) / max(1, mb_strlen($original)), 2);
            return call_ai([
                ['role' => 'system', 'content' => $cfg['prompts']['verifier'] . "\n\n" . $brief],
                ['role' => 'user', 'content' => "ORIGINAL :\n$original\n\nNOUVEAU :\n$new\n\nRatio de longueur nouveau/original : $ratio\nAnalyse critique."],
            ], 400, adaptive_timeout($hard, 40), 'verificateur', 0.2);
        };
        try {
            $verdict = $verify($improved);
            $pass = 0;
            while ($pass < (int)$q['passes'] && preg_match('/SCORE:\s*(\d+)/i', $verdict, $m)
                   && (int)$m[1] < (int)$q['threshold'] && remaining_budget($hard) > 28) {
                $pass++;
                log_p($pdo, $idx, 'accelerateur', "Score {$m[1]}/10 < {$q['threshold']} → passe $pass");
                $improved = clean_output(call_ai([
                    ['role' => 'system', 'content' => $cfg['prompts']['accelerator'] . "\n\n" . $gr . "\n\n" . $brief],
                    ['role' => 'user', 'content' => "TEXTE ORIGINAL :\n$original\n\nTEXTE À AMÉLIORER :\n$improved\n\nFAIBLESSES :\n$verdict"],
                ], $maxTok, adaptive_timeout($hard, CURL_TIMEOUT), 'accelerateur', 0.5));
                $v2 = $verify($improved);
                $verdict .= "\n--- Après passe $pass ---\n" . $v2;
                $verdictLast = $v2;
                if (!preg_match('/SCORE:\s*(\d+)/i', $v2)) break;
                $verdict = $verdict; // conserve l'historique ; le dernier SCORE fait foi
                if (preg_match('/SCORE:\s*(\d+)/i', $v2, $mm) && (int)$mm[1] >= (int)$q['threshold']) break;
            }
        } catch (Throwable $e) {
            $verdict = 'Vérification indisponible : ' . $e->getMessage();
        }
    }
    return [$improved, $verdict];
}

function act_logs(): array {
    $pdo = project_db(pid());
    $rows = $pdo->query("SELECT id, block_idx, agent, message, created_at FROM logs ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    return ['logs' => array_reverse($rows)];
}

// ============================================================
// BLOCS : lecture, édition, relance, export
// ============================================================
function act_blocks_full(): array {
    $pdo = project_db(pid());
    $off = max(0, (int)param('offset', 0)); $lim = clampi(param('limit', 10), 1, 30);
    $st = $pdo->prepare("SELECT idx, status, original, improved, analysis, attempts, updated_at FROM blocks ORDER BY idx LIMIT ? OFFSET ?");
    $st->bindValue(1, $lim, PDO::PARAM_INT); $st->bindValue(2, $off, PDO::PARAM_INT); $st->execute();
    $total = (int)$pdo->query("SELECT COUNT(*) FROM blocks")->fetchColumn();
    return ['blocks' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'offset' => $off, 'limit' => $lim];
}
function act_block_save(): array {
    $id = pid(); $pdo = project_db($id); $idx = (int)param('idx', -1);
    $txt = trim((string)param('improved', ''));
    if ($txt === '') throw new Exception('Le texte ne peut pas être vide.');
    $pdo->prepare("UPDATE blocks SET improved=?, status='done', analysis=COALESCE(analysis,'') || ?, updated_at=? WHERE idx=?")
        ->execute([$txt, "\n(édité manuellement)", date('c'), $idx]);
    touch_project($id);
    return ['ok' => true];
}
function act_block_retry(): array {
    $id = pid(); $pdo = project_db($id);
    if (param('all_errors')) $pdo->exec("UPDATE blocks SET status='pending', updated_at='" . date('c') . "' WHERE status='error'");
    else $pdo->prepare("UPDATE blocks SET status='pending', updated_at=? WHERE idx=?")->execute([date('c'), (int)param('idx', -1)]);
    meta_set($pdo, 'stage', 'ready');
    touch_project($id);
    return ['ok' => true];
}
function act_block_restore(): array {
    $id = pid(); $pdo = project_db($id);
    $pdo->prepare("UPDATE blocks SET improved=original, status='done', analysis=COALESCE(analysis,'') || ?, updated_at=? WHERE idx=?")
        ->execute(["\n(original rétabli par l'utilisateur)", date('c'), (int)param('idx', -1)]);
    touch_project($id);
    return ['ok' => true];
}

function act_export(): void {
    $id = pid(); $pdo = project_db($id);
    $st = master()->prepare("SELECT title FROM projects WHERE id=?"); $st->execute([$id]);
    $title = (string)$st->fetchColumn();
    $which = (string)param('which', 'improved');
    $parts = [];
    foreach ($pdo->query("SELECT original, improved, status FROM blocks ORDER BY idx")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $parts[] = ($which === 'improved' && $r['status'] === 'done' && trim((string)$r['improved']) !== '') ? $r['improved'] : $r['original'];
    }
    if (!$parts) $parts[] = project_source($pdo);
    $text = implode("\n\n", $parts);
    $fmt = (string)param('format', 'txt');
    if ($fmt === 'md') $text = "# $title\n\n" . $text;
    header('Content-Type: text/plain; charset=utf-8');
    if (!param('inline')) {
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower((string)iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title))), '-') ?: 'texte';
        header('Content-Disposition: attachment; filename="' . $slug . ($which === 'improved' ? '-ameliore' : '-original') . '.' . ($fmt === 'md' ? 'md' : 'txt') . '"');
    }
    echo $text;
}

// ============================================================
// JOURNAL DES APPELS IA (prompts & réponses)
// ============================================================
function act_calls_list(): array {
    $w = []; $args = [];
    if (param('project_id')) { $w[] = 'project_id=?'; $args[] = (string)param('project_id'); }
    if (param('agent'))      { $w[] = 'agent LIKE ?'; $args[] = '%' . (string)param('agent') . '%'; }
    if (param('only_errors')) $w[] = 'ok=0';
    $sql = "SELECT id, project_id, block_idx, agent, ok, ms, key_id, created_at, length(prompt) AS lp, substr(response,1,140) AS preview FROM calls"
         . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY id DESC LIMIT ' . clampi(param('limit', 80), 1, 300);
    $st = master()->prepare($sql); $st->execute($args);
    return ['calls' => $st->fetchAll(PDO::FETCH_ASSOC)];
}
function act_call_get(): array {
    $st = master()->prepare("SELECT * FROM calls WHERE id=?"); $st->execute([(int)param('call_id', 0)]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new Exception('Appel introuvable.');
    return ['call' => $r];
}

/* ═════════════════════════════════════════════════════════════
   INTERFACE
   ═════════════════════════════════════════════════════════════ */
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Atelier IA — Amélioration de textes</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
:root{--bg:#070b18;--card:#101830;--card2:#0c1427;--line:#1f2c53;--fg:#e8edff;--muted:#8a96bb;
--accent:#5eead4;--accent2:#a78bfa;--ok:#22c55e;--warn:#f59e0b;--err:#ef4444;--run:#3b82f6}
*{box-sizing:border-box}
body{margin:0;background:radial-gradient(1200px 700px at 10% -10%,#1b2a55 0%,var(--bg) 60%) fixed;color:var(--fg);
font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;min-height:100vh}
a{color:var(--accent);text-decoration:none}
.top{display:flex;align-items:center;gap:16px;padding:12px 24px;border-bottom:1px solid var(--line);flex-wrap:wrap;position:sticky;top:0;background:#070b18ee;backdrop-filter:blur(8px);z-index:20}
.brand{font-weight:700;font-size:17px;letter-spacing:.3px;color:var(--fg)}
.top nav{display:flex;gap:4px;flex:1}
.top nav a{padding:7px 13px;border-radius:9px;color:var(--muted);font-weight:600;font-size:14px}
.top nav a.on,.top nav a:hover{background:#15204380;color:var(--fg)}
.wrap{max-width:1280px;margin:0 auto;padding:20px}
.card{background:linear-gradient(180deg,var(--card),var(--card2));border:1px solid var(--line);border-radius:14px;padding:18px;margin-bottom:16px}
h2{margin:0 0 4px;font-size:22px}h3{margin:0 0 12px;font-size:12.5px;text-transform:uppercase;letter-spacing:.7px;color:var(--muted)}
.sub,.stat,small{color:var(--muted);font-size:13px}.stat b{color:var(--fg);font-size:15px}
button{cursor:pointer;border:none;border-radius:10px;padding:9px 16px;font-weight:600;font-size:14px;background:linear-gradient(135deg,var(--accent),var(--accent2));color:#0b1020;transition:.15s}
button:hover:not(:disabled){filter:brightness(1.1)}button:disabled{opacity:.45;cursor:not-allowed}
button.ghost{background:transparent;border:1px solid var(--line);color:var(--fg)}
button.danger{background:linear-gradient(135deg,#f87171,#ef4444);color:#fff}
button.small{padding:5px 10px;font-size:12.5px}
input[type=text],input[type=number],select,textarea{width:100%;padding:9px 11px;border-radius:9px;border:1px solid var(--line);background:#050a18;color:var(--fg);font:inherit;font-size:14px}
textarea{font:13px/1.5 ui-monospace,Menlo,monospace;resize:vertical}
input:focus,select:focus,textarea:focus{outline:2px solid #5eead455;border-color:var(--accent)}
label.f{display:block;margin:12px 0 5px;font-size:13px;font-weight:600;color:#c3cdf0}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}.between{justify-content:space-between}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:16px}.grid3{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}
@media(max-width:950px){.grid2,.grid3{grid-template-columns:1fr}}
.bar{height:11px;background:#0a1025;border-radius:999px;overflow:hidden;border:1px solid var(--line)}
.bar>i{display:block;height:100%;width:0;background:linear-gradient(90deg,var(--accent),var(--accent2));transition:width .4s}
.badge{padding:2px 9px;border-radius:999px;font-size:12px;font-weight:600;white-space:nowrap}
.b-pending{background:#1f2a4a;color:#b0bce0}.b-running{background:#12294f;color:#93c5fd}.b-done{background:#123a26;color:#86efac}.b-error{background:#3a1212;color:#fca5a5}
.b-genre{background:#2a1f55;color:#c4b5fd}.b-info{background:#12294f;color:#93c5fd}
table{width:100%;border-collapse:collapse;font-size:13.5px}th,td{padding:7px 9px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}
th{color:var(--muted);font-size:11.5px;text-transform:uppercase;letter-spacing:.5px}tr.click{cursor:pointer}tr.click:hover{background:#0e1730}
.scroll{max-height:520px;overflow:auto}
.logbox{max-height:520px;overflow:auto;font:12.5px/1.45 ui-monospace,Menlo,monospace;background:#050a18;border:1px solid var(--line);border-radius:10px;padding:10px}
.logline{padding:3px 0;border-bottom:1px dashed #16204a}.ag{color:var(--accent)}
.tabs{display:flex;gap:4px;margin:14px 0;border-bottom:1px solid var(--line);flex-wrap:wrap}
.tabs button{background:transparent;color:var(--muted);border-radius:9px 9px 0 0;padding:10px 16px}
.tabs button.on{color:var(--fg);background:var(--card);border:1px solid var(--line);border-bottom-color:var(--card)}
.chips{display:flex;flex-wrap:wrap;gap:6px}.chip{padding:5px 11px;border-radius:999px;border:1px solid var(--line);background:#0e1730;color:var(--muted);cursor:pointer;font-size:13px;user-select:none}
.chip.on{background:#15343a;border-color:var(--accent);color:var(--accent)}
.opt{border:1px solid var(--line);border-radius:11px;padding:11px;cursor:pointer;background:#0b1328}
.opt.on{border-color:var(--accent);background:#10262f}.opt b{display:block;font-size:14px}.opt span{font-size:12px;color:var(--muted)}
.agent-card{border:1px solid var(--line);border-radius:12px;padding:11px;margin-bottom:10px;background:#0b1328}
.agent-card.off{opacity:.55}.ac-head{display:flex;gap:6px;align-items:center}
.ac-icon{width:50px!important;text-align:center;font-size:18px}.ac-name{flex:1}
details summary{cursor:pointer;color:var(--muted);font-size:13px;margin:8px 0 6px}
.sw{position:relative;width:42px;height:24px;flex:none;margin:0}.sw input{opacity:0;width:0;height:0}
.sw span{position:absolute;inset:0;background:#26335f;border-radius:999px;cursor:pointer;transition:.2s}
.sw span:before{content:"";position:absolute;width:18px;height:18px;left:3px;top:3px;background:#fff;border-radius:50%;transition:.2s}
.sw input:checked+span{background:var(--accent)}.sw input:checked+span:before{transform:translateX(18px)}
.savebar{position:sticky;bottom:0;display:flex;gap:10px;flex-wrap:wrap;padding:12px 0;background:linear-gradient(0deg,var(--bg) 70%,transparent)}
.drop{border:2px dashed var(--line);border-radius:14px;padding:12px;transition:.15s}.drop.over{border-color:var(--accent);background:#0e1f2a}
.pcard{cursor:pointer;transition:.15s}.pcard:hover{border-color:var(--accent);transform:translateY(-2px)}
.cmp{display:grid;grid-template-columns:1fr 1fr;gap:12px}@media(max-width:950px){.cmp{grid-template-columns:1fr}}
.txt{white-space:pre-wrap;word-break:break-word;background:#050a18;border:1px solid var(--line);border-radius:10px;padding:12px;font-size:14px;line-height:1.6;max-height:420px;overflow:auto}
ins{background:#12402a;color:#bbf7d0;text-decoration:none;border-radius:3px}del{background:#471818;color:#fecaca;border-radius:3px}
dialog{background:var(--card);color:var(--fg);border:1px solid var(--line);border-radius:14px;max-width:960px;width:94vw;padding:22px}
dialog::backdrop{background:#000a}pre{white-space:pre-wrap;word-break:break-word;background:#050a18;border:1px solid var(--line);border-radius:10px;padding:12px;font-size:12.5px;max-height:340px;overflow:auto}
.keytag{display:inline-flex;align-items:center;gap:6px;padding:3px 9px;border-radius:999px;font:11.5px ui-monospace,monospace;background:#0e1730;border:1px solid var(--line);margin:2px 4px 2px 0}
.keytag .d{width:8px;height:8px;border-radius:50%;background:var(--muted)}.keytag.ok .d{background:var(--ok)}.keytag.fail .d{background:var(--err)}.keytag.mixed .d{background:var(--warn)}
.toast{position:fixed;right:20px;bottom:20px;display:flex;flex-direction:column;gap:8px;z-index:100}
.toast div{padding:11px 16px;border-radius:10px;background:#15204a;border:1px solid var(--line);box-shadow:0 8px 30px #0008;max-width:380px}
.toast .err{border-color:var(--err)}.toast .ok{border-color:var(--ok)}
.alert{padding:10px 14px;border-radius:10px;background:#3a2a0f;border:1px solid #6b4a12;color:#fcd34d;font-size:13px;margin-bottom:14px}
.steps li{margin:6px 0;color:var(--muted)}.steps li.on{color:var(--accent)}.steps li.done{color:var(--ok)}
ul.tight{margin:4px 0;padding-left:18px}.hero{text-align:center;padding:50px 20px}
.side{display:grid;grid-template-columns:200px 1fr;gap:16px}@media(max-width:850px){.side{grid-template-columns:1fr}}
.side .menu button{display:block;width:100%;text-align:left;margin-bottom:5px;background:transparent;border:1px solid transparent;color:var(--muted)}
.side .menu button.on{background:var(--card);border-color:var(--line);color:var(--fg)}
</style>
</head>
<body>
<div class="top">
  <a class="brand" href="#/">🪄 Atelier IA</a>
  <nav><a href="#/" data-nav="home">Projets</a><a href="#/new" data-nav="new">＋ Nouveau texte</a><a href="#/admin" data-nav="admin">⚙️ Admin</a></nav>
  <button class="ghost small" data-act="keys-open" id="keyPill">🔑 Clés : 0/10</button>
</div>
<div class="wrap" id="main"></div>
<div class="toast" id="toast"></div>

<dialog id="dlgKeys">
  <div class="row between" style="margin-bottom:10px"><h2 style="font-size:18px">🔑 Clés Agnes (jusqu'à 10, une par ligne)</h2><button class="ghost small" data-act="close-dlg">Fermer</button></div>
  <textarea id="keysInput" rows="7" placeholder="sk-xxxxxxxxxxxxxxxx&#10;sk-yyyyyyyyyyyyyyyy"></textarea>
  <label style="display:flex;gap:8px;align-items:center;margin:10px 0;font-size:13px;color:var(--muted)"><input type="checkbox" id="keysRemember"> Mémoriser sur cet appareil (localStorage) pour les restaurer automatiquement</label>
  <div class="row"><button data-act="keys-save" class="small">💾 Enregistrer</button><button class="ghost small" data-act="keys-test">🧪 Tester</button><span class="stat">Chargées : <b id="keyCount">0</b>/10</span></div>
  <div id="keyStatus" style="margin-top:10px"></div>
</dialog>
<dialog id="dlg"><div class="row between" style="margin-bottom:10px"><h2 id="dlgTitle" style="font-size:18px"></h2><button class="ghost small" data-act="close-dlg">Fermer</button></div><div id="dlgBody"></div></dialog>

<script>
const $=(s,r=document)=>r.querySelector(s),$$=(s,r=document)=>[...r.querySelectorAll(s)];
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const S={cfg:null,keys:0,project:null,tab:'brief',poll:null,auto:false,busy:false,admin:'prompts',rpage:0,rmode:'blocks',diff:true};
const INTENSITY={correction:['Correction','Orthographe & grammaire uniquement'],leger:['Polissage','Retouches discrètes, style conservé'],modere:['Amélioration','Réécriture équilibrée'],profond:['Réécriture profonde','Refonte complète du style']};
const QUALITY={rapide:['⚡ Rapide','Sans vérification'],standard:['✅ Standard','Vérification + 1 passe de correction'],premium:['💎 Premium','Vérification stricte + 2 passes']};
const OBJECTIVES=['Plus clair','Plus percutant','Plus émouvant','Plus professionnel','Plus accessible','Plus original','Plus concis','Plus élégant','Plus rassembleur','Plus crédible'];
const PRESERVE={noms_propres:'Noms propres',chiffres:'Chiffres & dates',citations:'Citations',structure:'Structure & titres',vers:'Vers & rimes',formules:'Formules signatures'};
const PROMPT_INFO={guardrails:['Garde-fous (ajoutés à tous les agents)','Règles absolues de fidélité, ajoutées aux prompts des ouvriers, du synthétiseur et de l\'accélérateur.'],
 analyst:['Analyste','Diagnostique le texte et compose l\'équipe d\'agents. Doit rester au format JSON demandé.'],
 synthesizer:['Synthétiseur','Fusionne les propositions des ouvriers en une version finale.'],
 verifier:['Vérificateur','Contrôle fidélité + qualité. Doit terminer par « SCORE: X/10 ».'],
 accelerator:['Accélérateur','Seconde passe si le score est sous le seuil.'],
 supervisor:['Superviseur','Bilan qualité périodique affiché dans le journal.']};
const SAMPLE="L'urgence écologique et climatique suppose de rompre avec le système de l'argent-roi.\n\nL'exigence d'une société d'harmonie des êtres humains entre eux et avec la nature doit déterminer toute l'action de l'État.\n\nLa France ne doit pas dépendre d'autres États pour ses productions essentielles : lorsqu'une crise éclate, il est déjà trop tard pour relocaliser.\n\nDe chacun selon ses moyens, à chacun selon ses besoins : cette phrase de la Sécurité sociale est la base d'une autre organisation sociale.";

async function api(action,{params={},body=null}={}){
  const qs=new URLSearchParams({action,...params});
  const r=await fetch('?'+qs,body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{});
  let j;try{j=await r.json()}catch(e){throw new Error('Réponse serveur invalide (HTTP '+r.status+')')}
  if(j.error)throw new Error(j.error);return j;
}
function toast(m,t=''){const d=document.createElement('div');d.className=t;d.textContent=m;$('#toast').appendChild(d);setTimeout(()=>d.remove(),t==='err'?7000:3500)}
const fmt=n=>Number(n||0).toLocaleString('fr-FR');
const ago=s=>{if(!s)return'';const d=new Date(s);return d.toLocaleDateString('fr-FR')+' '+d.toLocaleTimeString('fr-FR',{hour:'2-digit',minute:'2-digit'})};
const genreLabel=g=>S.cfg?.config.genres[g]?.label||g||'—';
function setBusy(el,b,txt){if(!el)return;el.disabled=b;if(txt!==undefined){if(b){el.dataset.old=el.textContent;el.textContent=txt}else if(el.dataset.old)el.textContent=el.dataset.old}}

/* ---------- Clés ---------- */
function renderKeyStatus(stats=[]){$('#keyStatus').innerHTML=stats.map(s=>{const c=s.fail===0?'ok':(s.ok===0?'fail':'mixed');return`<span class="keytag ${c}"><span class="d"></span>${esc(s.id)} — ${s.ok} OK / ${s.fail} échecs</span>`}).join('')}
function setKeyPill(n){S.keys=n;$('#keyPill').textContent=`🔑 Clés : ${n}/10`;$('#keyCount').textContent=n}
async function loadKeys(){try{const j=await api('get_keys');setKeyPill(j.count);renderKeyStatus(j.stats);return j}catch(e){}}
async function saveKeys(){const keys=$('#keysInput').value.split('\n').map(k=>k.trim()).filter(Boolean).slice(0,10);
  if(!keys.length)return toast('Collez au moins une clé.','err');
  try{const j=await api('set_keys',{body:{keys}});setKeyPill(j.count);renderKeyStatus(j.stats);
    try{if($('#keysRemember').checked)localStorage.setItem('agnes_keys',JSON.stringify(keys));else localStorage.removeItem('agnes_keys')}catch(e){}
    toast(j.count+' clé(s) enregistrée(s).','ok')}catch(e){toast(e.message,'err')}}
async function testKeys(){$('#keyStatus').innerHTML='<span class="sub">Test en cours…</span>';
  try{const j=await api('test_keys');$('#keyStatus').innerHTML=`<div class="sub" style="margin-bottom:6px">${j.results.filter(r=>r.ok).length}/${j.results.length} clés OK</div>`+j.results.map(r=>`<span class="keytag ${r.ok?'ok':'fail'}"><span class="d"></span>${esc(r.id)} ${r.ok?'✓':'✗'}</span>`).join('')}catch(e){toast(e.message,'err');loadKeys()}}
async function restoreKeys(){const j=await loadKeys();
  try{const saved=JSON.parse(localStorage.getItem('agnes_keys')||'null');
    if(saved&&saved.length){$('#keysRemember').checked=true;$('#keysInput').value=saved.join('\n');if(!j||j.count===0){const r=await api('set_keys',{body:{keys:saved}});setKeyPill(r.count)}}}catch(e){}}
function needKeys(){if(S.keys>0)return true;toast('Ajoutez d\'abord vos clés Agnes.','err');$('#dlgKeys').showModal();return false}

/* ---------- Routage ---------- */
async function route(){
  clearInterval(S.poll);S.auto=false;
  const parts=location.hash.replace(/^#\/?/,'').split('/');
  $$('[data-nav]').forEach(a=>a.classList.toggle('on',a.dataset.nav===(parts[0]==='p'?'home':(parts[0]||'home'))));
  try{
    if(!S.cfg)S.cfg=await api('cfg_get');
    if(parts[0]==='new')return viewNew();
    if(parts[0]==='admin')return viewAdmin(parts[1]);
    if(parts[0]==='p'&&parts[1])return viewProject(parts[1],parts[2]);
    return viewHome();
  }catch(e){$('#main').innerHTML=`<div class="card"><h2>Erreur</h2><p>${esc(e.message)}</p><a href="#/">← Retour</a></div>`}
}
window.addEventListener('hashchange',route);

/* ---------- Accueil ---------- */
async function viewHome(){
  const {projects}=await api('projects_list');
  if(!projects.length){$('#main').innerHTML=`<div class="card hero"><div style="font-size:46px">🪄</div><h2>Votre atelier d'écriture assisté par IA</h2>
    <p class="sub" style="max-width:620px;margin:10px auto 22px">Collez un texte (discours, poème, article, récit, e-mail…). Une équipe d'agents spécialisés l'analyse, l'améliore selon vos préférences et vérifie la fidélité au fond.</p>
    <a href="#/new"><button>＋ Créer mon premier projet</button></a></div>`;return}
  $('#main').innerHTML=`<div class="row between" style="margin-bottom:14px"><h2>Mes textes</h2><a href="#/new"><button>＋ Nouveau texte</button></a></div>
  <div class="grid3">${projects.map(p=>`<div class="card pcard" data-act="open-project" data-id="${p.id}">
    <div class="row between"><span class="badge b-genre">${esc(genreLabel(p.genre))}</span><button class="ghost small" data-act="del-project" data-id="${p.id}" title="Supprimer">🗑</button></div>
    <h3 style="margin:12px 0 4px;font-size:16px;color:var(--fg);text-transform:none;letter-spacing:0">${esc(p.title)}</h3>
    <div class="sub">${fmt(p.chars)} caractères · ${p.counts.total} blocs</div>
    <div class="bar" style="margin:12px 0 6px"><i style="width:${p.progress}%"></i></div>
    <div class="sub">${p.progress}% — ${p.counts.done} OK${p.counts.error?`, <span style="color:var(--err)">${p.counts.error} erreurs</span>`:''} · ${ago(p.updated_at)}</div></div>`).join('')}</div>`;
}

/* ---------- Nouveau projet ---------- */
function viewNew(){
  const g=S.cfg.config.genres;
  $('#main').innerHTML=`<h2>Nouveau texte</h2><p class="sub">Étape 1 : votre texte · Étape 2 : l'IA l'analyse et propose l'équipe d'agents adaptée · Étape 3 : vous affinez et lancez.</p>
  <div class="grid2" style="margin-top:14px"><div class="card">
    <label class="f" style="margin-top:0">Titre du projet</label><input type="text" id="nTitle" placeholder="Ex. Discours d'investiture, Recueil « Marées »…">
    <div class="row between" style="margin-top:14px"><label class="f" style="margin:0">Texte à améliorer</label><div class="row"><button class="ghost small" data-act="sample">Exemple</button><button class="ghost small" data-act="pick-file">📂 Importer .txt / .md</button></div></div>
    <input type="file" id="nFile" accept=".txt,.md,.text,text/plain" hidden>
    <div class="drop" id="drop" style="margin-top:6px"><textarea id="nText" rows="16" placeholder="Collez ici votre texte, même très long (des millions de caractères sont acceptés : il est envoyé par morceaux). Vous pouvez aussi glisser-déposer un fichier."></textarea></div>
    <div class="stat" id="nStats" style="margin-top:8px">0 caractère</div></div>
  <div class="card"><h3>Préférences essentielles</h3>
    <label class="f" style="margin-top:0">Type de texte</label><select id="nGenre"><option value="auto">🔎 Détection automatique par l'IA</option>${Object.entries(g).map(([k,v])=>`<option value="${k}">${esc(v.label)}</option>`).join('')}</select>
    <label class="f">Niveau de transformation</label><div class="grid2" id="nInt">${Object.entries(INTENSITY).map(([k,v])=>`<div class="opt ${k==='modere'?'on':''}" data-act="pick-opt" data-k="${k}"><b>${v[0]}</b><span>${v[1]}</span></div>`).join('')}</div>
    <label class="f">Votre objectif en une phrase <small>(facultatif)</small></label><textarea id="nNotes" rows="3" style="font-family:inherit" placeholder="Ex. Le rendre plus accessible aux jeunes sans perdre sa gravité."></textarea>
    <button id="bCreate" style="width:100%;margin-top:18px;padding:12px" data-act="create">🪄 Créer & analyser avec l'IA</button>
    <ol class="steps" id="nSteps" style="display:none;margin-top:14px"></ol></div></div>`;
  const ta=$('#nText'),upd=()=>{const t=ta.value,w=(t.match(/\S+/g)||[]).length;$('#nStats').innerHTML=`<b>${fmt(t.length)}</b> caractères · <b>${fmt(w)}</b> mots · ≈ <b>${Math.max(t?1:0,Math.ceil(t.length/1500))}</b> blocs`};
  ta.addEventListener('input',upd);
  const dz=$('#drop');dz.addEventListener('dragover',e=>{e.preventDefault();dz.classList.add('over')});dz.addEventListener('dragleave',()=>dz.classList.remove('over'));
  dz.addEventListener('drop',e=>{e.preventDefault();dz.classList.remove('over');if(e.dataTransfer.files[0])readFile(e.dataTransfer.files[0])});
  $('#nFile').addEventListener('change',e=>{if(e.target.files[0])readFile(e.target.files[0])});
}
function readFile(f){const r=new FileReader();r.onload=()=>{$('#nText').value=r.result;$('#nText').dispatchEvent(new Event('input'));if(!$('#nTitle').value)$('#nTitle').value=f.name.replace(/\.[^.]+$/,'')};r.readAsText(f)}
async function createProject(){
  const text=$('#nText').value;if(!text.trim())return toast('Collez d\'abord un texte.','err');
  if(!needKeys())return;
  const intensity=$('#nInt .opt.on')?.dataset.k||'modere';
  const steps=$('#nSteps');steps.style.display='block';
  const st=(i,t,c)=>{const li=steps.children[i];if(li){li.className=c;li.textContent=t}};
  steps.innerHTML='<li>Création du projet</li><li>Envoi du texte</li><li>Analyse IA</li>';
  const btn=$('#bCreate');btn.disabled=true;
  try{
    st(0,'Création du projet et de sa base de données…','on');
    const {id}=await api('project_create',{body:{title:$('#nTitle').value||'Texte sans titre',prefs:{genre:$('#nGenre').value,intensity,notes:$('#nNotes').value}}});
    st(0,'✓ Projet créé','done');
    const CH=120000,n=Math.ceil(text.length/CH);
    for(let i=0;i<n;i++){st(1,`Envoi du texte (${i+1}/${n})…`,'on');await api('project_chunk',{body:{id,i,text:text.slice(i*CH,(i+1)*CH)}})}
    st(1,'✓ Texte enregistré','done');
    st(2,'L\'analyste lit votre texte et compose l\'équipe d\'agents…','on');
    try{await api('project_analyze',{body:{id}});st(2,'✓ Analyse terminée','done')}catch(e){toast('Analyse impossible : '+e.message+' (relançable depuis le projet)','err')}
    location.hash='#/p/'+id;
  }catch(e){toast(e.message,'err');btn.disabled=false}
}

/* ---------- Projet ---------- */
async function viewProject(id,tab){
  const {project}=await api('project_get',{params:{id}});
  S.project=project;S.tab=tab||'brief';S.rpage=0;
  $('#main').innerHTML=`<div class="row between"><div class="row"><a href="#/" class="sub">← Projets</a></div><span class="badge b-genre" id="pGenre"></span></div>
  <div style="margin:8px 0"><h2 id="pTitle"></h2><div class="sub" id="pSub"></div></div>
  <div class="tabs" id="pTabs">${[['brief','🧭 Brief & agents'],['prod','⚙️ Production'],['result','📄 Résultat'],['journal','🧾 Journal IA']].map(([k,l])=>`<button data-act="tab" data-k="${k}">${l}</button>`).join('')}</div><div id="tabBody"></div>`;
  headProject();renderTab();
}
function headProject(){const p=S.project;$('#pTitle').textContent=p.title;$('#pGenre').textContent=genreLabel(p.prefs.genre);
  $('#pSub').textContent=`${fmt(p.chars)} caractères · ${p.counts.total} blocs · ${p.agents.filter(a=>a.enabled).length} agent(s) actif(s)`}
function syncBrief(){if(S.tab==='brief'&&$('#prefForm')){S.project.prefs=collectPrefs();S.project.agents=collectAgents();S.project.title=$('#pfTitle')?.value||S.project.title}}
function renderTab(){clearInterval(S.poll);$$('#pTabs button').forEach(b=>b.classList.toggle('on',b.dataset.k===S.tab));
  ({brief:tabBrief,prod:tabProd,result:tabResult,journal:tabJournal})[S.tab]();history.replaceState(null,'','#/p/'+S.project.id+'/'+S.tab)}

/* --- Brief --- */
function analysisCard(){
  const a=S.project.analysis;
  if(!a)return`<div class="card hero" style="padding:28px"><div style="font-size:34px">🔎</div><h2 style="font-size:18px">Texte pas encore analysé</h2><p class="sub">L'analyste détecte le genre, évalue le texte et compose l'équipe d'agents adaptée.</p><button data-act="analyze">🪄 Analyser avec l'IA</button></div>`;
  const li=l=>l&&l.length?`<ul class="tight">${l.map(x=>`<li>${esc(x)}</li>`).join('')}</ul>`:'<div class="sub">—</div>';
  return`<div class="card"><div class="row between"><h3 style="margin:0">Diagnostic de l'analyste</h3><button class="ghost small" data-act="analyze">🔄 Ré-analyser</button></div>
  ${a.warning?`<div class="alert" style="margin-top:12px">${esc(a.warning)}</div>`:''}
  <p style="margin:12px 0 6px"><span class="badge b-genre">${esc(genreLabel(a.genre))}</span> &nbsp;${esc(a.resume)}</p>
  <div class="sub">Ton actuel : <b style="color:var(--fg)">${esc(a.ton_actuel||'—')}</b> · Public : <b style="color:var(--fg)">${esc(a.public_cible||'—')}</b> · ${fmt(a.features?.words)} mots · ${a.features?.paragraphs} paragraphes</div>
  <div class="grid2" style="margin-top:12px"><div><small>✅ POINTS FORTS</small>${li(a.points_forts)}</div><div><small>⚠️ À AMÉLIORER</small>${li(a.points_faibles)}</div></div>
  ${a.explication_equipe?`<div class="sub" style="margin-top:8px">🤖 ${esc(a.explication_equipe)}</div>`:''}</div>`;
}
function tabBrief(){
  const p=S.project,pr=p.prefs,a=p.analysis||{},g=S.cfg.config.genres;
  const objs=[...new Set([...(a.objectifs_suggeres||[]),...OBJECTIVES,...pr.objectives])];
  $('#tabBody').innerHTML=`${analysisCard()}<div id="prefForm" class="grid2">
  <div class="card"><h3>Cahier des charges</h3>
    <label class="f" style="margin-top:0">Titre</label><input type="text" id="pfTitle" value="${esc(p.title)}">
    <label class="f">Type de texte</label><select id="pfGenre">${Object.entries(g).map(([k,v])=>`<option value="${k}" ${pr.genre===k?'selected':''}>${esc(v.label)}</option>`).join('')}</select>
    <label class="f">Ton souhaité</label><input type="text" id="pfTone" value="${esc(pr.tone)}" placeholder="Ex. chaleureux et solennel">
    ${a.tons_suggeres?.length?`<div class="chips" style="margin-top:6px">${a.tons_suggeres.map(t=>`<span class="chip" data-act="set-tone" data-v="${esc(t)}">${esc(t)}</span>`).join('')}</div>`:''}
    <label class="f">Public visé</label><input type="text" id="pfAud" value="${esc(pr.audience)}">
    <label class="f">Objectifs d'amélioration</label><div class="chips" id="pfObj">${objs.map(o=>`<span class="chip ${pr.objectives.includes(o)?'on':''}" data-act="chip">${esc(o)}</span>`).join('')}</div>
    <label class="f">Niveau de transformation</label><div class="grid2" id="pfInt">${Object.entries(INTENSITY).map(([k,v])=>`<div class="opt ${pr.intensity===k?'on':''}" data-act="pick-opt" data-k="${k}"><b>${v[0]}</b><span>${v[1]}</span></div>`).join('')}</div>
    <label class="f">Longueur</label><select id="pfLen"><option value="conserver" ${pr.length==='conserver'?'selected':''}>Conserver la longueur</option><option value="raccourcir" ${pr.length==='raccourcir'?'selected':''}>Raccourcir (≈ −20 %)</option><option value="etoffer" ${pr.length==='etoffer'?'selected':''}>Étoffer (≈ +20 %)</option></select>
    <label class="f">À préserver à l'identique</label><div class="chips" id="pfPres">${Object.entries(PRESERVE).map(([k,v])=>`<span class="chip ${pr.preserve.includes(k)?'on':''}" data-act="chip" data-k="${k}">${v}</span>`).join('')}</div>
    <label class="f">Niveau de qualité</label><div class="grid3" id="pfQ">${Object.entries(QUALITY).map(([k,v])=>`<div class="opt ${pr.quality===k?'on':''}" data-act="pick-opt" data-k="${k}"><b>${v[0]}</b><span>${v[1]}</span></div>`).join('')}</div>
    <label class="f">Consignes libres <small>(prioritaires sur tout le reste)</small></label><textarea id="pfNotes" rows="4" style="font-family:inherit">${esc(pr.notes)}</textarea>
    <details><summary>Réglages avancés</summary><label class="f" style="margin-top:0">Taille des blocs (caractères, 0 = automatique selon le type)</label><input type="number" id="pfBlock" min="0" max="6000" value="${pr.block_size||0}"></details></div>
  <div class="card"><div class="row between"><h3 style="margin:0">Équipe d'agents</h3><small>Mode Correction : seul le correcteur agit</small></div>
    <p class="sub" style="margin:6px 0 12px">Chaque agent propose sa version du bloc ; le synthétiseur fusionne. Modifiez librement noms et prompts.</p>
    <div id="agentList"></div>
    <div class="row" style="margin-top:6px"><select id="libSel" style="flex:1;min-width:160px"><option value="">+ Ajouter depuis la bibliothèque…</option>${S.cfg.config.agent_library.map(a=>`<option value="${a.id}">${esc(a.icon+' '+a.name)}</option>`).join('')}</select>
    <button class="ghost small" data-act="ag-add-lib">Ajouter</button><button class="ghost small" data-act="ag-add-custom">+ Agent perso</button></div></div></div>
  <div class="savebar"><button class="ghost" data-act="save-brief">💾 Enregistrer</button><button data-act="launch" ${p.analysis?'':'disabled'}>🚀 Préparer les blocs & lancer</button>
    ${p.counts.total?`<button class="ghost" data-act="tab" data-k="prod">Voir la production (${p.counts.done}/${p.counts.total})</button>`:''}</div>`;
  renderAgents();
}
function agentCard(a){return`<div class="agent-card ${a.enabled?'':'off'}" data-id="${esc(a.id)}"><div class="ac-head"><input type="text" class="ac-icon" value="${esc(a.icon)}" maxlength="4"><input type="text" class="ac-name" value="${esc(a.name)}" maxlength="60">
  <label class="sw"><input type="checkbox" class="ac-en" ${a.enabled?'checked':''}><span></span></label><button class="ghost small" data-act="ag-up">↑</button><button class="ghost small" data-act="ag-down">↓</button><button class="ghost small" data-act="ag-del">🗑</button></div>
  <details><summary>Prompt & créativité</summary><textarea class="ac-prompt" rows="6">${esc(a.prompt)}</textarea><div class="row" style="margin-top:8px"><small>Créativité : <b class="ac-tv">${a.temperature}</b></small><input type="range" class="ac-temp" min="0" max="1.2" step="0.05" value="${a.temperature}" style="flex:1"></div></details></div>`}
function renderAgents(){const l=$('#agentList');l.innerHTML=S.project.agents.length?S.project.agents.map(agentCard).join(''):'<div class="alert">Aucun agent : lancez l\'analyse ou ajoutez-en depuis la bibliothèque.</div>'}
function collectAgents(){return $$('#agentList .agent-card').map(c=>({id:c.dataset.id,name:$('.ac-name',c).value,icon:$('.ac-icon',c).value,prompt:$('.ac-prompt',c).value,temperature:parseFloat($('.ac-temp',c).value),enabled:$('.ac-en',c).checked?1:0}))}
function collectPrefs(){return{genre:$('#pfGenre').value,tone:$('#pfTone').value,audience:$('#pfAud').value,objectives:$$('#pfObj .chip.on').map(c=>c.textContent),
  intensity:$('#pfInt .opt.on')?.dataset.k||'modere',length:$('#pfLen').value,preserve:$$('#pfPres .chip.on').map(c=>c.dataset.k),
  notes:$('#pfNotes').value,quality:$('#pfQ .opt.on')?.dataset.k||'standard',block_size:parseInt($('#pfBlock').value)||0}}
async function saveBrief(quiet){syncBrief();const p=S.project;
  const j=await api('project_save',{body:{id:p.id,title:p.title,prefs:p.prefs,agents:p.agents}});S.project=j.project;headProject();if(!quiet)toast('Enregistré.','ok')}

/* --- Production --- */
function tabProd(){
  $('#tabBody').innerHTML=`<div class="card"><div class="row between"><div class="row"><button id="bStep" data-act="step">⏭ Traiter un lot</button><button class="ghost" id="bAuto" data-act="auto">⚡ Mode auto</button><button class="ghost" data-act="retry-errors">↻ Relancer les erreurs</button></div>
  <div class="stat">Blocs : <b id="sTotal">0</b> · OK : <b id="sDone">0</b> · Erreurs : <b id="sErr">0</b> · Dernier lot : <b id="sEl">—</b></div></div>
  <div class="bar" style="margin-top:14px"><i id="pBar"></i></div><div class="stat" id="pTxt" style="margin-top:6px"></div><div id="keyStatLive" style="margin-top:8px"></div></div>
  <div class="grid2"><div class="card"><h3>Blocs</h3><div class="scroll"><table><thead><tr><th>#</th><th>Statut</th><th>Orig.</th><th>Nouv.</th><th>Score</th></tr></thead><tbody id="blkTbl"></tbody></table></div></div>
  <div class="card"><h3>Journal des agents</h3><div class="logbox" id="logBox"></div></div></div>`;
  refreshProd();S.poll=setInterval(()=>{if(!S.busy)refreshProd()},3000);
}
async function refreshProd(){
  if(!$('#blkTbl'))return;
  try{const s=await api('status',{params:{id:S.project.id}});S.project.counts={...s.counts};
    $('#sTotal').textContent=s.counts.total;$('#sDone').textContent=s.counts.done;$('#sErr').textContent=s.counts.error;$('#pBar').style.width=s.progress+'%';
    $('#pTxt').textContent=s.counts.total?`${s.progress}% — ${s.counts.done} OK, ${s.counts.error} erreurs, ${s.counts.pending+s.counts.running} en attente (${s.keys} clé(s))`:'Aucun bloc : préparez-les depuis l\'onglet « Brief & agents ».';
    $('#blkTbl').innerHTML=s.blocks.map(r=>`<tr class="click" data-act="goto-block" data-i="${r.idx}"><td>${r.idx}</td><td><span class="badge b-${r.status}">${r.status}</span></td><td>${r.lo||0}</td><td>${r.li||0}</td><td>${r.score!=null?r.score+'/10':'—'}</td></tr>`).join('');
    $('#keyStatLive').innerHTML=(s.key_stats||[]).map(k=>`<span class="keytag ${k.fail===0?'ok':(k.ok===0?'fail':'mixed')}"><span class="d"></span>${esc(k.id)} ${k.ok}/${k.fail}</span>`).join('');
    const l=await api('logs',{params:{id:S.project.id}});const ag={planificateur:'',analyste:''};
    $('#logBox').innerHTML=l.logs.map(x=>`<div class="logline"><span class="ag">[${esc(x.agent)}]</span> ${x.block_idx!=null?`<span class="sub">#${x.block_idx}</span> `:''}${esc(x.message)}</div>`).join('')||'<div class="sub">—</div>';
    $('#logBox').scrollTop=1e9;
    if(!S.auto&&$('#bStep'))$('#bStep').disabled=!(s.counts.pending+s.counts.running)
  }catch(e){}
}
async function doStep(){
  if(S.busy)return;if(!needKeys())return;S.busy=true;const b=$('#bStep');if(b)b.disabled=true;
  try{const r=await api('step',{params:{id:S.project.id}});if($('#sEl'))$('#sEl').textContent=r.elapsed+'s'}
  catch(e){toast(e.message,'err');throw e}finally{S.busy=false;await refreshProd()}
}
async function autoLoop(){
  S.auto=true;const ba=$('#bAuto');if(ba)ba.textContent='⏸ Arrêter l\'auto';let fails=0;
  while(S.auto&&S.tab==='prod'){
    const s=await api('status',{params:{id:S.project.id}}).catch(()=>null);
    if(!s||s.counts.pending+s.counts.running===0)break;
    try{await doStep();fails=0}catch(e){if(++fails>=3)break;await new Promise(r=>setTimeout(r,2000))}
  }
  S.auto=false;if($('#bAuto'))$('#bAuto').textContent='⚡ Mode auto';
  const s=await api('status',{params:{id:S.project.id}}).catch(()=>null);
  if(s&&s.counts.total&&!s.counts.pending&&!s.counts.running)toast(`Terminé : ${s.counts.done} bloc(s) OK, ${s.counts.error} erreur(s).`,'ok');
}

/* --- Résultat --- */
function diffHtml(a,b){const A=a.split(/(\s+)/).filter(x=>x!==''),B=b.split(/(\s+)/).filter(x=>x!=='');const n=A.length,m=B.length;if(n*m>360000)return null;
  const dp=Array.from({length:n+1},()=>new Uint16Array(m+1));
  for(let i=n-1;i>=0;i--)for(let j=m-1;j>=0;j--)dp[i][j]=A[i]===B[j]?dp[i+1][j+1]+1:Math.max(dp[i+1][j],dp[i][j+1]);
  let i=0,j=0,ha='',hb='';
  while(i<n&&j<m){if(A[i]===B[j]){ha+=esc(A[i]);hb+=esc(B[j]);i++;j++}else if(dp[i+1][j]>=dp[i][j+1]){ha+='<del>'+esc(A[i])+'</del>';i++}else{hb+='<ins>'+esc(B[j])+'</ins>';j++}}
  while(i<n)ha+='<del>'+esc(A[i++])+'</del>';while(j<m)hb+='<ins>'+esc(B[j++])+'</ins>';return[ha,hb]}
function tabResult(){
  const id=S.project.id,u=(w,f)=>`?action=export&id=${id}&which=${w}&format=${f}`;
  $('#tabBody').innerHTML=`<div class="card"><div class="row between"><div class="row">
   <button class="ghost small ${S.rmode==='blocks'?'on':''}" data-act="rmode" data-k="blocks">Bloc par bloc</button><button class="ghost small" data-act="rmode" data-k="final">Texte final</button>
   <label class="row sub" style="gap:6px"><input type="checkbox" id="dfChk" ${S.diff?'checked':''}> Voir les modifications</label></div>
   <div class="row"><a href="${u('improved','txt')}"><button class="small">⬇ .txt</button></a><a href="${u('improved','md')}"><button class="small">⬇ .md</button></a><button class="ghost small" data-act="copy-final">📋 Copier</button><a href="${u('original','txt')}"><button class="ghost small">Original</button></a></div></div></div><div id="resBody"></div>`;
  $('#dfChk').onchange=e=>{S.diff=e.target.checked;loadResult()};loadResult();
}
async function loadResult(){
  const box=$('#resBody');box.innerHTML='<div class="sub">Chargement…</div>';
  if(S.rmode==='final'){const t=await fetch(`?action=export&id=${S.project.id}&which=improved&inline=1`).then(r=>r.text());box.innerHTML=`<div class="card"><div class="txt" style="max-height:none;font-size:15px">${esc(t)}</div></div>`;return}
  const PG=8,j=await api('blocks_full',{params:{id:S.project.id,offset:S.rpage*PG,limit:PG}});
  if(!j.total){box.innerHTML='<div class="card sub">Aucun bloc. Préparez le projet depuis « Brief & agents ».</div>';return}
  const pages=Math.ceil(j.total/PG);
  const pager=`<div class="row between" style="margin-bottom:12px"><button class="ghost small" data-act="rpage" data-d="-1" ${S.rpage<=0?'disabled':''}>←</button><span class="stat">Page <b>${S.rpage+1}</b>/${pages} — ${j.total} blocs</span><button class="ghost small" data-act="rpage" data-d="1" ${S.rpage>=pages-1?'disabled':''}>→</button></div>`;
  box.innerHTML=pager+j.blocks.map(b=>{
    let ho=esc(b.original),hi=b.improved?esc(b.improved):'<span class="sub">(pas encore traité)</span>';
    if(S.diff&&b.improved){const d=diffHtml(b.original,b.improved);if(d){ho=d[0];hi=d[1]}}
    const sc=(b.analysis||'').match(/SCORE:\s*(\d+)/gi);const score=sc?sc[sc.length-1].replace(/\D/g,''):null;
    return`<div class="card" data-idx="${b.idx}"><div class="row between"><div class="row"><b>Bloc #${b.idx}</b><span class="badge b-${b.status}">${b.status}</span>${score?`<span class="badge b-info">${score}/10</span>`:''}</div>
    <div class="row"><button class="ghost small" data-act="blk-edit">✏️ Éditer</button><button class="ghost small" data-act="blk-restore">↩ Original</button><button class="ghost small" data-act="blk-retry">🔁 Relancer</button><button class="ghost small" data-act="blk-info">ℹ️ Analyse</button></div></div>
    <div class="cmp" style="margin-top:10px"><div><small>ORIGINAL</small><div class="txt">${ho}</div></div><div><small>AMÉLIORÉ</small><div class="txt blk-imp" data-raw="${esc(b.improved||'')}">${hi}</div></div></div>
    <input type="hidden" class="blk-an" value="${esc(b.analysis||'')}"></div>`}).join('')+pager;
}

/* --- Journal IA --- */
async function callsTable(filter,mount,showProject){
  const j=await api('calls_list',{params:{...filter,limit:120}});
  mount.innerHTML=`<div class="scroll" style="max-height:640px"><table><thead><tr><th>#</th><th>Agent</th>${showProject?'<th>Projet</th>':''}<th>Bloc</th><th>Durée</th><th>Clé</th><th>Aperçu réponse</th></tr></thead><tbody>${j.calls.map(c=>`<tr class="click" data-act="call-open" data-id="${c.id}"><td>${c.id}</td><td>${esc(c.agent)}</td>${showProject?`<td>${esc(c.project_id||'')}</td>`:''}<td>${c.block_idx??'—'}</td><td>${(c.ms/1000).toFixed(1)}s</td><td>${esc(c.key_id)}</td><td style="${c.ok?'':'color:var(--err)'}">${esc(c.preview)}</td></tr>`).join('')||'<tr><td colspan="7" class="sub">Aucun appel.</td></tr>'}</tbody></table></div>`;
}
function tabJournal(){
  $('#tabBody').innerHTML=`<div class="card"><div class="row between"><h3 style="margin:0">Prompts envoyés & réponses de l'IA</h3><div class="row"><input type="text" id="jFilter" placeholder="Filtrer par agent…" style="width:200px"><button class="ghost small" data-act="journal-refresh">↻</button></div></div><p class="sub">Cliquez sur une ligne pour voir le prompt complet (système + utilisateur) et la réponse.</p><div id="jBody"></div></div>`;
  journalRefresh();
}
function journalRefresh(){callsTable({project_id:S.project.id,agent:$('#jFilter')?.value||''},$('#jBody'),false)}
async function openCall(id){
  const {call:c}=await api('call_get',{params:{call_id:id}});
  $('#dlgTitle').textContent=`Appel #${c.id} — ${c.agent} ${c.ok?'':'(échec)'}`;
  $('#dlgBody').innerHTML=`<div class="sub" style="margin-bottom:8px">${esc(c.model)} · ${(c.ms/1000).toFixed(1)}s · clé ${esc(c.key_id)} · ${ago(c.created_at)} · projet ${esc(c.project_id||'—')} · bloc ${c.block_idx??'—'}</div><h3>Prompt</h3><pre>${esc(c.prompt)}</pre><h3>Réponse</h3><pre>${esc(c.response)}</pre>`;
  $('#dlg').showModal();
}

/* ---------- ADMIN ---------- */
const ADMIN_TABS=[['prompts','📝 Prompts système'],['library','🤖 Bibliothèque d\'agents'],['genres','📚 Types de texte'],['params','🎛 Paramètres'],['advanced','🧪 Avancé'],['calls','🧾 Journal IA'],['keys','🔑 Clés']];
function viewAdmin(sec){
  S.admin=sec||S.admin;
  $('#main').innerHTML=`<h2>Administration</h2><div class="alert">⚠️ Accès libre, sans mot de passe. Protégez cette page (.htpasswd, IP) si le site est public.</div>
  <div class="side"><div class="menu card" style="padding:10px;align-self:start">${ADMIN_TABS.map(([k,l])=>`<button data-act="admin-tab" data-k="${k}" class="${S.admin===k?'on':''}">${l}</button>`).join('')}</div><div id="admBody"></div></div>`;
  ({prompts:admPrompts,library:admLibrary,genres:admGenres,params:admParams,advanced:admAdvanced,calls:admCalls,keys:admKeys})[S.admin]();
}
const isCustom=sec=>S.cfg.customized.includes(sec);
const saveBar=sec=>`<div class="savebar"><button data-act="adm-save" data-s="${sec}">💾 Enregistrer</button><button class="danger" data-act="adm-reset" data-s="${sec}">↺ Valeurs par défaut</button>${isCustom(sec)?'<span class="badge b-info" style="align-self:center">personnalisé</span>':''}</div>`;
function admPrompts(){const c=S.cfg.config.prompts,d=S.cfg.defaults.prompts;
  $('#admBody').innerHTML=Object.entries(PROMPT_INFO).map(([k,[t,h]])=>`<div class="card"><div class="row between"><h3 style="margin:0">${t}</h3>${c[k]!==d[k]?'<span class="badge b-info">modifié</span>':''}</div><p class="sub" style="margin:4px 0 8px">${h}</p><textarea data-p="${k}" rows="${k==='analyst'?10:6}">${esc(c[k])}</textarea></div>`).join('')+saveBar('prompts')}
function agLibCard(a){return`<div class="agent-card" data-id="${esc(a.id)}"><div class="ac-head"><input type="text" class="ac-icon" value="${esc(a.icon)}" maxlength="4"><input type="text" class="ac-name" value="${esc(a.name)}"><small style="white-space:nowrap">${esc(a.id)}</small><button class="ghost small" data-act="lib-del">🗑</button></div>
  <label class="f">Prompt système</label><textarea class="ac-prompt" rows="4">${esc(a.prompt)}</textarea><div class="grid2"><div><label class="f">Créativité (0–1.2)</label><input type="number" class="ac-temp" step="0.05" min="0" max="1.2" value="${a.temperature}"></div><div><label class="f">Genres associés (ids, vide = tous)</label><input type="text" class="ac-genres" value="${esc((a.genres||[]).join(', '))}"></div></div></div>`}
function admLibrary(){$('#admBody').innerHTML=`<div class="card"><p class="sub">Agents proposés à l'analyste et dans « Ajouter depuis la bibliothèque ». Ids de genres : ${Object.keys(S.cfg.config.genres).join(', ')}.</p><div id="libList">${S.cfg.config.agent_library.map(agLibCard).join('')}</div><button class="ghost small" data-act="lib-add">+ Nouvel agent</button></div>`+saveBar('agent_library')}
function admGenres(){const g=S.cfg.config.genres;
  $('#admBody').innerHTML=`<div class="card"><p class="sub">Chaque type de texte définit ses règles de spécialisation (injectées dans tous les prompts), la taille des blocs et l'équipe par défaut. Agents disponibles : ${S.cfg.config.agent_library.map(a=>a.id).join(', ')}.</p><div id="gList">${Object.entries(g).map(([k,v])=>genreCard(k,v)).join('')}</div><button class="ghost small" data-act="genre-add">+ Nouveau type de texte</button></div>`+saveBar('genres')}
function genreCard(k,v){return`<div class="agent-card" data-id="${esc(k)}"><div class="ac-head"><input type="text" class="g-label ac-name" value="${esc(v.label)}"><small style="white-space:nowrap">${esc(k)}</small>${k==='autre'?'':'<button class="ghost small" data-act="genre-del">🗑</button>'}</div>
  <div class="grid2"><div><label class="f">Taille des blocs</label><input type="number" class="g-size" value="${v.block_size}" min="400" max="6000"></div><div><label class="f">Agents par défaut (ids)</label><input type="text" class="g-ag" value="${esc((v.default_agents||[]).join(', '))}"></div></div>
  <label class="f">Règles de spécialisation</label><textarea class="g-rules" rows="3">${esc(v.rules)}</textarea></div>`}
const PARAM_DEF=[['model','Modèle texte','text'],['api_base','URL de l\'API','text'],['block_size','Taille de bloc par défaut','number'],['max_workers','Agents en parallèle (max)','number'],['score_threshold','Seuil de score (info)','number'],['context_chars','Contexte du bloc précédent (caractères)','number'],['supervisor_every','Superviseur tous les N blocs (0 = off)','number'],['default_temperature','Température par défaut','number']];
function admParams(){const p=S.cfg.config.params;$('#admBody').innerHTML=`<div class="card"><div class="grid2">${PARAM_DEF.map(([k,l,t])=>`<div><label class="f" style="margin-top:0">${l}</label><input type="${t}" data-k="${k}" step="any" value="${esc(p[k])}"></div>`).join('')}</div></div>`+saveBar('params')}
function admAdvanced(){const c=S.cfg.config;$('#admBody').innerHTML=`<div class="card"><h3>Directives d'intensité (JSON)</h3><textarea id="advInt" rows="9">${esc(JSON.stringify(c.intensity,null,2))}</textarea><div class="savebar"><button data-act="adm-save" data-s="intensity">💾 Enregistrer</button><button class="danger" data-act="adm-reset" data-s="intensity">↺ Défaut</button></div></div>
  <div class="card"><h3>Niveaux de qualité (JSON : verifier, passes, threshold)</h3><textarea id="advQ" rows="12">${esc(JSON.stringify(c.quality,null,2))}</textarea><div class="savebar"><button data-act="adm-save" data-s="quality">💾 Enregistrer</button><button class="danger" data-act="adm-reset" data-s="quality">↺ Défaut</button></div></div>
  <div class="card"><button class="danger" data-act="adm-reset" data-s="all">↺ Tout réinitialiser (prompts, agents, types, paramètres)</button></div>`}
function admCalls(){$('#admBody').innerHTML=`<div class="card"><div class="row between"><h3 style="margin:0">Tous les appels IA</h3><div class="row"><input type="text" id="aFilter" placeholder="Agent…" style="width:160px"><label class="row sub" style="gap:5px"><input type="checkbox" id="aErr"> erreurs</label><button class="ghost small" data-act="adm-calls-refresh">↻</button></div></div><div id="aBody" style="margin-top:12px"></div></div>`;admCallsRefresh()}
function admCallsRefresh(){callsTable({agent:$('#aFilter')?.value||'',only_errors:$('#aErr')?.checked?1:''},$('#aBody'),true)}
async function admKeys(){const j=await api('get_keys');$('#admBody').innerHTML=`<div class="card"><h3>Clés de cette session</h3><p>${j.masked.map(m=>`<span class="keytag"><span class="d"></span>${esc(m)}</span>`).join('')||'<span class="sub">Aucune clé.</span>'}</p><div class="chips">${j.stats.map(k=>`<span class="keytag ${k.fail===0?'ok':(k.ok===0?'fail':'mixed')}"><span class="d"></span>${esc(k.id)} ${k.ok} OK / ${k.fail} échecs</span>`).join('')}</div><button style="margin-top:14px" data-act="keys-open">Gérer les clés</button></div>`}

async function admSave(sec){
  let data={};
  if(sec==='prompts')$$('#admBody textarea[data-p]').forEach(t=>data[t.dataset.p]=t.value);
  else if(sec==='params')$$('#admBody input[data-k]').forEach(i=>data[i.dataset.k]=i.value);
  else if(sec==='agent_library')data=$$('#libList .agent-card').map(c=>({id:c.dataset.id,name:$('.ac-name',c).value,icon:$('.ac-icon',c).value,prompt:$('.ac-prompt',c).value,temperature:parseFloat($('.ac-temp',c).value),genres:$('.ac-genres',c).value}));
  else if(sec==='genres')$$('#gList .agent-card').forEach(c=>data[c.dataset.id]={label:$('.g-label',c).value,block_size:$('.g-size',c).value,rules:$('.g-rules',c).value,default_agents:$('.g-ag',c).value});
  else if(sec==='intensity'||sec==='quality'){try{data=JSON.parse($(sec==='intensity'?'#advInt':'#advQ').value)}catch(e){return toast('JSON invalide : '+e.message,'err')}}
  try{S.cfg=await api('cfg_save',{body:{section:sec,data}});toast('Configuration enregistrée.','ok');viewAdmin()}catch(e){toast(e.message,'err')}
}

/* ---------- Actions (délégation) ---------- */
const A={
 'keys-open'(){$('#dlgKeys').showModal()},'keys-save':saveKeys,'keys-test':testKeys,'close-dlg'(el){el.closest('dialog').close()},
 'open-project'(el){location.hash='#/p/'+el.dataset.id},
 async 'del-project'(el,e){e.stopPropagation();if(!confirm('Supprimer ce projet et sa base de données ?'))return;await api('project_delete',{body:{id:el.dataset.id}});viewHome()},
 'pick-opt'(el){$$('.opt',el.parentNode).forEach(o=>o.classList.remove('on'));el.classList.add('on')},
 'chip'(el){el.classList.toggle('on')},'set-tone'(el){$('#pfTone').value=el.dataset.v},
 'sample'(){$('#nText').value=SAMPLE;$('#nText').dispatchEvent(new Event('input'));if(!$('#nTitle').value)$('#nTitle').value='Exemple de discours'},
 'pick-file'(){$('#nFile').click()},'create':createProject,
 'tab'(el){syncBrief();S.tab=el.dataset.k;renderTab()},
 async 'analyze'(el){if(!needKeys())return;try{syncBrief();await saveBrief(true)}catch(e){}setBusy(el,true,'Analyse en cours…');
   try{const j=await api('project_analyze',{body:{id:S.project.id,keep_agents:false}});S.project=j.project;headProject();tabBrief();toast('Analyse terminée.','ok')}catch(e){toast(e.message,'err');setBusy(el,false)}},
 async 'save-brief'(){try{await saveBrief()}catch(e){toast(e.message,'err')}},
 async 'launch'(el){if(!needKeys())return;
   if(S.project.counts.done>0&&!confirm('Les blocs sont re-découpés : les résultats déjà produits seront effacés. Continuer ?'))return;
   try{setBusy(el,true,'Préparation…');await saveBrief(true);const j=await api('project_prepare',{body:{id:S.project.id}});S.project=j.project;headProject();S.tab='prod';renderTab();autoLoop()}catch(e){toast(e.message,'err');setBusy(el,false)}},
 'ag-add-lib'(){const id=$('#libSel').value;if(!id)return;syncBrief();const a=S.cfg.config.agent_library.find(x=>x.id===id);
   if(S.project.agents.some(x=>x.id===id))return toast('Agent déjà présent.');S.project.agents.push({id:a.id,name:a.name,icon:a.icon,prompt:a.prompt,temperature:a.temperature,enabled:1});renderAgents()},
 'ag-add-custom'(){syncBrief();S.project.agents.push({id:'c'+Math.random().toString(36).slice(2,8),name:'Nouvel agent',icon:'🎯',prompt:'Tu es un expert en … Réécris le texte pour …',temperature:0.7,enabled:1});renderAgents();$$('#agentList details').pop().open=true},
 'ag-up'(el){mv(el,-1)},'ag-down'(el){mv(el,1)},
 'ag-del'(el){syncBrief();const id=el.closest('.agent-card').dataset.id;S.project.agents=S.project.agents.filter(a=>a.id!==id);renderAgents()},
 'step'(){doStep().catch(()=>{})},
 'auto'(){if(S.auto){S.auto=false}else{if(!needKeys())return;autoLoop()}},
 async 'retry-errors'(){await api('block_retry',{body:{id:S.project.id,all_errors:1}});toast('Blocs en erreur remis en file.','ok');refreshProd()},
 'goto-block'(el){S.rpage=Math.floor(el.dataset.i/8);S.tab='result';S.rmode='blocks';renderTab()},
 'rmode'(el){S.rmode=el.dataset.k;loadResult()},
 'rpage'(el){S.rpage+=parseInt(el.dataset.d);loadResult()},
 async 'copy-final'(){const t=await fetch(`?action=export&id=${S.project.id}&which=improved&inline=1`).then(r=>r.text());await navigator.clipboard.writeText(t);toast('Texte copié.','ok')},
 'blk-edit'(el){const card=el.closest('.card'),imp=$('.blk-imp',card);
   if(imp.querySelector('textarea')){imp.innerHTML=esc(imp.dataset.raw);el.textContent='✏️ Éditer';return}
   imp.innerHTML=`<textarea rows="10" style="width:100%">${esc(imp.dataset.raw||$('.txt',card).textContent)}</textarea><button class="small" data-act="blk-save" style="margin-top:8px">💾 Enregistrer</button>`;el.textContent='✖ Annuler'},
 async 'blk-save'(el){const card=el.closest('.card');await api('block_save',{body:{id:S.project.id,idx:+card.dataset.idx,improved:$('textarea',card).value}});toast('Bloc mis à jour.','ok');loadResult()},
 async 'blk-restore'(el){await api('block_restore',{body:{id:S.project.id,idx:+el.closest('.card').dataset.idx}});toast('Original rétabli.','ok');loadResult()},
 async 'blk-retry'(el){await api('block_retry',{body:{id:S.project.id,idx:+el.closest('.card').dataset.idx}});toast('Bloc remis en file : relancez dans « Production ».','ok');loadResult()},
 'blk-info'(el){const card=el.closest('.card');$('#dlgTitle').textContent='Analyse du vérificateur — bloc #'+card.dataset.idx;$('#dlgBody').innerHTML=`<pre>${esc($('.blk-an',card).value||'(aucune analyse)')}</pre>`;$('#dlg').showModal()},
 'journal-refresh':journalRefresh,'call-open'(el){openCall(el.dataset.id)},
 'admin-tab'(el){location.hash='#/admin/'+el.dataset.k},'adm-calls-refresh':admCallsRefresh,
 'adm-save'(el){admSave(el.dataset.s)},
 async 'adm-reset'(el){if(!confirm('Revenir aux valeurs par défaut ?'))return;S.cfg=await api('cfg_reset',{body:{section:el.dataset.s}});toast('Réinitialisé.','ok');viewAdmin()},
 'lib-add'(){$('#libList').insertAdjacentHTML('beforeend',agLibCard({id:'',name:'Nouvel agent',icon:'🎯',prompt:'Tu es un expert en … Réécris le texte pour …',temperature:0.7,genres:[]}))},
 'lib-del'(el){el.closest('.agent-card').remove()},
 'genre-add'(){const k='t'+Math.random().toString(36).slice(2,7);$('#gList').insertAdjacentHTML('beforeend',genreCard(k,{label:'Nouveau type',block_size:1500,rules:'',default_agents:['clarte','correcteur']}))},
 'genre-del'(el){el.closest('.agent-card').remove()},
};
function mv(el,d){syncBrief();const id=el.closest('.agent-card').dataset.id,a=S.project.agents,i=a.findIndex(x=>x.id===id),j=i+d;if(j<0||j>=a.length)return;[a[i],a[j]]=[a[j],a[i]];renderAgents()}
document.addEventListener('click',e=>{const el=e.target.closest('[data-act]');if(!el)return;const f=A[el.dataset.act];if(f){const r=f(el,e);if(r&&r.catch)r.catch(err=>toast(err.message,'err'))}});
document.addEventListener('input',e=>{if(e.target.classList.contains('ac-temp')){const tv=e.target.closest('.agent-card').querySelector('.ac-tv');if(tv)tv.textContent=e.target.value}
  if(e.target.classList.contains('ac-en'))e.target.closest('.agent-card').classList.toggle('off',!e.target.checked)});

restoreKeys().then(route);
</script>
</body>
</html>
