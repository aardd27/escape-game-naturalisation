<?php

declare(strict_types=1);

require_once __DIR__ . '/flight/Flight.php';

Flight::set('flight.views.path', __DIR__ . '/views');

// Erreurs retournées en JSON propre sur les routes /api (évite JSON.parse unexpected character)
Flight::map('error', function (Throwable $ex): void {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    error_log(sprintf('[API] %s in %s:%d', $ex->getMessage(), $ex->getFile(), $ex->getLine()));

    if (str_starts_with($path, '/api')) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'error' => $ex->getMessage(),
            'file' => basename($ex->getFile()),
            'line' => $ex->getLine(),
        ], JSON_UNESCAPED_UNICODE);
        return;
    }

    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Erreur interne du serveur : ' . $ex->getMessage();
});

// En-têtes CORS et JSON pour les routes /api
Flight::before('start', function (): void {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if (str_starts_with($path, '/api')) {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Content-Type: application/json; charset=utf-8');
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }
});

function getPdo(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = getenv('DB_HOST') ?: 'db';
    $port = getenv('DB_PORT') ?: '5432';
    $dbname = getenv('DB_NAME') ?: 'mydb';
    $user = getenv('DB_USER') ?: 'postgres';
    $pass = getenv('DB_PASS') ?: 'postgres';

    $pdo = new PDO(
        "pgsql:host={$host};port={$port};dbname={$dbname}",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    return $pdo;
}

function parsePgIntArray(mixed $raw, array $fallback): array
{
    if (!is_string($raw) || $raw === '') {
        return $fallback;
    }
    $trimmed = trim($raw, '{}');
    if ($trimmed === '') {
        return $fallback;
    }
    return array_map('intval', explode(',', $trimmed));
}

function getJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw !== false && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }

    $data = Flight::request()->data;
    if (is_object($data) && method_exists($data, 'getData')) {
        return $data->getData();
    }
    return is_array($data) ? $data : [];
}

function formatObjetRow(array $row, bool $includeSecret = false): array
{
    $description = isset($row['description']) && $row['description'] !== null
        ? (string) $row['description']
        : null;

    return [
        'id' => (int) $row['objet_id'],
        'nom' => (string) $row['objet_nom'],
        // Conservé en miroir de description pour compatibilité avec accueil.php
        'sous_nom' => $description,
        'type_objet' => (string) $row['type_objet'],
        'min_zoom_visible' => (int) $row['min_zoom_visible'],
        'depart' => (bool) $row['depart'],
        'est_final' => (bool) $row['est_final'],
        'longitude' => (float) $row['longitude'],
        'latitude' => (float) $row['latitude'],
        // Ne pas exposer les codes dans les réponses publiques de la carte
        'code_secret' => $includeSecret && isset($row['code_secret']) && $row['code_secret'] !== null
            ? (string) $row['code_secret']
            : null,
        'code_requis' => $includeSecret && isset($row['code_requis']) && $row['code_requis'] !== null
            ? (string) $row['code_requis']
            : null,
        'objet_requis_id' => isset($row['objet_requis_id']) && $row['objet_requis_id'] !== null
            ? (int) $row['objet_requis_id']
            : null,
        'objet_libere_id' => isset($row['objet_libere_id']) && $row['objet_libere_id'] !== null
            ? (int) $row['objet_libere_id']
            : null,
        'indice' => isset($row['indice']) && $row['indice'] !== null
            ? (string) $row['indice']
            : null,
        'description' => $description,
        'icone' => [
            'id' => (int) $row['icone_id'],
            'url' => (string) $row['icone_url'],
            'taille' => parsePgIntArray($row['icone_taille'] ?? null, [52, 52]),
            'position' => parsePgIntArray($row['icone_ancre'] ?? null, [26, 52]),
        ],
    ];
}

function fetchObjetById(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('
        SELECT
            o.id AS objet_id,
            o.nom AS objet_nom,
            o.type_objet,
            o.min_zoom_visible,
            o.depart,
            o.est_final,
            ST_X(o.geom)::float8 AS longitude,
            ST_Y(o.geom)::float8 AS latitude,
            o.code_secret,
            o.code_requis,
            o.objet_requis_id,
            o.objet_libere_id,
            o.indice,
            o.description,
            i.id AS icone_id,
            i.url AS icone_url,
            i.taille AS icone_taille,
            i.position AS icone_ancre
        FROM objet o
        JOIN icone i ON o.icone_id = i.id
        WHERE o.id = :id
    ');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();

    return $row ?: null;
}

// Page d'accueil HTML (Vue.js + Leaflet)
Flight::route('GET /', function (): void {
    Flight::render('accueil');
});

// Objets de départ (ou ?id=N)
Flight::route('GET /api/objets', function (): void {
    $pdo = getPdo();
    $query = Flight::request()->query;

    if (isset($query['id'])) {
        $idRaw = (string) $query['id'];
        if (!ctype_digit($idRaw) || (int) $idRaw <= 0) {
            Flight::json(['error' => 'Paramètre id invalide'], 400);
            return;
        }
        $row = fetchObjetById($pdo, (int) $idRaw);
        if (!$row) {
            Flight::json(['error' => 'Objet introuvable'], 404);
            return;
        }
        Flight::json(formatObjetRow($row, false));
        return;
    }

    $stmt = $pdo->query('
        SELECT
            o.id AS objet_id,
            o.nom AS objet_nom,
            o.type_objet,
            o.min_zoom_visible,
            o.depart,
            o.est_final,
            ST_X(o.geom)::float8 AS longitude,
            ST_Y(o.geom)::float8 AS latitude,
            o.objet_requis_id,
            o.objet_libere_id,
            o.indice,
            o.description,
            i.id AS icone_id,
            i.url AS icone_url,
            i.taille AS icone_taille,
            i.position AS icone_ancre
        FROM objet o
        JOIN icone i ON o.icone_id = i.id
        WHERE o.depart = TRUE
        ORDER BY o.id ASC
    ');
    $rows = $stmt->fetchAll();

    Flight::json(array_map(static fn(array $r): array => formatObjetRow($r, false), $rows));
});

// Détails d'un objet par identifiant
Flight::route('GET /api/objets/@id:[0-9]+', function (string $id): void {
    $pdo = getPdo();
    $row = fetchObjetById($pdo, (int) $id);
    if (!$row) {
        Flight::json(['error' => 'Objet introuvable'], 404);
        return;
    }

    Flight::json(formatObjetRow($row, false));
});

// Vérifier un code à 4 chiffres pour un objet bloqué par code
Flight::route('POST /api/objets/@id:[0-9]+/verifier-code', function (string $id): void {
    $pdo = getPdo();
    $objet = fetchObjetById($pdo, (int) $id);
    if (!$objet) {
        Flight::json(['valide' => false, 'message' => 'Objet introuvable'], 404);
        return;
    }

    $body = getJsonBody();
    $codeSaisi = trim((string) ($body['code'] ?? ''));
    $codeAttendu = trim((string) ($objet['code_requis'] ?? ''));

    if ($codeAttendu === '' || $codeSaisi !== $codeAttendu) {
        Flight::json([
            'valide' => false,
            'message' => 'Code incorrect. Vérifiez votre indice et réessayez.',
        ]);
        return;
    }

    $objetLibere = null;
    if (!empty($objet['objet_libere_id'])) {
        $libereRow = fetchObjetById($pdo, (int) $objet['objet_libere_id']);
        if ($libereRow) {
            $objetLibere = formatObjetRow($libereRow, false);
        }
    }

    Flight::json([
        'valide' => true,
        'message' => 'Code validé.',
        'objet_libere' => $objetLibere,
    ]);
});

// Débloquer un objet bloqué par un autre objet de l'inventaire
Flight::route('POST /api/objets/@id:[0-9]+/debloquer-objet', function (string $id): void {
    $pdo = getPdo();
    $objet = fetchObjetById($pdo, (int) $id);
    if (!$objet) {
        Flight::json(['debloque' => false, 'message' => 'Objet introuvable'], 404);
        return;
    }

    $body = getJsonBody();
    $objetSelectionneId = isset($body['objet_id']) && $body['objet_id'] !== null ? (int) $body['objet_id'] : null;
    $requisId = $objet['objet_requis_id'] !== null ? (int) $objet['objet_requis_id'] : null;

    if ($requisId !== null && $objetSelectionneId === $requisId) {
        $objetLibere = null;
        if (!empty($objet['objet_libere_id'])) {
            $libereRow = fetchObjetById($pdo, (int) $objet['objet_libere_id']);
            if ($libereRow) {
                $objetLibere = formatObjetRow($libereRow, false);
            }
        }
        Flight::json([
            'debloque' => true,
            'objet_libere' => $objetLibere,
        ]);
        return;
    }

    $objetRequis = null;
    if ($requisId !== null) {
        $reqRow = fetchObjetById($pdo, $requisId);
        if ($reqRow) {
            $objetRequis = formatObjetRow($reqRow, false);
        }
    }

    Flight::json([
        'debloque' => false,
        'objet_requis' => $objetRequis,
        'indice' => $objet['indice'] ?? 'Sélectionnez le bon objet dans votre inventaire.',
    ]);
});

// Top 10 scores
Flight::route('GET /api/scores', function (): void {
    $pdo = getPdo();
    $stmt = $pdo->query('
        SELECT id, pseudo, score, duree_secondes, nb_activations_heatmap, date_enregistrement
        FROM score
        ORDER BY score DESC, duree_secondes ASC, id ASC
        LIMIT 10
    ');
    $scores = array_map(static function (array $r): array {
        return [
            'id' => (int) $r['id'],
            'pseudo' => (string) $r['pseudo'],
            'score' => (int) $r['score'],
            'duree_secondes' => (int) $r['duree_secondes'],
            'nb_activations_heatmap' => (int) $r['nb_activations_heatmap'],
            'date_enregistrement' => (string) $r['date_enregistrement'],
        ];
    }, $stmt->fetchAll());

    Flight::json($scores);
});

// Enregistrer un score
Flight::route('POST /api/scores', function (): void {
    $pdo = getPdo();
    $body = getJsonBody();

    $pseudo = trim((string) ($body['pseudo'] ?? ''));
    if ($pseudo === '' || mb_strlen($pseudo) > 60) {
        Flight::json(['error' => 'Pseudo invalide'], 400);
        return;
    }

    $score = max(0, (int) ($body['score'] ?? 0));
    $duree = max(0, (int) ($body['duree_secondes'] ?? 0));
    $heatmap = max(0, (int) ($body['nb_activations_heatmap'] ?? 0));

    $stmt = $pdo->prepare('
        INSERT INTO score (pseudo, score, duree_secondes, nb_activations_heatmap)
        VALUES (:pseudo, :score, :duree, :heatmap)
        RETURNING id, pseudo, score, duree_secondes, nb_activations_heatmap, date_enregistrement
    ');
    $stmt->execute([
        ':pseudo' => $pseudo,
        ':score' => $score,
        ':duree' => $duree,
        ':heatmap' => $heatmap,
    ]);
    $saved = $stmt->fetch();

    Flight::json([
        'success' => true,
        'data' => [
            'id' => (int) $saved['id'],
            'pseudo' => (string) $saved['pseudo'],
            'score' => (int) $saved['score'],
            'duree_secondes' => (int) $saved['duree_secondes'],
            'nb_activations_heatmap' => (int) $saved['nb_activations_heatmap'],
            'date_enregistrement' => (string) $saved['date_enregistrement'],
        ],
    ], 201);
});

Flight::start();
