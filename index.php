<?php 
ini_set('display_errors', 1);
error_reporting(E_ALL);


require_once 'fonctions.php'; 

// Les recherches actives
$recherches = recupererHistorique(); 
// Les recherches archivées
$archives = recupererArchives();
// Les tags pour la recherche
$tagsFiltres = recupererTousLesTags();

// Configuration de la pagination
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$parPage = 4; // ON CHANGE ICI : 4 éléments au lieu de 5
$totalRecherches = count($recherches);
$nombreDePages = ceil($totalRecherches / $parPage);
$offset = ($page - 1) * $parPage;

// On récupère uniquement la tranche pour la page actuelle
$recherchesPaginees = array_slice($recherches, $offset, $parPage);

// Noms uniques d'historique (autocomplétion + suggestions rapides + filtres)
$nomsUniques = array_values(array_unique(array_column($recherches, 'nom_produit')));

/**
 * Normalise les sources d'une fiche pour l'affichage et les exports.
 * Compatible avec un champ `sources_json` / `sources` (JSON ou tableau) ou
 * des champs plats `source_url`, `source_titre`, `source_extrait`.
 * Les anciennes entrées sans sources renvoient un tableau vide (fallback export).
 */
function normaliserSourcesFiche(array $fiche): array {
    $brut = $fiche['sources_json'] ?? $fiche['sources'] ?? null;
    $liste = [];
    if (is_array($brut)) {
        $liste = $brut;
    } elseif (is_string($brut) && trim($brut) !== '') {
        $decode = json_decode($brut, true);
        if (is_array($decode)) {
            $liste = $decode;
        }
    }
    if (empty($liste) && !empty($fiche['source_url'])) {
        $liste[] = [
            'url' => $fiche['source_url'],
            'titre' => $fiche['source_titre'] ?? '',
            'extrait' => $fiche['source_extrait'] ?? '',
        ];
    }
    $sources = [];
    foreach ($liste as $item) {
        if (!is_array($item)) {
            if (is_string($item) && trim($item) !== '') {
                $sources[] = ['url' => trim($item), 'titre' => '', 'extrait' => ''];
            }
            continue;
        }
        $url = trim((string)($item['url'] ?? $item['source_url'] ?? $item['lien'] ?? ''));
        $titre = trim((string)($item['titre'] ?? $item['title'] ?? $item['nom'] ?? ''));
        $extrait = trim((string)($item['extrait'] ?? $item['snippet'] ?? $item['excerpt'] ?? $item['content'] ?? ''));
        $date = trim((string)($item['date'] ?? $item['date_acces'] ?? $item['date_creation'] ?? ($fiche['date_creation'] ?? '')));
        $modele = trim((string)($item['modele'] ?? $item['model'] ?? (!empty($fiche['modele']) ? $fiche['modele'] : (defined('AI_MODEL') ? AI_MODEL : 'llama3.2:1b'))));
        if ($url === '' && $titre === '' && $extrait === '') {
            continue;
        }
        $sources[] = [
            'url' => $url,
            'titre' => $titre,
            'extrait' => $extrait,
            'date' => $date,
            'modele' => $modele,
        ];
    }
    return $sources;
}

if (isset($_GET['token'])) {
    $stmt = $pdo->prepare("SELECT contenu_html FROM analyses_partagees WHERE token = ?");
    $stmt->execute([$_GET['token']]);
    $analyse = $stmt->fetch();

    if ($analyse) {
        // Affichage de l'analyse dans le design du site
        echo '<!DOCTYPE html><html lang="fr"><head><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"></head><body class="bg-light p-5">';
        echo '<div class="container bg-white p-5 shadow rounded">' . $analyse['contenu_html'] . '</div>';
        echo '<div class="text-center mt-4"><a href="index.php" class="btn btn-primary">Nouvelle recherche</a></div>';
        echo '</body></html>';
        exit; 
    }
}
?>

<!DOCTYPE html>
    <html lang="fr" data-bs-theme="dark">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">

            <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
            <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
            <!-- Coloration syntaxique (blocs de code) -->
            <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/styles/atom-one-dark.min.css">
            <link rel="stylesheet" href="style.css">
            <title>IA Search Engine</title>
        </head>

        <body class="dark-mode">
            <div id="loader-overlay" role="status" aria-live="polite" aria-label="Chargement">
                <div class="loader-spinner" aria-hidden="true"></div>
                <h5 class="loader-message">L'IA génère votre réponse...</h5>
                <div class="loader-sub">Analyse en cours, merci de patienter</div>
                <div class="loader-timer" id="loaderTimer" aria-live="off"><i class="fa-solid fa-stopwatch" aria-hidden="true"></i> <span id="loaderTimerValue">0</span> ms</div>
            </div>


            <div class="app-container">
                <header class="app-header">
                    <h1 class="mb-1"><i class="fa-brands fa-searchengin"></i> IA Search Engine</h1>
                    <p class="app-subtitle">Recherche intelligente propulsée par IA &middot; résultats structurés, sources &amp; code</p>
                    <p class="app-subtitle" style="margin-top:.4rem;">
                        <kbd>Ctrl</kbd> + <kbd>K</kbd> ou <kbd>/</kbd> pour la recherche &middot; <kbd>Échap</kbd> pour quitter
                    </p>
                </header>

                <div class="alert alert-danger shadow-sm border-0 d-flex align-items-center" role="alert" style="border-left: 5px solid #ffc107;">
                    <i class="fa-solid fa-triangle-exclamation me-3" style="font-size: 1.5rem; color: #ffc107;"></i>
                    <div>
                        Ce site est un site de démonstration, ayant pour objectif de présenter mes compétences en intégration d'IA.
                    </div>
                </div>

                <div class="mb-4 w-100">
                    <div id="ollama-status-widget" class="d-flex align-items-center px-3 py-2 bg-dark rounded border border-secondary text-light w-100 shadow-sm" style="font-size: 0.9rem;">
                        <span id="ollama-indicator" class="spinner-border spinner-border-sm text-warning me-3 flex-shrink-0" role="status"></span>
                        <div class="d-flex flex-column w-100">
                            <div class="d-flex justify-content-between align-items-center">
                                <span id="ollama-status-text" class="fw-bold text-muted">Vérification d'Ollama...</span>
                            </div>
                            <small id="ollama-models" class="text-info mt-1" style="font-size: 0.8rem; display: none;"></small>
                        </div>
                    </div>
                </div>
                
                <div class="card search-card mb-4">
                    <form id="searchForm" class="row g-3" role="search">
                        <div class="col-12">
                            <label for="inputProduit" class="form-label visually-hidden">Que recherchez-vous ?</label>
                            <div class="search-input-wrap">
                                <i class="fa-solid fa-magnifying-glass search-icon" aria-hidden="true"></i>
                                <input type="text" name="produit" class="form-control search-input" placeholder="Que recherchez-vous ?" id="inputProduit" required autocomplete="off" aria-label="Recherche">
                                <span class="kbd-hint" aria-hidden="true"><kbd>Ctrl</kbd><kbd>K</kbd><span>ou</span><kbd>/</kbd></span>
                                <button type="submit" class="btn btn-primary search-submit fw-bold">
                                    <i class="fa-solid fa-magnifying-glass me-1" aria-hidden="true"></i> Rechercher
                                </button>
                                <div id="suggestionsBox" class="list-group shadow" role="listbox" aria-label="Suggestions"></div>
                            </div>
                        </div>

                        <div class="col-12 col-lg-6">
                            <label for="caractInput" class="form-label visually-hidden">Caractéristiques de recherche</label>
                            <input type="text" name="caract" id="caractInput" class="form-control" placeholder="Caractéristiques de recherche (optionnel)">
                        </div>

                        <div class="col-12 col-lg-3">
                            <label for="modeleSelect" class="form-label visually-hidden">Modèle Ollama</label>
                            <select name="modele" id="modeleSelect" class="form-select" title="Modèle Ollama (Auto = routage léger/complexe)">
                                <option value="">Auto (llama3.2:1b / qwen2.5:7b)</option>
                                <option value="<?php echo htmlspecialchars(defined('AI_MODEL_LEGER') ? AI_MODEL_LEGER : 'llama3.2:1b', ENT_QUOTES, 'UTF-8'); ?>">Léger : <?php echo htmlspecialchars(defined('AI_MODEL_LEGER') ? AI_MODEL_LEGER : 'llama3.2:1b', ENT_QUOTES, 'UTF-8'); ?></option>
                                <option value="<?php echo htmlspecialchars(defined('AI_MODEL_COMPLEXE') ? AI_MODEL_COMPLEXE : 'qwen2.5:7b', ENT_QUOTES, 'UTF-8'); ?>">Complexe : <?php echo htmlspecialchars(defined('AI_MODEL_COMPLEXE') ? AI_MODEL_COMPLEXE : 'qwen2.5:7b', ENT_QUOTES, 'UTF-8'); ?></option>
                            </select>
                        </div>

                        <div class="col-12 col-lg-3 d-flex gap-2">
                            <button type="button" class="btn btn-outline-secondary flex-fill" onclick="toggleDarkMode()" title="Basculer clair/sombre" aria-label="Basculer le thème">
                                <i class="fa-solid fa-circle-half-stroke" aria-hidden="true"></i>
                            </button>

                            <button type="button" class="btn btn-outline-info flex-fill" onclick="ideeDeRechercheIA()" title="Générer une idée de recherche par IA">
                                <i class="fa-solid fa-wand-magic-sparkles me-1" aria-hidden="true"></i> Idée IA
                            </button>
                        </div>
                    </form>

                    <!-- Suggestions rapides -->
                    <div class="quick-suggestions" id="quickSuggestions" aria-label="Suggestions rapides">
                        <span class="quick-suggestions-label"><i class="fa-solid fa-bolt" aria-hidden="true"></i> Suggestions rapides :</span>
                        <?php
                        $quick = !empty($nomsUniques) ? array_slice($nomsUniques, 0, 8) : [];
                        if (empty($quick)) {
                            $quick = ["Intelligence artificielle générative 2026", "Impact de l'IA sur le développement web", "Tendances cybersécurité et big data", "Automatisation des tâches par agents autonomes"];
                        }
                        foreach ($quick as $q): ?>
                            <button type="button" class="suggestion-chip" data-fill="<?php echo htmlspecialchars($q, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($q); ?></button>
                        <?php endforeach; ?>
                    </div>

                    <div class="mt-3" id="tagFilters">
                        <h6 class="text-muted mb-2" style="font-size: 0.8rem; text-transform: uppercase;">Filtrer par tags :</h6>

                        <button class="btn btn-sm btn-outline-secondary filter-btn m-1" data-tag="tous">Tous</button>

                        <?php
                        foreach ($tagsFiltres as $tag): ?>
                            <button class="btn btn-sm btn-primary filter-btn m-1" data-tag="<?php echo htmlspecialchars($tag); ?>">
                                <?php echo htmlspecialchars($tag); ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div id="ajax-status"></div>

                <!-- Bloc de réponse structuré -->
                <section id="answerBlock" class="answer-block hidden-section" aria-live="polite" aria-label="Réponse de l'IA">
                    <div class="answer-header">
                        <div class="answer-meta">
                            <span class="answer-status" id="answerStatus"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <span id="answerStatusText">Réponse générée</span></span>
                            <span class="answer-chip" id="answerTimeChip"><i class="fa-solid fa-bolt" aria-hidden="true"></i> <span id="answerTime">0</span> ms</span>
                            <span class="answer-chip" id="answerTokensChip"><i class="fa-solid fa-font" aria-hidden="true"></i> <span id="answerTokens">0</span> tokens</span>
                            <span class="answer-chip" id="answerWordsChip"><i class="fa-solid fa-pen-nib" aria-hidden="true"></i> <span id="answerWords">0</span> mots</span>
                            <span class="answer-chip" id="answerReliabilityChip" title="Fiabilité"><i class="fa-solid fa-gauge-high" aria-hidden="true"></i> <span id="answerReliability">—</span></span>
                            <span class="answer-chip" id="answerModeleChip" title="Modèle utilisé"><i class="fa-solid fa-microchip" aria-hidden="true"></i> <span id="answerModele">—</span></span>
                        </div>
                        <div class="answer-actions">
                            <button type="button" class="btn btn-sm btn-outline-light" id="answerCopyBtn"><i class="fa-solid fa-copy me-1" aria-hidden="true"></i> Copier</button>
                        </div>
                    </div>
                    <h2 class="answer-title" id="answerTitle"></h2>
                    <div id="answerContent" class="answer-content md-render"></div>
                </section>

                <div class="mb-4">
                    <div class="input-group shadow-sm rounded border border-secondary" style="background: #1e1e24;">
                        <span class="input-group-text bg-dark text-light border-0"><i class="fa-solid fa-filter text-info"></i></span>
                        <input type="text" id="filterInput" class="form-control bg-dark text-light border-0" placeholder="Filtrer l'historique instantanément (Nom, contenu...)..." style="box-shadow: none;">
                    </div>
                </div>

                <button id="btn-temps-recherche" style="display:none; position:fixed; bottom:20px; right:20px; z-index:9999;" class="btn btn-dark shadow">
                    Temps de génération : <span id="valeur-temps">0</span> ms
                </button>

                <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
                    <h3 id="view-title">Dernières recherches</h3>

                    <div class="d-flex flex-nowrap align-items-center gap-2 overflow-x-auto pb-2">      
                        <a href="statistiques.php" class="btn btn-info text-white text-nowrap">
                            <i class="fa-solid fa-chart-line"></i> Statistiques
                        </a>

                        <button type="button" class="btn btn-danger rounded-pill px-3 shadow-sm text-white text-nowrap" onclick="exporterHistoriquePDF()">
                            <i class="fa-solid fa-file-pdf me-1"></i> Exporter PDF
                        </button>

                        <button type="button" class="btn btn-outline-light rounded-pill px-3 shadow-sm text-white text-nowrap" onclick="exporterHistoriqueMarkdown()">
                            <i class="fa-solid fa-file-code me-1"></i> Exporter Markdown
                        </button>

                        <button class="btn btn-secondary rounded-pill px-3 shadow-sm text-white text-nowrap" onclick="lancerBriefingIA()">
                            <i class="fa-solid fa-chart-pie me-1"></i> Briefing IA
                        </button>

                        <button class="btn btn-warning rounded-pill px-3 shadow-sm text-white text-nowrap" onclick="lancerComparaisonIA()">
                            <i class="fa-solid fa-code-compare me-1"></i> Comparer 
                        </button>

                        <button id="toggle-archives" class="btn btn-success rounded-pill px-3 shadow-sm text-nowrap">
                            <i class="fa-solid fa-eye me-1"></i> Archivées
                        </button>
                        
                        <button id="toggle-view" class="btn btn-dark rounded-pill px-3 shadow-sm text-nowrap">
                            <i class="fa-solid fa-table-list me-1"></i> Exploration
                        </button>

                        <button type="button" class="btn btn-primary rounded-pill px-3 shadow-sm text-nowrap" onclick="declencherModeZen()">
                            <i class="fa-solid fa-moon"></i> Zen
                        </button>
                    </div>
                </div>

                <div class="mb-3">
                    <input type="text" id="filtreHistorique" class="form-control" placeholder="Filtrer l'historique affiché">
                </div>

                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h4 class="mb-0">Historique des recherches</h4>
                    
                    <span id="result-count" class="badge bg-secondary">
                        <?php echo count($recherches); ?> résultats au total
                    </span>
                </div>

                <div id="section-apercu" class="row g-3">
                    <?php 
                    foreach ($recherchesPaginees as $fiche): 
                        $dateFr = date('d/m/Y H:i', strtotime($fiche['date_creation']));

                        $isFavori = (isset($fiche['favoris']) && (int)$fiche['favoris'] === 1);
                        $classeEtoile = $isFavori ? 'fa-solid text-warning' : 'fa-regular text-muted';
                        $sourcesFiche = normaliserSourcesFiche($fiche);
                        $sourcesJson = htmlspecialchars(json_encode($sourcesFiche, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8');
                        $modeleFiche = !empty($fiche['modele']) ? $fiche['modele'] : (defined('AI_MODEL') ? AI_MODEL : 'llama3.2:1b');
                    ?>

                       <div class="col-12 col-md-6 col-xl-4 result-col">
                            <div class="preview-item result-card p-3 rounded-3">
                                <div class="result-card-content">                                
                                    <input type="checkbox" 
                                        class="select-fiche" 
                                        value="<?php echo htmlspecialchars($fiche['id'], ENT_QUOTES, 'UTF-8'); ?>" 
                                        data-nom="<?php echo htmlspecialchars($fiche['nom_produit'], ENT_QUOTES, 'UTF-8'); ?>" 
                                        data-resume="<?php echo htmlspecialchars($fiche['resume'], ENT_QUOTES, 'UTF-8'); ?>">

                                    <h5 class="result-title mb-1"><a href="#" class="result-title-link" data-preview-link aria-label="Voir le résultat"><i class="fa-solid fa-circle-check puce-success me-2"></i><?php echo htmlspecialchars($fiche['nom_produit']); ?></a></h5>
                                    <p class="result-excerpt"><?php echo htmlspecialchars(mb_strimwidth((string)($fiche['resume'] ?? ''), 0, 200, '…')); ?></p>
                                    
                                    <div class="mt-2 d-flex flex-wrap gap-2 align-items-center">
                                        <span class="badge bg-info text-light shadow-sm" style="font-size: 0.65rem; letter-spacing: 1px;">IA ENGINE</span>
                                        <span class="badge bg-dark border border-info text-info shadow-sm" title="Modèle utilisé"><i class="fa-solid fa-microchip me-1"></i><?php echo htmlspecialchars($modeleFiche, ENT_QUOTES, 'UTF-8'); ?></span>
                                        
                                        <span class="badge text-bg-success"><i class="fa-regular fa-clock me-1"></i> <?php echo $dateFr; ?></span>

                                        <?php 
                                        $tags = !empty($fiche['liste_tags']) ? explode(',', $fiche['liste_tags']) : [];
                                        $caracts = !empty($fiche['caracteristiques']) ? explode(',', $fiche['caracteristiques']) : [];
                                        
                                        foreach ($tags as $tag): ?>
                                            <span class="badge bg-warning"><i class="fa-solid fa-tag"></i> <?php echo htmlspecialchars(trim($tag)); ?></span>
                                        <?php endforeach; 
                                        
                                        foreach ($caracts as $c): ?>
                                            <span class="badge bg-secondary"><?php echo htmlspecialchars(trim($c)); ?></span>
                                        <?php endforeach; ?>

                                        <span class="score-badge badge <?php echo ($fiche['fiabilite'] > 70) ? 'bg-primary' : 'bg-warning'; ?> shadow-sm">
                                            <i class="fa-solid fa-gauge-high"></i> Fiabilité : <?php echo $fiche['fiabilite']; ?>%
                                        </span>

                                        <!-- Temps de génération -->
                                        <span class="badge bg-dark shadow-sm">
                                            <i class="fa-solid fa-bolt"></i> 
                                            <?php 
                                                $ms = $fiche['execution_time'] ?? 0;
                                                if ($ms >= 60000) {
                                                    // Conversion en minutes avec 1 décimale
                                                    echo round($ms / 60000, 1) . ' min';
                                                } elseif ($ms >= 1000) {
                                                    // Conversion en secondes
                                                    echo round($ms / 1000, 1) . ' s';
                                                } else {
                                                    // Affichage normal en ms
                                                    echo $ms . ' ms';
                                                }
                                            ?>
                                        </span>
                                                                                
                                        <button class="btn btn-sm btn-link text-decoration-none p-0" data-bs-toggle="tooltip" title="<?php echo htmlspecialchars($fiche['incertitude']); ?>">
                                            <i class="fa-solid fa-circle-question text-muted"></i>
                                        </button>
                                    </div>
                                </div>

                                <div class="result-card-actions d-flex flex-wrap align-items-center gap-2">
                                    <button class="btn btn-outline-danger" onclick="confirmSuppr('supprimer.php?id=<?php echo $fiche['id']; ?>')">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>

                                    <button class="btn btn-outline-warning" onclick="ouvrirModaleArchive(<?php echo $fiche['id']; ?>, this)">
                                        <i class="fa-solid fa-box-archive"></i>
                                    </button>

                                    <button class="btn btn-outline-primary btn-voir-resultat" 
                                            data-id="<?php echo $fiche['id']; ?>"
                                            data-nom="<?php echo htmlspecialchars($fiche['nom_produit'], ENT_QUOTES, 'UTF-8'); ?>"
                                            data-description="<?php echo htmlspecialchars($fiche['description_ia'], ENT_QUOTES, 'UTF-8'); ?>"
                                            data-resume="<?php echo htmlspecialchars($fiche['resume'], ENT_QUOTES, 'UTF-8'); ?>"
                                            data-time="<?php echo htmlspecialchars($fiche['execution_time'] ?? '0', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-tokens="<?php echo htmlspecialchars($fiche['token_count'] ?? '0', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-words="<?php echo htmlspecialchars($fiche['word_count'] ?? '0', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-tonalite="<?php echo htmlspecialchars(!empty($fiche['tonalite']) ? $fiche['tonalite'] : 'Non définie', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-sources="<?php echo $sourcesJson; ?>"
                                            data-date="<?php echo htmlspecialchars($fiche['date_creation'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            data-modele="<?php echo htmlspecialchars($modeleFiche, ENT_QUOTES, 'UTF-8'); ?>">
                                        <i class="fa-solid fa-eye me-1"></i> Voir le résultat
                                    </button>

                                    <button class="btn btn-outline-info btn-sm" onclick="relancerRecherche('<?php echo htmlspecialchars($fiche['nom_produit'], ENT_QUOTES, 'UTF-8'); ?>')" title="Rejouer cette recherche">
                                       <i class="fa-solid fa-rotate-right"></i>
                                    </button>

                                    <button type="button" class="btn btn-sm btn-link p-0 me-2 btn-favori" onclick="clicFavori(<?php echo $fiche['id']; ?>, this)" title="Épingler en favori" style="position: relative; z-index: 9999; cursor: pointer;">
                                        <i class="<?php echo $classeEtoile; ?> fa-lg fa-star"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php if ($nombreDePages > 1): ?>
                <nav aria-label="Page navigation" class="mt-4">
                    <ul class="pagination justify-content-center">
                        <li class="page-item <?php echo ($page <= 1) ? 'disabled' : ''; ?>">
                            <a class="page-link" href="?page=<?php echo $page - 1; ?>">Précédent</a>
                        </li>
                        <?php for($i = 1; $i <= $nombreDePages; $i++): ?>
                            <li class="page-item <?php echo ($i == $page) ? 'active' : ''; ?>">
                                <a class="page-link" href="?page=<?php echo $i; ?>"><?php echo $i; ?></a>
                            </li>
                        <?php endfor; ?>
                        <li class="page-item <?php echo ($page >= $nombreDePages) ? 'disabled' : ''; ?>">
                            <a class="page-link" href="?page=<?php echo $page + 1; ?>">Suivant</a>
                        </li>
                    </ul>
                </nav>
                <?php endif; ?>
                <div id="section-exploration" class="hidden-section mt-4">
                    <div class="table-responsive card border-0 shadow-sm p-3">
                        <table class="table table-hover align-middle">
                            <thead class="table-dark">
                                <tr>
                                    <th>Recherche</th>
                                    <th>Résultat</th>
                                    <th>Date de recherche</th>
                                    <th class="text-center">Action</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php foreach ($recherches as $donnees): ?>
                                    <tr>
                                        <td class="fw-bold" style="width: 15%;"><?php echo htmlspecialchars($donnees['nom_produit']); ?></td>

                                    <td class="description-cell py-3">
                                            <div class="md-render-direct mb-3">
                                                <?php echo htmlspecialchars($donnees['resume']); ?>
                                            </div>

                                            <div class="d-flex justify-content-end">
                                                <button class="btn btn-outline-primary btn-voir-resultat" 
                                                        data-nom="<?php echo htmlspecialchars($donnees['nom_produit'], ENT_QUOTES, 'UTF-8'); ?>"
                                                        data-description="<?php echo htmlspecialchars($donnees['description_ia'], ENT_QUOTES, 'UTF-8'); ?>"
                                                        data-date="<?php echo htmlspecialchars($donnees['date_creation'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                                        data-modele="<?php echo htmlspecialchars(!empty($donnees['modele']) ? $donnees['modele'] : (defined('AI_MODEL') ? AI_MODEL : 'llama3.2:1b'), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <i class="fa-solid fa-eye me-1"></i> Voir plus
                                                </button>
                                            </div>
                                        </td>

                                        <td style="width: 15%;">
                                            <span class="badge rounded-pill bg-success text-light border shadow-sm p-2">
                                                <i class="fa-regular fa-calendar-days me-1 text-light"></i> 
                                                <?php echo date('d/m/Y', strtotime($donnees['date_creation'])); ?> 
                                                <span class="text-light ms-1"><?php echo date('H:i', strtotime($donnees['date_creation'])); ?></span>
                                            </span>
                                        </td>

                                        <td class="text-center">
                                            <button class="btn btn-sm btn-outline-danger" onclick="confirmSuppr('supprimer.php?id=<?php echo $donnees['id']; ?>')">
                                                <i class="fa-solid fa-trash"></i>
                                            </button>
                                        </td>                                
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div id="section-archives" class="hidden-section mt-4">                
                    <?php if (empty($archives)): ?>
                        <div class="alert alert-info shadow-sm border-0 d-flex align-items-center mt-3" role="alert">
                            <i class="fa-solid fa-circle-info me-3" style="font-size: 1.5rem;"></i>
                            <div>Aucune recherche archivée pour le moment.</div>
                        </div>
                    <?php else: ?>
                        <div class="row g-3">
                            <?php foreach ($archives as $fiche): ?>
                                <div class="col-12">
                                    <div class="preview-item p-3 rounded-3 border border-warning d-flex justify-content-between align-items-center">
                                        <h5><?php echo htmlspecialchars($fiche['nom_produit']); ?></h5>
                                        <button class="btn btn-outline-success" onclick="desarchiver(<?php echo $fiche['id']; ?>)">
                                            <i class="fa-solid fa-box-open"></i> Désarchiver
                                        </button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>  
                
                <div class="text-center mt-5 mb-5">
                    <button class="btn btn-primary text-light text-decoration-none small" onclick="confirmSuppr('supprimer_tout.php', true)">
                        <i class="fa-solid fa-power-off me-1"></i> Réinitialiser les recherches
                    </button>
                </div>
                
                <footer class="footer mt-auto py-5 bg-white border-top">
                    <div class="container">
                        <div class="row align-items-center">
                            
                            <div class="col-md-6 text-center text-md-start">
                                <h6 class="text-uppercase fw-bold mb-1">IA Search Engine</h6>
                                <p class="text-muted small mb-0">
                                    &copy; <?php echo date('Y'); ?> 
                                    <a href="https://gabriel-cassano.be/" class="text-decoration-none text-primary fw-bold">Gabriele Cassano</a>
                                </p>
                            </div>

                            <div class="col-md-6 text-center text-md-end mt-3 mt-md-0">
                                <div class="d-inline-flex align-items-center bg-light p-2 px-3 rounded-pill border shadow-sm">
                                    <span class="text-muted small me-2 text-uppercase fw-bold" style="font-size: 0.7rem;">Model</span>
                                    <span class="badge bg-dark">
                                        <i class="fa-solid fa-microchip me-1 text-info"></i> 
                                        Auto : <?php echo htmlspecialchars(defined('AI_MODEL_LEGER') ? AI_MODEL_LEGER : 'llama3.2:1b', ENT_QUOTES, 'UTF-8'); ?> / <?php echo htmlspecialchars(defined('AI_MODEL_COMPLEXE') ? AI_MODEL_COMPLEXE : 'qwen2.5:7b', ENT_QUOTES, 'UTF-8'); ?>
                                    </span>
                                </div>
                            </div>

                        </div>
                    </div>
                </footer>           

                <button id="backToTop" class="btn btn-primary rounded-circle shadow" 
                        style="position: fixed; bottom: 30px; right: 30px; display: none; z-index: 9999;">
                    <i class="fa-solid fa-arrow-up"></i>
                </button>
            </div>

           <div class="modal fade swal-bootstrap-modal" id="previewModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered">
                    <div class="modal-content text-light border-0 p-4">
                        <div class="modal-body text-center p-0">
                            <div class="swal-bootstrap-icon swal-bootstrap-success mb-4">
                                <i class="fa-solid fa-brain"></i>
                            </div>
                            
                            <h3 class="fw-bold text-white mb-3" id="modal-product-name" style="font-size: 1.8rem;"></h3>
                            
                            <div id="modal-description" class="md-render text-start p-4 rounded-3 mb-4" style="background: rgba(255, 255, 255, 0.03); border: 1px solid rgba(255, 255, 255, 0.05); max-height: 300px; overflow-y: auto;"></div>
                        
                            <div id="chat-container" class="text-start mb-4 p-3 rounded-3" style="background: rgba(0, 0, 0, 0.2); border: 1px solid rgba(255, 255, 255, 0.05);">                                
                                <h6 class="text-dark mb-2" style="font-size: 0.9rem;"><i class="fa-solid fa-comments me-1"></i> Poser une question sur cette analyse</h6>

                                <div id="chat-history" class="mb-2 p-2 bg-black rounded border border-secondary text-light" style="height: 120px; overflow-y: auto; font-size: 0.85rem;">               
                                </div>

                                <div class="input-group input-group-sm">
                                    <input type="text" id="chat-input" class="form-control bg-white text-dark border-secondary" placeholder="Votre question...">
                                    <button class="btn btn-dark fw-bold px-3" type="button" onclick="poserQuestion()">Envoyer</button>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex justify-content-center align-items-center flex-wrap gap-2 w-100 mb-4">
                            <button type="button" class="btn btn-sm btn-outline-secondary px-3 py-1.5" onclick="copierTexte()">
                                <i class="fa-solid fa-copy me-1"></i> Copier
                            </button>

                            <button type="button" class="btn btn-sm btn-info px-3 py-1.5 text-whhite" id="btn-generer-resume" data-state="description">
                                <i class="fa-solid fa-wand-magic-sparkles me-1"></i> Résumé
                            </button>

                            <button type="button" class="btn btn-sm btn-secondary px-3 py-1.5" onclick="lireTexteIA()">
                                <i class="fa-solid fa-volume-high me-1"></i> Écouter
                            </button>

                            <button type="button" class="btn btn-sm btn-success px-3 py-1.5" id="btn-optimiser-ia" onclick="optimiserFicheActive()">
                                <i class="fa-solid fa-wand-magic-sparkles me-1"></i> Optimiser
                            </button>

                            <button type="button" class="btn btn-sm btn-warning px-3 py-1.5 text-white" id="btn-auditer-ia" onclick="auditerFicheActive()">
                                <i class="fa-solid fa-triangle-exclamation me-1"></i> Audit
                            </button>

                            <button type="button" class="btn btn-sm btn-primary px-4 py-1.5" data-bs-dismiss="modal">
                                <i class="fa-solid fa-xmark me-1"></i> Fermer
                            </button>
                        </div>

                        <div id="metrics-console" class="p-3 bg-dark border border-secondary rounded shadow-sm font-monospace text-start" style="font-size: 0.75rem; color: #00ff41;">
                            <div class="d-flex justify-content-between">
                                <span><i class="fa-solid fa-microchip me-1"></i>Status : <span id="api-status">OK</span></span>
                                <span><i class="fa-solid fa-clock me-1"></i>Latence: <span id="gen-time">0</span> ms</span>
                            </div>

                            <div class="mt-1">
                                <span><i class="fa-solid fa-font me-1"></i>Tokens: <span id="token-count">0</span></span>
                                <span class="ms-3"><i class="fa-solid fa-pen-nib me-1"></i>Mots: <span id="word-count">0</span></span>
                                <span class="ms-3"><i class="fa-solid fa-quote-left me-1"></i>Tonalité: <span id="tonalite-info">Aucune</span></span>
                                <span class="ms-3"><i class="fa-solid fa-microchip me-1"></i>Modèle: <span id="modele-info">—</span></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal fade swal-bootstrap-modal" id="confirmDeleteModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" style="max-width: 450px;">
                    <div class="modal-content text-light border-0 p-4">
                        <div class="modal-body text-center p-0">
                            <div class="swal-bootstrap-icon swal-bootstrap-danger mb-4">
                                <i class="fa-solid fa-xmark"></i>
                            </div>
                            <h3 class="fw-bold text-danger mb-2" style="font-size: 1.7rem;">Suppression</h3>
                            <p id="suppr-message" class="text-secondary px-2 mb-4" style="font-size: 0.95rem; line-height: 1.5;"></p>
                        </div>
                        <div class="d-flex justify-content-center gap-3 w-100">
                            <button type="button" class="btn swal-btn-cancel fw-semibold px-4 py-2" data-bs-dismiss="modal">Annuler</button>
                            <a id="btn-confirm-link" href="#" class="btn swal-btn-danger fw-bold px-4 py-2">Supprimer</a>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal fade swal-bootstrap-modal" id="confirmArchiveModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" style="max-width: 450px;">
                    <div class="modal-content text-light border-0 p-4">
                        <div class="modal-body text-center p-0">
                            <div class="swal-bootstrap-icon swal-bootstrap-warning mb-4">
                                <i class="fa-solid fa-exclamation"></i>
                            </div>
                            <h3 class="fw-bold text-warning mb-2" style="font-size: 1.7rem;">Archivage</h3>
                            <p class="text-secondary px-2 mb-4" style="font-size: 0.95rem; line-height: 1.5;">
                                Êtes-vous sûr de vouloir archiver cette recherche ? Elle sera retirée des recherches actives.
                            </p>
                        </div>
                        <div class="d-flex justify-content-center gap-3 w-100">
                            <button type="button" class="btn swal-btn-cancel fw-semibold px-4 py-2" data-bs-dismiss="modal">Annuler</button>
                            <button type="submit" id="btn-confirm-archive" class="btn swal-btn-confirm fw-bold px-4 py-2">Confirmer l'archivage</button>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="modal fade" id="modalDescription<?php echo htmlspecialchars((string)($donnees['id'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title">Détails</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <?php echo htmlspecialchars($donnees['description'] ?? ''); ?>
                        </div>

                        <p class="text-muted small">
                            <i class="fa-solid fa-calculator"></i> 
                            Nombre de caractères : <span id="char-count">0</span>
                        </p>
                    </div>
                </div>
            </div>

            <div id="resumeModal" class="mt-3" style="display:none;">
                <h6>Résumé</h6>
                <div id="modal-resume-result" class="p-2 bg-light border rounded"></div>
            </div>

            <div class="modal fade" id="compareModal" tabindex="-1" aria-labelledby="compareModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header bg-dark text-white">
                            <h5 class="modal-title" id="compareModalLabel">
                                <i class="fa-solid fa-microchip me-2 text-info"></i> Analyse comparative IA
                            </h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                        </div>
                        <div class="modal-body" id="compareModalBody">
                            <div class="text-center p-5">
                                <div class="spinner-border text-primary" role="status"></div>
                                <p class="mt-3">Préparation de l'analyse...</p>
                            </div>
                        </div>

                        <div class="modal-footer">
                            <button type="button" class="btn btn-warning text-white" onclick="copierAnalyse()">
                                <i class="fa-solid fa-copy me-1"></i> Copier
                            </button>

                            <button type="button" class="btn btn-info text-white" onclick="partagerAnalyse()">
                                <i class="fa-solid fa-share-nodes"></i> Partager
                            </button>

                            <form action="exporter.php" method="POST" id="pdfForm">
                                <input type="hidden" name="html_content" id="html_content_field">

                                <button type="button" class="btn btn-danger" onclick="submitPdfForm()">
                                    <i class="fa-solid fa-file-pdf"></i> PDF
                                </button>
                            </form>

                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fermer</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal fade" id="briefingModal" tabindex="-1" aria-labelledby="briefingModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered">
                    <div class="modal-content text-light border-0" style="background: #1e1e24;">
                        <div class="modal-header border-secondary">
                            <h5 class="modal-title" id="briefingModalLabel">
                                <i class="fa-solid fa-wand-magic-sparkles me-2 text-info"></i> Briefing & Tendances de vos recherches
                            </h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Fermer"></button>
                        </div>
                        <div class="modal-body p-4" id="briefingModalBody">
                            <div class="text-center p-5">
                                <div class="spinner-border text-info" role="status"></div>
                                <p class="mt-3 text-muted">L'IA analyse vos tendances de recherche...</p>
                            </div>
                        </div>
                        <div class="modal-footer border-secondary">
                            <button type="button" class="btn btn-outline-light btn-sm" onclick="copierBriefing()">
                                <i class="fa-solid fa-copy me-1"></i> Copier
                            </button>
                            <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Fermer</button>
                        </div>
                    </div>
                </div>
            </div>
            
            <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
            <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
            <script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
            <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>            
            <script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/highlight.min.js"></script>

            <!-- Script applicatif unique (tout le JS inline est regroupé ici) -->
            <script>
/* ============================================================
   IA Search Engine — Script applicatif unique (consolidation)
   Tout le JavaScript applicatif inline est regroupé ici.
   (Les éventuels scripts externes CDN restent séparés.)
   ============================================================ */
(function () {
    'use strict';

    /* -------------------- Helpers -------------------- */
    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function $(id) { return document.getElementById(id); }

    function debounce(fn, delaiEnMs) {
        let minuteur;
        return function (...argumentsPasses) {
            const ctx = this;
            clearTimeout(minuteur);
            minuteur = setTimeout(() => fn.apply(ctx, argumentsPasses), delaiEnMs);
        };
    }

    function showToast(options) {
        if (typeof window.Swal !== 'undefined' && typeof window.Swal.fire === 'function') {
            window.Swal.fire(options);
        } else {
            // Repli discret si SweetAlert2 n'est pas disponible
            console.log('[Toast]', options.title || options.text || '');
        }
    }

    function copyText(text, feedbackBtn) {
        const value = String(text == null ? '' : text);
        const done = () => {
            showToast({ toast: true, position: 'top-end', icon: 'success', title: 'Copié dans le presse-papier', showConfirmButton: false, timer: 1500 });
            if (feedbackBtn) {
                const original = feedbackBtn.innerHTML;
                feedbackBtn.innerHTML = '<i class="fa-solid fa-check"></i> Copié !';
                setTimeout(() => { feedbackBtn.innerHTML = original; }, 2000);
            }
        };
        const fail = (err) => {
            console.error('Erreur de copie :', err);
            // Repli sans Clipboard API
            try {
                const ta = document.createElement('textarea');
                ta.value = value; ta.style.position = 'fixed'; ta.style.opacity = '0';
                document.body.appendChild(ta); ta.select();
                document.execCommand('copy'); document.body.removeChild(ta); done();
            } catch (e) { showToast({ icon: 'error', title: 'Impossible de copier le texte.' }); }
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(value).then(done).catch(fail);
        } else { fail(new Error('Clipboard API indisponible')); }
    }

    /* -------------------- Markdown -------------------- */
    function markedParse(text) {
        const str = String(text == null ? '' : text);
        if (typeof window.marked !== 'undefined' && typeof window.marked.parse === 'function') {
            try { return window.marked.parse(str); } catch (e) { return escapeHtml(str); }
        }
        return escapeHtml(str).replace(/\n/g, '<br>');
    }

    /* -------------------- Blocs de code colorés + numéros de lignes -------------------- */
    function highlightLine(line, lang) {
        if (window.hljs) {
            try {
                if (lang && window.hljs.getLanguage(lang)) {
                    return window.hljs.highlight(line, { language: lang }).value;
                }
                return window.hljs.highlight(line, { language: 'plaintext' }).value;
            } catch (e) { return escapeHtml(line); }
        }
        return escapeHtml(line);
    }

    function enhanceCodeBlocks(root) {
        if (!root) return;
        const blocks = root.querySelectorAll('pre > code');
        blocks.forEach((code) => {
            const pre = code.parentElement;
            if (!pre || pre.dataset.enhanced === '1') return;
            pre.dataset.enhanced = '1';

            let raw = code.textContent || '';
            // retire un éventuel saut de ligne final
            raw = raw.replace(/\n$/, '');

            let lang = '';
            const cls = (code.className || '').match(/language-([\w-]+)/);
            if (cls) lang = cls[1];

            const lines = raw.split('\n');

            const wrapper = document.createElement('div');
            wrapper.className = 'code-block';

            const header = document.createElement('div');
            header.className = 'code-block-header';
            header.innerHTML =
                '<span class="code-lang">' + escapeHtml(lang || 'code') + '</span>' +
                '<button type="button" class="code-copy-btn" title="Copier le code"><i class="fa-solid fa-copy"></i> Copier</button>';

            const body = document.createElement('div');
            body.className = 'code-block-body';

            const gutter = document.createElement('span');
            gutter.className = 'code-gutter';
            gutter.setAttribute('aria-hidden', 'true');
            gutter.innerHTML = lines.map((_, i) => '<span class="ln">' + (i + 1) + '</span>').join('');

            const codeEl = document.createElement('code');
            codeEl.className = 'code-content' + (lang ? ' language-' + lang : '');
            codeEl.innerHTML = lines.map((line) => '<span class="code-line">' + (line === '' ? '&nbsp;' : highlightLine(line, lang)) + '</span>').join('');

            body.appendChild(gutter);
            body.appendChild(codeEl);
            wrapper.appendChild(header);
            wrapper.appendChild(body);

            pre.replaceWith(wrapper);

            const copyBtn = header.querySelector('.code-copy-btn');
            if (copyBtn) copyBtn.addEventListener('click', () => copyText(raw, copyBtn));
        });
    }

    /* ===================== ÉTAT ===================== */
    let idAArchiver = null;
    let boutonDeclencheur = null;
    let modeExplorationActif = false;

    // Stockage partagé (chat / audit) — un seul nom, pas de doublon
    window.currentId = window.currentId || null;
    window.currentDesc = window.currentDesc || null;
    window.currentResume = window.currentResume || null;

    /* ===================== THÈME ===================== */
    function toggleDarkMode() {
        document.body.classList.toggle('dark-mode');
        const isDark = document.body.classList.contains('dark-mode');
        try { localStorage.setItem('theme', isDark ? 'dark' : 'light'); } catch (e) { /* stockage indisponible */ }
    }

    /* ===================== RECHERCHE ===================== */
    function ideeDeRechercheIA() {
        const idees = [
            "Intelligence artificielle générative 2026",
            "Impact de l'IA sur le développement web",
            "Tendances cybersécurité et big data",
            "Automatisation des tâches par agents autonomes"
        ];
        const randomIdee = idees[Math.floor(Math.random() * idees.length)];
        const input = $('inputProduit');
        if (input) {
            input.value = randomIdee;
            const form = $('searchForm') || input.closest('form');
            const submitBtn = form ? form.querySelector('button[type="submit"], .btn-primary, button i.fa-search, button i.fa-magnifying-glass') : null;
            if (form) {
                if (submitBtn) { const btn = submitBtn.closest('button') || submitBtn; btn.click(); }
                else { form.submit(); }
            }
        }
    }

    function relancerRecherche(nomProduit) {
        const input = $('inputProduit');
        if (input) {
            input.value = nomProduit;
            window.scrollTo({ top: 0, behavior: 'smooth' });
            input.focus();
        }
    }

    /* Chronomètre d'attente (indicateur de chargement) */
    let _chronoTimer = null;
    let _chronoStart = 0;
    function startLoaderChrono() {
        stopLoaderChrono();
        _chronoStart = (window.performance && performance.now) ? performance.now() : Date.now();
        const val = $('loaderTimerValue'); if (val) val.textContent = '0';
        _chronoTimer = setInterval(function () {
            const now = (window.performance && performance.now) ? performance.now() : Date.now();
            const el = $('loaderTimerValue'); if (el) el.textContent = String(Math.round(now - _chronoStart));
        }, 100);
    }
    function stopLoaderChrono() {
        if (_chronoTimer) { clearInterval(_chronoTimer); _chronoTimer = null; }
        const now = (window.performance && performance.now) ? performance.now() : Date.now();
        const el = $('loaderTimerValue'); if (el && _chronoStart) el.textContent = String(Math.round(now - _chronoStart));
    }

    function lancerRecherche(form) {
        const loader = $('loader-overlay');
        const statusZone = $('ajax-status');
        if (loader) loader.style.display = 'flex';
        if (statusZone) statusZone.innerHTML = '';
        startLoaderChrono();

        const formData = new FormData(form);
        const nomSoumis = (formData.get('produit') || '').toString();

        fetch('generer.php', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'error') {
                    showToast({ icon: 'warning', title: 'Attention', text: data.message, confirmButtonColor: '#f39c12' });
                    stopLoaderChrono();
                    if (loader) loader.style.display = 'none';
                } else {
                    if (statusZone) {
                        statusZone.innerHTML =
                            '<div class="alert alert-success shadow-sm border-0">' +
                            '<i class="fa-solid fa-check-circle me-2"></i> Recherche réussie ! Mise à jour...</div>';
                    }
                    // Sauvegarde la réponse structurée pour l'afficher après rechargement de l'historique
                    try {
                        sessionStorage.setItem('lastAnswer', JSON.stringify({ nom: nomSoumis, data: data }));
                    } catch (e) { /* ignore */ }
                    stopLoaderChrono();
                    form.reset();
                    location.reload(); // rafraîchit l'historique côté PHP
                }
            })
            .catch(err => {
                console.error(err);
                if (statusZone) statusZone.innerHTML = '<div class="alert alert-danger shadow-sm border-0"><i class="fa-solid fa-exclamation-triangle me-2"></i> Erreur système.</div>';
                stopLoaderChrono();
                if (loader) loader.style.display = 'none';
            });
    }

    /* ===================== BLOC DE RÉPONSE STRUCTURÉ ===================== */
    function renderAnswer(payload) {
        const block = $('answerBlock');
        if (!block || !payload) return;
        const data = payload.data || payload;
        const nom = payload.nom || data.nom || '';

        const setText = (id, v) => { const el = $(id); if (el) el.textContent = v; };

        const st = $('answerStatus'); if (st) st.classList.remove('is-error');
        setText('answerStatusText', 'Réponse générée');
        setText('answerTime', String(data.execution_time != null ? data.execution_time : 0));
        setText('answerTokens', String(data.token_count != null ? data.token_count : 0));
        setText('answerWords', String(data.word_count != null ? data.word_count : 0));
        setText('answerReliability', (data.fiabilite != null ? data.fiabilite + '%' : '—'));
        setText('answerModele', data.modele || '—');
        setText('answerTitle', nom);

        const content = $('answerContent');
        const md = (typeof data.description === 'string' && data.description.trim() !== '')
            ? data.description
            : (data.resume || '');

        if (content) {
            content.innerHTML = markedParse(md);
            enhanceCodeBlocks(content);
        }
        block.dataset.raw = md;
        block.classList.remove('hidden-section');

        // Raccourci "temps de génération" (conservé)
        const vt = $('valeur-temps');
        if (vt) {
            vt.textContent = String(data.execution_time != null ? data.execution_time : 0);
            const b = $('btn-temps-recherche'); if (b) b.style.display = 'block';
        }
    }

    function restoreAnswer() {
        try {
            const raw = sessionStorage.getItem('lastAnswer');
            if (raw) {
                sessionStorage.removeItem('lastAnswer');
                const payload = JSON.parse(raw);
                renderAnswer(payload);
                const block = $('answerBlock');
                if (block) window.scrollTo({ top: block.offsetTop - 80, behavior: 'smooth' });
            }
        } catch (e) { /* ignore */ }
    }

    /* ===================== MODALE RÉSULTAT ===================== */
    let bModal = null;
    let btnAction = null;
    let supprModal = null;
    let archiveModal = null;

    function openPreview(btn) {
        if (!btn) return;
        const id = btn.getAttribute('data-id');
        const nom = btn.getAttribute('data-nom');
        const desc = btn.getAttribute('data-description');
        const resume = btn.getAttribute('data-resume');
        const time = btn.getAttribute('data-time') || '0';
        const tokens = btn.getAttribute('data-tokens') || '0';
        const words = btn.getAttribute('data-words') || '0';
        const tonalite = btn.getAttribute('data-tonalite') || 'Aucune';
        const modele = btn.getAttribute('data-modele') || '—';

        const setText = (id2, v) => { const el = $(id2); if (el) el.textContent = v; };
        setText('gen-time', time);
        setText('token-count', tokens);
        setText('word-count', words);
        setText('tonalite-info', tonalite);
        setText('modele-info', modele);
        setText('api-status', 'OK');

        window.currentId = id;
        window.currentDesc = desc;
        window.currentResume = (resume && resume.trim() !== "") ? resume : "Aucun résumé disponible.";

        const chatHistory = $('chat-history');
        if (chatHistory) chatHistory.innerHTML = '';

        setText('modal-product-name', nom);
        const modalDesc = $('modal-description');
        if (modalDesc) {
            modalDesc.innerHTML = markedParse(window.currentDesc || '');
            enhanceCodeBlocks(modalDesc);
        }

        if (btnAction) {
            btnAction.dataset.state = "description";
            btnAction.innerHTML = '<i class="fa-solid fa-wand-magic-sparkles me-1"></i> Résumé';
        }

        if (bModal) bModal.show();
    }

    function copierTexte() {
        const el = $('modal-description');
        const texteACopier = el ? el.innerText : '';
        copyText(texteACopier);
    }

    function updateMetrics(data) {
        const statusEl = $('api-status');
        if (statusEl) { statusEl.innerText = data.success ? 'CONNECTED' : 'ERROR'; statusEl.style.color = data.success ? '#00ff41' : '#ff4d4d'; }
        const gt = $('gen-time'); if (gt) gt.innerText = data.execution_time || '0';
        const content = (data.content != null) ? String(data.content) : '';
        const wordCount = content.split(' ').filter(Boolean).length;
        const tc = $('token-count'); if (tc) tc.innerText = Math.round(wordCount * 1.3);
    }

    /* ===================== SUPPRESSION ===================== */
    function confirmSuppr(url, isGlobal) {
        const link = $('btn-confirm-link'); if (link) link.href = url;
        const msg = $('suppr-message');
        if (msg) msg.innerText = isGlobal ? "Voulez-vous vider toute la base de données ?" : "Êtes-vous sûr de vouloir supprimer cette recherche ?";
        if (supprModal) supprModal.show();
    }

    /* ===================== ARCHIVAGE ===================== */
    function ouvrirModaleArchive(id, bouton) {
        idAArchiver = id;
        boutonDeclencheur = bouton;
        if (archiveModal) archiveModal.show();
    }

    function confirmerArchivage() {
        if (!idAArchiver) return;
        const formData = new FormData();
        formData.append('id', idAArchiver);

        fetch('archiver.php', { method: 'POST', body: formData })
            .then(response => response.json())
            .then(data => {
                if (archiveModal) archiveModal.hide();
                if (data && data.status === 'success') {
                    const elApercu = document.querySelector(`.result-col[data-id="${idAArchiver}"], .col-12[data-id="${idAArchiver}"]`);
                    const elTableau = document.querySelector(`tr[data-id="${idAArchiver}"]`);
                    const delai = 300;
                    const supprimer = (el) => { if (el) { el.style.transition = `opacity ${delai}ms ease`; el.style.opacity = "0"; } };
                    supprimer(elApercu); supprimer(elTableau);
                    showToast({
                        icon: 'success', title: 'Recherche archivée', toast: true, position: 'top-end', showConfirmButton: false, timer: 2000,
                        didClose: () => { location.reload(); }
                    });
                } else {
                    console.error("Erreur serveur :", data);
                    location.reload();
                }
            })
            .catch(err => { if (archiveModal) archiveModal.hide(); console.error("Erreur :", err); location.reload(); });
    }

    function desarchiver(id) {
        const formData = new FormData();
        formData.append('id', id);
        fetch('desarchiver.php', { method: 'POST', body: formData })
            .then(response => response.json())
            .then(data => {
                if (data.status === 'success') {
                    showToast({ icon: 'success', title: 'Recherche désarchivée', toast: true, position: 'top-end', showConfirmButton: false, timer: 2000, didClose: () => { location.reload(); } });
                } else {
                    console.warn("Le serveur a répondu, mais pas avec le succès attendu :", data);
                }
            })
            .catch(err => { console.error("Erreur critique lors de la connexion au serveur :", err); });
    }

    /* ===================== FAVORIS ===================== */
    function clicFavori(id, btn) {
        const icon = btn.querySelector('i');
        const xhr = new XMLHttpRequest();
        xhr.open('POST', 'favoris.php', true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        xhr.onreadystatechange = function () {
            if (xhr.readyState === 4 && xhr.status === 200) {
                try {
                    const data = JSON.parse(xhr.responseText);
                    if (data.status === 'success') {
                        if (icon) icon.className = (data.favoris === 1) ? 'fa-solid text-warning fa-lg fa-star' : 'fa-regular text-muted fa-lg fa-star';
                        location.reload();
                    } else { alert('Erreur serveur PHP'); }
                } catch (e) { alert('Erreur de réponse : ' + xhr.responseText); }
            }
        };
        xhr.send('id=' + encodeURIComponent(id));
    }

    /* ===================== MODE EXPLORATION ===================== */
    function rendreMarkdownExploration() {
        document.querySelectorAll('.md-render-direct').forEach(el => {
            if (!el.dataset.rendered) { el.innerHTML = markedParse(el.innerText); el.dataset.rendered = "true"; }
        });
    }

    function toggleView() {
        const sectionApercu = $('section-apercu');
        const sectionExplo = $('section-exploration');
        const sArchives = $('section-archives');
        const viewTitle = $('view-title');
        const btn = $('toggle-view');

        if (sArchives) sArchives.classList.add('hidden-section');
        modeExplorationActif = !modeExplorationActif;

        if (modeExplorationActif) {
            if (sectionApercu) sectionApercu.classList.add('hidden-section');
            if (sectionExplo) sectionExplo.classList.remove('hidden-section');
            rendreMarkdownExploration();
            if (btn) btn.innerHTML = "<i class='fa-solid fa-compress me-1'></i> Mode Aperçu";
            if (viewTitle) viewTitle.innerText = "Historique complet";
        } else {
            if (sectionApercu) sectionApercu.classList.remove('hidden-section');
            if (sectionExplo) sectionExplo.classList.add('hidden-section');
            if (btn) btn.innerHTML = "<i class='fa-solid fa-table-list me-1'></i> Mode Exploration";
            if (viewTitle) viewTitle.innerText = "Dernières recherches";
        }
    }

    function toggleArchives() {
        const sArchives = $('section-archives');
        const sApercu = $('section-apercu');
        const sExplo = $('section-exploration');
        if (!sArchives) return;
        sArchives.classList.toggle('hidden-section');
        if (!sArchives.classList.contains('hidden-section')) {
            if (sApercu) sApercu.classList.add('hidden-section');
            if (sExplo) sExplo.classList.add('hidden-section');
        } else {
            if (modeExplorationActif) { if (sExplo) sExplo.classList.remove('hidden-section'); }
            else { if (sApercu) sApercu.classList.remove('hidden-section'); }
        }
    }

    /* ===================== FILTRES ===================== */
    function appliquerFiltres(blocs, recherche) {
        let compte = 0;
        blocs.forEach(bloc => {
            const texte = bloc.textContent.toLowerCase();
            if (texte.includes(recherche)) { bloc.style.display = ""; compte++; }
            else { bloc.style.display = "none"; }
        });
        return compte;
    }

    function majCompteur(compte) {
        const compteurBadge = $('result-count');
        if (compteurBadge) compteurBadge.innerText = compte + " résultats trouvés";
    }

    function filtrerTableau() {
        const filterInput = $('filterInput'); if (!filterInput) return;
        const recherche = filterInput.value.toLowerCase();
        document.querySelectorAll('#section-exploration tbody tr').forEach(ligne => {
            ligne.style.display = ligne.textContent.toLowerCase().includes(recherche) ? "" : "none";
        });
        appliquerFiltres(document.querySelectorAll('#section-apercu .col-12'), recherche);
    }

    function filtrerHistoriqueDirect() {
        const input = $('filtreHistorique'); if (!input) return;
        const recherche = input.value.toLowerCase();
        document.querySelectorAll('#section-exploration tbody tr').forEach(ligne => {
            ligne.style.display = ligne.textContent.toLowerCase().includes(recherche) ? "" : "none";
        });
        const compte = appliquerFiltres(document.querySelectorAll('#section-apercu .col-12'), recherche);
        majCompteur(compte);
    }

    function filtrerParTag(tagSelectionne) {
        const fiches = document.querySelectorAll('#section-apercu .col-12');
        let compte = 0;
        fiches.forEach(container => {
            const estVisible = (tagSelectionne === 'tous' || container.innerText.includes(tagSelectionne));
            if (estVisible) { container.style.display = ''; compte++; }
            else { container.style.display = 'none'; }
        });
        majCompteur(compte);
    }

    /* ===================== AUTOCOMPLÉTION + SUGGESTIONS ===================== */
    // Noms d'historique injectés par PHP (une seule fois)
    const historiqueMotsCles = <?php echo json_encode($nomsUniques, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;

    function initAutocompletion() {
        const inputProduit = $('inputProduit');
        const suggestionsBox = $('suggestionsBox');
        if (!inputProduit || !suggestionsBox) return;

        inputProduit.addEventListener('input', function () {
            const valeur = this.value.toLowerCase().trim();
            suggestionsBox.innerHTML = '';
            if (valeur.length === 0) { suggestionsBox.style.display = 'none'; return; }

            const matches = historiqueMotsCles.filter(item => item.toLowerCase().includes(valeur));
            if (matches.length > 0) {
                suggestionsBox.style.display = 'block';
                matches.forEach(match => {
                    const item = document.createElement('a');
                    item.href = '#';
                    item.className = 'list-group-item list-group-item-action py-2 px-3';
                    item.setAttribute('role', 'option');
                    item.innerText = match;
                    item.addEventListener('click', function (e) {
                        e.preventDefault();
                        inputProduit.value = match;
                        suggestionsBox.style.display = 'none';
                        const form = $('searchForm');
                        if (form) form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
                    });
                    suggestionsBox.appendChild(item);
                });
            } else { suggestionsBox.style.display = 'none'; }
        });

        document.addEventListener('click', function (e) {
            if (!inputProduit.contains(e.target) && !suggestionsBox.contains(e.target)) {
                suggestionsBox.style.display = 'none';
            }
        });
    }

    function initQuickSuggestions() {
        document.querySelectorAll('.suggestion-chip').forEach(chip => {
            chip.addEventListener('click', function () {
                const input = $('inputProduit');
                if (input) { input.value = this.getAttribute('data-fill') || this.textContent.trim(); input.focus(); }
            });
        });
    }

    /* ===================== RACCOURCIS CLAVIER ===================== */
    function initShortcuts() {
        document.addEventListener('keydown', function (e) {
            const target = e.target;
            const isTyping = target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.isContentEditable);

            // Ctrl+K / Cmd+K : focus recherche
            if ((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K')) {
                e.preventDefault();
                const input = $('inputProduit');
                if (input) { input.focus(); input.select(); }
                return;
            }

            // "/" : focus recherche (si pas déjà en train d'écrire)
            if (e.key === '/' && !isTyping) {
                e.preventDefault();
                const input = $('inputProduit');
                if (input) { input.focus(); }
                return;
            }

            // Échap : quitter un champ / fermer suggestions
            if (e.key === 'Escape') {
                const suggestionsBox = $('suggestionsBox');
                if (suggestionsBox) suggestionsBox.style.display = 'none';
                if (target && target.blur) target.blur();
            }
        });
    }

    /* ===================== OPTIMISER FICHE ===================== */
    function optimiserFicheActive() {
        const nomProduitEl = $('modal-product-name');
        const nomProduit = nomProduitEl ? nomProduitEl.innerText : '';
        const modalDesc = $('modal-description');
        if (!nomProduit) return;
        if (modalDesc) modalDesc.innerHTML = '<div class="text-center p-4"><div class="spinner-border text-warning" role="status"></div><p class="mt-2 text-muted">Optimisation et enregistrement en cours...</p></div>';

        const formData = new FormData();
        formData.append('produit', nomProduit);
        formData.append('caract', 'Optimisation approfondie et détaillée (contenu optimisé par ia)');

        fetch('generer.php', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    showToast({ toast: true, position: 'top-end', icon: 'success', title: 'Fiche optimisée avec succès !', showConfirmButton: false, timer: 800, didClose: () => { location.reload(); } });
                } else { if (modalDesc) modalDesc.innerHTML = `<div class="alert alert-danger">Erreur : ${escapeHtml(data.message || '')}</div>`; }
            })
            .catch(err => { console.error("Erreur :", err); if (modalDesc) modalDesc.innerHTML = '<div class="alert alert-danger">Erreur de communication avec le serveur.</div>'; });
    }

    /* ===================== COMPARAISON IA ===================== */
    async function lancerComparaisonIA() {
        const checkboxes = document.querySelectorAll('.select-fiche:checked');
        if (checkboxes.length < 2) {
            showToast({ icon: 'warning', title: 'Attention', text: 'Veuillez sélectionner au moins 2 résultats de recherche !', confirmButtonColor: '#f39c12' });
            return;
        }
        const modalElement = $('compareModal');
        const modalBody = $('compareModalBody');
        let myModal = window.bootstrap ? window.bootstrap.Modal.getInstance(modalElement) : null;
        if (!myModal && window.bootstrap) myModal = new window.bootstrap.Modal(modalElement);
        if (modalBody) modalBody.innerHTML = '<div class="text-center p-5"><div class="spinner-grow text-primary"></div><p>Analyse IA en cours...</p></div>';
        if (myModal) myModal.show();

        const item1 = checkboxes[0].dataset.nom;
        const item2 = checkboxes[1].dataset.nom;
        try {
            const response = await fetch('comparer.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ item1, item2 }) });
            const data = await response.json();
            if (modalBody) {
                if (data.status === 'success') { modalBody.innerHTML = `<div class="p-3">${data.analyse}</div>`; enhanceCodeBlocks(modalBody); }
                else { modalBody.innerHTML = `<div class="alert alert-danger">Erreur : ${escapeHtml(data.message || '')}</div>`; }
            }
        } catch (error) { if (modalBody) modalBody.innerHTML = `<div class="alert alert-danger">Erreur de connexion avec l'IA.</div>`; }
    }

    function copierAnalyse() {
        const el = $('compareModalBody');
        copyText(el ? el.innerText : '');
    }

    function submitPdfForm() {
        const el = $('compareModalBody');
        const contenu = el ? el.innerHTML : '';
        if (contenu.trim() === "") { alert("Erreur : Le modal est vide !"); return; }
        const field = $('html_content_field'); if (field) field.value = contenu;
        const form = $('pdfForm'); if (form) form.submit();
    }

    function partagerAnalyse() {
        const el = $('compareModalBody');
        const contenu = el ? el.innerHTML : '';
        fetch('sauvegarder_partage.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: 'html_content=' + encodeURIComponent(contenu) })
            .then(res => res.json())
            .then(data => {
                if (data && data.url) { navigator.clipboard.writeText(data.url); showToast({ icon: 'success', title: 'Lien copié !', text: 'Le lien de partage a été copié dans votre presse-papier.', confirmButtonColor: '#3085d6' }); }
                else { showToast({ icon: 'error', title: 'Erreur', text: (data && data.message) || 'Impossible de créer le lien.' }); }
            })
            .catch(err => { console.error(err); showToast({ icon: 'error', title: 'Erreur', text: 'Impossible de créer le lien.' }); });
    }

    /* ===================== BRIEFING IA ===================== */
    async function lancerBriefingIA() {
        const bodyElement = $('briefingModalBody');
        if (!bodyElement) return;
        bodyElement.innerHTML = `<div class="text-center p-5"><div class="spinner-border text-info" role="status"></div><p class="mt-3 text-muted">L'IA analyse vos tendances de recherche...</p></div>`;
        const modalElement = $('briefingModal');
        let myModal = window.bootstrap ? window.bootstrap.Modal.getInstance(modalElement) : null;
        if (!myModal && window.bootstrap) myModal = new window.bootstrap.Modal(modalElement);
        if (myModal) myModal.show();

        try {
            const response = await fetch('tendance.php', { method: 'POST', headers: { 'Content-Type': 'application/json' } });
            if (!response.ok) throw new Error(`Erreur HTTP : ${response.status}`);
            const data = await response.json();
            if (data.status === 'success') {
                const contenuHtml = markedParse(data.briefing);
                bodyElement.innerHTML = `<div class="markdown-content" style="line-height: 1.6;" id="texteBriefingBrut">${contenuHtml}</div>`;
                enhanceCodeBlocks(bodyElement);
            } else {
                bodyElement.innerHTML = `<div class="alert alert-danger">Erreur : ${escapeHtml(data.message || "Impossible de générer le briefing.")}</div>`;
            }
        } catch (error) {
            console.error("Erreur critique lors de l'appel AJAX :", error);
            bodyElement.innerHTML = `<div class="alert alert-danger"><strong>Erreur de communication :</strong> ${escapeHtml(error.message || '')}</div>`;
        }
    }

    function ouvrirModaleBriefing(texteBriefing) {
        const modalElement = $('briefingModal');
        if (!modalElement) { console.error("L'élément HTML #briefingModal est introuvable dans la page !"); return; }
        const contenuHtml = markedParse(texteBriefing);
        const bodyElement = $('briefingModalBody');
        if (bodyElement) { bodyElement.innerHTML = `<div class="markdown-content" style="line-height: 1.6;">${contenuHtml}</div>`; enhanceCodeBlocks(bodyElement); }
        let myModal = window.bootstrap ? window.bootstrap.Modal.getInstance(modalElement) : null;
        if (!myModal && window.bootstrap) myModal = new window.bootstrap.Modal(modalElement);
        if (myModal) myModal.show();
    }

    function copierBriefing() {
        const contenuDiv = $('briefingModalBody');
        if (!contenuDiv) return;
        const texteACopier = contenuDiv.innerText || contenuDiv.textContent;
        copyText(texteACopier, document.querySelector('button[onclick="copierBriefing()"]'));
    }

    /* ===================== CHAT SUR FICHE ===================== */
    async function poserQuestion() {
        const input = $('chat-input'); if (!input) return;
        const question = input.value.trim();
        const chatHistory = $('chat-history'); if (!chatHistory) return;
        if (!question) return;

        if (!window.currentId) {
            chatHistory.innerHTML += `<div class="text-danger mt-1">Erreur : ID de fiche introuvable. Ouvrez la modale correctement.</div>`;
            return;
        }
        if (chatHistory.querySelector('.text-muted')) chatHistory.innerHTML = '';

        chatHistory.innerHTML += `<div class="mb-1 text-white"><b>Vous :</b> ${escapeHtml(question)}</div>`;
        input.value = '';
        chatHistory.innerHTML += `<div id="loading-ai" class="mb-1 text-info fst-italic">L'IA réfléchit...</div>`;
        chatHistory.scrollTop = chatHistory.scrollHeight;

        const formData = new FormData();
        formData.append('id', window.currentId);
        formData.append('question', question);

        try {
            const response = await fetch('discuter_fiche.php', { method: 'POST', body: formData });
            const data = await response.json();
            const loading = $('loading-ai'); if (loading) loading.remove();
            if (data.status === 'success') { chatHistory.innerHTML += `<div class="mb-2 text-warning"><b>IA :</b> ${data.reponse}</div>`; }
            else { chatHistory.innerHTML += `<div class="mb-2 text-danger"><b>Erreur :</b> ${escapeHtml(data.message || '')}</div>`; }
        } catch (e) {
            const loading = $('loading-ai'); if (loading) loading.remove();
            chatHistory.innerHTML += `<div class="mb-2 text-danger">Erreur de communication avec le serveur.</div>`;
        }
        chatHistory.scrollTop = chatHistory.scrollHeight;
    }

    async function auditerFicheActive() {
        if (!window.currentId) return;
        const chatHistory = $('chat-history'); if (!chatHistory) return;
        if (chatHistory.querySelector('.text-muted')) chatHistory.innerHTML = '';
        const loader = `<div class="mb-1 text-info fst-italic" id="audit-loader">L'auditeur IA analyse les failles du texte...</div>`;
        chatHistory.innerHTML += loader;
        chatHistory.scrollTop = chatHistory.scrollHeight;

        const formData = new FormData();
        formData.append('id', window.currentId);
        try {
            const res = await fetch('auditer_fiche.php', { method: 'POST', body: formData });
            const data = await res.json();
            const l = $('audit-loader'); if (l) l.remove();
            if (data.status === 'success') { chatHistory.innerHTML += `<div class="mb-2 p-2 rounded bg-opacity-15 border border-warning text-light"><b>🔍 Audit critique :</b> ${data.audit}</div>`; }
            else { chatHistory.innerHTML += `<div class="mb-2 text-danger">Erreur lors de l'audit.</div>`; }
        } catch (e) { const l = $('audit-loader'); if (l) l.remove(); chatHistory.innerHTML += `<div class="mb-2 text-danger">Erreur de communication.</div>`; }
        chatHistory.scrollTop = chatHistory.scrollHeight;
    }

    /* ===================== LECTURE VOCALE ===================== */
    function lireTexteIA() {
        if (!('speechSynthesis' in window)) {
            showToast({ icon: 'error', title: 'Non supporté', text: 'Votre navigateur ne supporte pas la synthèse vocale.', toast: true, position: 'top-end', timer: 2000, showConfirmButton: false });
            return;
        }
        window.speechSynthesis.cancel();
        const el = $('modal-description');
        const texteAAfficher = el ? el.innerText : '';
        if (!texteAAfficher || texteAAfficher.trim() === "") return;

        const utterance = new SpeechSynthesisUtterance(texteAAfficher);
        utterance.lang = 'fr-FR'; utterance.rate = 1.0;

        const btn = document.querySelector('button[onclick="lireTexteIA()"]');
        const originalHTML = btn ? btn.innerHTML : null;
        if (btn) {
            btn.innerHTML = '<i class="fa-solid fa-stop me-1"></i> Arrêter';
            btn.onclick = function () { window.speechSynthesis.cancel(); btn.innerHTML = originalHTML; btn.setAttribute('onclick', 'lireTexteIA()'); };
        }
        utterance.onend = function () { if (btn) { btn.innerHTML = originalHTML; btn.setAttribute('onclick', 'lireTexteIA()'); } };
        window.speechSynthesis.speak(utterance);
    }

    /* ===================== MODE ZEN ===================== */
    function declencherModeZen() {
        const estZenActif = document.body.classList.toggle('zen-mode-actif');
        const elementsMasquables = document.querySelectorAll('.alert, .footer, #section-apercu, #section-exploration, #section-archives');
        elementsMasquables.forEach(el => { if (el) el.style.display = estZenActif ? 'none' : ''; });

        const input = $('inputProduit');
        if (input) input.placeholder = estZenActif ? "Mode Zen activé" : "Que recherchez-vous ?";

        const boutonZen = document.querySelector('button[onclick="declencherModeZen()"]');
        if (boutonZen) {
            if (estZenActif) { boutonZen.innerHTML = '<i class="fa-solid fa-sun"></i> Mode normal'; boutonZen.classList.remove('btn-primary'); boutonZen.classList.add('btn-outline-primary'); }
            else { boutonZen.innerHTML = '<i class="fa-solid fa-moon"></i> Mode Zen'; boutonZen.classList.remove('btn-outline-primary'); boutonZen.classList.add('btn-primary'); }
        }
    }

    /* ===================== STATUT OLLAMA ===================== */
    async function checkOllamaStatus() {
        const indicator = $('ollama-indicator');
        const statusText = $('ollama-status-text');
        const modelsText = $('ollama-models');
        try {
            const response = await fetch('check_ollama.php', { method: 'GET', headers: { 'Content-Type': 'application/json' } });
            if (response.ok) {
                const data = await response.json();
                const models = data.models || [];
                if (indicator) { indicator.className = 'rounded-circle bg-success me-2'; indicator.style.width = '10px'; indicator.style.height = '10px'; indicator.innerHTML = ''; }
                if (statusText) { statusText.textContent = 'Ollama : En ligne'; statusText.className = 'fw-bold text-success'; }
                if (modelsText) {
                    if (models.length > 0) { modelsText.textContent = `Modèles disponibles : ${models.map(m => m.name).join(', ')}`; modelsText.style.display = 'block'; }
                    else { modelsText.textContent = 'Aucun modèle chargé'; modelsText.style.display = 'block'; }
                }
            } else { throw new Error('Erreur serveur'); }
        } catch (error) {
            if (indicator) { indicator.className = 'rounded-circle bg-danger me-2'; indicator.style.width = '10px'; indicator.style.height = '10px'; indicator.innerHTML = ''; }
            if (statusText) { statusText.textContent = 'Ollama : Hors ligne'; statusText.className = 'fw-bold text-danger'; }
            if (modelsText) modelsText.style.display = 'none';
        }
    }

    /* ===================== SOURCES & EXPORTS ===================== */
    function parseCardSources(btn) {
        if (!btn) return [];
        try {
            const raw = btn.getAttribute('data-sources') || '[]';
            const parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed : [];
        } catch (e) { return []; }
    }

    function normaliserSourceExport(src) {
        if (!src || typeof src !== 'object') return null;
        const source = {
            titre: String(src.titre ?? src.title ?? src.nom ?? '').trim(),
            url: String(src.url ?? src.source_url ?? src.lien ?? '').trim(),
            extrait: String(src.extrait ?? src.snippet ?? src.excerpt ?? src.content ?? '').trim(),
            date: String(src.date ?? src.date_acces ?? src.date_creation ?? '').trim(),
            modele: String(src.modele ?? src.model ?? '').trim()
        };
        if (!source.titre && !source.url && !source.extrait) return null;
        return source;
    }

    function formatDateExport(raw) {
        if (!raw) return '';
        const date = new Date(String(raw).replace(' ', 'T'));
        if (isNaN(date.getTime())) return String(raw);
        return `${date.toLocaleDateString('fr-FR')} ${date.toLocaleTimeString('fr-FR')}`;
    }

    function construireLignesSources(btn) {
        const sources = parseCardSources(btn).map(normaliserSourceExport).filter(Boolean);
        const dateFallback = formatDateExport(btn ? btn.getAttribute('data-date') : '');
        const modeleFallback = btn ? (btn.getAttribute('data-modele') || '') : '';
        const lignes = [];
        if (sources.length === 0) {
            lignes.push("Aucune source enregistrée pour cette entrée.");
            if (dateFallback || modeleFallback) {
                lignes.push(`Entrée du ${dateFallback || 'date inconnue'}${modeleFallback ? ` · Modèle : ${modeleFallback}` : ''}`);
            }
            return lignes;
        }
        sources.forEach((s, i) => {
            const meta = [s.date, s.modele].filter(Boolean).join(' · ');
            lignes.push(`[${i + 1}] ${s.titre || 'Source sans titre'}${s.url ? ` — ${s.url}` : ''}${meta ? ` (${meta})` : ''}`);
            if (s.extrait) lignes.push(`    Extrait : ${s.extrait}`);
        });
        if (!sources.some(s => s.date) && dateFallback) {
            lignes.push(`Entrée du ${dateFallback}${modeleFallback ? ` · Modèle : ${modeleFallback}` : ''}`);
        }
        return lignes;
    }

    function buildSourcesMarkdown(btn) {
        const lignes = construireLignesSources(btn);
        return ["## Sources & traçabilité", "", ...lignes].join("\n");
    }

    /* ===================== EXPORT MARKDOWN HISTORIQUE ===================== */
    function exporterHistoriqueMarkdown() {
        const cartes = Array.from(document.querySelectorAll('#section-apercu .col-12, #section-apercu .card'))
            .filter(item => window.getComputedStyle(item).display !== 'none' && !item.classList.contains('d-none'));
        const blocs = [];
        let count = 0;
        cartes.forEach(item => {
            const btnVoir = item.querySelector('.btn-voir-resultat');
            if (!btnVoir) return;
            count++;
            const nom = btnVoir.getAttribute('data-nom') || 'Sans titre';
            const description = btnVoir.getAttribute('data-description') || 'Aucune description';
            const resume = btnVoir.getAttribute('data-resume') || 'Aucun résumé';
            const tonalite = btnVoir.getAttribute('data-tonalite') || 'Non définie';
            const time = btnVoir.getAttribute('data-time') || '0';
            const tokens = btnVoir.getAttribute('data-tokens') || '0';
            const words = btnVoir.getAttribute('data-words') || '0';
            const modele = btnVoir.getAttribute('data-modele') || 'Non renseigné';
            blocs.push([
                `## ${count}. ${nom}`,
                "",
                `- Modèle : ${modele}`,
                `- Tonalité : ${tonalite}`,
                `- Latence : ${time} ms · Tokens : ${tokens} · Mots : ${words}`,
                "",
                "### Résumé",
                "",
                resume,
                "",
                "### Description / résultat complet",
                "",
                description,
                "",
                buildSourcesMarkdown(btnVoir)
            ].join("\n"));
        });
        if (count === 0) { alert("Aucune donnée à exporter."); return; }
        const now = new Date();
        const entete = [
            "# Rapport de recherche",
            "",
            `Export consolidé des analyses et des résultats système — ${now.toLocaleDateString('fr-FR')} à ${now.toLocaleTimeString('fr-FR')}`,
            ""
        ].join("\n");
        const markdown = `${entete}\n${blocs.join("\n\n---\n\n")}\n`;
        const blob = new Blob([markdown], { type: 'text/markdown;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `rapport-recherche-${now.toISOString().slice(0, 10)}.md`;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    /* ===================== EXPORT PDF HISTORIQUE ===================== */
    function exporterHistoriquePDF() {
        if (!window.jspdf) { alert("La librairie jsPDF n'est pas chargée."); return; }
        const { jsPDF } = window.jspdf;
        const doc = new jsPDF('p', 'mm', 'a4');
        const pageWidth = doc.internal.pageSize.width;
        const pageHeight = doc.internal.pageSize.height;
        const margin = 15;
        const contentWidth = pageWidth - (margin * 2);
        let y = 15;

        doc.setFont("helvetica", "bold"); doc.setFontSize(16); doc.setTextColor(15, 23, 42);
        doc.text("RAPPORT DE RECHERCHE", margin, y);
        y += 5;
        doc.setFont("helvetica", "normal"); doc.setFontSize(8.5); doc.setTextColor(100, 116, 139);
        doc.text(`Export consolidé des analyses et des résultats système — ${new Date().toLocaleDateString('fr-FR')} à ${new Date().toLocaleTimeString('fr-FR')}`, margin, y);
        y += 6; doc.setLineWidth(0.6); doc.setDrawColor(59, 130, 246); doc.line(margin, y, pageWidth - margin, y); y += 10;

        let count = 0;
        const cartes = document.querySelectorAll('#section-apercu .col-12, #section-apercu .card');
        if (cartes.length === 0) { alert("Aucune donnée à exporter."); return; }

        cartes.forEach(item => {
            const isVisible = window.getComputedStyle(item).display !== 'none' && !item.classList.contains('d-none');
            if (!isVisible) return;
            const btnVoir = item.querySelector('.btn-voir-resultat');
            if (!btnVoir) return;
            count++;
            const nom = btnVoir.getAttribute('data-nom') || 'Sans titre';
            const description = btnVoir.getAttribute('data-description') || 'Aucune description';
            const resume = btnVoir.getAttribute('data-resume') || 'Aucun résumé';
            const time = btnVoir.getAttribute('data-time') || '0';
            const tokens = btnVoir.getAttribute('data-tokens') || '0';
            const words = btnVoir.getAttribute('data-words') || '0';
            const tonalite = btnVoir.getAttribute('data-tonalite') || 'Non définie';
            const modele = btnVoir.getAttribute('data-modele') || 'Non renseigné';

            doc.setFont("helvetica", "normal"); doc.setFontSize(8.5);
            const splitResume = doc.splitTextToSize(resume, contentWidth - 12);
            const splitDesc = doc.splitTextToSize(description, contentWidth - 12);
            doc.setFontSize(7.5);
            const sourcesLignes = construireLignesSources(btnVoir);
            const splitSources = sourcesLignes.flatMap(ligne => doc.splitTextToSize(ligne, contentWidth - 12));
            const headerHeight = 38; const resumeBlockHeight = 5 + (splitResume.length * 4); const descTitleHeight = 9;
            const sourcesBlockHeight = 9 + (splitSources.length * 3.8);
            const totalCardHeight = headerHeight + resumeBlockHeight + descTitleHeight + (splitDesc.length * 4) + sourcesBlockHeight + 8;
            if (y + totalCardHeight > pageHeight - 15) { doc.addPage(); y = 15; }

            let currentY = y + 7;
            doc.setFillColor(239, 246, 255); doc.setDrawColor(59, 130, 246); doc.setLineWidth(0.4);
            doc.roundedRect(margin, currentY - 5, contentWidth, 9, 1.5, 1.5, 'FD');
            doc.setFont("helvetica", "bold"); doc.setFontSize(10); doc.setTextColor(15, 23, 42);
            doc.text(`${count}.  ${nom}`, margin + 4, currentY + 1);
            doc.setFont("helvetica", "bold"); doc.setFontSize(7.5); doc.setTextColor(3, 105, 161);
            doc.text(`Tonalité : ${tonalite}`, pageWidth - margin - 4, currentY + 1, { align: 'right' });
            currentY += 10;
            doc.setFont("helvetica", "normal"); doc.setFontSize(7.5); doc.setTextColor(71, 85, 105);
            doc.text(`Latence : ${time} ms   •   Tokens : ${tokens}   •   Mots : ${words}`, margin + 4, currentY);
            currentY += 4;
            doc.text(`Modèle : ${modele}`, margin + 4, currentY);
            currentY += 6;
            doc.setFont("helvetica", "bold"); doc.setFontSize(7.5); doc.setTextColor(100, 116, 139);
            doc.text("RÉSUMÉ", margin + 4, currentY); currentY += 4;
            doc.setFont("helvetica", "normal"); doc.setFontSize(8.5); doc.setTextColor(51, 65, 85);
            doc.text(splitResume, margin + 4, currentY); currentY += resumeBlockHeight - 5 + 4;
            doc.setFont("helvetica", "bold"); doc.setFontSize(7.5); doc.setTextColor(100, 116, 139);
            if (currentY + 9 > pageHeight - 15) { doc.addPage(); currentY = 15; }
            doc.text("DESCRIPTION / RÉSULTAT COMPLET", margin + 4, currentY + 4); currentY += 8;
            doc.setFont("helvetica", "normal"); doc.setFontSize(8.5); doc.setTextColor(51, 65, 85);
            for (let i = 0; i < splitDesc.length; i++) { if (currentY > pageHeight - 15) { doc.addPage(); currentY = 15; } doc.text(splitDesc[i], margin + 4, currentY); currentY += 4; }
            currentY += 4;
            if (currentY + 12 > pageHeight - 15) { doc.addPage(); currentY = 15; }
            doc.setFont("helvetica", "bold"); doc.setFontSize(7.5); doc.setTextColor(100, 116, 139);
            doc.text("SOURCES & TRAÇABILITÉ", margin + 4, currentY); currentY += 5;
            doc.setFont("helvetica", "normal"); doc.setFontSize(7.5); doc.setTextColor(51, 65, 85);
            for (let i = 0; i < splitSources.length; i++) {
                if (currentY > pageHeight - 15) { doc.addPage(); currentY = 15; }
                doc.text(splitSources[i], margin + 4, currentY);
                currentY += 3.8;
            }
            y = currentY + 10;
        });

        doc.save('rapport-recherche-design.pdf');
    }

    /* ===================== INIT (un seul point d'entrée) ===================== */
    function init() {
        // Thème : sombre par défaut, restaure la préférence
        try { if (localStorage.getItem('theme') === 'light') document.body.classList.remove('dark-mode'); } catch (e) {}

        // Recherche
        const searchForm = $('searchForm');
        if (searchForm) searchForm.addEventListener('submit', function (e) { e.preventDefault(); lancerRecherche(this); });

        // Réponse structurée après rechargement
        restoreAnswer();

        // Modales Bootstrap (une seule instance chacune)
        if (window.bootstrap) {
            const previewEl = $('previewModal'); if (previewEl) bModal = new window.bootstrap.Modal(previewEl);
            const supprEl = $('confirmDeleteModal'); if (supprEl) supprModal = new window.bootstrap.Modal(supprEl);
            const archiveEl = $('confirmArchiveModal'); if (archiveEl) archiveModal = new window.bootstrap.Modal(archiveEl);
            // tooltips
            document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => new window.bootstrap.Tooltip(el));
        }

        // Bouton résumé/description dans la modale
        btnAction = $('btn-generer-resume');
        if (btnAction) {
            btnAction.addEventListener('click', function () {
                const modalDesc = $('modal-description');
                if (this.dataset.state === "description") {
                    if (modalDesc) { modalDesc.innerHTML = markedParse(window.currentResume); enhanceCodeBlocks(modalDesc); }
                    this.innerHTML = '<i class="fa-solid fa-align-left me-1"></i> Description complète';
                    this.dataset.state = "resume";
                } else {
                    if (modalDesc) { modalDesc.innerHTML = markedParse(window.currentDesc); enhanceCodeBlocks(modalDesc); }
                    this.innerHTML = '<i class="fa-solid fa-wand-magic-sparkles me-1"></i> Résumé';
                    this.dataset.state = "description";
                }
            });
        }

        // Bouton copie du bloc de réponse
        const answerCopyBtn = $('answerCopyBtn');
        if (answerCopyBtn) answerCopyBtn.addEventListener('click', function () {
            const content = $('answerContent');
            copyText(content ? content.innerText : '', answerCopyBtn);
        });

        // "Voir le résultat" + titre cliquable
        document.querySelectorAll('.btn-voir-resultat').forEach(btn => btn.addEventListener('click', function (e) { e.preventDefault(); openPreview(this); }));
        document.querySelectorAll('[data-preview-link]').forEach(link => link.addEventListener('click', function (e) {
            e.preventDefault();
            const card = this.closest('.result-card') || this.closest('.preview-item');
            const btn = card ? card.querySelector('.btn-voir-resultat') : null;
            if (btn) btn.click();
        }));

        // Archivage
        const btnConfirmArchive = $('btn-confirm-archive'); if (btnConfirmArchive) btnConfirmArchive.addEventListener('click', confirmerArchivage);

        // Modes exploration / archives
        const toggleViewBtn = $('toggle-view'); if (toggleViewBtn) toggleViewBtn.addEventListener('click', toggleView);
        const toggleArchivesBtn = $('toggle-archives'); if (toggleArchivesBtn) toggleArchivesBtn.addEventListener('click', toggleArchives);

        // Filtres
        const filterInput = $('filterInput'); if (filterInput) filterInput.addEventListener('keyup', debounce(filtrerTableau, 300));
        const filtreHistorique = $('filtreHistorique'); if (filtreHistorique) filtreHistorique.addEventListener('keyup', debounce(filtrerHistoriqueDirect, 150));
        const tagFilters = $('tagFilters');
        if (tagFilters) tagFilters.addEventListener('click', function (e) {
            const bouton = e.target.closest('.filter-btn');
            if (bouton) { e.preventDefault(); filtrerParTag(bouton.getAttribute('data-tag')); }
        });

        // Entrée clavier dans le chat
        const chatInput = $('chat-input');
        if (chatInput) chatInput.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); poserQuestion(); } });

        // Bouton retour en haut
        const backToTop = $('backToTop');
        if (backToTop) {
            backToTop.addEventListener('click', function () { window.scrollTo({ top: 0, behavior: 'smooth' }); });
            window.addEventListener('scroll', function () { backToTop.style.display = (window.scrollY > 300) ? 'block' : 'none'; });
        }

        // Raccourcis clavier (Ctrl+K / Cmd+K, /, Échap)
        initShortcuts();
        // Autocomplétion + suggestions
        initAutocompletion();
        // Suggestions rapides
        initQuickSuggestions();

        // Statut Ollama (une seule sonde + un seul intervalle)
        checkOllamaStatus();
        setInterval(checkOllamaStatus, 10000);
    }

    /* Expose les fonctions utilisées par les attributs onclick inline */
    // Alias `runQuery` -> recherche principale (compat / clarté), sans remplacer `lancerRecherche`
    window.runQuery = lancerRecherche;

    Object.assign(window, {
        toggleDarkMode, ideeDeRechercheIA, relancerRecherche, confirmSuppr, ouvrirModaleArchive,
        lancerRecherche, runQuery: lancerRecherche, startLoaderChrono, stopLoaderChrono,
        desarchiver, clicFavori, copierTexte, updateMetrics, lancerComparaisonIA, copierAnalyse,
        submitPdfForm, partagerAnalyse, lancerBriefingIA, ouvrirModaleBriefing, copierBriefing,
        poserQuestion, auditerFicheActive, lireTexteIA, declencherModeZen, optimiserFicheActive,
        exporterHistoriquePDF, exporterHistoriqueMarkdown, checkOllamaStatus, filtrerTableau, filtrerHistoriqueDirect,
        confirmerArchivage, renderAnswer, enhanceCodeBlocks, debounce, escapeHtml
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else { init(); }

})();

            </script>
        </body>
    </html>
