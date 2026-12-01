<?php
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
const BATCH_MAX_DURATION = 55.0;
const HARD_DURATION      = 85.0;
const BULK_HARD_DURATION = 170.0;
const CURL_TIMEOUT       = 90;

// ============================================================
// CONFIGURATION PAR DÉFAUT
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
        'scenario' => ['label' => 'Scénario / script', 'block_size' => 2200,
            'rules' => "Respecte le format scénario : didascalies, dialogues, séquences. Ne change aucun événement. Renforce le sous-texte des dialogues et la lisibilité des scènes.",
            'default_agents' => ['narration', 'imagerie', 'hyper_impact', 'correcteur']],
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
        ['id' => 'narration', 'name' => 'Directeur de narration', 'icon' => '📖', 'temperature' => 0.75, 'genres' => ['roman_nouvelle', 'scenario'],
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
        ['id' => 'hyper_orateur', 'name' => 'Orateur de feu', 'icon' => '🔥', 'temperature' => 0.85, 'genres' => ['discours_politique', 'essai_tribune'],
         'prompt' => "Tu es un orateur de feu, dans la lignée des grandes harangues. Fais vibrer le texte : montées en puissance, phrases courtes et frappées, images saisissantes, rythme oral irrésistible. Amplifie la conviction sans trahir les faits ni les positions. Chaque paragraphe doit laisser une empreinte mémorable."],
        ['id' => 'hyper_narrateur', 'name' => 'Narrateur immersif', 'icon' => '🌊', 'temperature' => 0.8, 'genres' => ['roman_nouvelle', 'scenario'],
         'prompt' => "Tu es un narrateur immersif de très haut niveau. Plonge le lecteur dans la scène : cinq sens sollicités, micro-événements concrets, tension narrative accrue, rythme des phrases varié. Ne change aucun événement, aucun dialogue important, aucun point de vue."],
        ['id' => 'hyper_styliste', 'name' => 'Styliste virtuose', 'icon' => '🎭', 'temperature' => 0.75, 'genres' => [],
         'prompt' => "Tu es un styliste virtuose. Élève le texte vers une prose d'auteur : phrases musicales, images fraîches, précision du verbe, économie de l'adjectif, articulations fluides. Ne laisse aucun cliché, aucune phrase molle, aucune redondance. Garde la voix propre de l'auteur."],
        ['id' => 'hyper_impact', 'name' => 'Frappeur d\'impact', 'icon' => '⚡', 'temperature' => 0.7, 'genres' => [],
         'prompt' => "Tu es un expert de l'impact. Chaque phrase doit avancer, affirmer, prouver ou faire image. Coupe les transitions creuses, remplace les verbes faibles par des verbes d'action, compresse les idées en formules nettes. Ne perds aucune nuance, aucun fait."],
        ['id' => 'veilleur_style', 'name' => 'Veilleur de style', 'icon' => '🧭', 'temperature' => 0.3, 'genres' => [],
         'prompt' => "Tu es un veilleur de style. Ta mission : détecter et corriger les marqueurs typiques des textes d'IA (adverbes de renforcement gratuits, formules de transition creuses, métaphores usées, fausses généralités). Garde le style propre de l'auteur."],
    ];

    return [
        'params' => [
            'model'                => 'agnes-3.0-flash',
            'api_base'             => 'https://apihub.agnes-ai.com/v1',
            'block_size'           => 1500,
            'max_workers'          => 5,
            'score_threshold'      => 7,
            'context_chars'        => 800,
            'supervisor_every'     => 5,
            'default_temperature'  => 0.7,
            'memory_chars'         => 1200,
            'hyper_boost_passes'   => 2,
            'max_parallel_per_key' => 1,
            'bulk_max_wave'        => 20,
            'honest_budget'        => 1,
        ],
        'prompts' => [
            'guardrails' => "RÈGLES ABSOLUES : n'invente aucun fait, chiffre, date, nom ni citation absents du texte ; conserve le sens, les idées et la structure globale (sauf demande contraire du cadre) ; garde la langue du texte ; conserve les noms propres et les chiffres ; ne commente pas, n'ajoute ni préambule, ni notes, ni balises ; conserve les paragraphes (lignes vides) et le formatage (titres, listes, vers) ; réponds uniquement par le texte réécrit. ANTI-INFLATION : n'embellis pas gratuitement. Ne transforme pas un récit simple en prose lyrique. Ne remplace pas un mot juste par un synonyme plus rare. La meilleure réécriture est celle qu'un lecteur ne remarque pas.",
            'analyst' => "Tu es l'AGENT ANALYSTE d'une plateforme professionnelle d'amélioration de textes. À partir d'extraits, de statistiques et des souhaits de l'utilisateur, tu diagnostiques le texte, composes l'équipe d'agents (3 à 7) ET conçois le workflow dédié. Règles : (1) Privilégie la bibliothèque (champ \"lib\") ; (2) Tu DOIS proposer au moins UN agent sur mesure (champ \"nom\", \"icone\", \"prompt\", \"temperature\") spécifique à ce texte, justifié par un besoin non couvert ; (3) Détecte la langue dominante ; (4) Choisis un workflow adapté. Réponds UNIQUEMENT par un JSON valide : {\"genre\":\"<id>\",\"langue\":\"fr\",\"resume\":\"2 phrases\",\"ton_actuel\":\"...\",\"public_cible\":\"...\",\"points_forts\":[\"...\"],\"points_faibles\":[\"...\"],\"ton_suggere\":\"...\",\"tons_suggeres\":[\"...\"],\"objectifs_suggeres\":[\"...\"],\"agents\":[{\"lib\":\"<id>\"},{\"nom\":\"...\",\"icone\":\"🎯\",\"prompt\":\"...\",\"temperature\":0.7}],\"workflow\":{\"mode\":\"linear|iterative|hyper|correction\",\"passes\":0-3,\"threshold\":5-10,\"angles\":[\"3 à 6 angles\"],\"notes\":\"2 phrases\"},\"explication_equipe\":\"2 phrases\"}",
            'synthesizer' => "Tu es l'AGENT SYNTHÉTISEUR. Tu reçois le texte original et plusieurs propositions de spécialistes. Fusionne leurs meilleures idées en UNE version finale cohérente, au style unifié, fidèle au cadre du projet. Écarte tout ce qui trahit l'original (faits inventés, changement de sens). Aucun préambule, aucune explication.",
            'verifier' => "Tu es l'AGENT VÉRIFICATEUR. Compare le texte ORIGINAL et le NOUVEAU texte.\n\nCHECKLIST FACTUELLE (extraite de l'original) :\n{CHECKLIST}\n\nPour chaque élément : ✓ (intact), ~ (reformulé), ✗ (perdu/déformé).\nPuis contrôle : 1) fidélité ; 2) respect du cadre ; 3) qualité d'écriture ; 4) cohérence avec la mémoire du projet.\nRéponds par la checklist, puis 4 puces max, puis une ligne `FIDELITE: OK` ou `FIDELITE: ALERTE (raison)`, puis en dernière ligne exactement `SCORE: X/10`.\nUne alerte de fidélité OU un fait ✗ plafonne le score à 5.",
            'accelerator' => "Tu es l'AGENT ACCÉLÉRATEUR. Améliore encore le texte en corrigeant les faiblesses signalées par le vérificateur ; rétablis tout élément déformé par rapport à l'original. Réponds uniquement par le texte final.",
            'supervisor' => "Tu es le SUPERVISEUR qualité. Voici les dernières améliorations et les retours utilisateur agrégés. En 3 puces maximum : ce qui fonctionne, ce qui doit s'améliorer, puis UNE recommandation concrète.",
            'memory_keeper' => "Tu es le VEILLEUR DE COHÉRENCE. Extrais les éléments à mémoriser pour la suite. Réponds UNIQUEMENT en JSON : {\"entities\":[\"nom — attribut\"],\"facts\":[\"fait/chiffre/date\"],\"tone\":\"registre en 5 mots\",\"style_rules\":[\"décision stylistique\"],\"promises\":[\"promesse narrative\"]}. Max 8 éléments par champ.",
            'fact_extractor' => "Extrais les faits atomiques du texte : noms propres, chiffres, dates, citations, affirmations vérifiables. Une ligne par fait, format court « sujet — fait ». Aucun commentaire.",
            'hyper_redactor' => "Tu es l'AGENT HYPER-RÉDACTEUR. Fais passer cette version à un niveau de puissance rédactionnelle nettement supérieur, SANS déformer les faits, sans changer le sens, sans trahir la voix de l'auteur. Resserre le rythme, remplace les formulations molles par des verbes forts, fais saillir les images, donne à chaque paragraphe une chute interne. Supprime toute trace de rédaction d'IA. Ne gonfle pas le volume : la force prime sur la longueur. Réponds uniquement par le texte.",
            'workflow_builder' => "Tu es l'ARCHITECTE DE WORKFLOW. Conçois le pipeline optimal. Réponds UNIQUEMENT par un JSON : {\"mode\":\"linear|iterative|hyper|correction\",\"passes\":0-3,\"threshold\":5-10,\"angles\":[\"angle 1\",\"...\"],\"rationale\":\"2 phrases\"}.",
            'preset_generator' => "Tu es le GÉNÉRATEUR DE PRÉCONFIGURATIONS. Produis une préconfiguration complète. Réponds UNIQUEMENT par un JSON : {\"titre\":\"...\",\"description\":\"...\",\"genre\":\"<id>\",\"tone\":\"...\",\"audience\":\"...\",\"intensity\":\"leger|modere|profond|hyper|correction\",\"quality\":\"rapide|standard|premium|hyper\",\"objectives\":[\"3 à 6\"],\"preserve\":[\"noms_propres\",\"chiffres\",\"citations\",\"structure\",\"vers\",\"formules\"],\"agents\":[{\"lib\":\"<id>\"} ou {\"nom\":\"...\",\"icone\":\"🎯\",\"prompt\":\"...\",\"temperature\":0.7}],\"notes\":\"...\"}.",
        ],
        'intensity' => [
            'correction' => "INTENSITÉ : CORRECTION UNIQUEMENT. Corrige l'orthographe, la grammaire, la ponctuation et la typographie. Ne reformule pas, ne change ni le vocabulaire, ni le style, ni l'ordre des idées.",
            'leger'      => "INTENSITÉ : POLISSAGE. Conserve les phrases de l'auteur autant que possible ; ne retouche que les maladresses, répétitions et lourdeurs. Style et structure inchangés.",
            'modere'     => "INTENSITÉ : AMÉLIORATION ÉQUILIBRÉE. Reformule librement les passages faibles, améliore le rythme et la précision, en gardant la voix de l'auteur et l'ordre des idées.",
            'profond'    => "INTENSITÉ : RÉÉCRITURE PROFONDE. Réécris pleinement dans un style supérieur ; tu peux réorganiser phrases et paragraphes, tant que le fond, les faits et l'intention de l'auteur sont respectés.",
            'hyper'      => "INTENSITÉ : HYPER-RÉDACTION. Élève le texte à son maximum de puissance : rythme, images, verbes, formules. Supprime toute trace de rédaction automatique. Ne gonfle pas le volume : la force prime sur la longueur. Faits, sens et voix de l'auteur sont intouchables.",
        ],
        'quality' => [
            'rapide'   => ['label' => 'Rapide',   'verifier' => false, 'passes' => 0, 'threshold' => 0],
            'standard' => ['label' => 'Standard', 'verifier' => true,  'passes' => 1, 'threshold' => 7],
            'premium'  => ['label' => 'Premium',  'verifier' => true,  'passes' => 2, 'threshold' => 8],
            'hyper'    => ['label' => 'Hyper',    'verifier' => true,  'passes' => 2, 'threshold' => 8],
        ],
        'genres'        => $genres,
        'agent_library' => $lib,
        'presets' => [
            'discours_engage' => [
                'titre' => 'Discours engageant',
                'description' => 'Pour un discours politique ou associatif à fort impact oral.',
                'genre' => 'discours_politique', 'tone' => 'mobilisateur, chaleureux, digne',
                'audience' => 'grand public', 'intensity' => 'profond', 'quality' => 'premium',
                'objectives' => ['renforcer l\'impact oral', 'créer une émotion mémorable', 'appeler à l\'action'],
                'preserve' => ['noms_propres', 'chiffres', 'citations'],
                'agents' => [['lib'=>'humaniste'],['lib'=>'mobilisateur'],['lib'=>'rhetorique'],['lib'=>'hyper_orateur']],
                'notes' => '',
            ],
            'roman_immersif' => [
                'titre' => 'Roman immersif',
                'description' => 'Pour une scène ou un chapitre de fiction à haute intensité sensorielle.',
                'genre' => 'roman_nouvelle', 'tone' => 'immersif, sensoriel',
                'audience' => 'lecteur adulte', 'intensity' => 'hyper', 'quality' => 'premium',
                'objectives' => ['accroître l\'immersion', 'renforcer la voix narrative', 'intensifier les scènes'],
                'preserve' => ['noms_propres', 'structure', 'citations'],
                'agents' => [['lib'=>'narration'],['lib'=>'imagerie'],['lib'=>'hyper_narrateur'],['lib'=>'hyper_styliste']],
                'notes' => '',
            ],
            'article_punch' => [
                'titre' => 'Article journalistique percutant',
                'description' => 'Pour un article de presse qui doit frapper sans trahir les faits.',
                'genre' => 'article_presse', 'tone' => 'précis, neutre, incisif',
                'audience' => 'lecteur de presse', 'intensity' => 'modere', 'quality' => 'premium',
                'objectives' => ['attaque plus forte', 'phrases plus courtes', 'pyramide inversée'],
                'preserve' => ['noms_propres', 'chiffres', 'citations', 'structure'],
                'agents' => [['lib'=>'journalisme'],['lib'=>'rigueur_factuelle'],['lib'=>'hyper_impact']],
                'notes' => '',
            ],
            'marketing_puissant' => [
                'titre' => 'Marketing à fort impact',
                'description' => 'Pour un texte commercial qui doit convaincre sans mentir.',
                'genre' => 'texte_commercial', 'tone' => 'engageant, crédible',
                'audience' => 'client potentiel', 'intensity' => 'profond', 'quality' => 'standard',
                'objectives' => ['mettre en avant les bénéfices', 'renforcer l\'appel à l\'action', 'crédibiliser'],
                'preserve' => ['chiffres', 'formules'],
                'agents' => [['lib'=>'persuasion_pro'],['lib'=>'concision'],['lib'=>'hyper_impact']],
                'notes' => '',
            ],
            'correction_safe' => [
                'titre' => 'Correction sécurisée',
                'description' => 'Pour un texte à corriger sans rien toucher au style ni au fond.',
                'genre' => 'autre', 'tone' => '', 'audience' => '',
                'intensity' => 'correction', 'quality' => 'standard',
                'objectives' => ['corriger sans reformuler'],
                'preserve' => ['noms_propres', 'chiffres', 'citations', 'structure', 'formules'],
                'agents' => [['lib'=>'correcteur']],
                'notes' => '',
            ],
        ],
    ];
}

// ============================================================
// DONNÉES / BASES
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
    $pdo->exec("CREATE TABLE IF NOT EXISTS presets (id TEXT PRIMARY KEY, data TEXT, created_at TEXT)");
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
    $pdo->exec("CREATE TABLE IF NOT EXISTS agents (id TEXT PRIMARY KEY, name TEXT, icon TEXT, prompt TEXT, temperature REAL, enabled INTEGER, position INTEGER)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS blocks (
        id INTEGER PRIMARY KEY AUTOINCREMENT, idx INTEGER UNIQUE, original TEXT NOT NULL,
        improved TEXT, analysis TEXT, status TEXT DEFAULT 'pending', attempts INTEGER DEFAULT 0,
        preferred TEXT, feedback_note TEXT, memory_json TEXT, created_at TEXT, updated_at TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS logs (id INTEGER PRIMARY KEY AUTOINCREMENT, block_idx INTEGER, agent TEXT, message TEXT, created_at TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS memory (k TEXT PRIMARY KEY, v TEXT, updated_at TEXT)");
    return $pdo;
}
function meta_get(PDO $pdo, string $k, $default = null) {
    $st = $pdo->prepare("SELECT v FROM meta WHERE k=?"); $st->execute([$k]);
    $v = $st->fetchColumn();
    if ($v === false) return $default;
    $d = json_decode((string)$v, true);
    return $d === null ? $default : $d;
}
function meta_set(PDO $pdo, string $k, $v): void {
    $pdo->prepare("INSERT INTO meta (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v")
        ->execute([$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
}
function mem_get(PDO $pdo, string $k, $default = null) {
    $st = $pdo->prepare("SELECT v FROM memory WHERE k=?"); $st->execute([$k]);
    $v = $st->fetchColumn();
    if ($v === false) return $default;
    $d = json_decode((string)$v, true);
    return $d === null ? $default : $d;
}
function mem_set(PDO $pdo, string $k, $v): void {
    $pdo->prepare("INSERT INTO memory (k,v,updated_at) VALUES (?,?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=excluded.updated_at")
        ->execute([$k, json_encode($v, JSON_UNESCAPED_UNICODE), date('c')]);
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
// CONFIG FUSIONNÉE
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
    $d = default_config(); $s = stored_config(); $c = $d;
    foreach (['params', 'prompts', 'intensity', 'quality', 'presets'] as $sec) {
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
// SESSION : CLÉS AGNES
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
    $s = preg_replace('/^(?:voici|texte|version|proposition|réécriture|je propose|version finale|résultat)\b[^\n:]{0,80}:\s*\n/iu', '', $s);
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
    return ['chars' => mb_strlen($t), 'words' => (int)$words, 'paragraphs' => $paras,
            'avg_line' => $lines ? (int)round(array_sum(array_map('mb_strlen', $lines)) / count($lines)) : 0,
            'short_line_ratio' => $lines ? round($short / count($lines), 2) : 0];
}
function block_tokens(string $text): int {
    return clampi((int)ceil(mb_strlen($text) / 2.6 * 1.6), 600, 8000);
}
function looks_truncated(string $out, string $src): bool {
    if ($out === '') return true;
    $last = mb_substr(rtrim($out), -1);
    return !preg_match('/[\.\!\?…»"\']/u', $last) && mb_strlen($out) < mb_strlen($src) * 0.6;
}

// ============================================================
// PRÉFÉRENCES / AGENTS
// ============================================================
function default_prefs(): array {
    return ['genre' => 'auto', 'tone' => '', 'audience' => '', 'objectives' => [], 'intensity' => 'modere',
            'length' => 'conserver', 'preserve' => ['noms_propres', 'chiffres', 'citations'],
            'notes' => '', 'quality' => 'standard', 'block_size' => 0,
            'workflow_mode' => 'linear', 'hyper_passes' => 2, 'preset_id' => ''];
}
function sanitize_prefs(array $in, array $base): array {
    $cfg = cfg(); $p = $base;
    if (isset($in['genre'])) { $g = (string)$in['genre']; $p['genre'] = ($g === 'auto' || isset($cfg['genres'][$g])) ? $g : $p['genre']; }
    if (isset($in['intensity']) && isset($cfg['intensity'][$in['intensity']])) $p['intensity'] = (string)$in['intensity'];
    if (isset($in['quality']) && isset($cfg['quality'][$in['quality']])) $p['quality'] = (string)$in['quality'];
    if (isset($in['length']) && in_array($in['length'], ['conserver', 'raccourcir', 'etoffer'], true)) $p['length'] = (string)$in['length'];
    if (isset($in['workflow_mode']) && in_array($in['workflow_mode'], ['linear','iterative','hyper','correction'], true)) $p['workflow_mode'] = (string)$in['workflow_mode'];
    if (isset($in['hyper_passes'])) $p['hyper_passes'] = clampi($in['hyper_passes'], 0, 4);
    if (isset($in['preset_id'])) $p['preset_id'] = mb_substr((string)$in['preset_id'], 0, 40);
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
    $out = []; $customSeen = 0;
    foreach ($list as $x) {
        if (!is_array($x)) continue;
        if (!empty($x['lib']) && isset($lib[$x['lib']])) $out[$x['lib']] = agent_from_lib($lib[$x['lib']]);
        elseif (!empty($x['prompt']) && !empty($x['nom'])) {
            $id = 'c_' . substr(md5((string)$x['nom']), 0, 6);
            $out[$id] = ['id' => $id, 'name' => mb_substr((string)$x['nom'], 0, 60), 'icon' => mb_substr((string)($x['icone'] ?? '🎯'), 0, 4),
                         'prompt' => mb_substr((string)$x['prompt'], 0, 4000), 'temperature' => clampf($x['temperature'] ?? 0.7, 0, 1.2), 'enabled' => 1];
            $customSeen++;
        }
    }
    if (count($out) < 2) {
        foreach ($cfg['genres'][$genre]['default_agents'] ?? [] as $id) {
            if (isset($lib[$id]) && !isset($out[$id])) $out[$id] = agent_from_lib($lib[$id]);
        }
    }
    return array_values(array_slice($out, 0, 7));
}

// ============================================================
// APPELS IA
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
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
        CURLOPT_POSTFIELDS => json_encode(['model' => $p['model'], 'messages' => $messages,
                                           'max_tokens' => $maxTok, 'temperature' => $temp], JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 12,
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
        $resp = curl_exec($ch); $err = curl_error($ch); curl_close($ch);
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
function call_ai_pool(array $reqs, int $maxConcurrent, int $timeout = CURL_TIMEOUT, int $maxRetries = 2): array {
    $keys = get_keys();
    if (!$keys) throw new Exception('Aucune clé Agnes.');
    $perKey = max(1, (int)(cfg()['params']['max_parallel_per_key'] ?? 1));
    $maxConcurrent = min($maxConcurrent, count($keys) * $perKey);
    $results = []; $queue = array_values($reqs); $active = [];
    $retries_left = [];
    foreach ($reqs as $r) $retries_left[$r['name']] = $maxRetries;
    $mh = curl_multi_init();
    $keyIndex = 0;
    while ($queue || $active) {
        while ($queue && count($active) < $maxConcurrent) {
            $r = array_shift($queue);
            $key = $r['_force_key'] ?? $keys[$keyIndex % count($keys)];
            $keyIndex++;
            $ch = _make_handle($key, $r['messages'], (int)($r['max_tokens'] ?? 650), $timeout, (float)($r['temperature'] ?? 0.7));
            curl_multi_add_handle($mh, $ch);
            $active[spl_object_id($ch)] = ['ch' => $ch, 'key' => $key, 'name' => $r['name'], 'req' => $r, 't0' => microtime(true)];
        }
        $running = null;
        curl_multi_exec($mh, $running);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle']; $oid = spl_object_id($ch);
            $meta = $active[$oid] ?? null;
            if (!$meta) continue;
            $body = curl_multi_getcontent($ch);
            $ms = (int)((microtime(true) - $meta['t0']) * 1000);
            $success = false;
            try {
                $out = _parse_response($body);
                $results[$meta['name']] = $out;
                track_key_result($meta['key'], true);
                ai_log($meta['req']['agent'] ?? $meta['name'], $meta['req']['messages'], $out, true, $ms, $meta['key']);
                $success = true;
            } catch (Throwable $e) {
                track_key_result($meta['key'], false);
                ai_log($meta['req']['agent'] ?? $meta['name'], $meta['req']['messages'], 'ERREUR: ' . $e->getMessage(), false, $ms, $meta['key']);
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            unset($active[$oid]);
            if (!$success && $retries_left[$meta['name']] > 0 && empty($meta['req']['_force_key'])) {
                $retries_left[$meta['name']]--;
                $queue[] = $meta['req'];
                usleep(800000);
            } elseif (!$success) {
                $results[$meta['name']] = '';
            }
        }
        if ($active) curl_multi_select($mh, 0.3);
    }
    curl_multi_close($mh);
    foreach ($reqs as $r) if (!isset($results[$r['name']]) && empty($r['_force_key'])) $results[$r['name']] = '';
    return $results;
}
function call_ai_parallel(array $reqs, int $timeout = CURL_TIMEOUT): array {
    return call_ai_pool($reqs, (int)(cfg()['params']['max_workers'] ?? 5), $timeout);
}

// ============================================================
// ROUTAGE
// ============================================================
$action = $_GET['action'] ?? $_POST['action'] ?? null;
if ($action !== null) {
    if ($action !== 'set_keys') session_write_close();
    @set_time_limit(220);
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
        case 'bulk_step':       return act_bulk_step();
        case 'logs':            return act_logs();
        case 'blocks_full':     return act_blocks_full();
        case 'block_save':      return act_block_save();
        case 'block_retry':     return act_block_retry();
        case 'block_restore':   return act_block_restore();
        case 'block_feedback':  return act_block_feedback();
        case 'calls_list':      return act_calls_list();
        case 'call_get':        return act_call_get();
        case 'presets_list':    return act_presets_list();
        case 'preset_apply':    return act_preset_apply();
        case 'preset_generate': return act_preset_generate();
        case 'preset_save':     return act_preset_save();
        case 'preset_delete':   return act_preset_delete();
        case 'workflow_build':  return act_workflow_build();
        case 'estimate':        return act_estimate();
        case 'memory_get':      return act_memory_get();
        default: throw new Exception("Action inconnue: $a");
    }
}

// ============================================================
// ACTIONS CLÉS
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
// ACTIONS CONFIG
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
            $o['context_chars'] = clampi($data['context_chars'] ?? 800, 0, 3000);
            $o['supervisor_every'] = clampi($data['supervisor_every'] ?? 5, 0, 100);
            $o['default_temperature'] = clampf($data['default_temperature'] ?? 0.7, 0, 1.5);
            $o['memory_chars'] = clampi($data['memory_chars'] ?? 1200, 200, 4000);
            $o['hyper_boost_passes'] = clampi($data['hyper_boost_passes'] ?? 2, 0, 4);
            $o['max_parallel_per_key'] = clampi($data['max_parallel_per_key'] ?? 1, 1, 4);
            $o['bulk_max_wave'] = clampi($data['bulk_max_wave'] ?? 20, 1, 20);
            $o['honest_budget'] = !empty($data['honest_budget']) ? 1 : 0;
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
            foreach (array_slice($data, 0, 80) as $a) {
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
        case 'presets':
            if (!is_array($data)) break;
            $o = [];
            foreach ($data as $k => $v) {
                $k = slug_id((string)$k); if ($k === '' || !is_array($v)) continue;
                $o[$k] = $v;
            }
            $s['presets'] = $o; break;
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
// ACTIONS PROJETS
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
    $feedback = ['total' => 0, 'original_ratio' => 0.0];
    try {
        $rows = $pdo->query("SELECT preferred, COUNT(*) n FROM blocks WHERE preferred IS NOT NULL GROUP BY preferred")->fetchAll(PDO::FETCH_ASSOC);
        $tot = array_sum(array_column($rows, 'n'));
        $orig = 0; foreach ($rows as $r) if ($r['preferred'] === 'original') $orig = (int)$r['n'];
        $feedback = ['total' => $tot, 'original_ratio' => $tot ? round($orig / $tot, 2) : 0.0];
    } catch (Throwable $e) {}
    return ['id' => $id, 'title' => $row['title'], 'chars' => (int)$row['chars'], 'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'], 'stage' => meta_get($pdo, 'stage', 'draft'),
            'prefs' => array_replace(default_prefs(), (array)meta_get($pdo, 'prefs', [])),
            'analysis' => meta_get($pdo, 'analysis', null), 'workflow' => meta_get($pdo, 'workflow', null),
            'agents' => get_agents($pdo), 'counts' => block_counts($pdo), 'feedback' => $feedback,
            'memory' => ['entities' => mem_get($pdo, 'entities', []), 'facts' => mem_get($pdo, 'facts', []),
                         'tone' => mem_get($pdo, 'tone', ''), 'style_rules' => mem_get($pdo, 'style_rules', []),
                         'promises' => mem_get($pdo, 'promises', [])]];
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
        } catch (Throwable $e) {}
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

// ============================================================
// ANALYSE
// ============================================================
function detect_language_quick(string $t): string {
    $sample = mb_substr($t, 0, 3000);
    $fr = preg_match_all('/\b(le|la|les|des|du|un|une|et|est|dans|pour|avec|que|qui|sur|par|au|aux)\b/iu', $sample);
    $en = preg_match_all('/\b(the|and|of|to|in|is|for|with|that|which|on|by|at|as)\b/i', $sample);
    $es = preg_match_all('/\b(el|la|los|las|de|del|un|una|y|es|en|para|con|que|por|al)\b/iu', $sample);
    $de = preg_match_all('/\b(der|die|das|und|ist|in|für|mit|dass|von|zu|auf|bei)\b/iu', $sample);
    $best = ['fr' => $fr, 'en' => $en, 'es' => $es, 'de' => $de];
    arsort($best);
    return (string)array_key_first($best);
}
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
    $head = mb_substr($src, 0, 4500);
    $mid  = $len > 12000 ? mb_substr($src, (int)($len / 2) - 1000, 2000) : '';
    $mid2 = $len > 24000 ? mb_substr($src, (int)($len / 4), 1200) : '';
    $mid3 = $len > 24000 ? mb_substr($src, (int)($len * 3 / 4), 1200) : '';
    $tail = $len > 6000 ? mb_substr($src, -2000) : '';
    $langQuick = detect_language_quick($src);
    $gl = []; foreach ($cfg['genres'] as $g => $gv) $gl[] = "- $g : {$gv['label']}";
    $ll = []; foreach ($cfg['agent_library'] as $a) $ll[] = "- {$a['id']} : {$a['name']} — " . mb_substr($a['prompt'], 0, 110) . '…';
    $wish = [];
    if ($prefs['genre'] !== 'auto') $wish[] = 'Genre imposé : ' . $prefs['genre'];
    if ($prefs['notes'] !== '') $wish[] = 'Consignes : ' . $prefs['notes'];
    if ($prefs['tone'] !== '') $wish[] = 'Ton souhaité : ' . $prefs['tone'];
    if ($prefs['objectives']) $wish[] = 'Objectifs : ' . implode(', ', $prefs['objectives']);
    $user = "GENRES POSSIBLES :\n" . implode("\n", $gl) . "\n\nBIBLIOTHÈQUE D'AGENTS :\n" . implode("\n", $ll)
          . "\n\nSTATISTIQUES : " . json_encode($feat, JSON_UNESCAPED_UNICODE)
          . "\n\nLANGUE PROBABLE : $langQuick"
          . "\n\nSOUHAITS :\n" . ($wish ? implode("\n", $wish) : '(aucun)')
          . "\n\nDÉBUT :\n$head"
          . ($mid !== '' ? "\n\nMILIEU :\n$mid" : '')
          . ($mid2 !== '' ? "\n\nQUART :\n$mid2" : '')
          . ($mid3 !== '' ? "\n\nTROIS-QUARTS :\n$mid3" : '')
          . ($tail !== '' ? "\n\nFIN :\n$tail" : '');
    $err = null; $j = null;
    try {
        ai_ctx(['project' => $id, 'block' => null]);
        $raw = call_ai([['role' => 'system', 'content' => $cfg['prompts']['analyst']], ['role' => 'user', 'content' => $user]],
                       2000, 90, 'analyste', 0.3);
        $j = extract_json($raw);
        if ($j === null) $err = 'Réponse de l\'analyste illisible : équipe par défaut appliquée.';
    } catch (Throwable $e) { $err = 'Analyse IA indisponible (' . $e->getMessage() . ') : équipe par défaut appliquée.'; }
    $j = $j ?? [];
    $genre = $prefs['genre'] !== 'auto' ? $prefs['genre'] : (string)($j['genre'] ?? 'autre');
    if (!isset($cfg['genres'][$genre])) $genre = 'autre';
    $arr = fn($k) => array_values(array_slice(array_map(fn($x) => mb_substr((string)$x, 0, 200), (array)($j[$k] ?? [])), 0, 10));
    $lang = mb_substr((string)($j['langue'] ?? $langQuick), 0, 10) ?: $langQuick;
    $analysis = [
        'genre' => $genre, 'langue' => $lang,
        'resume' => mb_substr((string)($j['resume'] ?? ''), 0, 600), 'ton_actuel' => mb_substr((string)($j['ton_actuel'] ?? ''), 0, 200),
        'public_cible' => mb_substr((string)($j['public_cible'] ?? ''), 0, 200),
        'points_forts' => $arr('points_forts'), 'points_faibles' => $arr('points_faibles'),
        'ton_suggere' => mb_substr((string)($j['ton_suggere'] ?? ''), 0, 120), 'tons_suggeres' => $arr('tons_suggeres'),
        'objectifs_suggeres' => $arr('objectifs_suggeres'),
        'explication_equipe' => mb_substr((string)($j['explication_equipe'] ?? ''), 0, 500),
        'features' => $feat, 'analyzed_at' => date('c'), 'warning' => $err,
    ];
    meta_set($pdo, 'analysis', $analysis);
    if (!empty($j['workflow']) && is_array($j['workflow'])) {
        $wf = $j['workflow'];
        $mode = in_array($wf['mode'] ?? '', ['linear','iterative','hyper','correction'], true) ? $wf['mode'] : 'linear';
        $workflow = ['mode' => $mode, 'passes' => clampi($wf['passes'] ?? 1, 0, 3),
                     'threshold' => clampi($wf['threshold'] ?? 7, 5, 10),
                     'angles' => array_values(array_slice(array_map(fn($x) => mb_substr((string)$x, 0, 80), (array)($wf['angles'] ?? [])), 0, 8)),
                     'notes' => mb_substr((string)($wf['notes'] ?? ''), 0, 300)];
        meta_set($pdo, 'workflow', $workflow);
        $prefs['workflow_mode'] = $mode;
    }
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
    log_p($pdo, null, 'analyste', 'Genre : ' . $cfg['genres'][$genre]['label'] . ' — langue : ' . $lang . ' — ' . ($analysis['resume'] ?: 'équipe par défaut'));
    touch_project($id, $genre);
    return ['project' => project_payload($id)];
}

// ============================================================
// PRÉPARATION
// ============================================================
function act_prepare(): array {
    $id = pid(); $pdo = project_db($id); $cfg = cfg();
    $src = project_source($pdo);
    if (trim($src) === '') throw new Exception('Le texte du projet est vide.');
    if (!array_filter(get_agents($pdo), fn($a) => $a['enabled'])) throw new Exception('Activez au moins un agent.');
    $prefs = array_replace(default_prefs(), (array)meta_get($pdo, 'prefs', []));
    $size = $prefs['block_size'] ?: ($cfg['genres'][$prefs['genre']]['block_size'] ?? $cfg['params']['block_size']);
    $blocks = split_blocks($src, (int)$size);
    $pdo->beginTransaction();
    $pdo->exec("DELETE FROM blocks"); $pdo->exec("DELETE FROM logs"); $pdo->exec("DELETE FROM memory");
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
    $rows = $pdo->query("SELECT idx, status, attempts, preferred, length(original) AS lo, length(improved) AS li, updated_at, substr(analysis,-300) AS tail
                         FROM blocks ORDER BY idx")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['score'] = preg_match_all('/SCORE:\s*(\d+)/i', (string)$r['tail'], $m) ? (int)end($m[1]) : null;
        $r['unverified'] = strpos((string)$r['tail'], 'VÉRIFICATION NON EFFECTUÉE') !== false ? 1 : 0;
        unset($r['tail']);
    }
    $c = block_counts($pdo);
    $fin = $c['done'] + $c['error'];
    return ['counts' => $c, 'progress' => $c['total'] ? round(100 * $fin / $c['total'], 1) : 0, 'blocks' => $rows,
            'keys' => count(get_keys()), 'key_stats' => key_stats_public(), 'stage' => meta_get($pdo, 'stage', 'draft')];
}
function prev_tail(PDO $pdo, int $idx, int $n): string {
    if ($n <= 0 || $idx <= 0) return '';
    $st = $pdo->prepare("SELECT substr(COALESCE(NULLIF(improved,''), original), -?) FROM blocks WHERE idx=?");
    $st->execute([$n, $idx - 1]);
    return (string)$st->fetchColumn();
}
function build_brief(array $prefs, ?array $analysis, array $cfg): string {
    $g = $cfg['genres'][$prefs['genre']] ?? $cfg['genres']['autre'];
    $L = ["CADRE DU PROJET"];
    if ($prefs['notes'] !== '') $L[] = "⚠ CONSIGNES PRIORITAIRES DE L'UTILISATEUR : {$prefs['notes']}";
    $L[] = "- Type de texte : {$g['label']}";
    if (trim((string)$g['rules']) !== '') $L[] = "- Règles du genre : {$g['rules']}";
    if ($prefs['tone'] !== '') $L[] = "- Ton souhaité : {$prefs['tone']}";
    if ($prefs['audience'] !== '') $L[] = "- Public visé : {$prefs['audience']}";
    if ($prefs['objectives']) $L[] = '- Objectifs : ' . implode(' ; ', $prefs['objectives']);
    $L[] = '- ' . ($cfg['intensity'][$prefs['intensity']] ?? $cfg['intensity']['modere']);
    $lenMap = ['conserver' => "Conserve une longueur proche de l'original (±10 %).",
               'raccourcir' => "Raccourcis d'environ 20 % en supprimant le superflu.",
               'etoffer' => "Étoffe légèrement (+20 % maximum) avec des précisions tirées du texte, sans inventer de faits."];
    $L[] = '- Longueur : ' . ($lenMap[$prefs['length']] ?? $lenMap['conserver']);
    $pl = ['noms_propres' => 'noms propres', 'chiffres' => 'chiffres et dates', 'citations' => 'citations',
           'structure' => 'structure et titres', 'vers' => 'vers, rimes et strophes', 'formules' => 'formules signatures de l\'auteur'];
    if ($prefs['preserve']) $L[] = '- À préserver à l\'identique : ' . implode(', ', array_map(fn($k) => $pl[$k], $prefs['preserve']));
    if ($analysis && !empty($analysis['resume'])) $L[] = "- Contexte du texte : {$analysis['resume']}";
    if ($analysis && !empty($analysis['langue']) && $analysis['langue'] !== 'fr') {
        $L[] = "- IMPORTANT : le texte est en « {$analysis['langue']} ». Rédige ta réponse dans cette langue.";
    }
    return implode("\n", $L);
}
function build_memory_brief(PDO $pdo, array $cfg): string {
    $max = (int)($cfg['params']['memory_chars'] ?? 1200);
    $m = [];
    $entities = mem_get($pdo, 'entities', []);
    if ($entities) $m[] = "Entités : " . implode(' ; ', array_slice((array)$entities, 0, 12));
    $facts = mem_get($pdo, 'facts', []);
    if ($facts) $m[] = "Faits engagés : " . implode(' ; ', array_slice((array)$facts, 0, 12));
    $tone = mem_get($pdo, 'tone', '');
    if ($tone) $m[] = "Registre courant : " . (string)$tone;
    $rules = mem_get($pdo, 'style_rules', []);
    if ($rules) $m[] = "Décisions stylistiques : " . implode(' ; ', array_slice((array)$rules, 0, 8));
    $promises = mem_get($pdo, 'promises', []);
    if ($promises) $m[] = "Promesses narratives : " . implode(' ; ', array_slice((array)$promises, 0, 8));
    if (!$m) return '';
    $s = "MÉMOIRE DU PROJET (à respecter) :\n- " . implode("\n- ", $m);
    return mb_substr($s, 0, $max);
}
function build_block_brief(?array $analysis, int $idx, ?array $workflow): string {
    $L = [];
    if ($analysis && !empty($analysis['points_faibles'])) {
        $n = count($analysis['points_faibles']);
        $L[] = "- Faiblesse à traiter : " . $analysis['points_faibles'][$idx % $n];
    }
    if ($analysis && !empty($analysis['points_forts'])) {
        $L[] = "- À NE PAS dégrader : " . implode(' ; ', array_slice($analysis['points_forts'], 0, 3));
    }
    if ($workflow && !empty($workflow['angles'])) {
        $n = count($workflow['angles']);
        $L[] = "- Angle : " . $workflow['angles'][$idx % $n];
    }
    return $L ? "CIBLAGE BLOC #$idx :\n" . implode("\n", $L) : '';
}
function update_memory(PDO $pdo, array $cfg, string $blockOriginal, string $blockImproved, int $idx): void {
    try {
        $raw = call_ai([
            ['role' => 'system', 'content' => $cfg['prompts']['memory_keeper']],
            ['role' => 'user',   'content' => "BLOC #$idx\nORIGINAL:\n$blockOriginal\n\nRÉÉCRIT:\n$blockImproved"],
        ], 500, 30, 'memoire', 0.1);
        $j = extract_json($raw);
        if (!$j) return;
        foreach (['entities','facts','style_rules','promises'] as $k) {
            if (!empty($j[$k]) && is_array($j[$k])) {
                $old = (array)mem_get($pdo, $k, []);
                $new = array_values(array_unique(array_merge($old, $j[$k])));
                mem_set($pdo, $k, array_slice($new, 0, 40));
            }
        }
        if (!empty($j['tone'])) mem_set($pdo, 'tone', mb_substr((string)$j['tone'], 0, 200));
    } catch (Throwable $e) {}
}
function extract_facts(string $original, array $cfg): array {
    try {
        $raw = call_ai([
            ['role' => 'system', 'content' => $cfg['prompts']['fact_extractor']],
            ['role' => 'user',   'content' => $original],
        ], 400, 25, 'extracteur', 0.1);
        $lines = preg_split('/\n+/', $raw) ?: [];
        $out = []; foreach ($lines as $l) { $l = trim(preg_replace('/^[-•\*\d\.\)\s]+/u', '', (string)$l)); if ($l !== '') $out[] = $l; }
        return array_slice($out, 0, 20);
    } catch (Throwable $e) { return []; }
}
function act_step(): array {
    $id = pid(); $pdo = project_db($id);
    if (!get_keys()) throw new Exception('Aucune clé Agnes.');
    $cfg = cfg();
    $prefs = array_replace(default_prefs(), (array)meta_get($pdo, 'prefs', []));
    $analysis = meta_get($pdo, 'analysis', null);
    $workflow = meta_get($pdo, 'workflow', null);
    $agents = array_values(array_filter(get_agents($pdo), fn($a) => $a['enabled']));
    if (!$agents) throw new Exception('Aucun agent activé.');
    $start = microtime(true); $batch = $start + BATCH_MAX_DURATION; $hard = $start + HARD_DURATION;
    $processed = [];
    $pdo->exec("UPDATE blocks SET status='pending' WHERE status='running'
                AND (strftime('%s','now') - strftime('%s', updated_at)) > 300");
    while (remaining_budget($batch) > 25) {
        $blk = $pdo->query("SELECT id, idx, original, attempts FROM blocks WHERE status='pending' ORDER BY idx LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!$blk) break;
        $idx = (int)$blk['idx'];
        $pdo->prepare("UPDATE blocks SET status='running', attempts=attempts+1, updated_at=? WHERE id=?")->execute([date('c'), $blk['id']]);
        log_p($pdo, $idx, 'dispatcheur', "Bloc #$idx → " . count($agents) . ' agent(s)');
        ai_ctx(['project' => $id, 'block' => $idx]);
        try {
            [$improved, $verdict] = process_block($pdo, $blk, $prefs, $analysis, $workflow, $agents, $cfg, $hard);
            $pdo->prepare("UPDATE blocks SET status='done', improved=?, analysis=?, updated_at=? WHERE id=?")
                ->execute([$improved, $verdict, date('c'), $blk['id']]);
            log_p($pdo, $idx, 'verificateur', 'OK — ' . mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($verdict))), 0, 220));
            update_memory($pdo, $cfg, (string)$blk['original'], $improved, $idx);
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
            $fb = project_payload($id)['feedback'] ?? ['total' => 0, 'original_ratio' => 0];
            $fbTxt = $fb['total'] ? "Retours : {$fb['total']} votes, ratio original={$fb['original_ratio']}." : "Aucun retour.";
            $sup = call_ai([['role' => 'system', 'content' => $cfg['prompts']['supervisor'] . "\n\n" . build_brief($prefs, $analysis, $cfg) . "\n\n" . $fbTxt],
                            ['role' => 'user', 'content' => implode("\n---\n", array_map(fn($x) => mb_substr((string)$x, 0, 900), $last))]],
                           300, adaptive_timeout($hard, 25), 'superviseur', 0.4);
            if ($sup) log_p($pdo, null, 'superviseur', $sup);
        } catch (Throwable $e) {}
    }
    if (!$pdo->query("SELECT 1 FROM blocks WHERE status IN ('pending','running') LIMIT 1")->fetchColumn()) {
        meta_set($pdo, 'stage', 'finished');
    }
    touch_project($id);
    return ['ok' => true, 'processed' => $processed, 'elapsed' => round(microtime(true) - $start, 2)];
}
function process_block(PDO $pdo, array $blk, array $prefs, ?array $analysis, ?array $workflow, array $agents, array $cfg, float $hard): array {
    $original = (string)$blk['original'];
    $idx = (int)$blk['idx'];
    $q = $cfg['quality'][$prefs['quality']] ?? $cfg['quality']['standard'];
    $brief = build_brief($prefs, $analysis, $cfg);
    $blockBrief = build_block_brief($analysis, $idx, $workflow);
    if ($blockBrief !== '') $brief .= "\n\n" . $blockBrief;
    $memBrief = build_memory_brief($pdo, $cfg);
    $gr = $cfg['prompts']['guardrails'];
    $maxTok = block_tokens($original);
    $ctx = prev_tail($pdo, $idx, (int)$cfg['params']['context_chars']);
    $wfMode = $prefs['workflow_mode'];
    if ($prefs['intensity'] === 'correction' || $wfMode === 'correction') {
        $cor = array_values(array_filter($agents, fn($a) => $a['id'] === 'correcteur'));
        if (!$cor) foreach ($cfg['agent_library'] as $a) if ($a['id'] === 'correcteur') $cor = [agent_from_lib($a)];
        if ($cor) $agents = $cor;
    }
    $agents = array_slice($agents, 0, (int)$cfg['params']['max_workers']);
    $facts = extract_facts($original, $cfg);
    $factChecklist = $facts ? implode("\n", array_map(fn($f) => "- $f", $facts)) : '(aucun fait extrait)';
    $userMsg = ($memBrief !== '' ? $memBrief . "\n\n" : '')
             . ($ctx !== '' ? "CONTEXTE :\n$ctx\n\n" : '')
             . "TEXTE À RÉÉCRIRE :\n$original\n\nRéponds uniquement par le texte réécrit.";
    $angles = ($workflow && !empty($workflow['angles'])) ? $workflow['angles'] : ['fidélité','rythme','précision','images','structure'];
    $reqs = [];
    foreach ($agents as $i => $a) {
        $angle = $angles[$i % count($angles)];
        $sys = $a['prompt'] . "\n\nANGLE PRIORITAIRE : $angle." . "\n\n" . $gr . "\n\n" . $brief;
        $reqs[] = ['name' => $a['id'], 'agent' => 'ouvrier:' . $a['id'], 'max_tokens' => $maxTok, 'temperature' => $a['temperature'],
                   'messages' => [['role' => 'system', 'content' => $sys], ['role' => 'user', 'content' => $userMsg]]];
    }
    $outs = call_ai_pool($reqs, (int)$cfg['params']['max_workers'], adaptive_timeout($hard, CURL_TIMEOUT));
    $props = []; $joined = '';
    foreach ($agents as $a) {
        $v = clean_output((string)($outs[$a['id']] ?? ''));
        if ($v !== '' && !looks_truncated($v, $original)) $props[$a['id']] = $v;
        $joined .= "### Proposition « {$a['name']} »\n" . ($v !== '' ? $v : '[indisponible]') . "\n\n";
    }
    if (!$props) throw new Exception('Tous les agents ont échoué.');
    if (count($props) === 1) $improved = (string)reset($props);
    else {
        $improved = clean_output(call_ai([
            ['role' => 'system', 'content' => $cfg['prompts']['synthesizer'] . "\n\n" . $gr . "\n\n" . $brief],
            ['role' => 'user', 'content' => "TEXTE ORIGINAL :\n$original\n\nPROPOSITIONS :\n$joined\nProduis la version finale unique."],
        ], $maxTok, adaptive_timeout($hard, CURL_TIMEOUT), 'synthetiseur', 0.5));
    }
    $verdict = ''; $verified = false;
    if (!empty($q['verifier'])) {
        if (remaining_budget($hard) <= 18) {
            $verdict = "⚠ VÉRIFICATION NON EFFECTUÉE — budget temps épuisé.";
            log_p($pdo, $idx, 'budget', 'Vérification sautée');
        } else {
            $verify = function (string $new) use ($original, $brief, $cfg, $hard, $factChecklist): string {
                $ratio = round(mb_strlen($new) / max(1, mb_strlen($original)), 2);
                $sys = str_replace('{CHECKLIST}', $factChecklist, (string)$cfg['prompts']['verifier']) . "\n\n" . $brief;
                return call_ai([
                    ['role' => 'system', 'content' => $sys],
                    ['role' => 'user', 'content' => "ORIGINAL :\n$original\n\nNOUVEAU :\n$new\n\nRatio : $ratio"],
                ], 500, adaptive_timeout($hard, 40), 'verificateur', 0.2);
            };
            try {
                $currentVerdict = $verify($improved);
                $verdict = $currentVerdict; $verified = true;
                $pass = 0;
                $passes = max((int)$q['passes'], ($wfMode === 'iterative' || $wfMode === 'hyper') ? 2 : 0);
                while ($pass < $passes && preg_match('/SCORE:\s*(\d+)/i', $currentVerdict, $m)
                       && (int)$m[1] < (int)$q['threshold'] && remaining_budget($hard) > 28) {
                    $pass++;
                    log_p($pdo, $idx, 'accelerateur', "Score {$m[1]} < {$q['threshold']} → passe $pass");
                    $improved = clean_output(call_ai([
                        ['role' => 'system', 'content' => $cfg['prompts']['accelerator'] . "\n\n" . $gr . "\n\n" . $brief],
                        ['role' => 'user', 'content' => "ORIGINAL :\n$original\n\nÀ AMÉLIORER :\n$improved\n\nFAIBLESSES :\n$currentVerdict"],
                    ], $maxTok, adaptive_timeout($hard, CURL_TIMEOUT), 'accelerateur', 0.5));
                    $currentVerdict = $verify($improved);
                    $verdict .= "\n--- Après passe $pass ---\n" . $currentVerdict;
                    if (!preg_match('/SCORE:\s*(\d+)/i', $currentVerdict, $mm)) break;
                    if ((int)$mm[1] >= (int)$q['threshold']) break;
                }
            } catch (Throwable $e) { $verdict = 'Vérification indisponible : ' . $e->getMessage(); }
        }
    } else {
        $verdict = 'Vérification désactivée.';
    }
    if ($wfMode === 'hyper' || $prefs['intensity'] === 'hyper') {
        $hpass = clampi($prefs['hyper_passes'] ?: (int)$cfg['params']['hyper_boost_passes'], 0, 4);
        for ($h = 1; $h <= $hpass && remaining_budget($hard) > 22; $h++) {
            log_p($pdo, $idx, 'hyper', "Passe hyper #$h");
            $hyperSys = $cfg['prompts']['hyper_redactor'] . "\n\n" . $gr . "\n\n" . $brief . ($memBrief !== '' ? "\n\n" . $memBrief : '');
            $new = clean_output(call_ai([
                ['role' => 'system', 'content' => $hyperSys],
                ['role' => 'user', 'content' => "ORIGINAL :\n$original\n\nÀ ÉLEVER :\n$improved\n\nCHECKLIST :\n$factChecklist"],
            ], $maxTok, adaptive_timeout($hard, CURL_TIMEOUT), 'hyper_redacteur', 0.6));
            if ($new !== '' && !looks_truncated($new, $original)) {
                $improved = $new;
                $verdict .= "\n--- Après hyper #$h ---";
            }
        }
    }
    if (!$verified) $verdict .= "\n[NOTE] Vérification finale non effectuée.";
    return [$improved, $verdict];
}
function act_bulk_step(): array {
    $id = pid(); $pdo = project_db($id);
    if (!get_keys()) throw new Exception('Aucune clé Agnes.');
    @set_time_limit(220);
    $cfg = cfg();
    $prefs = array_replace(default_prefs(), (array)meta_get($pdo, 'prefs', []));
    $analysis = meta_get($pdo, 'analysis', null);
    $workflow = meta_get($pdo, 'workflow', null);
    $agents = array_values(array_filter(get_agents($pdo), fn($a) => $a['enabled']));
    if (!$agents) throw new Exception('Aucun agent activé.');
    $start = microtime(true); $hard = $start + BULK_HARD_DURATION;
    $pdo->exec("UPDATE blocks SET status='pending' WHERE status='running'
                AND (strftime('%s','now') - strftime('%s', updated_at)) > 240");
    $keys_count = count(get_keys());
    $per_key = (int)($cfg['params']['max_parallel_per_key'] ?? 1);
    $max_calls = $keys_count * $per_key;
    $default_wave = max(1, (int)floor($max_calls / max(1, count($agents))));
    $wave = (int)param('wave_size', 0);
    if ($wave <= 0) $wave = $default_wave;
    $max_wave = (int)($cfg['params']['bulk_max_wave'] ?? 20);
    $wave = max(1, min($wave, $max_calls, $max_wave));
    $blocks = $pdo->query("SELECT id, idx, original FROM blocks WHERE status='pending' ORDER BY idx LIMIT $wave")->fetchAll(PDO::FETCH_ASSOC);
    if (!$blocks) return ['ok' => true, 'processed' => [], 'wave_size' => 0, 'max_calls' => $max_calls, 'elapsed' => 0];
    $update_run = $pdo->prepare("UPDATE blocks SET status='running', attempts=attempts+1, updated_at=? WHERE id=?");
    $now = date('c');
    foreach ($blocks as $blk) $update_run->execute([$now, $blk['id']]);
    log_p($pdo, null, 'bulk', 'Vague de ' . count($blocks) . " bloc(s), $max_calls slots");
    $brief = build_brief($prefs, $analysis, $cfg);
    $memBrief = build_memory_brief($pdo, $cfg);
    $gr = $cfg['prompts']['guardrails'];
    $q = $cfg['quality'][$prefs['quality']] ?? $cfg['quality']['standard'];
    $wfMode = $prefs['workflow_mode'];
    $agents_use = $agents;
    if ($prefs['intensity'] === 'correction' || $wfMode === 'correction') {
        $cor = array_values(array_filter($agents, fn($a) => $a['id'] === 'correcteur'));
        if ($cor) $agents_use = $cor;
    }
    $agents_use = array_slice($agents_use, 0, (int)$cfg['params']['max_workers']);
    $fact_reqs = [];
    foreach ($blocks as $blk) {
        $fact_reqs[] = ['name' => "f_{$blk['idx']}", 'agent' => 'extracteur', 'max_tokens' => 400, 'temperature' => 0.1,
                        'messages' => [['role'=>'system','content'=>$cfg['prompts']['fact_extractor']], ['role'=>'user','content'=>$blk['original']]]];
    }
    $fact_outs = $fact_reqs ? call_ai_pool($fact_reqs, $max_calls, adaptive_timeout($hard, 25)) : [];
    $facts_by_idx = [];
    foreach ($blocks as $blk) {
        $raw = (string)($fact_outs["f_{$blk['idx']}"] ?? '');
        $lines = preg_split('/\n+/', $raw) ?: [];
        $out = [];
        foreach ($lines as $l) { $l = trim(preg_replace('/^[-•\*\d\.\)\s]+/u', '', (string)$l)); if ($l !== '') $out[] = $l; }
        $facts_by_idx[$blk['idx']] = array_slice($out, 0, 20);
    }
    $bc = [];
    foreach ($blocks as $blk) {
        $idx = (int)$blk['idx'];
        $ctx = '';
        if ($idx > 0) {
            $st = $pdo->prepare("SELECT status, substr(COALESCE(NULLIF(improved,''), original), -?) AS tail FROM blocks WHERE idx=?");
            $st->execute([(int)$cfg['params']['context_chars'], $idx - 1]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row && $row['status'] === 'done') $ctx = (string)$row['tail'];
        }
        $bBlockBrief = build_block_brief($analysis, $idx, $workflow);
        $bBrief = $brief . ($bBlockBrief !== '' ? "\n\n" . $bBlockBrief : '');
        $userMsg = ($memBrief !== '' ? $memBrief . "\n\n" : '')
                 . ($ctx !== '' ? "CONTEXTE :\n$ctx\n\n" : '')
                 . "TEXTE À RÉÉCRIRE :\n{$blk['original']}\n\nRéponds uniquement par le texte réécrit.";
        $facts = $facts_by_idx[$idx] ?? [];
        $checklist = $facts ? implode("\n", array_map(fn($f) => "- $f", $facts)) : '(aucun fait extrait)';
        $angles = ($workflow && !empty($workflow['angles'])) ? $workflow['angles'] : ['fidélité','rythme','précision','images','structure'];
        $bc[$idx] = ['blk' => $blk, 'original' => (string)$blk['original'], 'brief' => $bBrief,
                     'checklist' => $checklist, 'props' => [], 'angles' => $angles, 'userMsg' => $userMsg,
                     'improved' => null, 'verdict' => null, 'verified' => false, 'error' => null];
    }
    $worker_reqs = [];
    foreach ($bc as $idx => $b) {
        foreach ($agents_use as $i => $a) {
            $angle = $b['angles'][$i % count($b['angles'])];
            $sys = $a['prompt'] . "\n\nANGLE PRIORITAIRE : $angle." . "\n\n" . $gr . "\n\n" . $b['brief'];
            $worker_reqs[] = ['name' => "w_{$idx}_{$a['id']}", 'agent' => 'ouvrier:' . $a['id'],
                              'max_tokens' => block_tokens($b['original']), 'temperature' => $a['temperature'],
                              'messages' => [['role'=>'system','content'=>$sys], ['role'=>'user','content'=>$b['userMsg']]]];
        }
    }
    $worker_outs = call_ai_pool($worker_reqs, $max_calls, adaptive_timeout($hard, CURL_TIMEOUT));
    foreach ($bc as $idx => &$b) {
        foreach ($agents_use as $a) {
            $v = clean_output((string)($worker_outs["w_{$idx}_{$a['id']}"] ?? ''));
            if ($v !== '' && !looks_truncated($v, $b['original'])) $b['props'][$a['id']] = $v;
        }
        if (!$b['props']) { $b['error'] = 'Tous les agents ont échoué.'; continue; }
        if (count($b['props']) === 1) { $b['improved'] = (string)reset($b['props']); }
    }
    unset($b);
    $synth_reqs = [];
    foreach ($bc as $idx => $b) {
        if ($b['error'] || $b['improved'] !== null) continue;
        $joined = '';
        foreach ($agents_use as $a) {
            $v = $b['props'][$a['id']] ?? '';
            $joined .= "### Proposition « {$a['name']} »\n" . ($v !== '' ? $v : '[indisponible]') . "\n\n";
        }
        $synth_reqs[] = ['name' => "s_{$idx}", 'agent' => 'synthetiseur',
                         'max_tokens' => block_tokens($b['original']), 'temperature' => 0.5,
                         'messages' => [
                             ['role'=>'system','content'=>$cfg['prompts']['synthesizer'] . "\n\n" . $gr . "\n\n" . $b['brief']],
                             ['role'=>'user','content'=>"ORIGINAL :\n{$b['original']}\n\nPROPOSITIONS :\n$joined\nProduis la version finale unique."]
                         ]];
    }
    if ($synth_reqs) {
        $synth_outs = call_ai_pool($synth_reqs, $max_calls, adaptive_timeout($hard, CURL_TIMEOUT));
        foreach ($synth_outs as $name => $out) {
            $idx = (int)substr($name, 2);
            if (isset($bc[$idx])) $bc[$idx]['improved'] = clean_output((string)$out);
        }
    }
    $verify_reqs = [];
    if (!empty($q['verifier'])) {
        foreach ($bc as $idx => $b) {
            if ($b['error'] || $b['improved'] === null) continue;
            $ratio = round(mb_strlen($b['improved']) / max(1, mb_strlen($b['original'])), 2);
            $sys = str_replace('{CHECKLIST}', $b['checklist'], (string)$cfg['prompts']['verifier']) . "\n\n" . $b['brief'];
            $verify_reqs[] = ['name' => "v_{$idx}", 'agent' => 'verificateur', 'max_tokens' => 500, 'temperature' => 0.2,
                              'messages' => [
                                  ['role'=>'system','content'=>$sys],
                                  ['role'=>'user','content'=>"ORIGINAL :\n{$b['original']}\n\nNOUVEAU :\n{$b['improved']}\n\nRatio : $ratio"]
                              ]];
        }
        if ($verify_reqs) {
            $verify_outs = call_ai_pool($verify_reqs, $max_calls, adaptive_timeout($hard, 45));
            foreach ($verify_outs as $name => $out) {
                $idx = (int)substr($name, 2);
                if (isset($bc[$idx])) { $bc[$idx]['verdict'] = (string)$out; $bc[$idx]['verified'] = true; }
            }
        }
    } else {
        foreach ($bc as $idx => &$b) { $b['verdict'] = 'Vérification désactivée.'; $b['verified'] = true; }
        unset($b);
    }
    $passes = (int)$q['passes']; $threshold = (int)$q['threshold'];
    for ($p = 1; $p <= $passes; $p++) {
        if (remaining_budget($hard) < 25) break;
        $accel_reqs = [];
        foreach ($bc as $idx => $b) {
            if ($b['error'] || $b['improved'] === null || empty($b['verdict'])) continue;
            if (!preg_match('/SCORE:\s*(\d+)/i', $b['verdict'], $m)) continue;
            if ((int)$m[1] >= $threshold) continue;
            $accel_reqs[] = ['name' => "a_{$idx}", 'agent' => 'accelerateur',
                             'max_tokens' => block_tokens($b['original']), 'temperature' => 0.5,
                             'messages' => [
                                 ['role'=>'system','content'=>$cfg['prompts']['accelerator'] . "\n\n" . $gr . "\n\n" . $b['brief']],
                                 ['role'=>'user','content'=>"ORIGINAL :\n{$b['original']}\n\nÀ AMÉLIORER :\n{$b['improved']}\n\nFAIBLESSES :\n{$b['verdict']}"]
                             ]];
        }
        if (!$accel_reqs) break;
        $accel_outs = call_ai_pool($accel_reqs, $max_calls, adaptive_timeout($hard, CURL_TIMEOUT));
        foreach ($accel_outs as $name => $out) {
            $idx = (int)substr($name, 2);
            $cleaned = clean_output((string)$out);
            if (isset($bc[$idx]) && $cleaned !== '' && !looks_truncated($cleaned, $bc[$idx]['original'])) {
                $bc[$idx]['improved'] = $cleaned;
                $bc[$idx]['verdict'] .= "\n--- Après passe $p ---";
            }
        }
        $verify_reqs2 = [];
        foreach ($accel_outs as $name => $_x) {
            $idx = (int)substr($name, 2);
            if (!isset($bc[$idx])) continue;
            $b = $bc[$idx];
            $ratio = round(mb_strlen($b['improved']) / max(1, mb_strlen($b['original'])), 2);
            $sys = str_replace('{CHECKLIST}', $b['checklist'], (string)$cfg['prompts']['verifier']) . "\n\n" . $b['brief'];
            $verify_reqs2[] = ['name' => "v2_{$idx}", 'agent' => 'verificateur', 'max_tokens' => 500, 'temperature' => 0.2,
                               'messages' => [
                                   ['role'=>'system','content'=>$sys],
                                   ['role'=>'user','content'=>"ORIGINAL :\n{$b['original']}\n\nNOUVEAU :\n{$b['improved']}\n\nRatio : $ratio"]
                               ]];
        }
        if ($verify_reqs2) {
            $v2_outs = call_ai_pool($verify_reqs2, $max_calls, adaptive_timeout($hard, 45));
            foreach ($v2_outs as $name => $out) {
                $idx = (int)substr($name, 3);
                if (isset($bc[$idx])) $bc[$idx]['verdict'] .= "\n" . (string)$out;
            }
        }
    }
    if ($wfMode === 'hyper' || $prefs['intensity'] === 'hyper') {
        $hpass = clampi($prefs['hyper_passes'] ?: (int)$cfg['params']['hyper_boost_passes'], 0, 4);
        for ($h = 1; $h <= $hpass; $h++) {
            if (remaining_budget($hard) < 22) break;
            $hyper_reqs = [];
            foreach ($bc as $idx => $b) {
                if ($b['error'] || $b['improved'] === null) continue;
                $hyperSys = $cfg['prompts']['hyper_redactor'] . "\n\n" . $gr . "\n\n" . $b['brief'] . ($memBrief !== '' ? "\n\n" . $memBrief : '');
                $hyper_reqs[] = ['name' => "h_{$idx}", 'agent' => 'hyper_redacteur',
                                 'max_tokens' => block_tokens($b['original']), 'temperature' => 0.6,
                                 'messages' => [
                                     ['role'=>'system','content'=>$hyperSys],
                                     ['role'=>'user','content'=>"ORIGINAL :\n{$b['original']}\n\nÀ ÉLEVER :\n{$b['improved']}\n\nCHECKLIST :\n{$b['checklist']}"]
                                 ]];
            }
            if (!$hyper_reqs) break;
            $hyper_outs = call_ai_pool($hyper_reqs, $max_calls, adaptive_timeout($hard, CURL_TIMEOUT));
            foreach ($hyper_outs as $name => $out) {
                $idx = (int)substr($name, 2);
                $cleaned = clean_output((string)$out);
                if (isset($bc[$idx]) && $cleaned !== '' && !looks_truncated($cleaned, $bc[$idx]['original'])) {
                    $bc[$idx]['improved'] = $cleaned;
                    $bc[$idx]['verdict'] .= "\n--- Après hyper #$h ---";
                }
            }
        }
    }
    $processed = [];
    $upd = $pdo->prepare("UPDATE blocks SET status=?, improved=?, analysis=?, updated_at=? WHERE id=?");
    $mem_reqs = [];
    foreach ($bc as $idx => $b) {
        $t = date('c');
        if ($b['error'] || $b['improved'] === null) {
            $upd->execute(['error', null, 'ERREUR: ' . ($b['error'] ?? 'Aucune sortie'), $t, $b['blk']['id']]);
            $processed[] = ['idx' => $idx, 'status' => 'error', 'score' => null];
            continue;
        }
        $verdict = $b['verdict'] ?: '(pas de vérification)';
        if (!$b['verified']) $verdict .= "\n[NOTE] Vérification finale non effectuée.";
        $upd->execute(['done', $b['improved'], $verdict, $t, $b['blk']['id']]);
        $sc = preg_match('/SCORE:\s*(\d+)/i', $verdict, $m) ? (int)$m[1] : null;
        $processed[] = ['idx' => $idx, 'status' => 'done', 'score' => $sc];
        $mem_reqs[] = ['name' => "m_{$idx}", 'agent' => 'memoire', 'max_tokens' => 500, 'temperature' => 0.1,
                       'messages' => [
                           ['role'=>'system','content'=>$cfg['prompts']['memory_keeper']],
                           ['role'=>'user','content'=>"BLOC #$idx\nORIGINAL:\n{$b['original']}\n\nRÉÉCRIT:\n{$b['improved']}"]
                       ]];
    }
    if ($mem_reqs && remaining_budget($hard) > 12) {
        $mem_outs = call_ai_pool($mem_reqs, $max_calls, adaptive_timeout($hard, 25));
        foreach ($mem_outs as $raw) {
            $j = extract_json((string)$raw);
            if (!$j) continue;
            foreach (['entities','facts','style_rules','promises'] as $k) {
                if (!empty($j[$k]) && is_array($j[$k])) {
                    $old = (array)mem_get($pdo, $k, []);
                    $new = array_values(array_unique(array_merge($old, $j[$k])));
                    mem_set($pdo, $k, array_slice($new, 0, 40));
                }
            }
            if (!empty($j['tone'])) mem_set($pdo, 'tone', mb_substr((string)$j['tone'], 0, 200));
        }
    }
    if (!$pdo->query("SELECT 1 FROM blocks WHERE status IN ('pending','running') LIMIT 1")->fetchColumn()) {
        meta_set($pdo, 'stage', 'finished');
    }
    touch_project($id);
    return ['ok' => true, 'processed' => $processed, 'wave_size' => count($blocks),
            'max_calls' => $max_calls, 'elapsed' => round(microtime(true) - $start, 2)];
}
function act_logs(): array {
    $pdo = project_db(pid());
    $rows = $pdo->query("SELECT id, block_idx, agent, message, created_at FROM logs ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    return ['logs' => array_reverse($rows)];
}

// ============================================================
// BLOCS
// ============================================================
function act_blocks_full(): array {
    $pdo = project_db(pid());
    $off = max(0, (int)param('offset', 0)); $lim = clampi(param('limit', 10), 1, 30);
    $st = $pdo->prepare("SELECT idx, status, original, improved, analysis, preferred, feedback_note, attempts, updated_at FROM blocks ORDER BY idx LIMIT ? OFFSET ?");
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
        ->execute(["\n(original rétabli)", date('c'), (int)param('idx', -1)]);
    touch_project($id);
    return ['ok' => true];
}
function act_block_feedback(): array {
    $id = pid(); $pdo = project_db($id);
    $idx = (int)param('idx', -1);
    $pref = (string)param('preferred', '');
    if (!in_array($pref, ['original','improved'], true)) throw new Exception('Préférence invalide.');
    $pdo->prepare("UPDATE blocks SET preferred=?, feedback_note=?, updated_at=? WHERE idx=?")
        ->execute([$pref, mb_substr((string)param('note',''), 0, 500), date('c'), $idx]);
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
// JOURNAL
// ============================================================
function act_calls_list(): array {
    $w = []; $args = [];
    if (param('project_id')) { $w[] = 'project_id=?'; $args[] = (string)param('project_id'); }
    if (param('agent')) { $w[] = 'agent LIKE ?'; $args[] = '%' . (string)param('agent') . '%'; }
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

// ============================================================
// PRESETS
// ============================================================
function act_presets_list(): array {
    $builtin = cfg()['presets'];
    $custom = [];
    foreach (master()->query("SELECT id, data, created_at FROM presets ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $custom[] = ['id' => $r['id'], 'data' => json_decode((string)$r['data'], true), 'created_at' => $r['created_at']];
    }
    return ['builtin' => $builtin, 'custom' => $custom];
}
function act_preset_apply(): array {
    $id = pid(); $pdo = project_db($id);
    $pid2 = (string)param('preset_id', '');
    $custom = param('preset_data');
    $preset = null;
    if (is_array($custom)) $preset = $custom;
    else {
        $all = cfg()['presets'];
        if (isset($all[$pid2])) $preset = $all[$pid2];
        else {
            $st = master()->prepare("SELECT data FROM presets WHERE id=?"); $st->execute([$pid2]);
            $d = $st->fetchColumn();
            if ($d) $preset = json_decode((string)$d, true);
        }
    }
    if (!is_array($preset)) throw new Exception('Préconfiguration introuvable.');
    $cur = array_replace(default_prefs(), (array)meta_get($pdo, 'prefs', []));
    $new = sanitize_prefs([
        'genre' => $preset['genre'] ?? $cur['genre'],
        'tone' => $preset['tone'] ?? $cur['tone'],
        'audience' => $preset['audience'] ?? $cur['audience'],
        'intensity' => $preset['intensity'] ?? $cur['intensity'],
        'quality' => $preset['quality'] ?? $cur['quality'],
        'objectives' => $preset['objectives'] ?? $cur['objectives'],
        'preserve' => $preset['preserve'] ?? $cur['preserve'],
        'notes' => $preset['notes'] ?? $cur['notes'],
        'preset_id' => $pid2,
    ], $cur);
    meta_set($pdo, 'prefs', $new);
    if (!empty($preset['agents']) && is_array($preset['agents'])) {
        $team = resolve_agents($preset['agents'], cfg(), (string)$new['genre']);
        if ($team) save_agents($pdo, $team);
    }
    touch_project($id, $new['genre']);
    return ['project' => project_payload($id)];
}
function act_preset_generate(): array {
    if (!get_keys()) throw new Exception('Clés Agnes requises.');
    $demande = trim((string)param('demande', ''));
    if ($demande === '') throw new Exception('Décrivez votre besoin.');
    $cfg = cfg();
    $lib = [];
    foreach ($cfg['agent_library'] as $a) $lib[] = "- {$a['id']} : {$a['name']} — " . mb_substr($a['prompt'], 0, 90) . '…';
    $genres = [];
    foreach ($cfg['genres'] as $g => $gv) $genres[] = "- $g : {$gv['label']}";
    $user = "DEMANDE :\n$demande\n\nGENRES :\n" . implode("\n", $genres) . "\n\nAGENTS :\n" . implode("\n", $lib);
    $raw = call_ai([
        ['role' => 'system', 'content' => $cfg['prompts']['preset_generator']],
        ['role' => 'user',   'content' => $user],
    ], 1600, 60, 'generateur_preset', 0.4);
    $j = extract_json($raw);
    if (!$j) throw new Exception('Réponse IA illisible.');
    $id = 'ai_' . substr(md5($demande . microtime()), 0, 8);
    master()->prepare("INSERT INTO presets (id, data, created_at) VALUES (?,?,?)")
        ->execute([$id, json_encode($j, JSON_UNESCAPED_UNICODE), date('c')]);
    return ['id' => $id, 'preset' => $j];
}
function act_preset_save(): array {
    $data = param('data'); if (!is_array($data)) throw new Exception('Données invalides.');
    $id = slug_id((string)param('id', 'u_' . substr(md5(json_encode($data) . microtime()), 0, 8)));
    master()->prepare("INSERT INTO presets (id, data, created_at) VALUES (?,?,?) ON CONFLICT(id) DO UPDATE SET data=excluded.data")
        ->execute([$id, json_encode($data, JSON_UNESCAPED_UNICODE), date('c')]);
    return ['ok' => true, 'id' => $id];
}
function act_preset_delete(): array {
    $id = (string)param('id', '');
    if ($id === '') throw new Exception('ID manquant.');
    master()->prepare("DELETE FROM presets WHERE id=?")->execute([$id]);
    return ['ok' => true];
}

// ============================================================
// WORKFLOW + ESTIMATION + MÉMOIRE
// ============================================================
function act_workflow_build(): array {
    $id = pid(); $pdo = project_db($id);
    if (!get_keys()) throw new Exception('Clés Agnes requises.');
    $analysis = meta_get($pdo, 'analysis', null);
    if (!$analysis) throw new Exception('Analysez d\'abord le texte.');
    $prefs = array_replace(default_prefs(), (array)meta_get($pdo, 'prefs', []));
    $cfg = cfg();
    $user = "DIAGNOSTIC :\n" . json_encode($analysis, JSON_UNESCAPED_UNICODE)
          . "\n\nPRÉFÉRENCES :\n" . json_encode($prefs, JSON_UNESCAPED_UNICODE);
    $raw = call_ai([
        ['role' => 'system', 'content' => $cfg['prompts']['workflow_builder']],
        ['role' => 'user',   'content' => $user],
    ], 700, 45, 'architecte_workflow', 0.3);
    $j = extract_json($raw);
    if (!$j) throw new Exception('Réponse IA illisible.');
    $mode = in_array($j['mode'] ?? '', ['linear','iterative','hyper','correction'], true) ? $j['mode'] : 'linear';
    $workflow = ['mode' => $mode, 'passes' => clampi($j['passes'] ?? 1, 0, 3),
                 'threshold' => clampi($j['threshold'] ?? 7, 5, 10),
                 'angles' => array_values(array_slice(array_map(fn($x) => mb_substr((string)$x, 0, 80), (array)($j['angles'] ?? [])), 0, 8)),
                 'notes' => mb_substr((string)($j['rationale'] ?? ''), 0, 300), 'built_at' => date('c')];
    meta_set($pdo, 'workflow', $workflow);
    $prefs['workflow_mode'] = $mode;
    meta_set($pdo, 'prefs', $prefs);
    return ['project' => project_payload($id)];
}
function act_estimate(): array {
    $id = pid(); $pdo = project_db($id);
    $prefs = array_replace(default_prefs(), (array)meta_get($pdo, 'prefs', []));
    $cfg = cfg();
    $src = project_source($pdo);
    $size = $prefs['block_size'] ?: ($cfg['genres'][$prefs['genre']]['block_size'] ?? $cfg['params']['block_size']);
    $nb = max(1, (int)ceil(mb_strlen($src) / max(400, (int)$size)));
    $agents = array_filter(get_agents($pdo), fn($a) => $a['enabled']);
    $na = max(1, count($agents));
    $passes = 1 + (int)($cfg['quality'][$prefs['quality']]['passes'] ?? 1);
    $hyper = ($prefs['workflow_mode'] === 'hyper' || $prefs['intensity'] === 'hyper') ? (int)$cfg['params']['hyper_boost_passes'] : 0;
    $callsPerBlock = $na + 1 + $passes + $hyper + 2;
    $keys_count = count(get_keys());
    $wave = max(1, (int)floor($keys_count * (int)$cfg['params']['max_parallel_per_key'] / $na));
    $waves = (int)ceil($nb / $wave);
    return ['blocs' => $nb, 'appels_par_bloc' => $callsPerBlock, 'appels_total' => $nb * $callsPerBlock,
            'tokens_in_estimes' => $nb * $callsPerBlock * 1400, 'tokens_out_estimes' => $nb * $callsPerBlock * 900,
            'wave_size' => $wave, 'vagues' => $waves,
            'duree_estimee_min' => round($waves * 1.2, 1)];
}
function act_memory_get(): array {
    $pdo = project_db(pid());
    return ['memory' => ['entities' => mem_get($pdo, 'entities', []), 'facts' => mem_get($pdo, 'facts', []),
                         'tone' => mem_get($pdo, 'tone', ''), 'style_rules' => mem_get($pdo, 'style_rules', []),
                         'promises' => mem_get($pdo, 'promises', [])]];
}

// ============================================================
// INTERFACE
// ============================================================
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
h2{margin:0 0 12px;font-size:18px}
h3{margin:0 0 10px;font-size:15px;color:var(--accent)}
.f{display:block;font-size:13px;color:var(--muted);margin:12px 0 4px;font-weight:600;text-transform:uppercase;letter-spacing:.5px}
input,textarea,select{width:100%;padding:10px 12px;border-radius:9px;border:1px solid var(--line);background:#0a1124;color:var(--fg);font:14px/1.5 inherit}
textarea{resize:vertical;min-height:70px}
button{padding:10px 16px;border-radius:10px;border:1px solid var(--line);background:#15204380;color:var(--fg);
font-weight:600;cursor:pointer;font:14px/1 inherit;transition:.15s}
button:hover{background:#1f2c53}
button.primary{background:linear-gradient(135deg,#5eead4,#22c55e);color:#04140d;border:0}
button.danger{background:#3b1a1a;border-color:#7a2a2a;color:#fca5a5}
button.mini{padding:5px 10px;font-size:12px}
.grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px}
.grid3{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px}
.opt{padding:12px;border:1px solid var(--line);border-radius:10px;cursor:pointer;transition:.15s}
.opt:hover{border-color:var(--accent2)}
.opt.on{background:linear-gradient(135deg,#0e2440,#1a1d3d);border-color:var(--accent)}
.opt b{display:block;font-size:13px}
.opt span{display:block;font-size:11px;color:var(--muted);margin-top:2px}
.chip{display:inline-block;padding:5px 11px;border:1px solid var(--line);border-radius:99px;font-size:12px;
cursor:pointer;margin:3px 3px 0 0;transition:.15s}
.chip.on{background:#1a3d52;border-color:var(--accent);color:var(--accent)}
.savebar{display:flex;gap:8px;margin-top:14px;flex-wrap:wrap;align-items:center}
.toast{position:fixed;bottom:20px;right:20px;padding:12px 18px;border-radius:10px;background:#0f2a1d;border:1px solid #22c55e;z-index:100;font-size:14px}
.toast.err{background:#2a0f0f;border-color:#ef4444}
.bar{height:8px;background:#0a1124;border-radius:99px;overflow:hidden;margin-top:6px}
.bar>i{display:block;height:100%;background:linear-gradient(90deg,#5eead4,#22c55e);transition:width .3s}
.block{border:1px solid var(--line);border-radius:10px;padding:12px;margin-bottom:10px;background:#0a1124}
.block h4{margin:0 0 6px;font-size:13px;color:var(--muted)}
.block .orig,.block .impr{white-space:pre-wrap;font-size:13px;max-height:180px;overflow:auto;padding:8px;
border-radius:6px;background:#070b18;margin-top:6px}
.badge{display:inline-block;padding:2px 8px;border-radius:99px;font-size:11px;font-weight:700;margin-right:4px}
.badge.ok{background:#0f2a1d;color:#86efac}
.badge.err{background:#2a0f0f;color:#fca5a5}
.badge.pend{background:#2a2410;color:#fde68a}
.badge.run{background:#0e1a3a;color:#93c5fd}
.badge.unv{background:#3a2a0a;color:#fde68a}
.mem{font-size:12px;color:var(--muted);padding:8px;border-radius:8px;background:#070b18;margin-top:8px}
.mem b{color:var(--accent)}
.preset-card{border:1px solid var(--line);border-radius:10px;padding:12px;margin-bottom:8px;cursor:pointer}
.preset-card:hover{border-color:var(--accent)}
.preset-card h4{margin:0 0 4px;font-size:14px;color:var(--accent)}
.preset-card p{margin:0;font-size:12px;color:var(--muted)}
#modal{position:fixed;inset:0;background:#000000cc;display:none;align-items:center;justify-content:center;z-index:50;padding:20px}
#modal>div{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:20px;max-width:800px;width:100%;max-height:90vh;overflow:auto}
#bulkInfo{font-size:12px;color:var(--muted);margin-top:8px;min-height:16px}
.spinner{display:inline-block;width:14px;height:14px;border:2px solid var(--muted);border-top-color:var(--accent);
border-radius:50%;animation:spin .8s linear infinite;vertical-align:middle;margin-right:6px}
@keyframes spin{to{transform:rotate(360deg)}}
</style>
</head>
<body>
<div class="top">
  <div class="brand">✒️ Atelier IA</div>
  <nav>
    <a href="#" data-nav="home">Projets</a>
    <a href="#" data-nav="project" id="navProject" style="display:none">Projet</a>
    <a href="#" data-nav="presets">Préconfigurations</a>
    <a href="#" data-nav="keys">Clés</a>
    <a href="#" data-nav="admin">Admin</a>
  </nav>
</div>

<div class="wrap" id="app"></div>
<div id="modal" onclick="if(event.target.id==='modal')closeModal()"><div id="modalBody"></div></div>

<script>
const SELF = location.pathname.split('/').pop() || 'index.php';
const $ = s => document.querySelector(s);
const $$ = s => document.querySelectorAll(s);
const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
const S = { cfg: null, proj: null, keys: null, presets: null, tick: null, view: 'home', bulkRunning: false };
const INTENSITY = {
  correction:['Correction','Orthographe, grammaire, typographie uniquement'],
  leger:['Polissage','Retouches légères, style conservé'],
  modere:['Équilibré','Reformulation des passages faibles'],
  profond:['Profond','Réécriture complète, fond respecté'],
  hyper:['⚡ Hyper','Puissance rédactionnelle maximale, fond intouché'],
};
const QUALITY = {
  rapide:['Rapide','Sans vérification'],
  standard:['Standard','1 vérification'],
  premium:['Premium','2 passes vérif.'],
  hyper:['⚡ Hyper','2 passes + hyper-rédaction'],
};
const PRESERVE = {noms_propres:'Noms propres',chiffres:'Chiffres/dates',citations:'Citations',structure:'Structure',vers:'Vers/rimes',formules:'Formules'};
const WORKFLOW = {
  linear:['Linéaire','Ouvriers → synthèse → vérif'],
  iterative:['Itératif','+ passes accélérateur'],
  hyper:['⚡ Hyper','+ hyper-rédaction'],
  correction:['Correction','Correcteur seul, sûr'],
};

async function api(action, opts = {}) {
  const r = await fetch(SELF + '?action=' + action, {
    method: 'POST',
    headers: {'Content-Type': 'application/json'},
    body: JSON.stringify(opts.body || {})
  });
  const j = await r.json();
  if (j.error) throw new Error(j.error);
  return j;
}
function toast(msg, kind='ok') {
  const t = document.createElement('div');
  t.className = 'toast' + (kind === 'err' ? ' err' : '');
  t.textContent = msg; document.body.appendChild(t);
  setTimeout(() => t.remove(), 3600);
}
function openModal(html) { $('#modalBody').innerHTML = html; $('#modal').style.display = 'flex'; }
function closeModal() { $('#modal').style.display = 'none'; }
function fmtDate(s) { return s ? new Date(s).toLocaleString('fr-FR') : ''; }

// ---------------- HOME ----------------
async function viewHome() {
  S.view = 'home';
  const {projects} = await api('projects_list');
  $('#app').innerHTML = `
    <div class="card">
      <h2>Nouveau projet</h2>
      <label class="f">Titre</label>
      <input id="nTitle" placeholder="Ex : Discours d'ouverture">
      <label class="f">Texte complet (collez ici)</label>
      <textarea id="nText" rows="12" placeholder="Collez votre texte ici..."></textarea>
      <label class="f">Préconfiguration</label>
      <div id="nPresets" class="grid2"></div>
      <div class="savebar">
        <button class="primary" onclick="createProject()">✨ Créer le projet</button>
        <button onclick="viewPresets()">🧠 Générer une préconfiguration IA</button>
      </div>
    </div>
    <div class="card">
      <h2>Projets récents</h2>
      ${projects.length ? projects.map(p => `
        <div class="block" onclick="openProject('${p.id}')" style="cursor:pointer">
          <h4>${esc(p.title)} <span class="badge ${p.stage==='finished'?'ok':p.stage==='ready'?'run':'pend'}">${p.stage}</span></h4>
          <div style="font-size:12px;color:var(--muted)">${esc(p.genre)} • ${p.chars} car. • ${p.progress}%</div>
        </div>`).join('') : '<p style="color:var(--muted)">Aucun projet.</p>'}
    </div>`;
  window._presetToApply = null;
  loadPresetsInto('#nPresets', async id => {
    window._presetToApply = id;
    $$('#nPresets .preset-card').forEach(c => c.style.borderColor = '');
    event.currentTarget.style.borderColor = 'var(--accent)';
  });
}

async function loadPresetsInto(sel, onPick) {
  const {builtin, custom} = await api('presets_list');
  const all = {...builtin};
  custom.forEach(c => all[c.id] = c.data);
  $(sel).innerHTML = Object.entries(all).map(([id, p]) => `
    <div class="preset-card" onclick="(${onPick.toString()})('${id}')">
      <h4>${esc(p.titre || id)}</h4>
      <p>${esc(p.description || '')}</p>
    </div>`).join('');
}

async function createProject() {
  const title = $('#nTitle').value.trim() || 'Texte sans titre';
  const text = $('#nText').value;
  if (!text.trim()) return toast('Texte vide', 'err');
  let prefs = {};
  if (window._presetToApply) {
    const {builtin, custom} = await api('presets_list');
    const all = {...builtin}; custom.forEach(c => all[c.id] = c.data);
    const p = all[window._presetToApply];
    if (p) prefs = p;
  }
  const {id} = await api('project_create', {body: {title, prefs}});
  const chunkSize = 500000;
  for (let i = 0, pos = 0; pos < text.length; i++, pos += chunkSize) {
    await api('project_chunk', {body: {id, i, text: text.slice(pos, pos + chunkSize)}});
  }
  if (window._presetToApply) await api('preset_apply', {body: {id, preset_id: window._presetToApply}});
  toast('Projet créé');
  openProject(id);
}

// ---------------- PROJECT ----------------
async function openProject(id) {
  S.view = 'project';
  const {project} = await api('project_get', {body: {id}});
  S.proj = project;
  $('#navProject').style.display = 'inline-block';
  renderProject();
  if (S.tick) clearInterval(S.tick);
  S.tick = setInterval(refreshStatus, 3000);
}
async function refreshStatus() {
  if (!S.proj || S.view !== 'project') return;
  try {
    const st = await api('status', {body: {id: S.proj.id}});
    const p = $('#progressBar');
    if (p) p.style.width = st.progress + '%';
    const lbl = $('#progressLbl');
    if (lbl) lbl.textContent = st.counts.done + '/' + st.counts.total + ' blocs (' + st.progress + '%)';
    renderBlockList(st);
  } catch(e) {}
}
function renderProject() {
  const p = S.proj;
  const prefs = p.prefs;
  const analysis = p.analysis;
  const wf = p.workflow;
  const mem = p.memory;
  $('#app').innerHTML = `
    <div class="card">
      <h2>${esc(p.title)} <span class="badge ${p.stage==='finished'?'ok':'pend'}">${p.stage}</span></h2>
      <div style="font-size:12px;color:var(--muted)">${p.counts.total} blocs • ${p.feedback.total} retours</div>
      <div class="bar"><i id="progressBar" style="width:0"></i></div>
      <div style="font-size:12px;margin-top:4px" id="progressLbl">0/0 blocs</div>
      <div class="savebar">
        <button class="primary" onclick="analyzeProject()">🔍 Analyser & construire l'équipe</button>
        <button onclick="buildWorkflow()">🧠 Architecture IA</button>
        <button onclick="prepareProject()">⚙️ Préparer les blocs</button>
        <button onclick="runStep()">▶️ 1 bloc</button>
        <button class="primary" id="btnBulk" onclick="runBulk()">⚡ Bulk parallèle</button>
        <button id="btnStop" onclick="stopBulk()" style="display:none" class="danger">⏹ Stop</button>
        <button onclick="estimateCost()">💰 Estimer</button>
        <a href="${SELF}?action=export&id=${p.id}&which=improved&inline=1" target="_blank"><button>📥 Exporter</button></a>
      </div>
      <div id="bulkInfo"></div>
    </div>
    ${analysis ? `
    <div class="card">
      <h3>Diagnostic IA</h3>
      <div style="font-size:13px"><b>Genre :</b> ${esc(analysis.genre)} • <b>Langue :</b> ${esc(analysis.langue)} • <b>Ton :</b> ${esc(analysis.ton_actuel)}</div>
      <div style="font-size:13px;margin-top:8px"><b>Résumé :</b> ${esc(analysis.resume)}</div>
      ${(analysis.points_forts||[]).length ? `<div style="font-size:13px;margin-top:8px"><b>Points forts :</b> ${analysis.points_forts.map(esc).join(' • ')}</div>` : ''}
      ${(analysis.points_faibles||[]).length ? `<div style="font-size:13px;margin-top:4px"><b>Points faibles :</b> ${analysis.points_faibles.map(esc).join(' • ')}</div>` : ''}
      ${analysis.explication_equipe ? `<div style="font-size:13px;margin-top:8px"><b>Équipe :</b> ${esc(analysis.explication_equipe)}</div>` : ''}
    </div>` : ''}
    ${wf ? `
    <div class="card">
      <h3>Workflow dédié</h3>
      <div style="font-size:13px"><b>Mode :</b> ${WORKFLOW[wf.mode]?.[0] || wf.mode} • <b>Passes :</b> ${wf.passes} • <b>Seuil :</b> ${wf.threshold}/10</div>
      ${(wf.angles||[]).length ? `<div style="font-size:13px;margin-top:6px"><b>Angles :</b> ${wf.angles.map(esc).join(' • ')}</div>` : ''}
      ${wf.notes ? `<div style="font-size:12px;color:var(--muted);margin-top:6px">${esc(wf.notes)}</div>` : ''}
    </div>` : ''}
    <div class="card">
      <h3>Paramètres</h3>
      <div class="grid2">
        <div><label class="f">Ton</label><input id="pfTone" value="${esc(prefs.tone)}"></div>
        <div><label class="f">Public</label><input id="pfAud" value="${esc(prefs.audience)}"></div>
      </div>
      <label class="f">Intensité</label>
      <div class="grid2" id="pfInt">${Object.entries(INTENSITY).map(([k,v])=>`<div class="opt ${prefs.intensity===k?'on':''}" onclick="pickOpt(this,'pfInt')" data-k="${k}"><b>${v[0]}</b><span>${v[1]}</span></div>`).join('')}</div>
      <label class="f">Qualité</label>
      <div class="grid3" id="pfQ">${Object.entries(QUALITY).map(([k,v])=>`<div class="opt ${prefs.quality===k?'on':''}" onclick="pickOpt(this,'pfQ')" data-k="${k}"><b>${v[0]}</b><span>${v[1]}</span></div>`).join('')}</div>
      <label class="f">Workflow</label>
      <div class="grid3" id="pfWf">${Object.entries(WORKFLOW).map(([k,v])=>`<div class="opt ${prefs.workflow_mode===k?'on':''}" onclick="pickOpt(this,'pfWf')" data-k="${k}"><b>${v[0]}</b><span>${v[1]}</span></div>`).join('')}</div>
      <label class="f">À préserver</label>
      <div>${Object.entries(PRESERVE).map(([k,v])=>`<span class="chip ${prefs.preserve.includes(k)?'on':''}" onclick="this.classList.toggle('on')" data-k="${k}">${v}</span>`).join('')}</div>
      <label class="f">Notes prioritaires</label>
      <textarea id="pfNotes" rows="3">${esc(prefs.notes)}</textarea>
      <div class="savebar"><button onclick="savePrefs()">💾 Enregistrer</button></div>
    </div>
    <div class="card">
      <h3>Équipe d'agents (${p.agents.length})</h3>
      ${p.agents.map(a => `<div style="padding:8px;border-bottom:1px solid var(--line);font-size:13px"><b>${a.icon} ${esc(a.name)}</b>${a.id.startsWith('c_') ? ' <span class="badge pend">sur mesure</span>' : ''}<div style="font-size:11px;color:var(--muted)">${esc(a.prompt.substring(0,140))}…</div></div>`).join('')}
    </div>
    <div class="card">
      <h3>Mémoire du projet</h3>
      <div class="mem">
        ${mem.entities.length ? `<b>Entités :</b> ${mem.entities.map(esc).join(' • ')}<br>` : ''}
        ${mem.facts.length ? `<b>Faits :</b> ${mem.facts.map(esc).join(' • ')}<br>` : ''}
        ${mem.tone ? `<b>Registre :</b> ${esc(mem.tone)}<br>` : ''}
        ${mem.style_rules.length ? `<b>Décisions :</b> ${mem.style_rules.map(esc).join(' • ')}` : ''}
      </div>
    </div>
    <div class="card">
      <h3>Blocs</h3>
      <div id="blockList"><p style="color:var(--muted)">Chargement...</p></div>
    </div>`;
  refreshBlocks();
}
function pickOpt(el, group) {
  document.querySelectorAll('#' + group + ' .opt').forEach(o => o.classList.remove('on'));
  el.classList.add('on');
}
async function savePrefs() {
  const prefs = {
    tone: $('#pfTone').value,
    audience: $('#pfAud').value,
    intensity: $('#pfInt .opt.on')?.dataset.k || 'modere',
    quality: $('#pfQ .opt.on')?.dataset.k || 'standard',
    workflow_mode: $('#pfWf .opt.on')?.dataset.k || 'linear',
    preserve: [...document.querySelectorAll('.chip.on')].map(c => c.dataset.k),
    notes: $('#pfNotes').value,
  };
  const {project} = await api('project_save', {body: {id: S.proj.id, prefs}});
  S.proj = project;
  toast('Paramètres enregistrés');
}
async function analyzeProject() {
  toast('Analyse IA...');
  try {
    const {project} = await api('project_analyze', {body: {id: S.proj.id}});
    S.proj = project; renderProject();
    toast('Équipe construite');
  } catch(e) { toast(e.message, 'err'); }
}
async function buildWorkflow() {
  toast('Architecture de workflow...');
  try {
    const {project} = await api('workflow_build', {body: {id: S.proj.id}});
    S.proj = project; renderProject();
    toast('Workflow conçu');
  } catch(e) { toast(e.message, 'err'); }
}
async function prepareProject() {
  try {
    const {project} = await api('project_prepare', {body: {id: S.proj.id}});
    S.proj = project; renderProject();
    toast('Blocs préparés');
  } catch(e) { toast(e.message, 'err'); }
}
async function runStep() {
  toast('Production en cours...');
  try {
    const r = await api('step', {body: {id: S.proj.id}});
    toast(`Traités : ${r.processed.length} (${r.elapsed}s)`);
    refreshStatus();
  } catch(e) { toast(e.message, 'err'); }
}

async function runBulk() {
  if (S.bulkRunning) return;
  S.bulkRunning = true;
  const btnB = $('#btnBulk'), btnS = $('#btnStop'), info = $('#bulkInfo');
  if (btnB) { btnB.style.display = 'none'; }
  if (btnS) { btnS.style.display = 'inline-block'; }
  let totalDone = 0, totalErr = 0, wave = 0;
  const t0 = Date.now();
  while (S.bulkRunning) {
    wave++;
    if (info) info.innerHTML = `<span class="spinner"></span>Vague ${wave} en cours... (${totalDone}✓ / ${totalErr}✗ • ${((Date.now()-t0)/1000).toFixed(0)}s)`;
    try {
      const r = await api('bulk_step', {body: {id: S.proj.id}});
      const done = r.processed.filter(p => p.status === 'done').length;
      const err = r.processed.filter(p => p.status === 'error').length;
      totalDone += done; totalErr += err;
      if (info) info.textContent = `Vague ${wave} : ${r.wave_size} bloc(s) (${r.max_calls} slots) → ${done}✓ ${err}✗ — total ${totalDone}✓/${totalErr}✗ — ${((Date.now()-t0)/1000).toFixed(0)}s`;
      await refreshStatus();
      if (r.processed.length === 0) break;
      const st = await api('status', {body: {id: S.proj.id}});
      const remaining = st.counts.pending + st.counts.running;
      if (remaining === 0) break;
      await new Promise(res => setTimeout(res, 700));
    } catch(e) { toast(e.message, 'err'); break; }
  }
  S.bulkRunning = false;
  if (btnB) btnB.style.display = 'inline-block';
  if (btnS) btnS.style.display = 'none';
  if (info) info.textContent = `Terminé : ${totalDone} OK / ${totalErr} erreurs en ${((Date.now()-t0)/1000).toFixed(0)}s`;
  toast(`Bulk terminé : ${totalDone} OK / ${totalErr} err en ${((Date.now()-t0)/1000).toFixed(0)}s`);
  await refreshStatus();
}
function stopBulk() {
  S.bulkRunning = false;
  toast('Arrêt demandé — la vague en cours se termine');
}

async function estimateCost() {
  try {
    const e = await api('estimate', {body: {id: S.proj.id}});
    openModal(`<h2>Estimation</h2>
      <div style="font-size:14px;line-height:2">
        <div><b>Blocs :</b> ${e.blocs}</div>
        <div><b>Appels par bloc :</b> ${e.appels_par_bloc}</div>
        <div><b>Appels totaux :</b> ${e.appels_total}</div>
        <div><b>Taille de vague :</b> ${e.wave_size} blocs en parallèle</div>
        <div><b>Nombre de vagues :</b> ${e.vagues}</div>
        <div><b>Tokens entrée :</b> ~${e.tokens_in_estimes.toLocaleString()}</div>
        <div><b>Tokens sortie :</b> ~${e.tokens_out_estimes.toLocaleString()}</div>
        <div><b>Durée estimée :</b> ~${e.duree_estimee_min} min</div>
      </div>
      <div class="savebar"><button onclick="closeModal()">Fermer</button></div>`);
  } catch(e) { toast(e.message, 'err'); }
}
async function refreshBlocks() {
  const {blocks} = await api('blocks_full', {body: {id: S.proj.id, offset: 0, limit: 10}});
  renderBlockList({blocks: blocks.map(b => ({...b, score: null, unverified: (b.analysis||'').includes('NON EFFECTUÉE') ? 1 : 0}))});
}
function renderBlockList(st) {
  const list = $('#blockList');
  if (!list) return;
  const blocks = st.blocks || [];
  if (!blocks.length) { list.innerHTML = '<p style="color:var(--muted)">Aucun bloc. Cliquez sur « Préparer les blocs ».</p>'; return; }
  list.innerHTML = blocks.map(b => `
    <div class="block">
      <h4>Bloc #${b.idx} <span class="badge ${b.status === 'done' ? 'ok' : b.status === 'error' ? 'err' : b.status === 'running' ? 'run' : 'pend'}">${b.status}</span>
        ${b.score ? `<span class="badge ok">${b.score}/10</span>` : ''}
        ${b.unverified ? `<span class="badge unv">⚠ non vérifié</span>` : ''}
        ${b.preferred ? `<span class="badge ${b.preferred === 'improved' ? 'ok' : 'pend'}">${b.preferred === 'improved' ? '✓ IA' : '↺ original'}</span>` : ''}
      </h4>
      <div class="orig">${esc((b.original || '').substring(0, 400))}${(b.original || '').length > 400 ? '…' : ''}</div>
      ${b.improved ? `<div class="impr">${esc(b.improved.substring(0, 400))}${b.improved.length > 400 ? '…' : ''}</div>` : ''}
      <div class="savebar">
        <button class="mini" onclick="fbBlock(${b.idx},'improved')">👍 Version IA</button>
        <button class="mini" onclick="fbBlock(${b.idx},'original')">👎 Original</button>
        <button class="mini" onclick="retryBlock(${b.idx})">↻ Relancer</button>
        <button class="mini" onclick="restoreBlock(${b.idx})">↺ Restaurer</button>
        <button class="mini" onclick="showBlock(${b.idx})">🔍 Voir</button>
      </div>
    </div>`).join('');
}
async function fbBlock(idx, preferred) {
  await api('block_feedback', {body: {id: S.proj.id, idx, preferred}});
  toast('Retour enregistré');
  refreshBlocks();
}
async function retryBlock(idx) {
  await api('block_retry', {body: {id: S.proj.id, idx}});
  toast('Bloc relancé');
  refreshBlocks();
}
async function restoreBlock(idx) {
  await api('block_restore', {body: {id: S.proj.id, idx}});
  toast('Original restauré');
  refreshBlocks();
}
async function showBlock(idx) {
  const {blocks} = await api('blocks_full', {body: {id: S.proj.id, offset: 0, limit: 30}});
  const b = blocks.find(x => x.idx === idx);
  if (!b) return;
  openModal(`<h2>Bloc #${idx}</h2>
    <h3>Original</h3><div class="orig" style="max-height:none">${esc(b.original)}</div>
    <h3 style="margin-top:16px">Version améliorée</h3><div class="impr" style="max-height:none">${esc(b.improved || '')}</div>
    <h3 style="margin-top:16px">Analyse</h3><div style="font-size:12px;white-space:pre-wrap;color:var(--muted)">${esc(b.analysis || '')}</div>
    <div class="savebar"><button onclick="closeModal()">Fermer</button></div>`);
}

// ---------------- PRESETS ----------------
async function viewPresets() {
  S.view = 'presets';
  const {builtin, custom} = await api('presets_list');
  $('#app').innerHTML = `
    <div class="card">
      <h2>Générer une préconfiguration IA</h2>
      <p style="font-size:13px;color:var(--muted)">Décrivez votre objectif en quelques mots, l'IA construit une préconfiguration complète.</p>
      <label class="f">Votre besoin</label>
      <textarea id="genDemand" rows="3" placeholder="Ex : un discours de meeting politique à fort impact, pour un public populaire, sans démagogie"></textarea>
      <div class="savebar"><button class="primary" onclick="generatePreset()">🧠 Générer</button></div>
    </div>
    <div class="card">
      <h2>Préconfigurations intégrées (${Object.keys(builtin).length})</h2>
      ${Object.entries(builtin).map(([id,p]) => `<div class="preset-card"><h4>${esc(p.titre)}</h4><p>${esc(p.description)}</p></div>`).join('')}
    </div>
    ${custom.length ? `
    <div class="card">
      <h2>Préconfigurations IA (${custom.length})</h2>
      ${custom.map(c => `<div class="preset-card">
        <h4>${esc(c.data.titre || c.id)}</h4>
        <p>${esc(c.data.description || '')}</p>
        <button class="mini danger" onclick="deletePreset('${c.id}')" style="margin-top:6px">Supprimer</button>
      </div>`).join('')}
    </div>` : ''}`;
}
async function generatePreset() {
  const demande = $('#genDemand').value.trim();
  if (!demande) return toast('Décrivez votre besoin', 'err');
  toast('Génération IA...');
  try {
    await api('preset_generate', {body: {demande}});
    toast('Préconfiguration créée');
    viewPresets();
  } catch(e) { toast(e.message, 'err'); }
}
async function deletePreset(id) {
  await api('preset_delete', {body: {id}});
  toast('Supprimé');
  viewPresets();
}

// ---------------- KEYS ----------------
async function viewKeys() {
  S.view = 'keys';
  const k = await api('get_keys');
  $('#app').innerHTML = `
    <div class="card">
      <h2>Clés Agnes (${k.count}/${k.total_max})</h2>
      <textarea id="keysIn" rows="5" placeholder="Une clé par ligne"></textarea>
      <div class="savebar">
        <button class="primary" onclick="saveKeys()">💾 Enregistrer</button>
        <button onclick="testKeys()">🧪 Tester</button>
      </div>
      <div style="margin-top:12px;font-size:12px;color:var(--muted)">
        ${k.stats.map(s => `${esc(s.id)} : ✅ ${s.ok} / ❌ ${s.fail}`).join('<br>') || 'Aucune statistique.'}
      </div>
    </div>`;
}
async function saveKeys() {
  const keys = $('#keysIn').value.split('\n').map(s => s.trim()).filter(Boolean);
  const r = await api('set_keys', {body: {keys}});
  toast(`${r.count} clés enregistrées`);
}
async function testKeys() {
  toast('Test en cours...');
  const r = await api('test_keys');
  toast(r.results.filter(x => x.ok).length + '/' + r.results.length + ' OK');
}

// ---------------- ADMIN ----------------
async function viewAdmin() {
  S.view = 'admin';
  const {config, customized} = await api('cfg_get');
  S.cfg = config;
  $('#app').innerHTML = `
    <div class="card">
      <h2>Admin — Prompts système</h2>
      ${Object.entries(config.prompts).map(([k,v]) => `
        <label class="f">${k}</label>
        <textarea id="pr_${k}" rows="3">${esc(v)}</textarea>`).join('')}
      <div class="savebar"><button class="primary" onclick="savePrompts()">💾 Enregistrer</button></div>
    </div>
    <div class="card">
      <h2>Admin — Paramètres</h2>
      <div class="grid2">
        ${['model','api_base','block_size','max_workers','score_threshold','context_chars','supervisor_every','default_temperature','memory_chars','hyper_boost_passes','max_parallel_per_key','bulk_max_wave'].map(k => `
          <div><label class="f">${k}</label><input id="pr_${k}" value="${esc(config.params[k])}"></div>`).join('')}
      </div>
      <div class="savebar"><button class="primary" onclick="saveParams()">💾 Enregistrer</button></div>
    </div>`;
}
async function savePrompts() {
  const data = {};
  const {config} = await api('cfg_get');
  Object.keys(config.prompts).forEach(k => data[k] = $('#pr_' + k).value);
  await api('cfg_save', {body: {section: 'prompts', data}});
  toast('Prompts enregistrés');
}
async function saveParams() {
  const data = {};
  ['model','api_base','block_size','max_workers','score_threshold','context_chars','supervisor_every','default_temperature','memory_chars','hyper_boost_passes','max_parallel_per_key','bulk_max_wave'].forEach(k => {
    const el = $('#pr_' + k); if (el) data[k] = el.value;
  });
  await api('cfg_save', {body: {section: 'params', data}});
  toast('Paramètres enregistrés');
}

// ---------------- NAV ----------------
document.addEventListener('click', e => {
  const nav = e.target.closest('[data-nav]');
  if (!nav) return;
  e.preventDefault();
  const v = nav.dataset.nav;
  if (v === 'home') viewHome();
  else if (v === 'presets') viewPresets();
  else if (v === 'keys') viewKeys();
  else if (v === 'admin') viewAdmin();
});

(async () => {
  try {
    S.cfg = (await api('cfg_get')).config;
    S.keys = await api('get_keys');
    viewHome();
  } catch(e) { $('#app').innerHTML = '<div class="card" style="color:var(--err)">' + esc(e.message) + '</div>'; }
})();
</script>
</body>
</html>
