<?php

session_start();

session_unset();
session_destroy();

if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), "", time() - 42000, $params["path"], $params["domain"] ?? "", $params["secure"], $params["httponly"]);
}
?>
<!doctype html>
<html><head><meta charset="utf-8"><title>Signing out</title></head>
<body>
<script>
  sessionStorage.removeItem('neighborcare_user_token');
  window.location.replace('../pages/user-login.html');
</script>
<noscript><a href="../pages/user-login.html">Continue to sign in</a></noscript>
</body></html>
