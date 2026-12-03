
<?php
header('Content-Type: application/json; charset=utf-8');

http_response_code(200);

echo json_encode([
    'success' => true,
    'message' => 'MDRRMO API is running.',
    'status' => 'online'
]);
