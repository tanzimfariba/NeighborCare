<?php
session_start();

if (empty($_SESSION["user_id"])) {
    header("Location: ../pages/user-login.html");
    exit();
}

require __DIR__ . "/../pages/user-notifications.html";
?>
