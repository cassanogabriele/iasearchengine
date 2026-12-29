<?php
require_once 'config.php';
require 'vendor/autoload.php';

use Dompdf\Dompdf;

// Récupère les fiches des recherches de la base de données
function recupererHistorique($limite = null) {
    global $pdo;
    $sql = "SELECT r.*, GROUP_CONCAT(t.nom SEPARATOR ',') as liste_tags 
            FROM recherches r
            LEFT JOIN recherche_tags rt ON r.id = rt.recherche_id
            LEFT JOIN tags t ON rt.tag_id = t.id
            WHERE r.archive = 0 
            GROUP BY r.id
            ORDER BY r.favoris DESC, r.date_creation DESC";
    
    if ($limite !== null) {
        $sql .= " LIMIT " . (int)$limite;
    }
    
    $query = $pdo->query($sql);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

// Vérification du cache
function verifierCache($nom_produit, $caract) {
    global $pdo;
    $stmt = $pdo->prepare("
        SELECT description_ia FROM recherches 
        WHERE LOWER(nom_produit) = LOWER(?) 
        AND LOWER(caract_cle) = LOWER(?) 
        AND date_creation > NOW() - INTERVAL 30 MINUTE 
        LIMIT 1
    ");
    $stmt->execute([$nom_produit, $caract]);
    $resultat = $stmt->fetch();
    
    return $resultat ? $resultat['description_ia'] : null;
}

 // Sauvegarde de la nouvelle recherche en BDD avec les nouveaux champs
function sauvegarderRecherche($nom, $caract, $description, $resume, $fiabilite, $incertitude, $exec_time, $tokens, $mots, $tonalite, $modele = null) {
    global $pdo;

    if ($modele === null || trim((string)$modele) === '') {
        $modele = defined('AI_MODEL') ? AI_MODEL : 'llama3.2:1b';
    }

    $sql = "INSERT INTO recherches
            (nom_produit, caract_cle, description_ia, resume, date_creation, archive, fiabilite, incertitude, execution_time, token_count, word_count, tonalite, modele)
            VALUES (?, ?, ?, ?, NOW(), 0, ?, ?, ?, ?, ?, ?, ?)";  

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        $nom,  
        $caract, 
        $description,  
        $resume,      
        $fiabilite,    
        $incertitude,  
        $exec_time,    
        $tokens,      
        $mots,
        $tonalite,
        $modele
    ]);

    $recherche_id = $pdo->lastInsertId();

    $texte_complet = $nom . " " . $description . " " . $resume;

    extraireEtSauvegarderTags($pdo, $recherche_id, $texte_complet);  

    return $recherche_id;
}

function extraireEtSauvegarderTags($pdo, $recherche_id, $texte) {
    try {
        $stmt = $pdo->query("SELECT id, nom FROM tags");
        $tags_disponibles = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $trouves = [];

        foreach ($tags_disponibles as $tag_id => $nom_tag) {
            // On vérifie si le tag est dans le texte
            if (stripos($texte, $nom_tag) !== false) {
                $pdo->prepare("INSERT IGNORE INTO recherche_tags (recherche_id, tag_id) VALUES (?, ?)")
                    ->execute([$recherche_id, $tag_id]);
                $trouves[] = $nom_tag;
            }
        }
        
        // DEBUG : On renvoie les tags trouvés pour voir si ça marche
        // Si tu vois 'tags_trouves' vide dans ta réponse réseau, c'est que le texte ne contient aucun tag.
        error_log("ID: $recherche_id | Texte analysé: " . substr($texte, 0, 50) . "... | Tags trouvés: " . implode(',', $trouves));
        
    } catch (Exception $e) {
        error_log("Erreur tags: " . $e->getMessage());
    }
}

// Supprime une fiche de recherche par son ID
function supprimerFiche($id) {
    global $pdo;
    $stmt = $pdo->prepare("DELETE FROM recherches WHERE id = ?");
    return $stmt->execute([$id]);
}

// Vider toute la table
function viderTout() {
    global $pdo;
    return $pdo->exec("TRUNCATE TABLE recherches");
}

// Récupérer les recherches archivées
function recupererArchives() {
    global $pdo; 
    try {
        $stmt = $pdo->query("SELECT * FROM recherches WHERE archive = 1 ORDER BY date_creation DESC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

// Désarchiver une recherche 
function desarchiverRecherche($id) {
    global $pdo;
    try {
        $stmt = $pdo->prepare("UPDATE recherches SET archive = 0 WHERE id = ?");
        return $stmt->execute([$id]);
    } catch (Exception $e) {
        return false;
    }
}

function getStatistiquesPerformance() {
    global $pdo;
    // On récupère les données pour le graphique
    $stmt = $pdo->query("SELECT 
            DATE(date_creation) as jour, 
            AVG(execution_time) as avg_time, 
            AVG(token_count) as avg_tokens 
            FROM recherches 
            GROUP BY DATE(date_creation) 
            ORDER BY jour ASC LIMIT 30");
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function genererPDF($id) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT * FROM fiches_produits WHERE id = ?");
    $stmt->execute([$id]);
    $fiche = $stmt->fetch();

    $html = "<h1>Fiche : {$fiche['nom_produit']}</h1>
             <p><strong>Résumé:</strong> {$fiche['resume']}</p>
             <p><strong>Description:</strong> {$fiche['description_ia']}</p>
             <hr><small>Généré le: {$fiche['date_creation']} | Tokens: {$fiche['token_count']}</small>";

    $dompdf = new Dompdf();
    $dompdf->loadHtml($html);
    $dompdf->render();
    $dompdf->stream("analyse_{$fiche['nom_produit']}.pdf");
}

// Récupèrer tous les tags uniques pour les fitres de recherche
function recupererTousLesTags() {
    global $pdo;
    try {
        // On récupère uniquement les noms des tags, triés par ordre alphabétique
        $stmt = $pdo->query("SELECT DISTINCT nom FROM tags ORDER BY nom ASC");
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        error_log("Erreur lors de la récupération des tags: " . $e->getMessage());
        return [];
    }
}

/* ============================================================
 *  Optimisations vitesse IA : troncature contexte + cache rapide
 * ============================================================ */

/** Tronque une chaîne proprement (fin par …). */
function ia_truncate($text, $maxChars) {
    $text = (string)$text;
    $maxChars = (int)$maxChars;
    if ($maxChars <= 0 || mb_strlen($text) <= $maxChars) return $text;
    return mb_substr($text, 0, $maxChars - 1) . '…';
}

/**
 * Extrait au plus $maxExcerpts extraits (~$maxChars chacun) les plus pertinents
 * par rapport à $query (top 3-4 extraits, ~600-800 caractères chacun).
 */
function ia_excerpts($text, $query = '', $maxExcerpts = 4, $maxChars = 800) {
    $text = trim((string)$text);
    if ($text === '') return [];
    // Découpe en paragraphes (blocs séparés par une ligne vide)
    $chunks = preg_split('/\n\s*\n/u', $text, -1, PREG_SPLIT_NO_EMPTY);
    if (count($chunks) <= $maxExcerpts) {
        return array_map(fn($c) => ia_truncate(trim($c), $maxChars), array_slice($chunks, 0, $maxExcerpts));
    }
    // Score de pertinence : recouvrement de mots-clés avec la requête
    $qWords = [];
    foreach (preg_split('/\s+/u', mb_strtolower((string)$query), -1, PREG_SPLIT_NO_EMPTY) as $w) {
        if (mb_strlen($w) >= 3) $qWords[] = $w;
    }
    $scored = [];
    foreach ($chunks as $i => $chunk) {
        $low = mb_strtolower($chunk);
        $score = 0;
        foreach ($qWords as $w) { if (mb_strpos($low, $w) !== false) $score++; }
        $scored[] = ['i' => $i, 'score' => $score, 'chunk' => trim($chunk)];
    }
    usort($scored, fn($a, $b) => $b['score'] <=> $a['score'] ?: $a['i'] <=> $b['i']);
    $top = array_slice($scored, 0, $maxExcerpts);
    usort($top, fn($a, $b) => $a['i'] <=> $b['i']); // restaure l'ordre original
    return array_map(fn($t) => ia_truncate($t['chunk'], $maxChars), $top);
}

/** Répertoire du cache rapide. */
function ia_cache_dir() {
    $d = __DIR__ . '/cache';
    if (!is_dir($d)) { @mkdir($d, 0777, true); }
    return $d;
}

/** Clé de cache pour une requête identique (normalisée), modèle inclus. */
function ia_cache_key($nom, $caract, $modele = '') {
    $norm = mb_strtolower(trim((string)$nom)) . "\x00" . mb_strtolower(trim((string)$caract))
        . "\x00" . mb_strtolower(trim((string)$modele));
    return md5($norm);
}

/* ============================================================
 *  Routage explicite des modèles Ollama (léger / complexe)
 * ============================================================ */

/**
 * Choisit le modèle Ollama adapté à la tâche.
 *
 * - Choix manuel explicite toujours prioritaire (options['modele'], options['model']
 *   ou $choixManuel).
 * - Retourne le modèle léger (llama3.2:1b) pour les demandes courtes/factuelles.
 * - Retourne le modèle complexe (qwen2.5:7b) pour les synthèses longues,
 *   extractions lourdes ou tâches de code.
 *
 * @param string      $prompt      Prompt envoyé au modèle.
 * @param array       $options     Options (modele/model, tache/task, num_predict, num_ctx...).
 * @param string|null $choixManuel Choix explicite éventuel.
 * @return array{modele:string,tache:string,raison:string}
 */
function ia_router_modele($prompt, array $options = [], $choixManuel = null) {
    $leger = defined('AI_MODEL_LEGER') ? AI_MODEL_LEGER : (defined('AI_MODEL') ? AI_MODEL : 'llama3.2:1b');
    $complexe = defined('AI_MODEL_COMPLEXE') ? AI_MODEL_COMPLEXE : 'qwen2.5:7b';

    // 1. Choix manuel explicite : jamais écrasé par la détection automatique.
    $manuel = $choixManuel ?? ($options['modele'] ?? $options['model'] ?? null);
    if (is_string($manuel)) {
        $manuel = trim($manuel);
        if ($manuel !== '' && preg_match('/^[a-zA-Z0-9._:\/-]{1,100}$/', $manuel)) {
            return ['modele' => $manuel, 'tache' => 'manuel', 'raison' => 'Choix manuel explicite'];
        }
    }

    $prompt = trim((string)$prompt);
    $low = mb_strtolower($prompt);
    $longueur = mb_strlen($prompt);

    // 2. Indices explicites fournis dans les options.
    $tacheOpt = mb_strtolower(trim((string)($options['tache'] ?? $options['task'] ?? $options['type_tache'] ?? $options['complexite'] ?? '')));
    if ($tacheOpt !== '') {
        if (preg_match('/\b(code|codage|extraction|extraire|synthese|synth[eè]se|long|longue|complexe|complex|rapport|audit|comparaison|analyse)\b/u', $tacheOpt)) {
            return ['modele' => $complexe, 'tache' => 'complexe', 'raison' => 'Type de tâche explicite dans les options'];
        }
        if (preg_match('/\b(court|courte|simple|factuel|factuelle|actuel|actuelle|rapide|bref)\b/u', $tacheOpt)) {
            return ['modele' => $leger, 'tache' => 'simple', 'raison' => 'Type de tâche explicite dans les options'];
        }
    }

    $numPredict = (int)($options['num_predict'] ?? 0);
    $numCtx = (int)($options['num_ctx'] ?? 0);
    if ($numPredict >= 700 || $numCtx >= 4096) {
        return ['modele' => $complexe, 'tache' => 'complexe', 'raison' => 'Budget de génération/contexte élevé'];
    }

    // 3. Détection à partir du prompt.
    $scoreComplexe = 0;

    if ($longueur > 1200) {
        $scoreComplexe += 3;
    } elseif ($longueur > 600) {
        $scoreComplexe += 2;
    } elseif ($longueur > 320) {
        $scoreComplexe += 1;
    }

    $indicesComplexes = [
        'synth[eè]se', 'extraction', 'extraire', 'comparaison', 'comparer',
        'analyse approfondie', 'rapport', 'audit', 'code', 'coder', 'programme',
        'script', 'fonction', 'html', 'css', 'javascript', 'php', 'python', 'sql',
        'json', 'tableau', 'refactor', 'corrige', 'd[ée]bogue', 'algorithme',
        'impl[ée]mente', 'documentation', 'm[ée]moire', 'th[èe]se', 'article',
        'plan d[ée]taill[ée]', 'longue synth[eè]se', 'r[ée]dige.{0,20}(long|complet)',
        'approfondi'
    ];
    $motifsComplexes = 0;
    $motifFort = false;
    $motifsForts = [
        'synth[eè]se', 'extraction', 'extraire', 'comparaison', 'comparer', 'audit',
        'code', 'coder', 'programme', 'script', 'fonction', 'html', 'css', 'javascript',
        'php', 'python', 'sql', 'json', 'refactor', 'd[ée]bogue', 'algorithme',
        'impl[ée]mente', 'approfondi'
    ];
    foreach ($indicesComplexes as $motif) {
        if (preg_match('/(?<![\p{L}])' . $motif . '(?![\p{L}])/iu', $low)) {
            $motifsComplexes++;
            foreach ($motifsForts as $fort) {
                if (preg_match('/(?<![\p{L}])' . $fort . '(?![\p{L}])/iu', $low)) {
                    $motifFort = true;
                }
            }
        }
    }
    if ($motifFort) {
        $scoreComplexe += 2;
    } elseif ($motifsComplexes >= 2) {
        $scoreComplexe += 2;
    } elseif ($motifsComplexes === 1) {
        $scoreComplexe += 1;
    }

    // Requête courte et factuelle/actuelle : orientation modèle léger.
    $indicesLegers = '/\b(actuel|actuelle|aujourd\'hui|derni[eè]re|derni[eè]res|r[ée]cent|r[ée]cente|news|actualit[ée]|prix|m[ée]t[ée]o|date|combien|qui est|quand|o[uù])\b/iu';
    if ($longueur <= 320 && preg_match($indicesLegers, $low)) {
        $scoreComplexe -= 2;
    }
    if ($longueur <= 220 && $motifsComplexes === 0) {
        $scoreComplexe -= 1;
    }

    if ($scoreComplexe >= 2) {
        return ['modele' => $complexe, 'tache' => 'complexe', 'raison' => 'Synthèse longue / extraction / code détecté'];
    }
    return ['modele' => $leger, 'tache' => 'simple', 'raison' => 'Requête courte ou factuelle'];
}

/** Lecture cache (TTL secondes). Renvoie null si absent/expiré/corrompu. */
function ia_cache_get($key, $ttl = 1800) {
    $file = ia_cache_dir() . '/' . preg_replace('/[^a-f0-9]/', '', $key) . '.json';
    if (!is_file($file)) return null;
    if ((time() - filemtime($file)) > (int)$ttl) { @unlink($file); return null; }
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') return null;
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/** Écriture cache (atomique). */
function ia_cache_set($key, $payload) {
    $dir = ia_cache_dir();
    $file = $dir . '/' . preg_replace('/[^a-f0-9]/', '', $key) . '.json';
    $tmp = $file . '.' . getmypid() . '.tmp';
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (@file_put_contents($tmp, $json, LOCK_EX) !== false) { @rename($tmp, $file); }
    return true;
}

/** Purge simple des entrées expirées du cache. */
function ia_cache_purge($ttl = 1800) {
    $dir = ia_cache_dir();
    foreach (glob($dir . '/*.json') ?: [] as $f) {
        if ((time() - filemtime($f)) > (int)$ttl) @unlink($f);
    }
}

/**
 * (1) Requêtes HTTP externes en PARALLÈLE via curl_multi.
 * Timeout court par source (4-6 s max par défaut, surchargeable par requête).
 * Une source lente/échouée ne bloque pas les autres ; renvoie toujours un tableau.
 *
 * @param array $requests liste : ['key'=>k, 'url'=>..., 'method'=>'GET'|'POST',
 *                        'body'=>..., 'headers'=>[...], 'timeout'=>int(secondes),
 *                        'connect_timeout'=>int(secondes)]
 * @param int   $timeout  timeout par source par défaut (secondes)
 * @return array key => ['ok'=>bool,'status'=>int,'body'=>string,'error'=>?string]
 */
function ia_curl_multi(array $requests, int $timeout = 5) {
    $mh = curl_multi_init();
    $handles = [];
    foreach (array_values($requests) as $i => $req) {
        $ch = curl_init($req['url'] ?? '');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, (int)($req['connect_timeout'] ?? min($timeout, 5)));
        curl_setopt($ch, CURLOPT_TIMEOUT, (int)($req['timeout'] ?? $timeout)); // 4-6 s max par source
        if (strtoupper($req['method'] ?? 'GET') === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if (isset($req['body'])) curl_setopt($ch, CURLOPT_POSTFIELDS, $req['body']);
        }
        if (!empty($req['headers'])) curl_setopt($ch, CURLOPT_HTTPHEADER, $req['headers']);
        $key = $req['key'] ?? (string)$i;
        $handles[] = ['key' => $key, 'ch' => $ch];
        curl_multi_add_handle($mh, $ch);
    }

    $running = null;
    do {
        curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1.0);
    } while ($running > 0);

    // Récupère les erreurs par handle (curl_multi ne remplit pas curl_errno seul)
    $failed = [];
    $queued = 0;
    while ($info = curl_multi_info_read($mh, $queued)) {
        if (isset($info['result']) && $info['result'] !== CURLE_OK && isset($info['handle'])) {
            $failed[spl_object_id($info['handle'])] = curl_strerror($info['result']);
        }
    }

    $results = [];
    foreach ($handles as $entry) {
        $ch = $entry['ch'];
        $body = curl_multi_getcontent($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $id = spl_object_id($ch);
        $error = $failed[$id] ?? (curl_error($ch) ?: null);
        $results[$entry['key']] = [
            'ok' => (!isset($failed[$id]) && $status >= 200 && $status < 400),
            'status' => $status,
            'body' => $body === false ? '' : $body,
            'error' => $error,
        ];
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $results;
}
?>