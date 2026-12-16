<?php
declare(strict_types=1);
require __DIR__ . '/../../app/bootstrap.php';

unset($_SESSION['admin_id']);
session_regenerate_id(true);
redirect(admin_url('login.php'));
