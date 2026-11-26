DENTAL CLINIC MANAGEMENT SYSTEM — XAMPP SETUP

1. Extract the DENTALCLINIC1.0 folder into C:\xampp\htdocs\.
2. Start Apache and MySQL from XAMPP Control Panel.
3. The application uses SMILEWARE_DB_HOST, SMILEWARE_DB_PORT, SMILEWARE_DB_NAME, SMILEWARE_DB_USER, and SMILEWARE_DB_PASSWORD when set. Local XAMPP defaults are localhost:3306, dental_clinic, root, and an empty password.
4. For a clean installation, import database/dental_clinic.sql in phpMyAdmin. It creates the schema and the default admin only; it contains no sample patient, appointment, dentist, branch assignment, service, records.
5. Open http://localhost/DENTALCLINIC1.0/ and sign in at /admin/login.php.
6. Sign in with the default admin account and change its password immediately. Admin, receptionist, and dentist portals use email and password only.
7. Add real clinic services, dentists, branches and staff accounts in the Admin portal. Patients sign in with their email and password.

DEFAULT ADMIN — CLEAN INSTALL ONLY
Email: admin@gmail.com
Password: admin@123
Change this password immediately after first sign-in. Existing admin passwords are not reset by the application.

UPGRADE NOTE
The included SQL file is for a new empty database. It does not delete records in an existing database. Back up an existing installation before upgrading. This delivery removes old email-sending configuration and demo seed rows.
