<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Accepts JSON and multipart/form-data.
 * Stores incident photos in PostgreSQL BYTEA.
 * Saves the image retrieval URL in photo_url.
 */

header('Content-Type: application/json; charset=utf-8');

$allowedOrigins = [
    'https://mdrrmo-constituents-aedw.hatchable.site',
    'https://mdrrmo-emergency-uyf0.hatchable.site'
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: {$origin}");
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

/**
 * Send JSON response.
 */
function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// Handle browser preflight.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Accept POST only.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

$pdo = null;

try {

    /*
     * Database connection.
     */
    require_once __DIR__ . '/../../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    /*
     * API base URL.
     * Can be overridden using a Render environment variable.
     */
    $apiBaseUrl = rtrim(
        getenv('API_BASE_URL') ?: 'https://mdrmo-api-bx6u.onrender.com',
        '/'
    );

    /*
     * Read JSON or multipart/form-data.
     */
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    if (stripos($contentType, 'application/json') !== false) {

        $rawInput = file_get_contents('php://input');
        $input = json_decode($rawInput, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($input)) {
            respond(400, [
                'success' => false,
                'message' => 'Invalid JSON request.'
            ]);
        }

    } else {
        $input = $_POST;
    }

    /*
     * Extract submitted information.
     */
    $emergencyType = trim(
        (string)($input['emergency_type'] ?? '')
    );

    $description = trim(
        (string)($input['description'] ?? '')
    );

    $personsRaw = $input['persons_affected'] ?? null;
    $latitudeRaw = $input['latitude'] ?? null;
    $longitudeRaw = $input['longitude'] ?? null;
    $accuracyRaw = $input['gps_accuracy'] ?? null;

    error_log('Received Content-Type: ' . $contentType);
    error_log('Received Emergency Type: ' . $emergencyType);
    error_log('Photo received: ' . (isset($_FILES['photo']) ? 'yes' : 'no'));

    /*
     * Normalize emergency type.
     */
    if ($emergencyType === 'Vehicular Accident') {
        $emergencyType = 'Road Accident';
    }

    /*
     * Validate emergency type.
     */
    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other'
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, [
            'success' => false,
            'message' => 'Please select a valid emergency type.',
            'received_emergency_type' => $emergencyType
        ]);
    }

    /*
     * Validate description.
     */
    if ($description === '') {
        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.'
        ]);
    }

    if (strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'The description must not exceed 5000 characters.'
        ]);
    }

    /*
     * Validate persons affected.
     */
    if (
        $personsRaw === null ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    $personsAffected = (int)$personsRaw;

    /*
     * Validate GPS coordinates.
     */
    if (
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.'
        ]);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;

    if (
        $latitude < -90 || $latitude > 90 ||
        $longitude < -180 || $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }

    /*
     * Validate GPS accuracy.
     */
    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {

        if (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    /*
     * Process optional uploaded photo.
     */
    $photoData = null;
    $photoMimeType = null;

    if (isset($_FILES['photo'])) {

        $photo = $_FILES['photo'];

        if ($photo['error'] !== UPLOAD_ERR_NO_FILE) {

            if ($photo['error'] !== UPLOAD_ERR_OK) {
                respond(422, [
                    'success' => false,
                    'message' => 'The photo upload failed. Please try again.'
                ]);
            }

            if (
                (int)$photo['size'] <= 0 ||
                (int)$photo['size'] > 5 * 1024 * 1024
            ) {
                respond(422, [
                    'success' => false,
                    'message' => 'The photo must be greater than 0 bytes and must not exceed 5 MB.'
                ]);
            }

            if (!is_uploaded_file($photo['tmp_name'])) {
                respond(422, [
                    'success' => false,
                    'message' => 'The uploaded photo is invalid.'
                ]);
            }

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detectedMime = $finfo->file($photo['tmp_name']);

            $allowedMimes = [
                'image/jpeg',
                'image/png',
                'image/webp',
                'image/gif'
            ];

            if (!in_array($detectedMime, $allowedMimes, true)) {
                respond(422, [
                    'success' => false,
                    'message' => 'Upload a JPEG, PNG, WEBP, or GIF image.'
                ]);
            }

            if (@getimagesize($photo['tmp_name']) === false) {
                respond(422, [
                    'success' => false,
                    'message' => 'The uploaded file is not a valid image.'
                ]);
            }

            $photoData = file_get_contents($photo['tmp_name']);

            if ($photoData === false) {
                throw new RuntimeException(
                    'Unable to read uploaded photo.'
                );
            }

            $photoMimeType = $detectedMime;
        }
    }

    /*
     * Connect to PostgreSQL.
     */
    $pdo = getDatabaseConnection();

    /*
     * Start transaction.
     */
    $pdo->beginTransaction();

    /*
     * Insert incident and actual image data.
     *
     * photo_url is initially NULL because we need
     * the generated incident_id to construct its URL.
     */
    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            status,
            reported_at,
            updated_at,
            photo_data,
            photo_mime_type,
            photo_url
        )
        VALUES (
            :emergency_type,
            :description,
            :persons_affected,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(:geom_longitude, :geom_latitude),
                4326
            ),
            'Reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP,
            :photo_data,
            :photo_mime_type,
            NULL
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->bindValue(':emergency_type', $emergencyType, PDO::PARAM_STR);
    $stmt->bindValue(':description', $description, PDO::PARAM_STR);
    $stmt->bindValue(':persons_affected', $personsAffected, PDO::PARAM_INT);
    $stmt->bindValue(':latitude', $latitude);
    $stmt->bindValue(':longitude', $longitude);
    $stmt->bindValue(':gps_accuracy', $accuracy);
    $stmt->bindValue(':geom_longitude', $longitude);
    $stmt->bindValue(':geom_latitude', $latitude);

    if ($photoData !== null) {
        $stmt->bindValue(':photo_data', $photoData, PDO::PARAM_LOB);
        $stmt->bindValue(':photo_mime_type', $photoMimeType, PDO::PARAM_STR);
    } else {
        $stmt->bindValue(':photo_data', null, PDO::PARAM_NULL);
        $stmt->bindValue(':photo_mime_type', null, PDO::PARAM_NULL);
    }

    $stmt->execute();

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'The database did not return the newly created incident.'
        );
    }

    $incidentId = (int)$incident['incident_id'];

    /*
     * Generate and save photo URL.
     *
     * Only create a URL when an actual photo was uploaded.
     */
    $photoUrl = null;

    if ($photoData !== null) {

        $photoUrl = $apiBaseUrl .
            '/api/incidents/photo.php?id=' . $incidentId;

        $updatePhotoUrl = $pdo->prepare("
            UPDATE public.emergency_incidents
            SET photo_url = :photo_url,
                updated_at = CURRENT_TIMESTAMP
            WHERE incident_id = :incident_id
        ");

        $updatePhotoUrl->execute([
            ':photo_url' => $photoUrl,
            ':incident_id' => $incidentId
        ]);
    }

    /*
     * Commit incident and photo URL.
     */
    $pdo->commit();

    error_log(
        'Incident saved. ID: ' . $incidentId .
        '; Photo saved: ' . ($photoData !== null ? 'yes' : 'no') .
        '; Photo URL: ' . ($photoUrl ?? 'none')
    );

    /*
     * Successful response.
     */
    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => $incidentId,
        'reported_at' => $incident['reported_at'],
        'photo_uploaded' => $photoData !== null,
        'photo_url' => $photoUrl
    ]);

} catch (Throwable $e) {

    if (
        $pdo instanceof PDO &&
        $pdo->inTransaction()
    ) {
        $pdo->rollBack();
    }

    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}
