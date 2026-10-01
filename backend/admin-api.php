<?php

session_start();
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . "/db.php";

function admin_response(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

function admin_input(): array
{
    $payload = json_decode(file_get_contents("php://input"), true);
    return is_array($payload) ? $payload : $_POST;
}

function admin_rows(mysqli $conn, string $sql): array
{
    $result = $conn->query($sql);
    return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

function ensure_admin_settings(mysqli $conn): void
{
    $conn->query("CREATE TABLE IF NOT EXISTS platform_settings (
        setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
        setting_value VARCHAR(255) NOT NULL,
        updated_by INT DEFAULT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $defaults = [
        "registration_enabled" => "1",
        "moderation_required" => "1",
        "admin_notifications_enabled" => "1"
    ];
    $stmt = $conn->prepare("INSERT IGNORE INTO platform_settings (setting_key, setting_value) VALUES (?, ?)");
    foreach ($defaults as $key => $value) {
        $stmt->bind_param("ss", $key, $value);
        $stmt->execute();
    }
    $stmt->close();
}

function setting_values(mysqli $conn, int $admin_id): array
{
    ensure_admin_settings($conn);
    $values = [];
    foreach (admin_rows($conn, "SELECT setting_key, setting_value FROM platform_settings") as $row) {
        $values[$row["setting_key"]] = $row["setting_value"] === "1";
    }

    $stmt = $conn->prepare("SELECT two_factor_enabled FROM users WHERE user_id = ? AND role = 'admin'");
    $stmt->bind_param("i", $admin_id);
    $stmt->execute();
    $user_settings = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $values["two_factor_enabled"] = (bool) ($user_settings["two_factor_enabled"] ?? false);
    return $values;
}

if (($_SESSION["role"] ?? "") !== "admin" || empty($_SESSION["user_id"])) {
    admin_response(401, ["message" => "Admin sign-in required."]);
}

$admin_id = (int) $_SESSION["user_id"];
$action = $_GET["action"] ?? $_POST["action"] ?? "dashboard";
$input = $_SERVER["REQUEST_METHOD"] === "POST" ? admin_input() : [];

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if ($action === "request_status") {
        $request_id = (int) ($input["request_id"] ?? 0);
        $status = $input["status"] ?? "";
        if ($request_id < 1 || !in_array($status, ["open", "in_progress", "completed", "closed"], true)) {
            admin_response(400, ["message" => "Choose a valid request status."]);
        }
        $stmt = $conn->prepare("UPDATE help_requests SET status = ? WHERE request_id = ?");
        $stmt->bind_param("si", $status, $request_id);
        $stmt->execute();
        $stmt->close();
        admin_response(200, ["message" => "Request status saved."]);
    }

    if ($action === "report_status") {
        $report_id = (int) ($input["report_id"] ?? 0);
        $status = $input["status"] ?? "";
        if ($report_id < 1 || !in_array($status, ["pending", "reviewed", "dismissed"], true)) {
            admin_response(400, ["message" => "Choose a valid report status."]);
        }

        $conn->begin_transaction();
        $stmt = $conn->prepare("SELECT reporter_id, status FROM reports WHERE report_id = ? FOR UPDATE");
        $stmt->bind_param("i", $report_id);
        $stmt->execute();
        $report = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$report) {
            $conn->rollback();
            admin_response(404, ["message" => "Report not found."]);
        }

        if ($report["status"] !== $status) {
            $stmt = $conn->prepare("UPDATE reports SET status = ? WHERE report_id = ?");
            $stmt->bind_param("si", $status, $report_id);
            if (!$stmt->execute()) {
                $stmt->close();
                $conn->rollback();
                admin_response(500, ["message" => "Could not update report status."]);
            }
            $stmt->close();

            $title = "Report status updated";
            $message = "Your report #RPT-" . $report_id . " is now " . $status . ".";
            $reporter_id = (int) $report["reporter_id"];
            $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type, related_id) VALUES (?, ?, ?, 'report_update', ?)");
            $stmt->bind_param("issi", $reporter_id, $title, $message, $report_id);
            if (!$stmt->execute()) {
                $stmt->close();
                $conn->rollback();
                admin_response(500, ["message" => "Could not notify the reporter."]);
            }
            $stmt->close();
        }
        $conn->commit();
        admin_response(200, ["message" => "Report status saved."]);
    }

    if ($action === "report_account_action") {
        $report_id = (int) ($input["report_id"] ?? 0);
        $status = $input["status"] ?? "";
        if ($report_id < 1 || !in_array($status, ["active", "banned"], true)) {
            admin_response(400, ["message" => "Choose a valid account action."]);
        }

        $conn->begin_transaction();
        $stmt = $conn->prepare("SELECT r.reporter_id, r.reported_user_id, r.status AS report_status, u.status AS account_status
            FROM reports r JOIN users u ON u.user_id = r.reported_user_id
            WHERE r.report_id = ? AND u.role = 'resident' FOR UPDATE");
        $stmt->bind_param("i", $report_id);
        $stmt->execute();
        $report = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$report) {
            $conn->rollback();
            admin_response(400, ["message" => "This report does not identify a resident account."]);
        }

        $reported_user_id = (int) $report["reported_user_id"];
        $reporter_id = (int) $report["reporter_id"];
        $changed = $report["account_status"] !== $status;
        if ($changed) {
            $stmt = $conn->prepare("UPDATE users SET status = ? WHERE user_id = ? AND role = 'resident'");
            $stmt->bind_param("si", $status, $reported_user_id);
            if (!$stmt->execute()) {
                $stmt->close();
                $conn->rollback();
                admin_response(500, ["message" => "Could not update the reported account."]);
            }
            $stmt->close();
        }

        $report_status = "reviewed";
        if ($report["report_status"] !== $report_status) {
            $stmt = $conn->prepare("UPDATE reports SET status = ? WHERE report_id = ?");
            $stmt->bind_param("si", $report_status, $report_id);
            $stmt->execute();
            $stmt->close();
        }

        if ($changed || $report["report_status"] !== $report_status) {
            $action_text = $status === "banned" ? "suspended" : "restored";
            $title = "Report reviewed";
            $message = "Your report #RPT-" . $report_id . " was reviewed. The reported account was " . $action_text . ".";
            $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type, related_id) VALUES (?, ?, ?, 'report_update', ?)");
            $stmt->bind_param("issi", $reporter_id, $title, $message, $report_id);
            if (!$stmt->execute()) {
                $stmt->close();
                $conn->rollback();
                admin_response(500, ["message" => "Could not notify the reporter."]);
            }
            $stmt->close();
        }

        $conn->commit();
        admin_response(200, ["message" => "Account action saved and reporter notified."]);
    }

    if ($action === "user_status") {
        $user_id = (int) ($input["user_id"] ?? 0);
        $status = $input["status"] ?? "";
        if ($user_id < 1 || !in_array($status, ["active", "pending", "banned"], true)) {
            admin_response(400, ["message" => "Choose a valid account status."]);
        }
        $stmt = $conn->prepare("UPDATE users SET status = ? WHERE user_id = ? AND role = 'resident'");
        $stmt->bind_param("si", $status, $user_id);
        $stmt->execute();
        $stmt->close();
        admin_response(200, ["message" => "Account status saved."]);
    }

    if ($action === "announcement_create") {
        $title = trim((string) ($input["title"] ?? ""));
        $content = trim((string) ($input["content"] ?? ""));
        if ($title === "" || $content === "" || strlen($title) > 200) {
            admin_response(400, ["message" => "Enter a title and message (title must be 200 characters or less)."]);
        }
        $stmt = $conn->prepare("INSERT INTO announcements (admin_id, title, content) VALUES (?, ?, ?)");
        $stmt->bind_param("iss", $admin_id, $title, $content);
        $stmt->execute();
        $stmt->close();
        admin_response(201, ["message" => "Announcement published."]);
    }

    if ($action === "announcement_delete") {
        $announcement_id = (int) ($input["announcement_id"] ?? 0);
        if ($announcement_id < 1) {
            admin_response(400, ["message" => "Invalid announcement."]);
        }
        $stmt = $conn->prepare("DELETE FROM announcements WHERE announcement_id = ?");
        $stmt->bind_param("i", $announcement_id);
        $stmt->execute();
        $stmt->close();
        admin_response(200, ["message" => "Announcement deleted."]);
    }

    if ($action === "notification_read") {
        $notification_id = (int) ($input["notification_id"] ?? 0);
        $is_read = !empty($input["is_read"]) ? 1 : 0;
        $stmt = $conn->prepare("UPDATE notifications SET is_read = ? WHERE notification_id = ? AND user_id = ?");
        $stmt->bind_param("iii", $is_read, $notification_id, $admin_id);
        $stmt->execute();
        $stmt->close();
        admin_response(200, ["message" => "Notification updated."]);
    }

    if ($action === "notifications_read_all") {
        $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0");
        $stmt->bind_param("i", $admin_id);
        $stmt->execute();
        $stmt->close();
        admin_response(200, ["message" => "Notifications marked as read."]);
    }

    if ($action === "settings_update") {
        $key = $input["key"] ?? "";
        $value = !empty($input["value"]) ? "1" : "0";
        if ($key === "two_factor_enabled") {
            $stmt = $conn->prepare("UPDATE users SET two_factor_enabled = ? WHERE user_id = ? AND role = 'admin'");
            $enabled = (int) $value;
            $stmt->bind_param("ii", $enabled, $admin_id);
        } elseif (in_array($key, ["registration_enabled", "moderation_required", "admin_notifications_enabled"], true)) {
            ensure_admin_settings($conn);
            $stmt = $conn->prepare("INSERT INTO platform_settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)");
            $stmt->bind_param("ssi", $key, $value, $admin_id);
        } else {
            admin_response(400, ["message" => "Unknown setting."]);
        }
        $stmt->execute();
        $stmt->close();
        admin_response(200, ["message" => "Setting saved."]);
    }

    if ($action === "profile_update") {
        $first_name = trim((string) ($input["first_name"] ?? ""));
        $last_name = trim((string) ($input["last_name"] ?? ""));
        $email = trim((string) ($input["email"] ?? ""));
        $department = trim((string) ($input["department"] ?? ""));
        if ($first_name === "" || $last_name === "" || strlen($first_name) > 50 || strlen($last_name) > 50 || strlen($department) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            admin_response(400, ["message" => "Enter valid profile details."]);
        }
        $stmt = $conn->prepare("UPDATE users SET first_name = ?, last_name = ?, email = ?, department = ? WHERE user_id = ? AND role = 'admin'");
        $stmt->bind_param("ssssi", $first_name, $last_name, $email, $department, $admin_id);
        if (!$stmt->execute()) {
            $stmt->close();
            admin_response(409, ["message" => "That email address is already in use."]);
        }
        $stmt->close();
        $_SESSION["first_name"] = $first_name;
        $_SESSION["last_name"] = $last_name;
        $_SESSION["email"] = $email;
        admin_response(200, ["message" => "Profile saved."]);
    }

    if ($action === "password_update") {
        $current_password = (string) ($input["current_password"] ?? "");
        $new_password = (string) ($input["new_password"] ?? "");
        $stmt = $conn->prepare("SELECT password_hash FROM users WHERE user_id = ? AND role = 'admin'");
        $stmt->bind_param("i", $admin_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row || !password_verify($current_password, $row["password_hash"])) {
            admin_response(401, ["message" => "Current password is incorrect."]);
        }
        if (strlen($new_password) < 12 || !preg_match("/[A-Z]/", $new_password) || !preg_match("/[0-9]/", $new_password) || !preg_match("/[^A-Za-z0-9]/", $new_password)) {
            admin_response(400, ["message" => "Use 12 or more characters with an uppercase letter, a number, and a symbol."]);
        }
        $hash = password_hash($new_password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?");
        $stmt->bind_param("si", $hash, $admin_id);
        $stmt->execute();
        $stmt->close();
        admin_response(200, ["message" => "Password changed."]);
    }

    admin_response(400, ["message" => "Unknown admin action."]);
}

if ($action === "navigation") {
    $stmt = $conn->prepare("SELECT first_name, last_name, department, admin_level FROM users WHERE user_id = ? AND role = 'admin' LIMIT 1");
    $stmt->bind_param("i", $admin_id);
    $stmt->execute();
    $profile = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$profile) admin_response(404, ["message" => "Admin account not found."]);
    $pending_reports = (int) $conn->query("SELECT COUNT(*) AS total FROM reports WHERE status = 'pending'")->fetch_assoc()["total"];
    $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM notifications WHERE user_id = ? AND is_read = 0");
    $stmt->bind_param("i", $admin_id);
    $stmt->execute();
    $unread_notifications = (int) $stmt->get_result()->fetch_assoc()["total"];
    $stmt->close();
    admin_response(200, ["profile" => $profile, "pending_reports" => $pending_reports, "unread_notifications" => $unread_notifications]);
}

if ($action === "dashboard") {
    $summary = $conn->query("SELECT
        (SELECT COUNT(*) FROM users) AS users,
        (SELECT COUNT(*) FROM help_requests WHERE status IN ('open', 'in_progress')) AS active_requests,
        (SELECT COUNT(*) FROM reports WHERE status = 'pending') AS open_reports,
        (SELECT COUNT(*) FROM announcements) AS announcements")->fetch_assoc();
    $recent_requests = admin_rows($conn, "SELECT hr.request_id, hr.title, hr.status, hr.urgency, hr.created_at, c.name AS category, CONCAT(u.first_name, ' ', u.last_name) AS resident
        FROM help_requests hr JOIN categories c ON c.category_id = hr.category_id JOIN users u ON u.user_id = hr.user_id
        ORDER BY hr.created_at DESC LIMIT 6");
    $status_rows = admin_rows($conn, "SELECT status, COUNT(*) AS total FROM help_requests GROUP BY status");
    $request_status = array_fill_keys(["open", "in_progress", "completed", "closed"], 0);
    foreach ($status_rows as $row) $request_status[$row["status"]] = (int) $row["total"];

    $monthly_rows = admin_rows($conn, "SELECT YEAR(created_at) AS year, MONTH(created_at) AS month, COUNT(*) AS total FROM help_requests WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 5 MONTH) GROUP BY YEAR(created_at), MONTH(created_at)");
    $monthly_lookup = [];
    foreach ($monthly_rows as $row) $monthly_lookup[$row["year"] . "-" . $row["month"]] = (int) $row["total"];
    $monthly_requests = [];
    $month = new DateTimeImmutable("first day of this month");
    for ($offset = 5; $offset >= 0; $offset--) {
        $item = $month->modify("-$offset months");
        $key = $item->format("Y-n");
        $monthly_requests[] = ["label" => $item->format("M"), "total" => $monthly_lookup[$key] ?? 0];
    }

    admin_response(200, ["summary" => $summary, "recent_requests" => $recent_requests, "request_status" => $request_status, "monthly_requests" => $monthly_requests]);
}

if ($action === "users") {
    admin_response(200, ["users" => admin_rows($conn, "SELECT user_id, first_name, last_name, email, neighborhood, role, status, created_at FROM users ORDER BY created_at DESC")]);
}

if ($action === "user_profile") {
    $user_id = (int) ($_GET["user_id"] ?? 0);
    if ($user_id < 1) admin_response(400, ["message" => "Choose a valid user profile."]);
    $stmt = $conn->prepare("SELECT user_id, first_name, last_name, email, phone, address, newsletter, neighborhood, points, role, status, department, admin_level, two_factor_enabled, profile_photo, created_at
        FROM users WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$user) admin_response(404, ["message" => "User profile not found."]);
    admin_response(200, ["user" => $user]);
}

if ($action === "requests") {
    $requests = admin_rows($conn, "SELECT hr.request_id, hr.title, hr.status, hr.urgency, hr.location, hr.created_at, c.name AS category, CONCAT(u.first_name, ' ', u.last_name) AS resident
        FROM help_requests hr JOIN categories c ON c.category_id = hr.category_id JOIN users u ON u.user_id = hr.user_id ORDER BY hr.created_at DESC");
    $categories = admin_rows($conn, "SELECT name FROM categories ORDER BY name ASC");
    admin_response(200, ["requests" => $requests, "categories" => $categories]);
}

if ($action === "reports") {
    $reports = admin_rows($conn, "SELECT r.report_id, r.reason, r.status, r.created_at, CONCAT(reporter.first_name, ' ', reporter.last_name) AS reporter,
        r.reported_user_id, r.reported_request_id, CONCAT(target.first_name, ' ', target.last_name) AS reported_user, target.status AS reported_user_status, target.role AS reported_user_role, hr.title AS reported_request
        FROM reports r JOIN users reporter ON reporter.user_id = r.reporter_id
        LEFT JOIN users target ON target.user_id = r.reported_user_id
        LEFT JOIN help_requests hr ON hr.request_id = r.reported_request_id
        ORDER BY r.created_at DESC");
    $counts = array_fill_keys(["pending", "reviewed", "dismissed"], 0);
    foreach (admin_rows($conn, "SELECT status, COUNT(*) AS total FROM reports GROUP BY status") as $row) $counts[$row["status"]] = (int) $row["total"];
    admin_response(200, ["reports" => $reports, "counts" => $counts]);
}

if ($action === "announcements") {
    $announcements = admin_rows($conn, "SELECT a.announcement_id, a.title, a.content, a.created_at, CONCAT(u.first_name, ' ', u.last_name) AS author,
        (SELECT COUNT(*) FROM users WHERE role = 'resident' AND status = 'active') AS reach
        FROM announcements a JOIN users u ON u.user_id = a.admin_id ORDER BY a.created_at DESC");
    admin_response(200, ["announcements" => $announcements]);
}

if ($action === "notifications") {
    $stmt = $conn->prepare("SELECT notification_id, title, message, type, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 100");
    $stmt->bind_param("i", $admin_id);
    $stmt->execute();
    $notifications = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    admin_response(200, ["notifications" => $notifications]);
}

if ($action === "statistics") {
    $days = (int) ($_GET["days"] ?? 30);
    if (!in_array($days, [30, 90, 365], true)) $days = 30;
    $summary = $conn->query("SELECT
        (SELECT COUNT(*) FROM users) AS users,
        (SELECT COUNT(*) FROM help_requests WHERE created_at >= DATE_SUB(NOW(), INTERVAL $days DAY)) AS requests_created,
        (SELECT COUNT(*) FROM help_requests WHERE status = 'completed') AS requests_completed,
        (SELECT COUNT(*) FROM offers WHERE created_at >= DATE_SUB(NOW(), INTERVAL $days DAY)) AS offers")->fetch_assoc();
    $total_requests = (int) $conn->query("SELECT COUNT(*) AS total FROM help_requests")->fetch_assoc()["total"];
    $summary["completion_rate"] = $total_requests > 0 ? round(((int) $summary["requests_completed"] / $total_requests) * 100, 1) : 0;
    $categories = admin_rows($conn, "SELECT c.name, COUNT(hr.request_id) AS total FROM categories c LEFT JOIN help_requests hr ON hr.category_id = c.category_id AND hr.created_at >= DATE_SUB(NOW(), INTERVAL $days DAY) GROUP BY c.category_id, c.name ORDER BY total DESC, c.name ASC LIMIT 6");
    $months = admin_rows($conn, "SELECT YEAR(created_at) AS year, MONTH(created_at) AS month, COUNT(*) AS total FROM help_requests WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 5 MONTH) GROUP BY YEAR(created_at), MONTH(created_at)");
    $lookup = [];
    foreach ($months as $row) $lookup[$row["year"] . "-" . $row["month"]] = (int) $row["total"];
    $monthly = [];
    $month = new DateTimeImmutable("first day of this month");
    for ($offset = 5; $offset >= 0; $offset--) {
        $item = $month->modify("-$offset months");
        $monthly[] = ["label" => $item->format("M"), "total" => $lookup[$item->format("Y-n")] ?? 0];
    }
    admin_response(200, ["summary" => $summary, "categories" => $categories, "monthly_requests" => $monthly]);
}

if ($action === "settings") {
    ensure_admin_settings($conn);
    $stmt = $conn->prepare("SELECT first_name, last_name, email, department FROM users WHERE user_id = ? AND role = 'admin'");
    $stmt->bind_param("i", $admin_id);
    $stmt->execute();
    $profile = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    admin_response(200, ["profile" => $profile, "settings" => setting_values($conn, $admin_id)]);
}

admin_response(400, ["message" => "Unknown admin page."]);

?>