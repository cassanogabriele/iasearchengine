#!/usr/bin/env php
<?php
/**
 * CLI de veille planifiée IA Search Engine.
 * Lecture des sources configurées -> déduplication -> synthèse Ollama citée [n]
 * -> rapport Markdown + PDF horodaté (via exporter.php).
 *
 * Exemples :
 *   php cli/veille.php --list-sources
 *   php cli/veille.php --add-source="https://exemple.tld/flux.xml" --name="Mon flux" --type=rss
 *   php cli/veille.php
 *   php cli/veille.php --model=qwen2.5:7b --max-items=10
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI uniquement.\n");
}

$usage = <<<TXT
Usage : php cli/veille.php [options]

Options :
  --list-sources            Liste les sources surveillées
  --add-source=URL          Ajoute (ou réactive) une source URL/RSS
  --name=NOM                Nom de la source (avec --add-source)
  --type=auto|rss|atom|page Type de source (défaut : auto)
  --source-id=ID            Limite le run à une source
  --max-items=N             Éléments max par source (défaut : 20)
  --model=MODELE            Force le modèle Ollama (sinon routage existant)
  --dry-run                 Affiche le schéma et les sources sans collecter
  --help                    Affiche cette aide

TXT;

$options = getopt('', [
    'help',
    'list-sources',
    'add-source:',
    'name:',
    'type:',
    'source-id:',
    'max-items:',
    'model:',
    'dry-run',
]) ?: [];

if (isset($options['help'])) {
    echo $usage;
    exit(0);
}

$projectRoot = dirname(__DIR__);
chdir($projectRoot);

require_once $projectRoot . '/config.php';
require_once $projectRoot . '/fonctions.php';
require_once $projectRoot . '/exporter.php';
require_once $projectRoot . '/veille/veille.php';

/** @var PDO $pdo */
try {
    veille_ensure_schema($pdo);
} catch (Throwable $e) {
    fwrite(STDERR, "Erreur schéma veille : " . $e->getMessage() . "\n");
    exit(1);
}

$type = strtolower(trim((string)($options['type'] ?? 'auto')));
if (!in_array($type, ['auto', 'rss', 'atom', 'page'], true)) {
    fwrite(STDERR, "Type invalide (auto|rss|atom|page).\n");
    exit(1);
}

if (isset($options['add-source'])) {
    $url = trim((string)$options['add-source']);
    if (!veille_url_valide($url)) {
        fwrite(STDERR, "URL http(s) invalide.\n");
        exit(1);
    }
    $hash = hash('sha256', $url);
    $nom = trim((string)($options['name'] ?? ''));
    if ($nom === '') {
        $nom = (string)(parse_url($url, PHP_URL_HOST) ?: $url);
    }
    $stmt = $pdo->prepare('SELECT id FROM veille_sources WHERE url_hash = ?');
    $stmt->execute([$hash]);
    $existingId = $stmt->fetchColumn();
    if ($existingId !== false) {
        $pdo->prepare('UPDATE veille_sources SET nom = ?, type = ?, actif = 1, derniere_erreur = NULL WHERE id = ?')
            ->execute([$nom, $type, (int)$existingId]);
        echo "Source mise à jour : #" . (int)$existingId . " " . $url . "\n";
    } else {
        $pdo->prepare('INSERT INTO veille_sources (nom, url, url_hash, type, actif) VALUES (?, ?, ?, ?, 1)')
            ->execute([$nom, $url, $hash, $type]);
        echo "Source ajoutée : #" . (int)$pdo->lastInsertId() . " " . $url . "\n";
    }
    if (!isset($options['list-sources']) && !isset($options['dry-run'])) {
        exit(0);
    }
}

if (isset($options['list-sources'])) {
    $rows = $pdo->query('SELECT id, nom, url, type, actif, derniere_collecte, derniere_erreur FROM veille_sources ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        echo "Aucune source configurée. Utiliser --add-source=URL.\n";
        exit(0);
    }
    foreach ($rows as $row) {
        printf(
            "#%d [%s] %s (%s) actif=%d derniere_collecte=%s%s\n",
            (int)$row['id'],
            $row['type'],
            $row['nom'],
            $row['url'],
            (int)$row['actif'],
            $row['derniere_collecte'] ?? '-',
            !empty($row['derniere_erreur']) ? ' erreur=' . $row['derniere_erreur'] : ''
        );
    }
    exit(0);
}

if (isset($options['dry-run'])) {
    echo "Schéma veille prêt (idempotent).\n";
    $count = (int)$pdo->query('SELECT COUNT(*) FROM veille_sources WHERE actif = 1')->fetchColumn();
    echo "Sources actives : " . $count . "\n";
    exit(0);
}

$maxItems = max(1, min(50, (int)($options['max-items'] ?? VEILLE_MAX_ITEMS_PAR_SOURCE)));
$forcedModel = isset($options['model']) ? trim((string)$options['model']) : null;
if ($forcedModel === '') {
    $forcedModel = null;
}

$sqlSources = 'SELECT * FROM veille_sources WHERE actif = 1';
$params = [];
if (isset($options['source-id'])) {
    $sqlSources .= ' AND id = ?';
    $params[] = (int)$options['source-id'];
}
$sqlSources .= ' ORDER BY id ASC';
$stmt = $pdo->prepare($sqlSources);
$stmt->execute($params);
$sourcesAInterroger = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!$sourcesAInterroger) {
    fwrite(STDERR, "Aucune source active. Ajouter une source avec --add-source=URL --name=NOM --type=rss|page.\n");
    exit(1);
}

$pdo->prepare("INSERT INTO veille_runs (date_debut, statut) VALUES (NOW(), 'running')")->execute();
$runId = (int)$pdo->lastInsertId();
$modeleUtilise = null;

try {
    $nbCollectes = 0;
    $nbNouveaux = 0;
    $nbSourcesOk = 0;
    $erreurs = [];
    $itemsNouveaux = [];

    $insertItem = $pdo->prepare(
        'INSERT IGNORE INTO veille_items (run_id, source_id, empreinte, titre, url, extrait, date_source, date_collecte)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
    );

    foreach ($sourcesAInterroger as $source) {
        $sourceId = (int)$source['id'];
        $collecte = veille_collecter_source($source, $maxItems);
        if ($collecte['error'] !== null) {
            $erreurs[] = $source['nom'] . ' : ' . $collecte['error'];
            $pdo->prepare('UPDATE veille_sources SET derniere_collecte = NOW(), derniere_erreur = ? WHERE id = ?')
                ->execute([$collecte['error'], $sourceId]);
            continue;
        }
        $nbSourcesOk++;
        $majSource = 'UPDATE veille_sources SET derniere_collecte = NOW(), derniere_erreur = NULL';
        $majParams = [];
        if (strtolower((string)$source['type']) === 'auto' && $collecte['type_detecte'] !== '') {
            $majSource .= ', type = ?';
            $majParams[] = $collecte['type_detecte'];
        }
        $majSource .= ' WHERE id = ?';
        $majParams[] = $sourceId;
        $pdo->prepare($majSource)->execute($majParams);

        foreach ($collecte['items'] as $item) {
            $nbCollectes++;
            $empreinte = veille_empreinte($sourceId, $item['url'], $item['titre'], $item['extrait']);
            $insertItem->execute([
                $runId,
                $sourceId,
                $empreinte,
                $item['titre'],
                $item['url'],
                $item['extrait'],
                $item['date_source'],
            ]);
            if ($insertItem->rowCount() === 1) {
                $itemId = (int)$pdo->lastInsertId();
                $itemsNouveaux[] = [
                    'id' => $itemId,
                    'source_id' => $sourceId,
                    'titre' => $item['titre'],
                    'url' => $item['url'],
                    'extrait' => $item['extrait'],
                    'date_source' => $item['date_source'],
                    'date_collecte' => date('Y-m-d H:i:s'),
                ];
                $nbNouveaux++;
            }
        }
    }

    if ($nbSourcesOk === 0 && $erreurs) {
        $message = implode(' | ', $erreurs);
        $pdo->prepare("UPDATE veille_runs SET date_fin = NOW(), statut = 'error', nb_sources = ?, nb_items = ?, nb_nouveaux = 0, erreur = ? WHERE id = ?")
            ->execute([count($sourcesAInterroger), $nbCollectes, veille_tronquer($message, 2000), $runId]);
        fwrite(STDERR, "Échec de collecte : " . $message . "\n");
        exit(1);
    }

    $sourcesSynthese = array_slice($itemsNouveaux, 0, 15);
    $sourcesExport = [];
    foreach ($sourcesSynthese as $item) {
        $sourcesExport[] = [
            'titre' => $item['titre'],
            'url' => $item['url'],
            'extrait' => $item['extrait'],
            'date' => $item['date_source'] ?? $item['date_collecte'],
        ];
    }

    if ($sourcesSynthese) {
        $prompt = veille_construire_prompt($sourcesSynthese);
        $optionsIA = ['num_predict' => 700, 'temperature' => 0.2, 'num_ctx' => 4096];
        $routage = ia_router_modele($prompt, $optionsIA, $forcedModel);
        $modeleUtilise = $routage['modele'];
        $timeoutOllama = $modeleUtilise === (defined('AI_MODEL_COMPLEXE') ? AI_MODEL_COMPLEXE : 'qwen2.5:7b') ? 180 : 120;
        $synthese = veille_appel_ollama($prompt, $modeleUtilise, $timeoutOllama);
        $statutRun = 'success';
    } else {
        $synthese = "Aucun nouvel élément collecté lors de ce run (sources déjà vues ou flux vides).";
        $statutRun = 'empty';
    }

    $titreSynthese = 'Veille ' . date('Y-m-d H:i');
    $pdo->prepare(
        'INSERT INTO veille_syntheses (run_id, titre, contenu_markdown, modele, date_creation)
         VALUES (?, ?, ?, ?, NOW())'
    )->execute([$runId, $titreSynthese, $synthese, $modeleUtilise]);
    $syntheseId = (int)$pdo->lastInsertId();

    $insertSource = $pdo->prepare(
        'INSERT INTO veille_synthese_sources (synthese_id, item_id, rang, titre, url, extrait, date_source)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($sourcesSynthese as $i => $item) {
        $insertSource->execute([
            $syntheseId,
            (int)$item['id'],
            $i + 1,
            $item['titre'],
            $item['url'],
            $item['extrait'],
            $item['date_source'],
        ]);
    }

    $rapports = veille_generer_rapports($projectRoot, $runId, $synthese, $sourcesExport, $modeleUtilise);
    $pdo->prepare('UPDATE veille_syntheses SET rapport_md = ?, rapport_pdf = ? WHERE id = ?')
        ->execute([$rapports['md'], $rapports['pdf'], $syntheseId]);
    $pdo->prepare(
        'UPDATE veille_runs
         SET date_fin = NOW(), statut = ?, modele = ?, nb_sources = ?, nb_items = ?, nb_nouveaux = ?,
             rapport_md = ?, rapport_pdf = ?, erreur = ?
         WHERE id = ?'
    )->execute([
        $statutRun,
        $modeleUtilise,
        count($sourcesAInterroger),
        $nbCollectes,
        $nbNouveaux,
        $rapports['md'],
        $rapports['pdf'],
        $erreurs ? veille_tronquer(implode(' | ', $erreurs), 2000) : null,
        $runId,
    ]);

    echo "Run #" . $runId . " : " . $statutRun
        . " | sources=" . count($sourcesAInterroger)
        . " | items=" . $nbCollectes
        . " | nouveaux=" . $nbNouveaux
        . " | modele=" . ($modeleUtilise ?? '-') . "\n";
    echo "Synthese #" . $syntheseId . " liee a " . count($sourcesExport) . " source(s).\n";
    echo "Markdown : " . $rapports['md'] . "\n";
    echo "PDF : " . $rapports['pdf'] . "\n";
    if ($erreurs) {
        echo "Erreurs partielles : " . implode(' | ', $erreurs) . "\n";
    }
    exit(0);
} catch (Throwable $e) {
    $pdo->prepare("UPDATE veille_runs SET date_fin = NOW(), statut = 'error', erreur = ? WHERE id = ?")
        ->execute([veille_tronquer($e->getMessage(), 2000), $runId]);
    fwrite(STDERR, "Erreur veille : " . $e->getMessage() . "\n");
    exit(1);
}
