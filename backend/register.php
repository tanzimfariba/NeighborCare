<?php

require_once "db.php";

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
        (first_name, last_name, email, phone, address, password_hash, newsletter)
        VALUES (?, ?, ?, ?, ?, ?, ?)";

$stmt = $conn->prepare($sql);

$stmt->bind_param(
    "ssssssi",
    $first_name,
    $last_name,
    $email,
    $phone,
    $address,
    $hashed_password,
    $newsletter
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