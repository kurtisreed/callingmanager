<?php
// Load configuration and work out which ward's database this request uses
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/tenant.php';

$tenant = current_tenant();

$servername = $tenant['db_host'];
$username   = $tenant['db_user'];
$password   = $tenant['db_password'];
$dbname     = $tenant['db_name'];

// Validate required configuration
if (empty($username) || $password === null || empty($dbname)) {
    http_response_code(500);
    error_log('Database configuration incomplete: Missing required environment variables');
    echo json_encode(['error' => 'Database configuration error']);
    exit;
}

// Create connection
$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) {
    http_response_code(500);
    error_log('Database connection failed: ' . $conn->connect_error);
    echo json_encode(['error' => 'Database connection failed']);
    exit;
}
