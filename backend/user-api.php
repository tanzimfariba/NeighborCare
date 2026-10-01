<?php

session_start();
require_once __DIR__ . "/db.php";

header("Content-Type: application/json; charset=utf-8");

if (empty($_SESSION["user_id"])) {
    http_response_code(401);
    echo json_encode(["error" => "You must be logged in."]);
    exit;
}

$user_id = (int) $_SESSION["user_id"];
$account_stmt = $conn->prepare("SELECT role, status FROM users WHERE user_id = ? LIMIT 1");
$account_stmt->bind_param("i", $user_id);
$account_stmt->execute();
$account = $account_stmt->get_result()->fetch_assoc();
$account_stmt->close();
if (!$account || $account["role"] !== "resident" || $account["status"] !== "active") {
    session_unset();
    session_destroy();
    http_response_code(403);
    echo json_encode(["error" => "This account is not active."]);
    exit;
}

$action = $_GET["action"] ?? $_POST["action"] ?? "dashboard";

function api_error(string $message, int $status = 400): void
{
    http_response_code($status);
    echo json_encode(["error" => $message]);
    exit;
}

function request_payload(): array
{
    $content_type = $_SERVER["CONTENT_TYPE"] ?? "";
    if (stripos($content_type, "application/json") !== false) {
        $payload = json_decode(file_get_contents("php://input"), true);
        return is_array($payload) ? $payload : [];
    }

    return $_POST;
}

function clean_string($value, int $max_length = 255): string
{
    return substr(trim((string) $value), 0, $max_length);
}

function request_rows(mysqli $conn, string $where = "", string $types = "", array $params = []): array
{
    $sql = "SELECT hr.request_id, hr.user_id, hr.title, hr.description, hr.status,
                   hr.urgency, hr.location, hr.created_at, c.name AS category,
                   CONCAT(u.first_name, ' ', u.last_name) AS requester
            FROM help_requests hr
            JOIN categories c ON c.category_id = hr.category_id
            JOIN users u ON u.user_id = hr.user_id
            $where
            ORDER BY hr.created_at DESC";
    $stmt = $conn->prepare($sql);
    if ($types !== "") {
        $bind = [$types];
        foreach ($params as $key => $value) {
            $bind[] = &$params[$key];
        }
        call_user_func_array([$stmt, "bind_param"], $bind);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

if ($action === "dashboard") {
    $stmt = $conn->prepare("SELECT user_id, first_name, last_name, email, address, neighborhood, points FROM users WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$user) api_error("User account not found.", 404);

    $name = trim($user["first_name"] . " " . $user["last_name"]);
    $address_parts = array_map("trim", explode(",", (string) $user["address"]));
    $location = $user["neighborhood"] ?: ($address_parts[count($address_parts) > 1 ? count($address_parts) - 2 : 0] ?? "Local Area");
    $initials = strtoupper(substr($user["first_name"], 0, 1) . substr($user["last_name"], 0, 1));
    $my_requests = array_slice(request_rows($conn, "WHERE hr.user_id = ? AND hr.status IN ('open', 'in_progress')", "i", [$user_id]), 0, 10);
    $nearby_requests = array_slice(request_rows($conn, "WHERE hr.status = 'open' AND hr.user_id <> ?", "i", [$user_id]), 0, 10);
    $stmt = $conn->prepare("SELECT
        (SELECT COUNT(*) FROM offers WHERE helper_id = ? AND status IN ('pending', 'accepted')) AS volunteering,
        (SELECT COUNT(*) FROM offers WHERE helper_id = ? AND status = 'completed') AS tasks_done,
        (SELECT COUNT(*) FROM help_requests WHERE user_id = ? AND status = 'completed') AS completed_requests,
        (SELECT COUNT(*) FROM help_requests WHERE user_id = ? AND status IN ('open', 'in_progress')) AS active_requests");
    $stmt->bind_param("iiii", $user_id, $user_id, $user_id, $user_id);
    $stmt->execute();
    $stats = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $points = (int) $user["points"];
    $tier = $points >= 500 ? "Platinum" : ($points >= 200 ? "Gold" : ($points >= 100 ? "Silver" : "Bronze"));
    $stmt = $conn->prepare("SELECT COUNT(*) AS count FROM notifications WHERE user_id = ? AND is_read = 0");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $unread = (int) $stmt->get_result()->fetch_assoc()["count"];
    $stmt->close();
    $stmt = $conn->prepare("SELECT title, message, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 5");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $recent_notifications = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    echo json_encode([
        "user" => [
            "id" => (int) $user["user_id"], "first_name" => $user["first_name"], "last_name" => $user["last_name"],
            "name" => $name, "initials" => $initials, "email" => $user["email"], "address" => $user["address"],
            "location" => $location, "neighborhood" => $user["neighborhood"], "points" => $points, "tier" => $tier
        ],
        "my_requests" => $my_requests,
        "nearby_requests" => $nearby_requests,
        "unread_notifications" => $unread,
        "notifications" => $recent_notifications,
        "stats" => [
            "active_requests" => (int) $stats["active_requests"],
            "volunteering" => (int) $stats["volunteering"],
            "tasks_done" => (int) $stats["tasks_done"],
            "completed_requests" => (int) $stats["completed_requests"]
        ]
    ]);
    exit;
}

if ($action === "create_request" && $_SERVER["REQUEST_METHOD"] === "POST") {
    $payload = request_payload();
    $title = clean_string($payload["title"] ?? "", 200);
    $description = clean_string($payload["description"] ?? "", 5000);
    $category = clean_string($payload["category"] ?? "", 100);
    $urgency = ucfirst(strtolower(clean_string($payload["urgency"] ?? "Medium", 10)));
    $location = clean_string($payload["location"] ?? "", 255);
    if ($title === "" || $category === "" || $location === "" || !in_array($urgency, ["Low", "Medium", "High"], true)) {
        api_error("Title, category, urgency, and location are required.");
    }

    $stmt = $conn->prepare("SELECT category_id FROM categories WHERE name = ? LIMIT 1");
    $stmt->bind_param("s", $category);
    $stmt->execute();
    $category_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$category_row) api_error("Please select a valid category.");

    $category_id = (int) $category_row["category_id"];
    $stmt = $conn->prepare("INSERT INTO help_requests (user_id, category_id, title, description, urgency, location) VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("iissss", $user_id, $category_id, $title, $description, $urgency, $location);
    if (!$stmt->execute()) api_error("Unable to create the request.", 500);
    $request_id = $conn->insert_id;
    $stmt->close();

    $message = $name = "A new help request was posted in " . $location . ".";
    $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type, related_id) SELECT user_id, ?, ?, 'new_request', ? FROM users WHERE user_id <> ?");
    $notification_title = "New request nearby";
    $stmt->bind_param("ssii", $notification_title, $message, $request_id, $user_id);
    $stmt->execute();
    $stmt->close();
    echo json_encode(["success" => true, "request_id" => $request_id]);
    exit;
}

if ($action === "requests") {
    $query = clean_string($_GET["q"] ?? "", 100);
    $status = clean_string($_GET["status"] ?? "", 20);
    $urgency = ucfirst(strtolower(clean_string($_GET["urgency"] ?? "", 10)));
    $category = clean_string($_GET["category"] ?? "", 100);
    $location = clean_string($_GET["location"] ?? "", 255);
    $where = "WHERE hr.user_id <> ? AND hr.status <> 'closed'";
    $types = "i";
    $params = [$user_id];
    if ($query !== "") { $where .= " AND (hr.title LIKE ? OR hr.description LIKE ? OR CONCAT(u.first_name, ' ', u.last_name) LIKE ?)"; $like = "%$query%"; $types .= "sss"; array_push($params, $like, $like, $like); }
    if (in_array($status, ["open", "in_progress", "completed"], true)) { $where .= " AND hr.status = ?"; $types .= "s"; $params[] = $status; }
    if (in_array($urgency, ["Low", "Medium", "High"], true)) { $where .= " AND hr.urgency = ?"; $types .= "s"; $params[] = $urgency; }
    if ($category !== "") { $where .= " AND c.name = ?"; $types .= "s"; $params[] = $category; }
    if ($location !== "") { $where .= " AND hr.location = ?"; $types .= "s"; $params[] = $location; }
    echo json_encode(["requests" => request_rows($conn, $where, $types, $params)]);
    exit;
}

if ($action === "volunteer" && $_SERVER["REQUEST_METHOD"] === "POST") {
    $payload = request_payload();
    $request_id = (int) ($payload["request_id"] ?? 0);
    $stmt = $conn->prepare("SELECT user_id, title FROM help_requests WHERE request_id = ? AND status = 'open' LIMIT 1");
    $stmt->bind_param("i", $request_id);
    $stmt->execute();
    $request = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$request || (int) $request["user_id"] === $user_id) api_error("This request is no longer available.");
    $stmt = $conn->prepare("SELECT offer_id FROM offers WHERE request_id = ? AND helper_id = ? LIMIT 1");
    $stmt->bind_param("ii", $request_id, $user_id);
    $stmt->execute();
    if ($stmt->get_result()->num_rows > 0) api_error("You already volunteered for this request.");
    $stmt->close();
    $status = "pending";
    $stmt = $conn->prepare("INSERT INTO offers (request_id, helper_id, status) VALUES (?, ?, ?)");
    $stmt->bind_param("iis", $request_id, $user_id, $status);
    $stmt->execute();
    $stmt->close();
    $title = "A neighbor volunteered";
    $message = "Someone volunteered to help with your request: " . $request["title"];
    $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type, related_id) VALUES (?, ?, ?, 'offer', ?)");
    $owner_id = (int) $request["user_id"];
    $stmt->bind_param("issi", $owner_id, $title, $message, $request_id);
    $stmt->execute();
    $stmt->close();
    echo json_encode(["success" => true]);
    exit;
}

if ($action === "report_request_action" && $_SERVER["REQUEST_METHOD"] === "POST") {
    $payload = request_payload();
    $offer_id = (int) ($payload["offer_id"] ?? 0);
    $disposition = clean_string($payload["disposition"] ?? "", 20);
    if ($offer_id < 1 || !in_array($disposition, ["reopen", "cancel"], true)) {
        api_error("Choose whether to reopen or cancel this request.");
    }

    $conn->begin_transaction();
    $stmt = $conn->prepare("SELECT o.request_id, o.helper_id, hr.status AS request_status
        FROM offers o JOIN help_requests hr ON hr.request_id = o.request_id
        WHERE o.offer_id = ? AND hr.user_id = ? FOR UPDATE");
    $stmt->bind_param("ii", $offer_id, $user_id);
    $stmt->execute();
    $offer = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$offer) {
        $conn->rollback();
        api_error("You can only manage your own request.", 403);
    }
    if ($offer["request_status"] === "completed") {
        $conn->rollback();
        api_error("A confirmed completed request cannot be changed.", 409);
    }

    $request_id = (int) $offer["request_id"];
    $helper_id = (int) $offer["helper_id"];
    $stmt = $conn->prepare("SELECT report_id FROM reports
        WHERE reporter_id = ? AND reported_user_id = ? AND reported_request_id = ? LIMIT 1");
    $stmt->bind_param("iii", $user_id, $helper_id, $request_id);
    $stmt->execute();
    $has_report = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if (!$has_report) {
        $conn->rollback();
        api_error("Report the volunteer before changing this request.", 403);
    }

    $request_status = $disposition === "cancel" ? "closed" : "open";
    $stmt = $conn->prepare("UPDATE help_requests SET status = ? WHERE request_id = ? AND user_id = ? AND status <> 'completed'");
    $stmt->bind_param("sii", $request_status, $request_id, $user_id);
    if (!$stmt->execute()) {
        $stmt->close();
        $conn->rollback();
        api_error("Could not update the request.", 500);
    }
    $stmt->close();

    if ($disposition === "cancel") {
        $stmt = $conn->prepare("UPDATE offers SET status = 'rejected' WHERE request_id = ? AND status IN ('pending', 'accepted', 'completed')");
        $stmt->bind_param("i", $request_id);
    } else {
        $stmt = $conn->prepare("UPDATE offers SET status = 'rejected' WHERE offer_id = ? AND status <> 'rejected'");
        $stmt->bind_param("i", $offer_id);
    }
    if (!$stmt->execute()) {
        $stmt->close();
        $conn->rollback();
        api_error("Could not update volunteer offers.", 500);
    }
    $stmt->close();
    $conn->commit();
    $message = $disposition === "cancel" ? "Request canceled." : "Request reopened for other volunteers.";
    echo json_encode(["success" => true, "status" => $request_status, "message" => $message]);
    exit;
}

if ($action === "report_volunteer" && $_SERVER["REQUEST_METHOD"] === "POST") {
    $payload = request_payload();
    $offer_id = (int) ($payload["offer_id"] ?? 0);
    $reason = trim((string) ($payload["reason"] ?? ""));
    if ($offer_id < 1 || $reason === "" || strlen($reason) > 2000) {
        api_error("Write a reason for the report (up to 2,000 characters).");
    }

    $stmt = $conn->prepare("SELECT o.request_id, o.helper_id, o.status, hr.user_id AS owner_id
                            FROM offers o JOIN help_requests hr ON hr.request_id = o.request_id
                            WHERE o.offer_id = ? LIMIT 1");
    $stmt->bind_param("i", $offer_id);
    $stmt->execute();
    $offer = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$offer) api_error("Volunteer offer not found.", 404);
    if ((int) $offer["owner_id"] !== $user_id) {
        api_error("You can only report a volunteer on your own request.", 403);
    }

    $reported_user_id = (int) $offer["helper_id"];
    $request_id = (int) $offer["request_id"];
    $stmt = $conn->prepare("SELECT report_id FROM reports
                            WHERE reporter_id = ? AND reported_user_id = ? AND reported_request_id = ? AND status = 'pending'
                            LIMIT 1");
    $stmt->bind_param("iii", $user_id, $reported_user_id, $request_id);
    $stmt->execute();
    $already_reported = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    if ($already_reported) api_error("You already have a pending report for this volunteer and request.", 409);

    $stmt = $conn->prepare("INSERT INTO reports (reporter_id, reported_user_id, reported_request_id, reason, status)
                            VALUES (?, ?, ?, ?, 'pending')");
    $stmt->bind_param("iiis", $user_id, $reported_user_id, $request_id, $reason);
    if (!$stmt->execute()) api_error("Could not submit the report.", 500);
    $stmt->close();
    http_response_code(201);
    echo json_encode(["success" => true, "message" => "Your report was sent to the admin."]);
    exit;
}

if ($action === "offer_action" && $_SERVER["REQUEST_METHOD"] === "POST") {
    $payload = request_payload();
    $offer_id = (int) ($payload["offer_id"] ?? 0);
    $next_status = clean_string($payload["status"] ?? "", 20);
    if (!in_array($next_status, ["accepted", "rejected", "completed"], true)) {
        api_error("Invalid offer status.");
    }

    $stmt = $conn->prepare("SELECT o.request_id, o.helper_id, o.status, hr.user_id AS owner_id, hr.title
                            FROM offers o JOIN help_requests hr ON hr.request_id = o.request_id
                            WHERE o.offer_id = ? LIMIT 1");
    $stmt->bind_param("i", $offer_id);
    $stmt->execute();
    $offer = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$offer) api_error("Offer not found.", 404);

    $owner_id = (int) $offer["owner_id"];
    $helper_id = (int) $offer["helper_id"];
    $current_status = $offer["status"];
    $is_owner = $user_id === $owner_id;
    $is_helper = $user_id === $helper_id;
    $allowed = ($is_owner && in_array($next_status, ["accepted", "rejected"], true) && $current_status === "pending")
        || ($is_helper && $next_status === "completed" && $current_status === "accepted")
        || ($is_owner && $next_status === "completed" && $current_status === "completed");
    if (!$allowed) api_error("You cannot make that status change.", 403);

    if ($is_owner && $next_status === "completed" && $current_status === "completed") {
        $stmt = $conn->prepare("SELECT status FROM help_requests WHERE request_id = ? AND user_id = ? LIMIT 1");
        $stmt->bind_param("ii", $offer["request_id"], $user_id);
        $stmt->execute();
        $request_state = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$request_state || $request_state["status"] === "completed") {
            api_error("This request has already been confirmed.");
        }

        $conn->begin_transaction();
        $stmt = $conn->prepare("UPDATE help_requests SET status = 'completed' WHERE request_id = ? AND user_id = ? AND status <> 'completed'");
        $stmt->bind_param("ii", $offer["request_id"], $user_id);
        $stmt->execute();
        $request_updated = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$request_updated) {
            $conn->rollback();
            api_error("This request has already been confirmed.");
        }

        $stmt = $conn->prepare("UPDATE users SET points = points + 10 WHERE user_id = ?");
        $stmt->bind_param("i", $helper_id);
        $stmt->execute();
        $stmt->close();

        $notification_title = "Help confirmed";
        $notification_message = "You earned 10 kindness points for completing: " . $offer["title"];
        $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type, related_id) VALUES (?, ?, ?, 'completion', ?)");
        $stmt->bind_param("issi", $helper_id, $notification_title, $notification_message, $offer["request_id"]);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
        echo json_encode(["success" => true, "status" => "completed"]);
        exit;
    }

    $stmt = $conn->prepare("UPDATE offers SET status = ? WHERE offer_id = ?");
    $stmt->bind_param("si", $next_status, $offer_id);
    $stmt->execute();
    $stmt->close();
    if ($next_status === "accepted") {
        $stmt = $conn->prepare("UPDATE help_requests SET status = 'in_progress' WHERE request_id = ? AND user_id = ?");
        $stmt->bind_param("ii", $offer["request_id"], $user_id);
        $stmt->execute();
        $stmt->close();
    }
    $notification_title = $next_status === "accepted" ? "Volunteer accepted" : ($next_status === "rejected" ? "Volunteer request declined" : "Volunteer marked help completed");
    $notification_message = $next_status === "accepted" ? "You were selected to help with: " . $offer["title"] : ($next_status === "rejected" ? "Your offer was not selected for: " . $offer["title"] : "A volunteer marked this request completed. Please confirm the help was received.");
    $recipient_id = $is_owner ? $helper_id : $owner_id;
    $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type, related_id) VALUES (?, ?, ?, 'offer_update', ?)");
    $stmt->bind_param("issi", $recipient_id, $notification_title, $notification_message, $offer["request_id"]);
    $stmt->execute();
    $stmt->close();
    echo json_encode(["success" => true, "status" => $next_status]);
    exit;
}

if ($action === "history") {
    $my_requests = request_rows($conn, "WHERE hr.user_id = ?", "i", [$user_id]);
    $stmt = $conn->prepare("SELECT hr.request_id, hr.title, hr.description, hr.status, hr.urgency, hr.location, hr.created_at, c.name AS category, CONCAT(u.first_name, ' ', u.last_name) AS requester
                            FROM offers o JOIN help_requests hr ON hr.request_id = o.request_id JOIN categories c ON c.category_id = hr.category_id JOIN users u ON u.user_id = hr.user_id
                            WHERE o.helper_id = ? ORDER BY o.created_at DESC");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $volunteered = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $stmt = $conn->prepare("SELECT o.offer_id, o.request_id, o.helper_id, o.status, o.created_at,
                                   CONCAT(u.first_name, ' ', u.last_name) AS helper_name,
                                   hr.title, hr.status AS request_status,
                                   EXISTS(SELECT 1 FROM reports r WHERE r.reporter_id = hr.user_id AND r.reported_user_id = o.helper_id AND r.reported_request_id = hr.request_id) AS has_reported_volunteer
                            FROM offers o JOIN users u ON u.user_id = o.helper_id
                            JOIN help_requests hr ON hr.request_id = o.request_id
                            WHERE hr.user_id = ? ORDER BY o.created_at DESC");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $offers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($volunteered as &$activity) {
        $activity["offer_id"] = null;
        $activity["offer_status"] = "";
        $offer_stmt = $conn->prepare("SELECT offer_id, status FROM offers WHERE request_id = ? AND helper_id = ? LIMIT 1");
        $activity_request_id = (int) $activity["request_id"];
        $offer_stmt->bind_param("ii", $activity_request_id, $user_id);
        $offer_stmt->execute();
        $offer_data = $offer_stmt->get_result()->fetch_assoc();
        if ($offer_data) {
            $activity["offer_id"] = (int) $offer_data["offer_id"];
            $activity["offer_status"] = $offer_data["status"];
        }
        $offer_stmt->close();
    }
    unset($activity);
    echo json_encode(["requests" => $my_requests, "volunteered" => $volunteered, "offers" => $offers]);
    exit;
}

if ($action === "notifications") {
    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        $payload = request_payload();
        $notification_id = (int) ($payload["notification_id"] ?? 0);
        if ($notification_id > 0) {
            $stmt = $conn->prepare("SELECT notification_id FROM notifications WHERE notification_id = ? AND user_id = ? LIMIT 1");
            $stmt->bind_param("ii", $notification_id, $user_id);
            $stmt->execute();
            $belongs_to_user = $stmt->get_result()->num_rows === 1;
            $stmt->close();
            if (!$belongs_to_user) api_error("Notification not found.", 404);

            $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?");
            $stmt->bind_param("ii", $notification_id, $user_id);
            $stmt->execute();
            $stmt->close();
            echo json_encode(["success" => true, "notification_id" => $notification_id, "is_read" => true]);
            exit;
        }

        $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $stmt->close();
    }
    $stmt = $conn->prepare("SELECT notification_id, title, message, type, related_id, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 50");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    echo json_encode(["notifications" => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
    $stmt->close();
    exit;
}

if ($action === "profile") {
    $profile_user_id = (int) ($_GET["user_id"] ?? $user_id);
    $is_public_profile = $profile_user_id !== $user_id;
    if ($is_public_profile && $_SERVER["REQUEST_METHOD"] !== "GET") {
        api_error("You cannot edit another user's profile.", 403);
    }

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        $payload = request_payload();
        $name_parts = preg_split('/\s+/', clean_string($payload["name"] ?? "", 100), 2);
        $first_name = clean_string($name_parts[0] ?? "", 50);
        $last_name = clean_string($name_parts[1] ?? "", 50);
        $email = clean_string($payload["email"] ?? "", 150);
        $neighborhood = clean_string($payload["neighborhood"] ?? "", 100);
        if ($first_name === "" || $last_name === "" || !filter_var($email, FILTER_VALIDATE_EMAIL)) api_error("Please provide a valid name and email.");
        $stmt = $conn->prepare("UPDATE users SET first_name = ?, last_name = ?, email = ?, neighborhood = ?, address = ? WHERE user_id = ?");
        $stmt->bind_param("sssssi", $first_name, $last_name, $email, $neighborhood, $neighborhood, $user_id);
        if (!$stmt->execute()) api_error("Unable to save profile. The email may already be in use.", 409);
        $stmt->close();
    }
    $stmt = $conn->prepare("SELECT user_id, first_name, last_name, email, address, neighborhood, points, created_at FROM users WHERE user_id = ? AND role = 'resident' AND status = 'active'");
    $stmt->bind_param("i", $profile_user_id);
    $stmt->execute();
    $profile = $stmt->get_result()->fetch_assoc();
    if ($profile) {
        $profile["name"] = trim($profile["first_name"] . " " . $profile["last_name"]);
        $profile["initials"] = strtoupper(substr($profile["first_name"], 0, 1) . substr($profile["last_name"], 0, 1));
        $profile["location"] = $profile["neighborhood"] ?: $profile["address"];
        $profile_points = (int) $profile["points"];
        $profile["tier"] = $profile_points >= 500 ? "Platinum" : ($profile_points >= 200 ? "Gold" : ($profile_points >= 100 ? "Silver" : "Bronze"));
        $stats_stmt = $conn->prepare("SELECT
            (SELECT COUNT(*) FROM help_requests WHERE user_id = ?) AS request_count,
            (SELECT COUNT(*) FROM offers WHERE helper_id = ?) AS volunteering_count,
            (SELECT COUNT(*) FROM help_requests WHERE user_id = ? AND status = 'completed') +
            (SELECT COUNT(*) FROM offers WHERE helper_id = ? AND status = 'completed') AS completed_count");
        $stats_stmt->bind_param("iiii", $profile_user_id, $profile_user_id, $profile_user_id, $profile_user_id);
        $stats_stmt->execute();
        $profile["stats"] = $stats_stmt->get_result()->fetch_assoc();
        $stats_stmt->close();
    }
    echo json_encode(["user" => $profile]);
    $stmt->close();
    exit;
}

api_error("Unknown action.", 404);