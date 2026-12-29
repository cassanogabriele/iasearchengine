<?php
header('Content-Type: application/json');
require_once 'config.php';
require_once 'fonctions.php';

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['id'])) {
    $id = (int)$_POST['id'];

    $stmt = $pdo->prepare("SELECT description_ia, nom_produit FROM recherches WHERE id = ?");
    $stmt->execute([$id]);
    $fiche = $stmt->fetch();

    if ($fiche) {
        // (2) Contexte tronqué : top 3-4 extraits max ~600-800 caractères
        $extraits = ia_excerpts($fiche['description_ia'], '', 4, 800);
        $contexte = implode("\n\n---\n\n", $extraits);
        $prompt = "Agis en tant qu'auditeur technique senior. Analyse ce texte sur '{$fiche['nom_produit']}' : \n\n$contexte\n\nFonde ton analyse en un court paragraphe (en français) pour pointer les limites, les manques ou les biais potentiels de cette génération.";

        // (3) Optimisation Ollama + routage explicite
        $optionsIA = ["num_predict" => 350, "temperature" => 0.2, "num_ctx" => 2048];
        $choixManuel = $_POST['modele'] ?? $_POST['model'] ?? null;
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
        curl_close($ch);

        $result = json_decode($response, true);
        echo json_encode(['status' => 'success', 'audit' => trim($result['response'] ?? 'Pas d\'audit disponible.'), 'modele' => $modele]);
        exit;
    }
}
echo json_encode(['status' => 'error', 'message' => 'Erreur technique.']);