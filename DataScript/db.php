<?php
$servername = "localhost";
$dbname = "YOUR_DATABASE_NAME";
$username = "YOUR_DATABASE_USER";
$password = "YOUR_DATABASE_PASSWORD";

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @new mysqli($servername, $username, $password, $dbname);

if ($conn->connect_error) {
    error_log('air DB: ' . $conn->connect_error);
    http_response_code(500);
    die('Database connection failed.');
}
    
$conn->set_charset("utf8mb4");

?>