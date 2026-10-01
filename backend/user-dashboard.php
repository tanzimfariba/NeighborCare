<?php

session_start();
require_once "db.php";

header("Content-Type: application/json; charset=utf-8");

if (empty($_SESSION["user_id"])) {
    http_response_code(401);
    echo json_encode(["error" => "You must be logged in."]);
    exit;
}

$user_id = (int) $_SESSION["user_id"];
$sql = "SELECT user_id, first_name, last_name, email, address
        FROM users
        WHERE user_id = ?
        LIMIT 1";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
$user = $result->fetch_assoc();

if (!$user) {
    http_response_code(404);
    echo json_encode(["error" => "User account not found."]);
    $stmt->close();
    $conn->close();
    exit;
}

$name = trim($user["first_name"] . " " . $user["last_name"]);
$initials = strtoupper(substr($user["first_name"], 0, 1) . substr($user["last_name"], 0, 1));
$address_parts = array_map("trim", explode(",", $user["address"]));
$location = count($address_parts) > 1 ? $address_parts[count($address_parts) - 2] : $address_parts[0];

 echo json_encode([
    "user" => [
        "id" => $user["user_id"],
        "first_name" => $user["first_name"],
        "last_name" => $user["last_name"],
        "name" => $name,
        "initials" => $initials,
        "email" => $user["email"],
        "address" => $user["address"],
        "location" => $location
    ]
]);

$stmt->close();
$conn->close();

?>
