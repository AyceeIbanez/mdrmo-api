<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Accepts JSON and multipart/form-data requests.
 * Validates emergency information and GPS coordinates.
 * Inserts the incident into public.emergency_incidents.
 * Creates the PostGIS geometry from longitude and latitude.
 */

header('Content-Type: application/json; charset=utf-8');

// Allow the current Hatchable website and the previous website domain.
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
 * Send a JSON response and stop execution.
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

// Handle browser preflight requests.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Only POST requests are accepted.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

try {

    /*
     * Load database connection.
     *
     * Docker structure:
     * /var/www/html/api/incidents/create.php
     * /var/www/src/db_connection.php
     */
    require_once __DIR__ . '/../../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    /*
     * Read JSON or FormData.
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

    // Log received values for debugging in Render.
    error_log('Received Content-Type: ' . $contentType);
    error_log('Received Emergency Type: ' . $emergencyType);

    /*
     * Normalize emergency type.
     * The website uses "Vehicular Accident".
     * The database/API uses "Road Accident".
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
     * Optional photo validation.
     *
     * IMPORTANT:
     * This validates the uploaded photo but does not store it.
     * Permanent photo storage still needs to be implemented.
     */
    if (
        isset($_FILES['photo']) &&
        $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {

        if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'The photo upload failed. Please try again.'
            ]);
        }

        if ((int)$_FILES['photo']['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'The photo must not exceed 5 MB.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($_FILES['photo']['tmp_name']);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if (!in_array($mime, $allowedMimes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Upload a JPEG, PNG, WEBP, or GIF image.'
            ]);
        }
    }

    /*
     * Connect to PostgreSQL.
     */
    $pdo = getDatabaseConnection();

    /*
     * Insert emergency incident.
     *
     * geom uses longitude first, then latitude.
     * photo_url remains NULL until photo storage is connected.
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
            NULL
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':description' => $description,
        ':persons_affected' => $personsAffected,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $accuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'The database did not return the newly created incident.'
        );
    }

    /*
     * Successful response.
     */
    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int)$incident['incident_id'],
        'reported_at' => $incident['reported_at']
    ]);

} catch (Throwable $e) {

    // Detailed errors are recorded in Render logs.
    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}
