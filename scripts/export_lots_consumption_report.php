<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use Doctrine\DBAL\DriverManager;
use Symfony\Component\Dotenv\Dotenv;

$projectDir = dirname(__DIR__);
$dotenv = new Dotenv();
foreach ([$projectDir . '/.env', $projectDir . '/.env.local'] as $file) {
    if (is_file($file)) {
        $dotenv->loadEnv($file);
    }
}

$databaseUrl = $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL') ?: null;
if ($databaseUrl === null) {
    fwrite(STDERR, "DATABASE_URL introuvable.\n");
    exit(1);
}

$years = [2022, 2023, 2024, 2025];
$lots = ['106', '109', '115', '129'];
$outPath = $argv[1] ?? ($projectDir . '/exports/etat_consommations_lots_106_109_115_129_2022_2025.csv');

$conn = DriverManager::getConnection(['url' => $databaseUrl]);
$hasIndexReelReference = (bool) $conn->fetchOne(
    'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :table AND column_name = :column',
    ['table' => 'releve_item', 'column' => 'index_reel_reference']
);
$indexReelReferenceSelect = $hasIndexReelReference ? 'ri.index_reel_reference' : 'NULL AS index_reel_reference';

$sql = <<<SQL
SELECT
    r.annee,
    l.numero_lot,
    COALESCE(
        NULLIF(TRIM(CONCAT(COALESCE(c_active.prenom, ''), ' ', COALESCE(c_active.nom, ''))), ''),
        NULLIF(TRIM(CONCAT(COALESCE(c_legacy.prenom, ''), ' ', COALESCE(c_legacy.nom, ''))), ''),
        'N/A'
    ) AS coproprietaire,
    c.type AS nature,
    c.emplacement,
    COALESCE(ri.numero_compteur, c.numero_serie, CONCAT('#', c.id)) AS numero_compteur,
    ri.index_n1,
    ri.index_n,
    {$indexReelReferenceSelect},
    ri.index_virtuel,
    ri.index_compteur_demonte,
    ri.index_nouveau_compteur,
    ri.consommation,
    ri.forfait,
    er.code AS etat_code,
    er.libelle AS etat_libelle,
    ri.commentaire
FROM releve_new r
INNER JOIN lot l ON l.id = r.lot_id
INNER JOIN releve_item ri ON ri.releve_id = r.id
INNER JOIN compteur c ON c.id = ri.compteur_id
LEFT JOIN etat_compteur er ON er.id = ri.etat_id
LEFT JOIN lot_coproprietaire lc_active
    ON lc_active.lot_id = l.id
   AND lc_active.date_debut <= MAKEDATE(r.annee + 1, 1) - INTERVAL 1 DAY
   AND (lc_active.date_fin IS NULL OR lc_active.date_fin >= MAKEDATE(r.annee + 1, 1) - INTERVAL 1 DAY)
LEFT JOIN coproprietaire c_active ON c_active.id = lc_active.coproprietaire_id
LEFT JOIN coproprietaire c_legacy ON c_legacy.id = l.coproprietaire_id
WHERE r.annee IN (:years)
  AND l.numero_lot IN (:lots)
ORDER BY
    r.annee,
    CAST(l.numero_lot AS UNSIGNED),
    CASE c.type WHEN 'EC' THEN 1 WHEN 'EF' THEN 2 ELSE 3 END,
    CASE
        WHEN LOWER(c.emplacement) LIKE '%cuisine%' THEN 1
        WHEN LOWER(c.emplacement) LIKE '%salle%' OR LOWER(c.emplacement) LIKE '%sdb%' THEN 2
        ELSE 3
    END,
    c.id
SQL;

$rows = $conn->executeQuery(
    $sql,
    ['years' => $years, 'lots' => $lots],
    ['years' => Doctrine\DBAL\ArrayParameterType::INTEGER, 'lots' => Doctrine\DBAL\ArrayParameterType::STRING]
)->fetchAllAssociative();

if (!is_dir(dirname($outPath))) {
    mkdir(dirname($outPath), 0775, true);
}

$headers = [
    'annee',
    'numero_lot',
    'coproprietaire',
    'nature',
    'emplacement',
    'numero_compteur',
    'index_n1',
    'index_n',
    'index_reel_reference',
    'index_virtuel',
    'index_compteur_demonte',
    'index_nouveau_compteur',
    'consommation',
    'forfait_applique',
    'forfait_valeur',
    'etat',
    'commentaire',
];

$fh = fopen($outPath, 'wb');
if (!$fh) {
    fwrite(STDERR, "Impossible d'ecrire {$outPath}\n");
    exit(1);
}

fputcsv($fh, $headers, ';');
foreach ($rows as $row) {
    $consommation = $row['consommation'] !== null ? (float) $row['consommation'] : null;
    $forfait = (int) ($row['forfait'] ?? 0) === 1;
    fputcsv($fh, [
        $row['annee'],
        $row['numero_lot'],
        $row['coproprietaire'],
        $row['nature'],
        $row['emplacement'],
        $row['numero_compteur'],
        $row['index_n1'],
        $row['index_n'],
        $row['index_reel_reference'] ?? '',
        $row['index_virtuel'] ?? '',
        $row['index_compteur_demonte'] ?? '',
        $row['index_nouveau_compteur'] ?? '',
        $consommation !== null ? number_format($consommation, 3, '.', '') : '',
        $forfait ? 'oui' : 'non',
        $forfait && $consommation !== null ? number_format($consommation, 3, '.', '') : '',
        trim((string) ($row['etat_libelle'] ?: $row['etat_code'] ?: '')),
        $row['commentaire'] ?? '',
    ], ';');
}
fclose($fh);

printf("Lignes exportees: %d\n", count($rows));
printf("Fichier: %s\n", $outPath);
