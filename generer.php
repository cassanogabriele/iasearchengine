<?php
$start_time = microtime(true);

set_time_limit(240); 
header('Content-Type: application/json');

require 'config.php';
require_once 'fonctions.php';

// ============================================================
//  Optimisations vitesse :
//   - cache rapide (15-30 min) sur requêtes identiques
//   - contexte tronqué (nom + caractéristiques, extraits courts)
//   - Ollama : num_predict=350, temperature=0.2, num_ctx=2048, keep_alive=15m
//   - timeout de connexion court, une seule requête (pas de source lente)
// ============================================================
const IA_CACHE_TTL = 1800;      // 30 minutes
const IA_NUM_PREDICT = 350;     // jetons max générés
const IA_TEMPERATURE = 0.2;
const IA_NUM_CTX = 2048;
const IA_KEEP_ALIVE = '15m';
const IA_MAX_NOM = 200;         // tronque le sujet
const IA_MAX_CARACT = 800;      // ~800 caractères de contexte

if ($_SERVER["REQUEST_METHOD"] === "POST" && !empty($_POST['produit'])) {
    $nom = htmlspecialchars(trim((string)$_POST['produit']));
    $caract = htmlspecialchars(trim((string)($_POST['caract'] ?? '')));

    // (2) Limiter & tronquer le contexte envoyé au LLM
    $nom = ia_truncate($nom, IA_MAX_NOM);
    $caract = ia_truncate($caract, IA_MAX_CARACT);

    // Un prompt textuel simple et direct
    $prompt = "Fais une description détaillée, complète et professionnelle sur : $nom. $caract";

    // Options de génération (surchargeables via le formulaire pour guider le routage)
    $optionsIA = [
        "num_predict" => (int)($_POST['num_predict'] ?? IA_NUM_PREDICT),
        "temperature" => IA_TEMPERATURE,
        "num_ctx" => (int)($_POST['num_ctx'] ?? IA_NUM_CTX),
    ];
    if (!empty($_POST['tache'])) {
        $optionsIA['tache'] = (string)$_POST['tache'];
    }

    // Routage explicite : choix manuel prioritaire, sinon détection prompt/options
    $choixManuel = $_POST['modele'] ?? $_POST['model'] ?? null;
    $routage = ia_router_modele($prompt, $optionsIA, is_string($choixManuel) ? $choixManuel : null);
    $modele = $routage['modele'];

    // (4) Cache rapide : requête identique (même modèle) déjà vue il y a < TTL ?
    $cacheKey = ia_cache_key($nom, $caract, $modele);
    $cached = ia_cache_get($cacheKey, IA_CACHE_TTL);
    if ($cached !== null) {
        // Réponse immédiate, sans appel Ollama ni re-sauvegarde
        if (empty($cached['modele'])) {
            $cached['modele'] = $modele;
        }
        $cached['cached'] = true;
        echo json_encode($cached);
        exit();
    }

    // (3) Optimisation Ollama
    $data = [
        "model" => $modele,
        "prompt" => $prompt,
        "stream" => false,
        "keep_alive" => IA_KEEP_ALIVE,
        "options" => $optionsIA,
    ];
    
    $ch = curl_init(API_URL);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    // (1) Timeouts courts : pas de blocage long ; connexion 4-6 s max
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, ($modele === (defined('AI_MODEL_COMPLEXE') ? AI_MODEL_COMPLEXE : 'qwen2.5:7b')) ? 180 : 120);
    $response = curl_exec($ch);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($curl_error) {
        echo json_encode(['status' => 'error', 'message' => 'Curl Error: ' . $curl_error]);
        exit;
    }

    $result = json_decode($response, true);
    $description = trim($result['response'] ?? '');

    if (!empty($description)) {
        $resume = substr($description, 0, 150) . "..."; // Un mini résumé automatique
        $fiabilite = 90;
        $incertitude = "Aucune";
        
        $end_time = microtime(true);
        $execution_time = round(($end_time - $start_time) * 1000); 
        $token_count = round(str_word_count($description) * 1.3);
        $word_count = str_word_count($description);    

        if ($word_count > 150) {
            $complexite = "Technique / Avancé";
        } elseif ($word_count > 80) {
            $complexite = "Intermédiaire";
        } else {
            $complexite = "Standard";
        }

        $textLower = mb_strtolower($description);

        if (strpos($textLower, 'historique') !== false || strpos($textLower, 'depuis') !== false) {
            $tonalite = "Historique / Narratif";
        } elseif (strpos($textLower, 'analyse') !== false || strpos($textLower, 'système') !== false) {
            $tonalite = "Analytique / Neutre";
        } else {
            $tonalite = "Professionnel / Informatif";
        }
        
        if (strpos($caract, 'Optimisation') !== false) {
            $nom .= " (optimisé par IA)";
        }

        sauvegarderRecherche(
            $nom, 
            $caract, 
            $description, 
            $resume, 
            $fiabilite, 
            $incertitude, 
            $execution_time, 
            $token_count, 
            $word_count,
            $tonalite,
            $modele
        );

        $payload = [
            'status' => 'success', 
            'resume' => $resume, 
            'description' => $description, 
            'fiabilite' => $fiabilite, 
            'incertitude' => $incertitude,
            'execution_time' => $execution_time,
            'token_count' => $token_count,
            'word_count' => $word_count,
            'complexite' => $complexite,
            'tonalite' => $tonalite,
            'modele' => $modele,
            'tache' => $routage['tache'],
            'routage_raison' => $routage['raison']
        ];

        // (4) Stocke en cache 15-30 min pour les requêtes identiques
        ia_cache_set($cacheKey, $payload);

        $payload['cached'] = false;
        echo json_encode($payload);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'L\'IA n\'a rien renvoyé.']);
    }
    
    exit();
}
