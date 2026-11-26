<?php
require_once '../config/database.php';

// Keep the staff portal out of the public-facing homepage.
// Direct visits to /admin/ go straight to staff sign-in unless already authenticated.
if (isset($_SESSION['user']) && in_array(($_SESSION['user']['role'] ?? ''), ['admin', 'receptionist', 'dentist'], true)) {
    redirect('dashboard.php');
}
redirect('login.php');
