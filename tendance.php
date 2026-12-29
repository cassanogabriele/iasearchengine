<?php
$start_time = microtime(true);

set_time_limit(240); 
header('Content-Type: application/json');

require 'config.php';
require_once 'fonctions.php';

try {
    // On récupère l'historique et on limite aux 20 dernières entrées pour éviter le timeout
    $recherches = recupererHistorique();
    if (is_array($recherches)) {
        $recherches = array_slice($recherches, 0, 20);
    }
    
    if (empty($recherches)) {
        echo json_encode([
            'status' => 'error', 
            'message' => 'Aucune recherche disponible pour générer un briefing.'
        ]);
        exit;
    }

    // On extrait les noms des produits
    $sujets = array_column($recherches, 'nom_produit');
    $listeSujets = ia_truncate(implode(', ', array_unique($sujets)), 1500);

    // Un prompt direct et court adapté au modèle
    $prompt = "Fais un court rapport d'analyse professionnel (en français, format Markdown) sur les tendances qui se dégagent de ces recherches récentes : [$listeSujets].";

    // (3) Optimisation Ollama + routage explicite + (2) contexte tronqué
    $optionsIA = ["num_predict" => 350, "temperature" => 0.2, "num_ctx" => 2048];
    $choixManuel = $_POST['modele'] ?? $_POST['model'] ?? null;
    $routage = ia_router_modele($prompt, $optionsIA, is_string($choixManuel) ? $choixManuel : null);
    $modele = $routage['modele'];
    $data = [
        "model" => $modele, 
        "prompt" => $prompt, 
        "stream" => false,
        "keep_alive" => "15m",
        "options" => $optionsIA
    ];
    
    $ch = curl_init(API_URL);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 120);
    
    $response = curl_exec($ch);
    $curl_error = curl_error($ch);
    curl_close($ch);

    if ($curl_error) {
        echo json_encode(['status' => 'error', 'message' => 'Curl Error: ' . $curl_error]);
        exit;
    }

    $result = json_decode($response, true);
    $analyseTexte = trim($result['response'] ?? '');

    if (!empty($analyseTexte)) {
        echo json_encode([
            'status' => 'success', 
            'briefing' => $analyseTexte,
            'modele' => $modele
        ]);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'L\'IA n\'a rien renvoyé.']);
    }

} catch (Exception $e) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Erreur technique : ' . $e->getMessage()
    ]);
}

exit();