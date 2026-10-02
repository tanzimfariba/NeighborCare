<?php

session_name('ADMINSESSID');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'path' => '/'
]);
session_start();
header("Content-Type: application/json; charset=utf-8");
require_once "db.php";

function respond(int $status, string $message, ?string $redirect = null): void
{
    http_response_code($status);
    $response = ["message" => $message];
    if ($redirect !== null) {
        $response["redirect"] = $redirect;
    }
    echo json_encode($response);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(405, "Invalid request.");
}

$email = trim($_POST["email"] ?? "");
$password = $_POST["password"] ?? "";

if ($email === "" || $password === "") {
    respond(400, "Enter your email and password.");
}

$stmt = $conn->prepare(
    "SELECT user_id, first_name, last_name, email, password_hash, role, status, admin_level
     FROM users WHERE email = ? LIMIT 1"
);
$stmt->bind_param("s", $email);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows !== 1) {
    $stmt->close();
    $conn->close();
    respond(401, "Invalid email or password.");
}

$user = $result->fetch_assoc();
$stmt->close();
$conn->close();

if (
    $user["role"] !== "admin" ||
    $user["status"] !== "active" ||
    !password_verify($password, $user["password_hash"])
) {
    respond(401, "Invalid email or password.");
}

session_regenerate_id(true);
$_SESSION["user_id"] = $user["user_id"];
$_SESSION["first_name"] = $user["first_name"];
$_SESSION["last_name"] = $user["last_name"];
$_SESSION["email"] = $user["email"];
$_SESSION["role"] = "admin";
$_SESSION["admin_level"] = $user["admin_level"];

respond(200, "Signed in.", "admin-dashboard.html");

?>