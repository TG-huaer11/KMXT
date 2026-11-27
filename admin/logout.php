<?php
require_once __DIR__ . '/../common.php';
unset($_SESSION[ADMIN_SESSION], $_SESSION['admin_id'], $_SESSION['csrf_token']);
header('Location: login.php');
exit;