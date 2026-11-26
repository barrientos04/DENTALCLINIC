<?php
// Public default page: send visitors directly to the patient portal.
// Staff/admin pages are available only by entering their URL directly.
header('Location: patient/index.php');
exit;
