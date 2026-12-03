<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 *
 * POST /api/incidents/create.php
 *
 * Accepts:
 * - Incident details
 * - Optional image upload
 *
 * Stores images directly in PostgreSQL BYTEA.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

function sendResponse(int $statusCode, array $data): void
{
    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

// Handle browser preflight request.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');

    sendResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use POST.'
    ]);
}

try {
    // -------------------------------------------------
    // 1. DATABASE CONNECTION
    // -------------------------------------------------

    $databaseFile = dirname(__DIR__, 3) . '/src/db_connection.php';

    if (!file_exists($databaseFile)) {
        throw new RuntimeException(
            'Database connection file not found: ' . $databaseFile
        );
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() was not found.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database connection is invalid.'
        );
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // -------------------------------------------------
    // 2. READ REQUEST DATA
    // -------------------------------------------------

    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    if (stripos($contentType, 'application/json') !== false) {
        $rawInput = file_get_contents('php://input');
        $input = json_decode($rawInput ?: '{}', true);

        if (!is_array($input)) {
            sendResponse(400, [
                'success' => false,
                'message' => 'Invalid JSON request.'
            ]);
        }
    } else {
        // FormData / multipart/form-data
        $input = $_POST;
    }

    // Detect requests rejected because of PHP post_max_size.
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    $postMaxSize = trim((string)ini_get('post_max_size'));

    if (
        $contentLength > 0 &&
        empty($_POST) &&
        empty($_FILES) &&
        $postMaxSize !== '' &&
        $contentLength > parseSizeToBytes($postMaxSize)
    ) {
        sendResponse(413, [
            'success' => false,
            'message' => 'The submitted request exceeds the PHP upload limit.'
        ]);
    }

    // -------------------------------------------------
    // 3. VALIDATE INCIDENT DETAILS
    // -------------------------------------------------

    $emergencyType = trim((string)($input['emergency_type'] ?? ''));
    $description = trim((string)($input['description'] ?? ''));

    $personsAffected = filter_var(
        $input['persons_affected'] ?? null,
        FILTER_VALIDATE_INT
    );

    $latitude = $input['latitude'] ?? null;
    $longitude = $input['longitude'] ?? null;
    $gpsAccuracy = $input['gps_accuracy'] ?? null;

    if ($emergencyType === '') {
        sendResponse(400, [
            'success' => false,
            'message' => 'Emergency type is required.'
        ]);
    }

    if ($description === '') {
        sendResponse(400, [
            'success' => false,
            'message' => 'Incident description is required.'
        ]);
    }

    if ($personsAffected === false || $personsAffected === null || $personsAffected < 0) {
        sendResponse(400, [
            'success' => false,
            'message' => 'Persons affected must be a non-negative integer.'
        ]);
    }

    if (
        !is_numeric($latitude) ||
        (float)$latitude < -90 ||
        (float)$latitude > 90
    ) {
        sendResponse(400, [
            'success' => false,
            'message' => 'Invalid latitude.'
        ]);
    }

    if (
        !is_numeric($longitude) ||
        (float)$longitude < -180 ||
        (float)$longitude > 180
    ) {
        sendResponse(400, [
            'success' => false,
            'message' => 'Invalid longitude.'
        ]);
    }

    if (
        $gpsAccuracy !== null &&
        $gpsAccuracy !== '' &&
        !is_numeric($gpsAccuracy)
    ) {
        sendResponse(400, [
            'success' => false,
            'message' => 'Invalid GPS accuracy.'
        ]);
    }

    $latitude = (float)$latitude;
    $longitude = (float)$longitude;

    $gpsAccuracy = (
        $gpsAccuracy === null || $gpsAccuracy === ''
    ) ? null : (float)$gpsAccuracy;

    // Match the emergency type to the expected database value.
    if (strcasecmp($emergencyType, 'Vehicular Accident') === 0) {
        $emergencyType = 'Road Accident';
    }

    // -------------------------------------------------
    // 4. RECEIVE AND VALIDATE OPTIONAL PHOTO
    // -------------------------------------------------

    $photoData = null;
    $photoMimeType = null;
    $photoUploaded = false;

    if (isset($_FILES['photo'])) {
        $photo = $_FILES['photo'];

        $uploadError = (int)($photo['error'] ?? UPLOAD_ERR_NO_FILE);

        if ($uploadError !== UPLOAD_ERR_NO_FILE) {

            if ($uploadError !== UPLOAD_ERR_OK) {
                $uploadMessages = [
                    UPLOAD_ERR_INI_SIZE =>
                        'The image exceeds the server upload_max_filesize limit.',
                    UPLOAD_ERR_FORM_SIZE =>
                        'The image exceeds the allowed form upload size.',
                    UPLOAD_ERR_PARTIAL =>
                        'The image was only partially uploaded.',
                    UPLOAD_ERR_NO_TMP_DIR =>
                        'The server temporary upload directory is missing.',
                    UPLOAD_ERR_CANT_WRITE =>
                        'The server could not write the uploaded image.',
                    UPLOAD_ERR_EXTENSION =>
                        'A PHP extension stopped the image upload.'
                ];

                $message = $uploadMessages[$uploadError]
                    ?? 'The image upload failed.';

                error_log(
                    'MDRRMO photo upload error: ' .
                    $uploadError . ' - ' . $message
                );

                sendResponse(400, [
                    'success' => false,
                    'message' => $message,
                    'upload_error_code' => $uploadError
                ]);
            }

            $temporaryPath = $photo['tmp_name'] ?? '';
            $photoSize = (int)($photo['size'] ?? 0);

            if (
                $temporaryPath === '' ||
                !is_uploaded_file($temporaryPath)
            ) {
                sendResponse(400, [
                    'success' => false,
                    'message' => 'The uploaded image could not be received by the server.'
                ]);
            }

            // Maximum file size: 5 MB.
            $maximumPhotoSize = 5 * 1024 * 1024;

            if ($photoSize <= 0 || $photoSize > $maximumPhotoSize) {
                sendResponse(400, [
                    'success' => false,
                    'message' => 'Image must be greater than 0 bytes and no larger than 5 MB.'
                ]);
            }

            // Detect actual MIME type from file contents.
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detectedMime = $finfo->file($temporaryPath);

            $allowedMimeTypes = [
                'image/jpeg',
                'image/png',
                'image/webp',
                'image/gif'
            ];

            if (!in_array($detectedMime, $allowedMimeTypes, true)) {
                sendResponse(400, [
                    'success' => false,
                    'message' => 'Only JPEG, PNG, WEBP, and GIF images are allowed.'
                ]);
            }

            // Confirm that the uploaded file is a valid image.
            if (@getimagesize($temporaryPath) === false) {
                sendResponse(400, [
                    'success' => false,
                    'message' => 'The uploaded file is not a valid image.'
                ]);
            }

            $photoData = file_get_contents($temporaryPath);

            if ($photoData === false || $photoData === '') {
                throw new RuntimeException(
                    'Unable to read the uploaded image.'
                );
            }

            $photoMimeType = $detectedMime;
            $photoUploaded = true;

            error_log(
                'MDRRMO photo received successfully. Size: ' .
                strlen($photoData) . ' bytes; MIME: ' . $photoMimeType
            );
        }
    }

    // -------------------------------------------------
    // 5. SAVE INCIDENT AND PHOTO IN POSTGRESQL
    // -------------------------------------------------

    $pdo->beginTransaction();

    /*
     * decode(:photo_hex, 'hex') converts the hexadecimal
     * image data into PostgreSQL BYTEA.
     *
     * This avoids relying on filesystem storage.
     */

    $photoHex = $photoData !== null
        ? bin2hex($photoData)
        : null;

    $insertSql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            geom,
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
            'Reported',
            ST_SetSRID(
                ST_MakePoint(:longitude, :latitude),
                4326
            ),
            CASE
                WHEN CAST(:photo_hex AS TEXT) IS NULL THEN NULL
                ELSE decode(:photo_hex, 'hex')
            END,
            :photo_mime_type,
            NULL
        )
        RETURNING incident_id, reported_at
    ";

    $insertStatement = $pdo->prepare($insertSql);

    $insertStatement->bindValue(
        ':emergency_type',
        $emergencyType,
        PDO::PARAM_STR
    );

    $insertStatement->bindValue(
        ':description',
        $description,
        PDO::PARAM_STR
    );

    $insertStatement->bindValue(
        ':persons_affected',
        $personsAffected,
        PDO::PARAM_INT
    );

    $insertStatement->bindValue(
        ':latitude',
        $latitude
    );

    $insertStatement->bindValue(
        ':longitude',
        $longitude
    );

    $insertStatement->bindValue(
        ':gps_accuracy',
        $gpsAccuracy,
        $gpsAccuracy === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );

    $insertStatement->bindValue(
        ':photo_hex',
        $photoHex,
        $photoHex === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );

    $insertStatement->bindValue(
        ':photo_mime_type',
        $photoMimeType,
        $photoMimeType === null ? PDO::PARAM_NULL : PDO::PARAM_STR
    );

    $insertStatement->execute();

    $incident = $insertStatement->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'Incident insertion did not return an incident ID.'
        );
    }

    $incidentId = (int)$incident['incident_id'];

    // -------------------------------------------------
    // 6. GENERATE AND SAVE PHOTO URL
    // -------------------------------------------------

    $photoUrl = null;

    if ($photoUploaded) {

        $apiBaseUrl = 'https://mdrmo-api-bx6u.onrender.com';

        $photoUrl = $apiBaseUrl .
            '/api/incidents/photo.php?id=' .
            $incidentId;

        $updateStatement = $pdo->prepare("
            UPDATE public.emergency_incidents
            SET photo_url = :photo_url,
                updated_at = NOW()
            WHERE incident_id = :incident_id
        ");

        $updateStatement->execute([
            ':photo_url' => $photoUrl,
            ':incident_id' => $incidentId
        ]);

        if ($updateStatement->rowCount() !== 1) {
            throw new RuntimeException(
                'Photo URL could not be saved.'
            );
        }
    }

    // -------------------------------------------------
    // 7. COMMIT TRANSACTION
    // -------------------------------------------------

    $pdo->commit();

    error_log(
        'MDRRMO incident saved successfully. Incident ID: ' .
        $incidentId .
        '; Photo uploaded: ' .
        ($photoUploaded ? 'YES' : 'NO')
    );

    // -------------------------------------------------
    // 8. RETURN SUCCESS RESPONSE
    // -------------------------------------------------

    sendResponse(201, [
        'success' => true,
        'message' => $photoUploaded
            ? 'Emergency report and photo submitted successfully.'
            : 'Emergency report submitted successfully without a photo.',
        'incident_id' => $incidentId,
        'reported_at' => $incident['reported_at'],
        'photo_uploaded' => $photoUploaded,
        'photo_url' => $photoUrl
    ]);

} catch (Throwable $e) {

    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'MDRRMO create incident error: ' .
        $e->getMessage()
    );

    sendResponse(500, [
        'success' => false,
        'message' => 'Unable to submit emergency report. Please try again.'
    ]);
}

/**
 * Converts PHP size values such as 8M, 512K, and 1G to bytes.
 */
function parseSizeToBytes(string $value): int
{
    $value = trim($value);

    if ($value === '') {
        return 0;
    }

    $unit = strtolower(substr($value, -1));
    $number = (float)$value;

    switch ($unit) {
        case 'g':
            $number *= 1024;
            // Fall through.
        case 'm':
            $number *= 1024;
            // Fall through.
        case 'k':
            $number *= 1024;
    }

    return (int)$number;
}
