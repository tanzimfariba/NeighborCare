<?php
session_name('ADMINSESSID');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'path' => '/'
]);
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db.php';

function admin_response(int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}
function admin_input(): array {
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true);
    return is_array($json) ? $json : $_POST;
}
function rows(mysqli $conn, string $sql): array {
    $result = $conn->query($sql);
    if (!$result) admin_response(500, ['message' => 'Database query failed.']);
    return $result->fetch_all(MYSQLI_ASSOC);
}
function notify_user(mysqli $conn, int $userId, string $title, string $message, string $type, ?int $relatedId = null): void {
    $stmt = $conn->prepare('INSERT INTO notifications (user_id,title,message,type,related_id) VALUES (?,?,?,?,?)');
    $stmt->bind_param('isssi', $userId, $title, $message, $type, $relatedId);
    if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('Notification could not be created.'); }
    $stmt->close();
}
function notify_admins(mysqli $conn, string $title, string $message, string $type, ?int $relatedId = null, int $excludeAdminId = 0): void {
    $stmt = $conn->prepare("SELECT user_id FROM users WHERE role='admin' AND status='active' AND user_id <> ?");
    $stmt->bind_param('i', $excludeAdminId); $stmt->execute();
    $admins = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
    foreach ($admins as $admin) notify_user($conn, (int)$admin['user_id'], $title, $message, $type, $relatedId);
}
function ensure_settings(mysqli $conn): void {
    $sql = "CREATE TABLE IF NOT EXISTS platform_settings (
        setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
        setting_value VARCHAR(255) NOT NULL,
        updated_by INT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_platform_setting_admin FOREIGN KEY (updated_by) REFERENCES users(user_id) ON DELETE SET NULL ON UPDATE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    if (!$conn->query($sql)) admin_response(500, ['message'=>'Could not initialize platform settings.']);
    $defaults = ['registration_enabled'=>'1','moderation_required'=>'1','admin_notifications_enabled'=>'1'];
    $stmt = $conn->prepare('INSERT IGNORE INTO platform_settings(setting_key,setting_value) VALUES(?,?)');
    foreach ($defaults as $k=>$v) { $stmt->bind_param('ss',$k,$v); $stmt->execute(); }
    $stmt->close();
}
function settings(mysqli $conn, int $adminId): array {
    ensure_settings($conn);
    $out=[];
    foreach (rows($conn,'SELECT setting_key,setting_value FROM platform_settings') as $r) $out[$r['setting_key']] = $r['setting_value']==='1';
    $stmt=$conn->prepare("SELECT two_factor_enabled FROM users WHERE user_id=? AND role='admin'"); $stmt->bind_param('i',$adminId); $stmt->execute();
    $r=$stmt->get_result()->fetch_assoc(); $stmt->close(); $out['two_factor_enabled']=(bool)($r['two_factor_enabled']??false);
    return $out;
}
function setting_enabled(mysqli $conn, string $key, bool $default=true): bool {
    ensure_settings($conn); $stmt=$conn->prepare('SELECT setting_value FROM platform_settings WHERE setting_key=? LIMIT 1'); $stmt->bind_param('s',$key); $stmt->execute(); $r=$stmt->get_result()->fetch_assoc(); $stmt->close(); return $r ? $r['setting_value']==='1' : $default;
}

if (($_SESSION['role'] ?? '') !== 'admin' || empty($_SESSION['user_id'])) admin_response(401,['message'=>'Admin sign-in required.']);
$adminId=(int)$_SESSION['user_id'];
$action=$_GET['action'] ?? $_POST['action'] ?? 'dashboard';
$input=$_SERVER['REQUEST_METHOD']==='POST' ? admin_input() : [];

try {
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if ($action==='request_status') {
        $id=(int)($input['request_id']??0); $status=$input['status']??'';
        if($id<1 || !in_array($status,['open','in_progress','completed','closed'],true)) admin_response(400,['message'=>'Choose a valid request status.']);
        $conn->begin_transaction();
        $stmt=$conn->prepare("SELECT user_id,title,status FROM help_requests WHERE request_id=? FOR UPDATE"); $stmt->bind_param('i',$id); $stmt->execute(); $r=$stmt->get_result()->fetch_assoc(); $stmt->close();
        if(!$r){$conn->rollback();admin_response(404,['message'=>'Request not found.']);}
        if($r['status']!==$status){
            $stmt=$conn->prepare('UPDATE help_requests SET status=? WHERE request_id=?'); $stmt->bind_param('si',$status,$id); if(!$stmt->execute()){ $stmt->close();$conn->rollback();admin_response(500,['message'=>'Could not update request.']); } $stmt->close();
            notify_user($conn,(int)$r['user_id'],'Help request updated','Your request "'.$r['title'].'" is now '.str_replace('_',' ',$status).'.','request_update',$id);
        }
        $conn->commit(); admin_response(200,['message'=>'Request status saved.']);
    }
    if ($action==='report_status') {
        $id=(int)($input['report_id']??0); $status=$input['status']??'';
        if($id<1||!in_array($status,['pending','reviewed','dismissed'],true)) admin_response(400,['message'=>'Choose a valid report status.']);
        $conn->begin_transaction();
        $stmt=$conn->prepare('SELECT reporter_id,status FROM reports WHERE report_id=? FOR UPDATE');$stmt->bind_param('i',$id);$stmt->execute();$r=$stmt->get_result()->fetch_assoc();$stmt->close();
        if(!$r){$conn->rollback();admin_response(404,['message'=>'Report not found.']);}
        if($r['status']!==$status){
            $stmt=$conn->prepare('UPDATE reports SET status=? WHERE report_id=?');$stmt->bind_param('si',$status,$id);if(!$stmt->execute()){ $stmt->close();$conn->rollback();admin_response(500,['message'=>'Could not update report.']);}$stmt->close();
            notify_user($conn,(int)$r['reporter_id'],'Report status updated','Your report #RPT-'.$id.' is now '.$status.'.','report_update',$id);
        }
        $conn->commit(); admin_response(200,['message'=>'Report status saved.']);
    }
    if ($action==='report_account_action') {
        $id=(int)($input['report_id']??0);$status=$input['status']??'';
        if($id<1||!in_array($status,['active','banned'],true)) admin_response(400,['message'=>'Choose a valid account action.']);
        $conn->begin_transaction();
        $stmt=$conn->prepare("SELECT r.reporter_id,r.reported_user_id,r.status report_status,u.status account_status FROM reports r JOIN users u ON u.user_id=r.reported_user_id WHERE r.report_id=? AND u.role='resident' FOR UPDATE");$stmt->bind_param('i',$id);$stmt->execute();$r=$stmt->get_result()->fetch_assoc();$stmt->close();
        if(!$r){$conn->rollback();admin_response(404,['message'=>'This report does not identify a resident account.']);}
        $uid=(int)$r['reported_user_id'];$reporter=(int)$r['reporter_id'];$changed=$r['account_status']!==$status;
        if($changed){$stmt=$conn->prepare("UPDATE users SET status=? WHERE user_id=? AND role='resident'");$stmt->bind_param('si',$status,$uid);if(!$stmt->execute()){ $stmt->close();$conn->rollback();admin_response(500,['message'=>'Could not update account.']);}$stmt->close();notify_user($conn,$uid,$status==='banned'?'Account suspended':'Account restored',$status==='banned'?'Your NeighborCare account has been suspended by an administrator.':'Your NeighborCare account has been restored.','account_update',$uid);}
        if($r['report_status']!=='reviewed'){$stmt=$conn->prepare("UPDATE reports SET status='reviewed' WHERE report_id=?");$stmt->bind_param('i',$id);$stmt->execute();$stmt->close();}
        if($changed||$r['report_status']!=='reviewed') notify_user($conn,$reporter,'Report reviewed','Your report #RPT-'.$id.' was reviewed.','report_update',$id);
        $conn->commit();admin_response(200,['message'=>'Account action saved and users notified.']);
    }
    if ($action==='user_status') {
        $uid=(int)($input['user_id']??0);$status=$input['status']??'';
        if($uid<1||!in_array($status,['active','pending','banned'],true)) admin_response(400,['message'=>'Choose a valid account status.']);
        $conn->begin_transaction();$stmt=$conn->prepare("SELECT first_name,last_name,status FROM users WHERE user_id=? AND role='resident' FOR UPDATE");$stmt->bind_param('i',$uid);$stmt->execute();$u=$stmt->get_result()->fetch_assoc();$stmt->close();
        if(!$u){$conn->rollback();admin_response(404,['message'=>'Resident account not found.']);}
        if($u['status']!==$status){$stmt=$conn->prepare("UPDATE users SET status=? WHERE user_id=? AND role='resident'");$stmt->bind_param('si',$status,$uid);if(!$stmt->execute()){ $stmt->close();$conn->rollback();admin_response(500,['message'=>'Could not update account status.']);}$stmt->close();notify_user($conn,$uid,'Account status updated','Your NeighborCare account status is now '.$status.'.','account_update',$uid);}
        $conn->commit();admin_response(200,['message'=>'Account status saved.']);
    }
    if ($action==='announcement_create') {
        $title=trim((string)($input['title']??''));$content=trim((string)($input['content']??''));
        if($title===''||$content===''||strlen($title)>200||strlen($content)>10000) admin_response(400,['message'=>'Enter a title and message.']);
        $conn->begin_transaction();$stmt=$conn->prepare('INSERT INTO announcements(admin_id,title,content) VALUES(?,?,?)');$stmt->bind_param('iss',$adminId,$title,$content);if(!$stmt->execute()){ $stmt->close();$conn->rollback();admin_response(500,['message'=>'Could not publish announcement.']);}$announcementId=$stmt->insert_id;$stmt->close();
        $stmt=$conn->prepare("INSERT INTO notifications(user_id,title,message,type,related_id) SELECT user_id,?,?, 'announcement', ? FROM users WHERE role='resident' AND status='active'");$msg=$title.': '.$content;$stmt->bind_param('ssi',$title,$msg,$announcementId);if(!$stmt->execute()){ $stmt->close();$conn->rollback();admin_response(500,['message'=>'Announcement saved but notifications could not be created.']);}$stmt->close();
        $conn->commit();admin_response(201,['message'=>'Announcement published and residents notified.','announcement_id'=>$announcementId]);
    }
    if ($action==='announcement_delete') {
        $id=(int)($input['announcement_id']??0);if($id<1)admin_response(400,['message'=>'Invalid announcement.']);$stmt=$conn->prepare('DELETE FROM announcements WHERE announcement_id=?');$stmt->bind_param('i',$id);$stmt->execute();$affected=$stmt->affected_rows;$stmt->close();if(!$affected)admin_response(404,['message'=>'Announcement not found.']);admin_response(200,['message'=>'Announcement deleted.']);
    }
    if ($action==='notification_read') {
        $id=(int)($input['notification_id']??0);$read=!empty($input['is_read'])?1:0;$stmt=$conn->prepare('UPDATE notifications SET is_read=? WHERE notification_id=? AND user_id=?');$stmt->bind_param('iii',$read,$id,$adminId);$stmt->execute();$stmt->close();admin_response(200,['message'=>'Notification updated.']);
    }
    if ($action==='notifications_read_all') {$stmt=$conn->prepare('UPDATE notifications SET is_read=1 WHERE user_id=? AND is_read=0');$stmt->bind_param('i',$adminId);$stmt->execute();$stmt->close();admin_response(200,['message'=>'Notifications marked as read.']);}
    if ($action==='settings_update') {
        $key=(string)($input['key']??'');$enabled=!empty($input['value'])?'1':'0';
        if($key==='two_factor_enabled') admin_response(400,['message'=>'Two-factor authentication requires authenticator setup before it can be enabled.']);
        if(!in_array($key,['registration_enabled','moderation_required','admin_notifications_enabled'],true))admin_response(400,['message'=>'Unknown setting.']);
        ensure_settings($conn);$stmt=$conn->prepare('INSERT INTO platform_settings(setting_key,setting_value,updated_by) VALUES(?,?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),updated_by=VALUES(updated_by)');$stmt->bind_param('ssi',$key,$enabled,$adminId);$stmt->execute();$stmt->close();admin_response(200,['message'=>'Setting saved.']);
    }
    if ($action==='profile_update') {
        $first=trim((string)($input['first_name']??''));$last=trim((string)($input['last_name']??''));$email=trim((string)($input['email']??''));$dept=trim((string)($input['department']??''));
        if($first===''||$last===''||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($first)>50||strlen($last)>50||strlen($email)>150||strlen($dept)>100)admin_response(400,['message'=>'Enter valid profile details.']);
        $stmt=$conn->prepare('UPDATE users SET first_name=?,last_name=?,email=?,department=? WHERE user_id=? AND role=\'admin\'');$stmt->bind_param('ssssi',$first,$last,$email,$dept,$adminId);if(!$stmt->execute()){ $stmt->close();admin_response(409,['message'=>'That email address is already in use.']);}$stmt->close();$_SESSION['first_name']=$first;$_SESSION['last_name']=$last;$_SESSION['email']=$email;admin_response(200,['message'=>'Profile saved.']);
    }
    if ($action==='password_update') {
        $current=(string)($input['current_password']??'');$new=(string)($input['new_password']??'');$stmt=$conn->prepare("SELECT password_hash FROM users WHERE user_id=? AND role='admin'");$stmt->bind_param('i',$adminId);$stmt->execute();$r=$stmt->get_result()->fetch_assoc();$stmt->close();if(!$r||!password_verify($current,$r['password_hash']))admin_response(401,['message'=>'Current password is incorrect.']);if(strlen($new)<12||!preg_match('/[A-Z]/',$new)||!preg_match('/[0-9]/',$new)||!preg_match('/[^A-Za-z0-9]/',$new))admin_response(400,['message'=>'Use 12 or more characters with an uppercase letter, a number, and a symbol.']);$hash=password_hash($new,PASSWORD_DEFAULT);$stmt=$conn->prepare('UPDATE users SET password_hash=? WHERE user_id=?');$stmt->bind_param('si',$hash,$adminId);$stmt->execute();$stmt->close();session_regenerate_id(true);admin_response(200,['message'=>'Password changed.']);
    }
    admin_response(400,['message'=>'Unknown admin action.']);
}

if ($action==='navigation') {
    $stmt=$conn->prepare("SELECT first_name,last_name,department,admin_level FROM users WHERE user_id=? AND role='admin' AND status='active'");$stmt->bind_param('i',$adminId);$stmt->execute();$profile=$stmt->get_result()->fetch_assoc();$stmt->close();if(!$profile)admin_response(403,['message'=>'Admin account is not active.']);
    $pending=(int)$conn->query("SELECT COUNT(*) total FROM reports WHERE status='pending'")->fetch_assoc()['total'];$stmt=$conn->prepare('SELECT COUNT(*) total FROM notifications WHERE user_id=? AND is_read=0');$stmt->bind_param('i',$adminId);$stmt->execute();$unread=(int)$stmt->get_result()->fetch_assoc()['total'];$stmt->close();admin_response(200,['profile'=>$profile,'pending_reports'=>$pending,'unread_notifications'=>$unread]);
}
if ($action==='dashboard') {
    $summary=$conn->query("SELECT (SELECT COUNT(*) FROM users WHERE role='resident') users,(SELECT COUNT(*) FROM help_requests WHERE status IN('open','in_progress')) active_requests,(SELECT COUNT(*) FROM reports WHERE status='pending') open_reports,(SELECT COUNT(*) FROM announcements) announcements")->fetch_assoc();
    $recent=rows($conn,"SELECT hr.request_id,hr.title,hr.status,hr.urgency,hr.created_at,c.name category,CONCAT(u.first_name,' ',u.last_name) resident FROM help_requests hr JOIN categories c ON c.category_id=hr.category_id JOIN users u ON u.user_id=hr.user_id ORDER BY hr.created_at DESC LIMIT 6");
    $requestStatus=array_fill_keys(['open','in_progress','completed','closed'],0);foreach(rows($conn,'SELECT status,COUNT(*) total FROM help_requests GROUP BY status') as $r)$requestStatus[$r['status']]=(int)$r['total'];
    $monthlyRows=rows($conn,"SELECT YEAR(created_at) year,MONTH(created_at) month,COUNT(*) total FROM help_requests WHERE created_at>=DATE_SUB(CURDATE(),INTERVAL 5 MONTH) GROUP BY YEAR(created_at),MONTH(created_at)");$lookup=[];foreach($monthlyRows as $r)$lookup[$r['year'].'-'.$r['month']]=(int)$r['total'];$monthly=[];$m=new DateTimeImmutable('first day of this month');for($i=5;$i>=0;$i--){$x=$m->modify("-$i months");$monthly[]=['label'=>$x->format('M'),'total'=>$lookup[$x->format('Y-n')]??0];}
    admin_response(200,['summary'=>$summary,'recent_requests'=>$recent,'request_status'=>$requestStatus,'monthly_requests'=>$monthly]);
}
if ($action==='users') admin_response(200,['users'=>rows($conn,"SELECT user_id,first_name,last_name,email,neighborhood,role,status,created_at FROM users ORDER BY created_at DESC")]);
if ($action==='user_profile') {
    $uid=(int)($_GET['user_id']??0);if($uid<1)admin_response(400,['message'=>'Choose a valid user profile.']);$stmt=$conn->prepare('SELECT user_id,first_name,last_name,email,phone,address,newsletter,neighborhood,points,role,status,department,admin_level,two_factor_enabled,profile_photo,created_at FROM users WHERE user_id=? LIMIT 1');$stmt->bind_param('i',$uid);$stmt->execute();$u=$stmt->get_result()->fetch_assoc();$stmt->close();if(!$u)admin_response(404,['message'=>'User profile not found.']);
    $stmt=$conn->prepare('SELECT COUNT(*) total FROM help_requests WHERE user_id=?');$stmt->bind_param('i',$uid);$stmt->execute();$u['request_count']=(int)$stmt->get_result()->fetch_assoc()['total'];$stmt->close();$stmt=$conn->prepare("SELECT COUNT(*) total FROM offers WHERE helper_id=? AND status='completed'");$stmt->bind_param('i',$uid);$stmt->execute();$u['completed_help_count']=(int)$stmt->get_result()->fetch_assoc()['total'];$stmt->close();admin_response(200,['user'=>$u]);
}
if ($action==='requests') {
    $requests=rows($conn,"SELECT hr.request_id,hr.title,hr.status,hr.urgency,hr.location,hr.created_at,c.name category,CONCAT(u.first_name,' ',u.last_name) resident FROM help_requests hr JOIN categories c ON c.category_id=hr.category_id JOIN users u ON u.user_id=hr.user_id ORDER BY hr.created_at DESC");$categories=rows($conn,'SELECT name FROM categories ORDER BY name ASC');admin_response(200,['requests'=>$requests,'categories'=>$categories]);
}
if ($action==='reports') {
    $reports=rows($conn,"SELECT r.report_id,r.reason,r.status,r.created_at,CONCAT(reporter.first_name,' ',reporter.last_name) reporter,r.reported_user_id,r.reported_request_id,CONCAT(target.first_name,' ',target.last_name) reported_user,target.status reported_user_status,target.role reported_user_role,hr.title reported_request FROM reports r JOIN users reporter ON reporter.user_id=r.reporter_id LEFT JOIN users target ON target.user_id=r.reported_user_id LEFT JOIN help_requests hr ON hr.request_id=r.reported_request_id ORDER BY r.created_at DESC");$counts=array_fill_keys(['pending','reviewed','dismissed'],0);foreach(rows($conn,'SELECT status,COUNT(*) total FROM reports GROUP BY status') as $r)$counts[$r['status']]=(int)$r['total'];admin_response(200,['reports'=>$reports,'counts'=>$counts]);
}
if ($action==='announcements') admin_response(200,['announcements'=>rows($conn,"SELECT a.announcement_id,a.title,a.content,a.created_at,CONCAT(u.first_name,' ',u.last_name) author,(SELECT COUNT(*) FROM users WHERE role='resident' AND status='active') reach FROM announcements a JOIN users u ON u.user_id=a.admin_id ORDER BY a.created_at DESC")]);
if ($action==='notifications') {$stmt=$conn->prepare("SELECT notification_id,title,message,type,is_read,created_at FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 100");$stmt->bind_param('i',$adminId);$stmt->execute();$n=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);$stmt->close();admin_response(200,['notifications'=>$n]);}
if ($action==='statistics') {
    $days=(int)($_GET['days']??30);if(!in_array($days,[30,90,365],true))$days=30;$summary=$conn->query("SELECT (SELECT COUNT(*) FROM users WHERE role='resident') users,(SELECT COUNT(*) FROM help_requests WHERE created_at>=DATE_SUB(NOW(),INTERVAL $days DAY)) requests_created,(SELECT COUNT(*) FROM help_requests WHERE status='completed') requests_completed,(SELECT COUNT(*) FROM offers WHERE created_at>=DATE_SUB(NOW(),INTERVAL $days DAY)) offers")->fetch_assoc();$total=(int)$conn->query('SELECT COUNT(*) total FROM help_requests')->fetch_assoc()['total'];$summary['completion_rate']=$total?round(((int)$summary['requests_completed']/$total)*100,1):0;$categories=rows($conn,"SELECT c.name,COUNT(hr.request_id) total FROM categories c LEFT JOIN help_requests hr ON hr.category_id=c.category_id AND hr.created_at>=DATE_SUB(NOW(),INTERVAL $days DAY) GROUP BY c.category_id,c.name ORDER BY total DESC,c.name ASC LIMIT 6");$months=rows($conn,"SELECT YEAR(created_at) year,MONTH(created_at) month,COUNT(*) total FROM help_requests WHERE created_at>=DATE_SUB(CURDATE(),INTERVAL 5 MONTH) GROUP BY YEAR(created_at),MONTH(created_at)");$lookup=[];foreach($months as $r)$lookup[$r['year'].'-'.$r['month']]=(int)$r['total'];$monthly=[];$m=new DateTimeImmutable('first day of this month');for($i=5;$i>=0;$i--){$x=$m->modify("-$i months");$monthly[]=['label'=>$x->format('M'),'total'=>$lookup[$x->format('Y-n')]??0];}admin_response(200,['summary'=>$summary,'categories'=>$categories,'monthly_requests'=>$monthly]);
}
if ($action==='settings') {$stmt=$conn->prepare("SELECT first_name,last_name,email,department FROM users WHERE user_id=? AND role='admin'");$stmt->bind_param('i',$adminId);$stmt->execute();$profile=$stmt->get_result()->fetch_assoc();$stmt->close();admin_response(200,['profile'=>$profile,'settings'=>settings($conn,$adminId)]);}
admin_response(400,['message'=>'Unknown admin page.']);
} catch (Throwable $e) {
    if ($conn->errno) { /* connection remains usable for normal requests */ }
    error_log('NeighborCare admin API: '.$e->getMessage());
    admin_response(500,['message'=>'The admin operation could not be completed.']);
}
?>
