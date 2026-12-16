<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

unset($_SESSION['student_id']);
session_regenerate_id(true);
flash('You have been logged out.', 'info');
redirect(url('login.php'));
