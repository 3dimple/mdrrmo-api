
<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 *
 * POST:
 * https://mdrrmo-api-9x6c.onrender.com/api/incidents/create.php
 *
 * Accepts:
 * 1. application/json (Step 1 reference)
 * 2. multipart/form-data (existing photo upload support)
 *
 * Database:
 * PostgreSQL + PostGIS
 * public.emergency_incidents
 */

// ==========================================
// CORS CONFIGURATION
// ==========================================

$allowedOrigin = 'https://mdrrmo-constituents-s6g8.hatchable.site';

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origin === $allowedOrigin) {
    header("Access-Control-Allow-Origin: $allowedOrigin");
}

header('Vary: Origin');
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

// ==========================================
// JSON RESPONSE FUNCTION
// ==========================================

function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// ==========================================
// HANDLE PREFLIGHT REQUEST
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

// ==========================================
// PROCESS EMERGENCY REPORT
// ==========================================

try {

    // Load existing PostgreSQL connection.
    require_once __DIR__ . '/../../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    // ======================================
    // READ REQUEST DATA
    // ======================================

    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    $photoFile = null;

    if (stripos($contentType, 'application/json') !== false) {

        // Read JSON request from JavaScript Fetch API.
        $rawInput = file_get_contents('php://input');

        $data = json_decode($rawInput, true);

        if (!is_array($data)) {
            respond(400, [
                'success' => false,
                'message' => 'Invalid JSON request.'
            ]);
        }

    } else {

        // Maintain compatibility with FormData submissions.
        $data = $_POST;

        if (isset($_FILES['photo'])) {
            $photoFile = $_FILES['photo'];
        }
    }

    // ======================================
    // GET FORM VALUES
    // ======================================

    $emergencyType = trim(
        (string)($data['emergency_type'] ?? '')
    );

    $description = trim(
        (string)($data['description'] ?? '')
    );

    $personsRaw = $data['persons_affected'] ?? null;

    $latitudeRaw = $data['latitude'] ?? null;

    $longitudeRaw = $data['longitude'] ?? null;

    $accuracyRaw = $data['gps_accuracy'] ?? null;

    // photo_path is accepted from the JSON example.
    // A path alone does not upload or store an image.
    $photoPath = $data['photo_path'] ?? null;

    // ======================================
    // VALIDATE EMERGENCY CATEGORY
    // ======================================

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
            'message' => 'Please select a valid emergency type.'
        ]);
    }

    // ======================================
    // VALIDATE DESCRIPTION
    // ======================================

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

    // ======================================
    // VALIDATE PERSONS AFFECTED
    // ======================================

    if (
        $personsRaw === null ||
        filter_var(
            $personsRaw,
            FILTER_VALIDATE_INT
        ) === false ||
        (int)$personsRaw < 0
    ) {

        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    $personsAffected = (int)$personsRaw;

    // ======================================
    // VALIDATE GPS COORDINATES
    // ======================================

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
        !is_finite($latitude) ||
        !is_finite($longitude) ||
        $latitude < -90 ||
        $latitude > 90 ||
        $longitude < -180 ||
        $longitude > 180
    ) {

        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }

    // ======================================
    // VALIDATE GPS ACCURACY
    // ======================================

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {

        if (
            !is_numeric($accuracyRaw) ||
            !is_finite((float)$accuracyRaw) ||
            (float)$accuracyRaw < 0
        ) {

            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    // ======================================
    // OPTIONAL PHOTO VALIDATION
    // ======================================

    // Supports actual multipart file uploads.
    // JSON photo_path is not an actual uploaded file.

    if (
        $photoFile !== null &&
        $photoFile['error'] !== UPLOAD_ERR_NO_FILE
    ) {

        if ($photoFile['error'] !== UPLOAD_ERR_OK) {

            respond(422, [
                'success' => false,
                'message' => 'The photo upload failed.'
            ]);
        }

        if ((int)$photoFile['size'] > 5 * 1024 * 1024) {

            respond(422, [
                'success' => false,
                'message' => 'The photo must not exceed 5 MB.'
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);

        $mime = $finfo->file($photoFile['tmp_name']);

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

    // ======================================
    // DATABASE CONNECTION
    // ======================================

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid database connection.'
        );
    }

    // ======================================
    // INSERT EMERGENCY REPORT
    // ======================================

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            status,
            reported_at,
            updated_at
        )
        VALUES (
            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,

            ST_SetSRID(
                ST_MakePoint(
                    :geom_longitude,
                    :geom_latitude
                ),
                4326
            ),

            :description,
            :persons_affected,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $accuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude,
        ':description' => $description,
        ':persons_affected' => $personsAffected
    ]);

    // ======================================
    // VERIFY DATABASE INSERTION
    // ======================================

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {

        throw new RuntimeException(
            'The database did not return the newly created incident.'
        );
    }

    // ======================================
    // SUCCESS RESPONSE
    // ======================================

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int)$incident['incident_id'],
        'reported_at' => $incident['reported_at']
    ]);

} catch (Throwable $e) {

    // Keep detailed errors in Render logs.
    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}
