<?php
require dirname(__DIR__) . '/app/bootstrap.php';
if (!is_file(BASE_PATH . '/storage/installed.lock')) { header('Location: ' . url('install/')); exit; }
if (empty($_SESSION['user_id'])) { header('Location: ' . url('login.php')); exit; }
header('Location: ' . url('dashboard.php')); exit;
