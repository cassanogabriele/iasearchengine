<?php
header('Content-Type: application/json');
require 'config.php';
require_once 'fonctions.php'; 

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $input = json_decode(file_get_contents('php://input'), true);
    
    // Correction : On extrait les infos proprement, qu'il s'agisse d'un objet ou d'une chaîne
    $n1 = is_array($input['item1']) ? ($input['item1']['nom'] ?? 'Inconnu') : $input['item1'];
    $r1 = is_array($input['item1']) ? ($input['item1']['resume'] ?? 'Pas de résumé') : 'Pas de résumé';
    
    $n2 = is_array($input['item2']) ? ($input['item2']['nom'] ?? 'Inconnu') : $input['item2'];
    $r2 = is_array($input['item2']) ? ($input['item2']['resume'] ?? 'Pas de résumé') : 'Pas de résumé';

    // (2) Contexte tronqué (~600-800 caractères par élément)
    $n1 = ia_truncate($n1, 200); $n2 = ia_truncate($n2, 200);
    $r1 = ia_truncate($r1, 800); $r2 = ia_truncate($r2, 800);

    $prompt = "Tu es un expert. Compare {$n1} et {$n2}. 
    Données : 
    - {$n1}: {$r1}
    - {$n2}: {$r2}
    
    Réponds EXCLUSIVEMENT en code HTML brut. N'utilise aucun markdown.
    Structure le résultat avec :
    <h3>Analyse : {$n1} vs {$n2}</h3>
    <h4>Points communs</h4><ul><li>[Liste]</li></ul>
    <h4>Différences</h4><ul><li>[Liste]</li></ul>
    <h4>Tableau synthétique</h4>
    <table border='1' style='width:100%; border-collapse:collapse;'>
      <tr><th>Critère</th><th>{$n1}</th><th>{$n2}</th></tr>
      <tr><td>Genre</td><td>Info</td><td>Info</td></tr>
    </table>";

    // (3) Optimisation Ollama + routage explicite
    $optionsIA = ["num_predict" => 350, "temperature" => 0.2, "num_ctx" => 2048];
    $choixManuel = is_array($input) ? ($input['modele'] ?? $input['model'] ?? null) : null;
    $routage = ia_router_modele($prompt, $optionsIA, is_string($choixManuel) ? $choixManuel : null);
    $modele = $routage['modele'];
    $data = ["model" => $modele, "prompt" => $prompt, "stream" => false,
             "keep_alive" => "15m",
             "options" => $optionsIA];
    
    $ch = curl_init(API_URL);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 120);
    
    $response = curl_exec($ch);
    
    if (curl_errno($ch)) {
        echo json_encode(['status' => 'error', 'message' => curl_error($ch)]);
    } else {
        $result = json_decode($response, true);
        // On vérifie si 'response' existe avant d'envoyer
        $analyse = $result['response'] ?? 'Erreur : Aucune réponse reçue de l\'IA.';
        echo json_encode(['status' => 'success', 'analyse' => $analyse, 'modele' => $modele]);
    }
    curl_close($ch);
}
?>