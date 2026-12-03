<?php
declare(strict_types=1);

/**
 * MDRRMO Response Emergency System
 * Command Center - Incident Details API
 *
 * Endpoint:
 * GET /api/incidents/view.php?id=1
 *
 * Returns one incident and its photo information.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

/**
 * Send JSON response.
 */
function mdrrmoIncidentViewResponse(
    int $statusCode,
    array $payload
): void {
    http_response_code($statusCode);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

/**
 * Handle CORS preflight.
 */
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/**
 * Only GET requests are allowed.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');

    mdrrmoIncidentViewResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET to retrieve an incident.'
    ]);
}

try {

    /**
     * Load PostgreSQL connection helper.
     *
     * Docker structure:
     * /var/www/html/api/incidents/view.php
     * /var/www/src/db_connection.php
     */
    $databaseFile = dirname(__DIR__, 3)
        . '/src/db_connection.php';

    if (
        !is_file($databaseFile) ||
        !is_readable($databaseFile)
    ) {
        throw new RuntimeException(
            'Database connection helper not found or unreadable.'
        );
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() is not defined.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database helper did not return a valid PDO connection.'
        );
    }

    /**
     * Validate incident ID.
     */
    $id = filter_input(
        INPUT_GET,
        'id',
        FILTER_VALIDATE_INT
    );

    if ($id === false || $id === null || $id < 1) {
        mdrrmoIncidentViewResponse(400, [
            'success' => false,
            'message' => 'A valid incident ID is required.'
        ]);
    }

    /**
     * Retrieve incident details.
     *
     * Do not select photo_data here.
     * The actual image is served separately by photo.php.
     */
    $sql = "
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            reported_at,
            updated_at,
            photo_url,
            photo_mime_type,

            CASE
                WHEN photo_data IS NOT NULL
                     AND OCTET_LENGTH(photo_data) > 0
                THEN TRUE
                ELSE FALSE
            END AS has_photo

        FROM public.emergency_incidents
        WHERE incident_id = :incident_id
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':incident_id' => $id
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    /**
     * Check whether incident exists.
     */
    if (!$incident) {
        mdrrmoIncidentViewResponse(404, [
            'success' => false,
            'message' => 'Incident not found.'
        ]);
    }

    /**
     * Convert database values to proper JSON types.
     */
    $incident['incident_id'] = (int)$incident['incident_id'];

    $incident['persons_affected'] =
        (int)$incident['persons_affected'];

    foreach (
        ['latitude', 'longitude', 'gps_accuracy'] as $field
    ) {
        if (
            isset($incident[$field]) &&
            is_numeric($incident[$field])
        ) {
            $incident[$field] = (float)$incident[$field];
        }
    }

    /**
     * Convert PostgreSQL boolean to PHP boolean.
     */
    $incident['has_photo'] = in_array(
        $incident['has_photo'],
        [true, 1, '1', 't', 'true'],
        true
    );

    /**
     * Normalize empty photo URL.
     */
    if (
        !isset($incident['photo_url']) ||
        trim((string)$incident['photo_url']) === ''
    ) {
        $incident['photo_url'] = null;
    }

    /**
     * Return incident details.
     */
    mdrrmoIncidentViewResponse(200, [
        'success' => true,
        'message' => 'Incident details retrieved successfully.',
        'data' => $incident
    ]);

} catch (Throwable $e) {

    /**
     * Log technical details in Render.
     */
    error_log(
        'MDRRMO incident view API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    mdrrmoIncidentViewResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident details. Check the Render server logs.'
    ]);
}
