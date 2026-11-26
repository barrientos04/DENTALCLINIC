-- Optional fictional test dentist accounts for local development only.
-- Import the clinic schema first. All accounts below use:
-- Password: SmileDemo!2026
-- Sign in at admin/login.php. These are test records, not real clinic staff.

USE dental_clinic;

INSERT IGNORE INTO users (fullname,email,password,role,phone,branch) VALUES
('Andrea Santos','andrea.santos.taytay2@smileware.test','$2y$10$NEukBI9QsyZucThu5djqbO9tzMc4Za2H8k8rU4VayWblBQL4kQmlm','dentist','','Taytay Branch'),
('Miguel Reyes','miguel.reyes.taytay2@smileware.test','$2y$10$NEukBI9QsyZucThu5djqbO9tzMc4Za2H8k8rU4VayWblBQL4kQmlm','dentist','','Taytay Branch'),
('Carla Mendoza','carla.mendoza.taytay2@smileware.test','$2y$10$NEukBI9QsyZucThu5djqbO9tzMc4Za2H8k8rU4VayWblBQL4kQmlm','dentist','','Taytay Branch'),
('Rafael Cruz','rafael.cruz.taytay@smileware.test','$2y$10$NEukBI9QsyZucThu5djqbO9tzMc4Za2H8k8rU4VayWblBQL4kQmlm','dentist','','Taytay Branch'),
('Daniel Garcia','daniel.garcia.cainta@smileware.test','$2y$10$NEukBI9QsyZucThu5djqbO9tzMc4Za2H8k8rU4VayWblBQL4kQmlm','dentist','','Cainta Branch'),
('Sofia Villanueva','sofia.villanueva.lipa@smileware.test','$2y$10$NEukBI9QsyZucThu5djqbO9tzMc4Za2H8k8rU4VayWblBQL4kQmlm','dentist','','Lipa City Branch (Solleza & Co. Dental Clinic)'),
('Paolo Castillo','paolo.castillo.batangas@smileware.test','$2y$10$NEukBI9QsyZucThu5djqbO9tzMc4Za2H8k8rU4VayWblBQL4kQmlm','dentist','','Batangas City Branch'),
('Camille Navarro','camille.navarro.stotomas@smileware.test','$2y$10$NEukBI9QsyZucThu5djqbO9tzMc4Za2H8k8rU4VayWblBQL4kQmlm','dentist','','Sto. Tomas Branch'),
('Luis Bautista','luis.bautista.rosario@smileware.test','$2y$10$NEukBI9QsyZucThu5djqbO9tzMc4Za2H8k8rU4VayWblBQL4kQmlm','dentist','','Rosario Branch'),
('Elena Ramos','elena.ramos.guiguinto@smileware.test','$2y$10$NEukBI9QsyZucThu5djqbO9tzMc4Za2H8k8rU4VayWblBQL4kQmlm','dentist','','Guiguinto Branch');

INSERT INTO dentists (user_id,name,specialization,available_days)
SELECT u.id,u.fullname,
       CASE u.email
         WHEN 'miguel.reyes.taytay2@smileware.test' THEN 'Orthodontics'
         WHEN 'carla.mendoza.taytay2@smileware.test' THEN 'Oral Surgery'
         ELSE 'General Dentistry'
       END,
       'Mon,Tue,Wed,Thu,Fri,Sat'
FROM users u
WHERE u.email IN (
 'andrea.santos.taytay2@smileware.test','miguel.reyes.taytay2@smileware.test','carla.mendoza.taytay2@smileware.test',
 'rafael.cruz.taytay@smileware.test','daniel.garcia.cainta@smileware.test',
 'sofia.villanueva.lipa@smileware.test','paolo.castillo.batangas@smileware.test',
 'camille.navarro.stotomas@smileware.test','luis.bautista.rosario@smileware.test','elena.ramos.guiguinto@smileware.test'
)
AND NOT EXISTS (SELECT 1 FROM dentists d WHERE d.user_id=u.id);

INSERT IGNORE INTO dentist_branches (dentist_id,branch_name)
SELECT d.id,u.branch FROM dentists d JOIN users u ON u.id=d.user_id
WHERE u.email IN (
 'andrea.santos.taytay2@smileware.test','miguel.reyes.taytay2@smileware.test','carla.mendoza.taytay2@smileware.test',
 'rafael.cruz.taytay@smileware.test','daniel.garcia.cainta@smileware.test',
 'sofia.villanueva.lipa@smileware.test','paolo.castillo.batangas@smileware.test',
 'camille.navarro.stotomas@smileware.test','luis.bautista.rosario@smileware.test','elena.ramos.guiguinto@smileware.test'
) AND u.role='dentist' AND u.branch IS NOT NULL;

