<?php

require_once "db.php";

function registration_setting(mysqli $conn, string $key, string $default = "1"): string {
    $table = $conn->query("SHOW TABLES LIKE 'platform_settings'");
    if (!$table || $table->num_rows === 0) return $default;
    $stmt = $conn->prepare("SELECT setting_value FROM platform_settings WHERE setting_key = ? LIMIT 1");
    $stmt->bind_param("s", $key); $stmt->execute(); $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
    return $row["setting_value"] ?? $default;
}

if (registration_setting($conn, "registration_enabled") !== "1") die("New user registration is currently disabled by the administrator.");

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    die("Invalid request.");
}

$first_name = trim($_POST["first_name"] ?? "");
$last_name = trim($_POST["last_name"] ?? "");
$email = trim($_POST["email"] ?? "");
$phone = trim($_POST["phone"] ?? "");
$address = trim($_POST["address"] ?? "");
$password = $_POST["password"] ?? "";
$confirm_password = $_POST["confirm_password"] ?? "";

$newsletter = isset($_POST["newsletter"]) ? 1 : 0;
$terms = isset($_POST["terms"]);


// Check required fields
if (
    empty($first_name) ||
    empty($last_name) ||
    empty($email) ||
    empty($address) ||
    empty($password)
) {
    die("Please fill in all required fields.");
}


// Check terms
if (!$terms) {
    die("You must agree to the Terms of Service.");
}


// Check email
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    die("Invalid email address.");
}


// Check password
if ($password !== $confirm_password) {
    die("Passwords do not match.");
}


// Check if email already exists
$sql = "SELECT user_id FROM users WHERE email = ?";

$stmt = $conn->prepare($sql);
$stmt->bind_param("s", $email);
$stmt->execute();

$result = $stmt->get_result();

if ($result->num_rows > 0) {
    die("An account with this email already exists.");
}

$stmt->close();


// Hash password
$hashed_password = password_hash($password, PASSWORD_DEFAULT);


// Insert user
$sql = "INSERT INTO users
        (first_name, last_name, email, phone, address, password_hash, newsletter, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)";

$stmt = $conn->prepare($sql);

$status = 'active';

$stmt->bind_param(
    "ssssssis",
    $first_name,
    $last_name,
    $email,
    $phone,
    $address,
    $hashed_password,
    $newsletter,
    $status
);

if ($stmt->execute()) {

    echo "
    <script>
        alert('Registration successful!');
        window.location.href='../pages/user-login.html';
    </script>
    ";

} else {

    echo "Registration failed: " . $conn->error;
}

$stmt->close();
$conn->close();

?>