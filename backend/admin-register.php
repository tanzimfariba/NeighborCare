<?php

header("Content-Type: application/json; charset=utf-8");
require_once "db.php";

function respond(int $status, string $message): void
{
    http_response_code($status);
    echo json_encode(["message" => $message]);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(405, "Invalid request.");
}

$first_name = trim($_POST["first_name"] ?? "");
$last_name = trim($_POST["last_name"] ?? "");
$email = trim($_POST["email"] ?? "");
$password = $_POST["password"] ?? "";
$confirm_password = $_POST["confirm_password"] ?? "";

if ($first_name === "" || $last_name === "" || $email === "" || $password === "") {
    respond(400, "Please fill in all required fields.");
}

if (strlen($first_name) > 50 || strlen($last_name) > 50 || strlen($email) > 150) {
    respond(400, "One or more fields are too long.");
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(400, "Enter a valid email address.");
}

if ($password !== $confirm_password) {
    respond(400, "The passwords do not match.");
}

if (
    strlen($password) < 12 ||
    !preg_match("/[A-Z]/", $password) ||
    !preg_match("/[0-9]/", $password) ||
    !preg_match("/[^A-Za-z0-9]/", $password)
) {
    respond(400, "Use at least 12 characters with an uppercase letter, a number, and a symbol.");
}

$lock_result = // Bootstrap registration is intentionally available only until the first admin exists.
$conn->query("SELECT GET_LOCK('neighborcare_admin_setup', 10) AS acquired");
if (!$lock_result || $lock_result->fetch_assoc()["acquired"] != 1) {
    respond(503, "Admin setup is busy. Please try again.");
}

$status = 201;
$message = "Admin account created. You can now sign in.";

$admin_result = $conn->query("SELECT user_id FROM users WHERE role = 'admin' LIMIT 1");
if (!$admin_result || $admin_result->num_rows > 0) {
    $status = 409;
    $message = "An admin account is already set up. Please sign in instead.";
} else {
    $email_stmt = $conn->prepare("SELECT user_id FROM users WHERE email = ? LIMIT 1");
    $email_stmt->bind_param("s", $email);
    $email_stmt->execute();
    $email_exists = $email_stmt->get_result()->num_rows > 0;
    $email_stmt->close();

    if ($email_exists) {
        $status = 409;
        $message = "An account with this email already exists.";
    } else {
        $password_hash = password_hash($password, PASSWORD_DEFAULT);
        $insert_stmt = $conn->prepare(
              "INSERT INTO users (first_name, last_name, email, password_hash, role, status, department, admin_level)
               VALUES (?, ?, ?, ?, 'admin', 'active', 'Administration', 'manager')"
        );
           $insert_stmt->bind_param("ssss", $first_name, $last_name, $email, $password_hash);

        if (!$insert_stmt->execute()) {
            $status = 500;
            $message = "Could not create the admin account. Please try again.";
        }
        $insert_stmt->close();
    }
}

$conn->query("SELECT RELEASE_LOCK('neighborcare_admin_setup')");
$conn->close();
respond($status, $message);

?>