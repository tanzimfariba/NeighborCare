<?php

session_start();

require_once "db.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    die("Invalid request.");
}

$email = trim($_POST["email"] ?? "");
$password = $_POST["password"] ?? "";


// Check empty fields
if (empty($email) || empty($password)) {
    die("Please enter your email and password.");
}


// Find user
$sql = "SELECT user_id, first_name, last_name, email, password_hash, role, status
        FROM users
        WHERE email = ?";

$stmt = $conn->prepare($sql);
$stmt->bind_param("s", $email);
$stmt->execute();

$result = $stmt->get_result();


// User not found
if ($result->num_rows === 0) {
    die("Invalid email or password.");
}

$user = $result->fetch_assoc();


// Verify password
if (password_verify($password, $user["password_hash"])) {

    if ($user["role"] !== "resident" || $user["status"] !== "active") {
        echo "<script>alert('This account is not active. Please contact NeighborCare support.'); window.location.href='../pages/user-login.html';</script>";
        exit;
    }

    session_regenerate_id(true);
    $_SESSION["user_id"] = $user["user_id"];
    $_SESSION["first_name"] = $user["first_name"];
    $_SESSION["last_name"] = $user["last_name"];
    $_SESSION["email"] = $user["email"];

    echo "
    <script>
        alert('Login successful!');
        window.location.href='../pages/user-dashboard.html';
    </script>
    ";

} else {

    die("Invalid email or password.");

}

$stmt->close();
$conn->close();

?>