<?php
require_once __DIR__ . '/vendor/autoload.php';

use Dompdf\Dompdf;

/**
 * Normalise une liste de sources pour l'affichage et les exports.
 * Format accepté : JSON [{titre,url,extrait,date,modele}, ...] ou tableau PHP.
 */
function exporter_normaliser_sources($brut, array $meta = []): array {
    $liste = [];
    if (is_array($brut)) {
        $liste = $brut;
    } elseif (is_string($brut) && trim($brut) !== '') {
        $decode = json_decode($brut, true);
        if (is_array($decode)) {
            $liste = $decode;
        }
    }
    $dateFallback = trim((string)($meta['date'] ?? ''));
    $modeleFallback = trim((string)($meta['modele'] ?? ''));

    $sources = [];
    foreach ($liste as $item) {
        if (!is_array($item)) {
            if (is_string($item) && trim($item) !== '') {
                $sources[] = [
                    'titre' => '',
                    'url' => trim($item),
                    'extrait' => '',
                    'date' => $dateFallback,
                    'modele' => $modeleFallback,
                ];
            }
            continue;
        }
        $source = [
            'titre' => trim((string)($item['titre'] ?? $item['title'] ?? $item['nom'] ?? '')),
            'url' => trim((string)($item['url'] ?? $item['source_url'] ?? $item['lien'] ?? '')),
            'extrait' => trim((string)($item['extrait'] ?? $item['snippet'] ?? $item['excerpt'] ?? $item['content'] ?? '')),
            'date' => trim((string)($item['date'] ?? $item['date_source'] ?? $item['date_acces'] ?? $item['date_creation'] ?? $dateFallback)),
            'modele' => trim((string)($item['modele'] ?? $item['model'] ?? $modeleFallback)),
        ];
        if ($source['titre'] === '' && $source['url'] === '' && $source['extrait'] === '') {
            continue;
        }
        $sources[] = $source;
    }
    return $sources;
}

/**
 * Lit et normalise les sources transmises par le formulaire web d'export.
 * Format attendu : sources_json = JSON [{titre,url,extrait,date,modele}, ...].
 */
function exporter_lire_sources(): array {
    return exporter_normaliser_sources(
        $_POST['sources_json'] ?? $_POST['sources'] ?? null,
        [
            'date' => $_POST['date'] ?? '',
            'modele' => $_POST['modele'] ?? '',
        ]
    );
}

function exporter_sources_markdown(array $sources, array $meta = []): string {
    $lignes = ["## Sources & traçabilité", ""];
    if (empty($sources)) {
        $lignes[] = "Aucune source enregistrée pour cette entrée.";
        $date = trim((string)($meta['date'] ?? ($_POST['date'] ?? '')));
        $modele = trim((string)($meta['modele'] ?? ($_POST['modele'] ?? '')));
        if ($date !== '' || $modele !== '') {
            $lignes[] = "Entrée du " . ($date !== '' ? $date : 'date inconnue') . ($modele !== '' ? " · Modèle : $modele" : '');
        }
        return implode("\n", $lignes);
    }
    foreach ($sources as $i => $s) {
        $metaLigne = implode(' · ', array_filter([$s['date'] ?? '', $s['modele'] ?? ''], static fn($v) => $v !== ''));
        $ligne = '[' . ($i + 1) . '] ' . (($s['titre'] ?? '') !== '' ? $s['titre'] : 'Source sans titre');
        if (($s['url'] ?? '') !== '') {
            $ligne .= ' — ' . $s['url'];
        }
        if ($metaLigne !== '') {
            $ligne .= ' (' . $metaLigne . ')';
        }
        $lignes[] = $ligne;
        if (($s['extrait'] ?? '') !== '') {
            $lignes[] = '    Extrait : ' . $s['extrait'];
        }
        $lignes[] = '';
    }
    return rtrim(implode("\n", $lignes));
}

function exporter_sources_html(array $sources, array $meta = []): string {
    $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<section class="sources-tracabilite" style="margin-top:18px;padding-top:10px;border-top:2px solid #3b82f6;">';
    $html .= '<h2 style="font-size:13px;color:#0f172a;margin:0 0 8px;">Sources &amp; traçabilité</h2>';
    if (empty($sources)) {
        $html .= '<p style="font-size:9px;color:#475569;margin:0;">Aucune source enregistrée pour cette entrée.</p>';
        $date = trim((string)($meta['date'] ?? ($_POST['date'] ?? '')));
        $modele = trim((string)($meta['modele'] ?? ($_POST['modele'] ?? '')));
        if ($date !== '' || $modele !== '') {
            $html .= '<p style="font-size:8px;color:#64748b;margin:4px 0 0;">Entrée du ' . $e($date !== '' ? $date : 'date inconnue')
                . ($modele !== '' ? ' · Modèle : ' . $e($modele) : '') . '</p>';
        }
    } else {
        $html .= '<ol style="margin:0;padding-left:18px;font-size:9px;color:#334155;">';
        foreach ($sources as $i => $s) {
            $html .= '<li style="margin-bottom:6px;" value="' . ($i + 1) . '">';
            $html .= '<strong>[' . ($i + 1) . '] ' . $e(($s['titre'] ?? '') !== '' ? $s['titre'] : 'Source sans titre') . '</strong>';
            if (($s['url'] ?? '') !== '') {
                $html .= '<br><span style="color:#0369a1;word-break:break-all;">' . $e($s['url']) . '</span>';
            }
            $metaLigne = array_filter([$s['date'] ?? '', $s['modele'] ?? ''], static fn($v) => $v !== '');
            if ($metaLigne) {
                $html .= '<br><span style="color:#64748b;">' . $e(implode(' · ', $metaLigne)) . '</span>';
            }
            if (($s['extrait'] ?? '') !== '') {
                $html .= '<br><span style="color:#475569;">Extrait : ' . $e($s['extrait']) . '</span>';
            }
            $html .= '</li>';
        }
        $html .= '</ol>';
    }
    $html .= '</section>';
    return $html;
}

function exporter_construire_markdown(string $markdown, array $sources, array $meta = []): string {
    if (stripos($markdown, '## Sources & traçabilité') === false) {
        $markdown = rtrim($markdown) . "\n\n" . exporter_sources_markdown($sources, $meta) . "\n";
    }
    return $markdown;
}

function exporter_construire_document_html(string $contenu, array $sources, array $meta = []): string {
    if (stripos($contenu, 'Sources &amp; traçabilité') === false && stripos($contenu, 'Sources & traçabilité') === false) {
        $contenu .= exporter_sources_html($sources, $meta);
    }
    return '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
        . '<style>body{font-family:DejaVu Sans,sans-serif;font-size:10px;color:#1e293b;}'
        . 'h1,h2,h3{color:#0f172a;}img{max-width:100%;}pre{white-space:pre-wrap;}</style>'
        . '</head><body>' . $contenu . '</body></html>';
}

/** Conversion Markdown minimale (titres, listes, code, gras, inline code) pour les exports PDF CLI. */
function exporter_markdown_en_html(string $markdown): string {
    $inline = static function (string $texte): string {
        $html = htmlspecialchars($texte, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = preg_replace('/`([^`]+)`/', '<code>$1</code>', $html) ?? $html;
        $html = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $html) ?? $html;
        return $html;
    };

    $lignes = preg_split('/\R/', $markdown) ?: [];
    $html = '';
    $liste = null;
    $code = false;
    $codeBuffer = '';

    $fermerListe = static function () use (&$html, &$liste): void {
        if ($liste !== null) {
            $html .= '</' . $liste . '>';
            $liste = null;
        }
    };

    foreach ($lignes as $ligne) {
        if (preg_match('/^\s*```/', $ligne)) {
            $fermerListe();
            if (!$code) {
                $code = true;
                $codeBuffer = '';
            } else {
                $html .= '<pre><code>' . htmlspecialchars($codeBuffer, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code></pre>';
                $code = false;
            }
            continue;
        }
        if ($code) {
            $codeBuffer .= $ligne . "\n";
            continue;
        }
        $trim = trim($ligne);
        if ($trim === '') {
            $fermerListe();
            continue;
        }
        if (preg_match('/^(#{1,3})\s+(.+)$/', $trim, $m)) {
            $fermerListe();
            $niveau = strlen($m[1]);
            $html .= '<h' . $niveau . '>' . $inline($m[2]) . '</h' . $niveau . '>';
            continue;
        }
        if (preg_match('/^[-*]\s+(.+)$/', $trim, $m)) {
            if ($liste !== 'ul') {
                $fermerListe();
                $html .= '<ul>';
                $liste = 'ul';
            }
            $html .= '<li>' . $inline($m[1]) . '</li>';
            continue;
        }
        if (preg_match('/^\d+\.\s+(.+)$/', $trim, $m)) {
            if ($liste !== 'ol') {
                $fermerListe();
                $html .= '<ol>';
                $liste = 'ol';
            }
            $html .= '<li>' . $inline($m[1]) . '</li>';
            continue;
        }
        $fermerListe();
        $html .= '<p>' . $inline($trim) . '</p>';
    }
    if ($code) {
        $html .= '<pre><code>' . htmlspecialchars($codeBuffer, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code></pre>';
    }
    $fermerListe();
    return $html;
}

function exporter_pdf_depuis_html(string $html): string {
    $dompdf = new Dompdf(['isRemoteEnabled' => false]);
    $dompdf->loadHtml($html, 'UTF-8');
    $dompdf->render();
    return $dompdf->output();
}

// Exécution de l'endpoint web uniquement hors CLI.
if (PHP_SAPI !== 'cli') {
    $sources = exporter_lire_sources();

    // Export Markdown
    if (isset($_POST['markdown_content'])) {
        $markdown = exporter_construire_markdown(
            (string)$_POST['markdown_content'],
            $sources,
            ['date' => $_POST['date'] ?? '', 'modele' => $_POST['modele'] ?? '']
        );
        $nomFichier = preg_replace('/[^a-zA-Z0-9._-]+/', '-', (string)($_POST['filename'] ?? 'rapport-recherche.md'));
        if ($nomFichier === '' || !str_ends_with($nomFichier, '.md')) {
            $nomFichier = 'rapport-recherche.md';
        }
        header('Content-Type: text/markdown; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $nomFichier . '"');
        echo $markdown;
        exit;
    }

    // Export PDF via Dompdf
    if (isset($_POST['html_content'])) {
        $html = exporter_construire_document_html(
            (string)$_POST['html_content'],
            $sources,
            ['date' => $_POST['date'] ?? '', 'modele' => $_POST['modele'] ?? '']
        );
        $dompdf = new Dompdf();
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();
        $nomFichier = preg_replace('/[^a-zA-Z0-9._-]+/', '-', (string)($_POST['filename'] ?? 'comparaison.pdf'));
        if ($nomFichier === '' || !str_ends_with($nomFichier, '.pdf')) {
            $nomFichier = 'comparaison.pdf';
        }
        $dompdf->stream($nomFichier, ['Attachment' => true]);
        exit;
    }

    die("Aucun contenu à exporter.");
}
