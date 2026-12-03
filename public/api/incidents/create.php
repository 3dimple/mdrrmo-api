<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Receives emergency reports from the MDRRMO website.
 * Saves incident information and optional photo attachment to PostgreSQL/PostGIS.
 */

header('Content-Type: application/json; charset=utf-8');

// Allow the existing Padre Burgos website.
$allowedOrigins = [
    'https://mdrrmo-constituents-s6g8.hatchable.site',
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $origin");
}

header('Vary: Origin');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

function respond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// Handle browser CORS preflight.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Only accept POST requests.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');

    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

/**
 * Upload a validated photo to Cloudinary if credentials are set.
 * Returns the HTTPS secure_url on success, or null if not configured.
 */
function storePhotoInCloudinary(string $tmpFilePath, string $mimeType, string $originalName): ?string
{
    $cloudName = getenv('CLOUDINARY_CLOUD_NAME') ?: '';
    $apiKey = getenv('CLOUDINARY_API_KEY') ?: '';
    $apiSecret = getenv('CLOUDINARY_API_SECRET') ?: '';

    if ($cloudName === '' || $apiKey === '' || $apiSecret === '') {
        return null;
    }

    $timestamp = time();
    $folder = 'mdrrmo/incidents';
    $signature = hash('sha1', "folder={$folder}&timestamp={$timestamp}{$apiSecret}");

    $endpoint = "https://api.cloudinary.com/v1_1/{$cloudName}/image/upload";
    $postFields = [
        'file' => new CURLFile($tmpFilePath, $mimeType, $originalName),
        'api_key' => $apiKey,
        'timestamp' => (string) $timestamp,
        'folder' => $folder,
        'signature' => $signature,
    ];

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postFields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
    ]);

    $rawResponse = curl_exec($ch);
    $curlError = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($rawResponse === false || $httpCode < 200 || $httpCode >= 300) {
        error_log("MDRRMO Cloudinary upload failed ({$httpCode}): " . ($curlError ?: $rawResponse));
        return null;
    }

    $decoded = json_decode($rawResponse, true);
    if (is_array($decoded) && !empty($decoded['secure_url'])) {
        return (string) $decoded['secure_url'];
    }

    return null;
}

/**
 * Fallback local storage under public/uploads/incidents/ (or project root/uploads/incidents/).
 * Note: Render's ephemeral disk may clear local files on redeploy unless backed by external storage.
 */
function storePhotoLocally(string $tmpFilePath, string $mimeType): string
{
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];
    $ext = $extensions[$mimeType] ?? 'jpg';

    $baseDir = dirname(__DIR__, 2);
    $uploadDir = $baseDir . '/uploads/incidents';

    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('Failed to create photo upload directory.');
    }

    $filename = 'incident_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $targetPath = $uploadDir . '/' . $filename;

    if (!move_uploaded_file($tmpFilePath, $targetPath)) {
        throw new RuntimeException('Failed to move uploaded photo file.');
    }

    return 'uploads/incidents/' . $filename;
}

try {
    // FIXED: Use PHP's correct __DIR__ constant.
    require_once __DIR__ . '/../../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    // Receive form data.
    $emergencyType = trim(
        (string)($_POST['emergency_type'] ?? '')
    );

    $description = trim(
        (string)($_POST['description'] ?? '')
    );

    $personsRaw = $_POST['persons_affected'] ?? null;

    $latitudeRaw = $_POST['latitude'] ?? null;

    $longitudeRaw = $_POST['longitude'] ?? null;

    $accuracyRaw = $_POST['gps_accuracy'] ?? null;

    // Allowed emergency categories.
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

    if ($description === '') {
        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.'
        ]);
    }

    if (strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'Description must not exceed 5000 characters.'
        ]);
    }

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

    // Validate GPS coordinates.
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
    $personsAffected = (int)$personsRaw;

    if (
        $latitude < -90 || $latitude > 90 ||
        $longitude < -180 || $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are invalid.'
        ]);
    }

    // Validate GPS accuracy.
    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a valid number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    // Validate and store optional photo attachment.
    $photoPath = null;

    if (
        isset($_FILES['photo']) &&
        is_array($_FILES['photo']) &&
        ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
    ) {
        if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'Photo upload failed.'
            ]);
        }

        if ((int)$_FILES['photo']['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'Photo must not exceed 5 MB.'
            ]);
        }

        $tmpFilePath = (string)$_FILES['photo']['tmp_name'];
        $originalName = (string)($_FILES['photo']['name'] ?? 'incident.jpg');

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($tmpFilePath);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if (!in_array($mime, $allowedMimes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Only JPEG, PNG, WEBP, and GIF images are allowed.'
            ]);
        }

        $photoPath = storePhotoInCloudinary($tmpFilePath, $mime, $originalName)
            ?? storePhotoLocally($tmpFilePath, $mime);
    }

    // Connect through the existing PHP database connection.
    $pdo = getDatabaseConnection();

    // Insert incident, photo_path, and generate PostGIS geometry.
    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            photo_path,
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
            :photo_path,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, photo_path, reported_at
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
        ':persons_affected' => $personsAffected,
        ':photo_path' => $photoPath,
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'Database did not return the incident reference number.'
        );
    }

    // Successful API response.
    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully!',
        'incident_id' => (int)$incident['incident_id'],
        'photo_path' => $incident['photo_path'],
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
        'message' => 'Unable to save the emergency report. Please try again.'
    ]);
}
