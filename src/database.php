
<?php

try {

    // Validate the limit
    $limit = isset($limit) ? (int) $limit : 50;
    $limit = max(1, min($limit, 100));

    // Check database connection
    if (!isset($pdo) || !$pdo instanceof PDO) {
        throw new RuntimeException('Database connection is not available.');
    }

    // Check SQL query
    if (!isset($sql) || !is_string($sql) || trim($sql) === '') {
        throw new RuntimeException('SQL query is missing.');
    }

    // Check parameters
    $params = isset($params) && is_array($params) ? $params : [];

    $sql .= ' LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Convert numeric fields
    foreach ($incidents as &$incident) {

        if (isset($incident['incident_id'])) {
            $incident['incident_id'] = (int) $incident['incident_id'];
        }

        foreach ([
            'persons_affected',
            'latitude',
            'longitude',
            'gps_accuracy'
        ] as $field) {

            if (
                array_key_exists($field, $incident) &&
                $incident[$field] !== null &&
                $incident[$field] !== '' &&
                is_numeric($incident[$field])
            ) {
                $incident[$field] = (float) $incident[$field];
            }
        }
    }

    unset($incident);

    jsonResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);

} catch (Throwable $e) {

    error_log(
        'MDRRMO incident list API error: ' . $e->getMessage()
    );

    jsonResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}
