
-- FixItPro single installer.
-- Select an empty target database before importing this file. This script
-- intentionally does not CREATE or USE a database and contains no accounts.

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;

-- ============================================================
-- SkilledWorkers2 (FixItPro) — Reconciled Schema (Source of Truth)
-- A fresh install using ONLY this file creates a working database.
-- Tables are ordered by dependency (no forward FK references).
-- ============================================================

CREATE TABLE IF NOT EXISTS `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `email` varchar(150) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('customer','worker','admin') NOT NULL DEFAULT 'customer',
  `avatar` varchar(255) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `default_barangay` varchar(100) DEFAULT NULL,
  `default_landmark` varchar(255) DEFAULT NULL,
  `default_lat` decimal(10,8) DEFAULT NULL,
  `default_lng` decimal(11,8) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `is_verified` tinyint(1) DEFAULT 0,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `google_subject` varchar(255) DEFAULT NULL,
  `booking_restricted_until` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `uq_users_google_subject` (`google_subject`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `categories` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `icon` varchar(10) DEFAULT '?',
  `description` text DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `suggested_min_rate` decimal(10,2) DEFAULT 0.00,
  `suggested_max_rate` decimal(10,2) DEFAULT 0.00,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_profiles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `id_document` varchar(255) DEFAULT NULL,
  `bio` text DEFAULT NULL,
  `availability_note` text DEFAULT NULL,
  `hourly_rate` decimal(10,2) DEFAULT 0.00,
  `minimum_billable_hours` decimal(3,1) NOT NULL DEFAULT 1.0,
  `experience_years` int(11) NOT NULL DEFAULT 0,
  `certifications` text DEFAULT NULL,
  `service_radius_km` int(11) DEFAULT 10,
  `is_available` tinyint(1) DEFAULT 0,
  `lat` decimal(10,8) DEFAULT NULL,
  `lng` decimal(11,8) DEFAULT NULL,
  `avg_rating` decimal(3,2) DEFAULT 0.00,
  `total_jobs` int(11) DEFAULT 0,
  `total_earnings` decimal(12,2) DEFAULT 0.00,
  `accepts_advance_booking` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1 = worker accepts advance booking requests while offline',
  `service_lat` decimal(10,8) DEFAULT NULL COMMENT 'Worker-defined saved service location latitude',
  `service_lng` decimal(11,8) DEFAULT NULL COMMENT 'Worker-defined saved service location longitude',
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_id` (`user_id`),
  CONSTRAINT `worker_profiles_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bookings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) NOT NULL,
  `worker_id` int(11) NOT NULL,
  `category_id` int(11) NOT NULL,
  `title` varchar(255) DEFAULT NULL,
  `scheduled_at` datetime NOT NULL,
  `proposed_time` datetime DEFAULT NULL,
  `proposal_expires_at` datetime DEFAULT NULL,
  `reschedule_requested_by` enum('customer','worker') DEFAULT NULL,
  `pending_expires_at` datetime DEFAULT NULL,
  `travel_started_at` datetime(3) DEFAULT NULL,
  `travel_started_at_ms` bigint(20) unsigned DEFAULT NULL,
  `arrival_method` enum('gps','manual') DEFAULT NULL,
  `arrival_verified_at` datetime DEFAULT NULL,
  `arrival_lat` decimal(10,8) DEFAULT NULL,
  `arrival_lng` decimal(11,8) DEFAULT NULL,
  `arrival_accuracy_m` decimal(8,2) DEFAULT NULL,
  `arrival_distance_m` decimal(10,2) DEFAULT NULL,
  `address` text NOT NULL,
  `lat` decimal(10,8) DEFAULT NULL,
  `lng` decimal(11,8) DEFAULT NULL,
  `destination_confirmed` tinyint(1) NOT NULL DEFAULT 0,
  `status` enum('pending','accepted','arrived','in_progress','completed','cancelled','reschedule_requested','declined','overdue','expired') NOT NULL DEFAULT 'pending',
  `cancelled_by` enum('customer','worker','admin','system') DEFAULT NULL,
  `is_advance_booking` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = booking was submitted while worker was offline (advance booking)',
  `started_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `proof_image` varchar(255) DEFAULT NULL,
  `job_photo` varchar(255) DEFAULT NULL,
  `request_key` char(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `request_fingerprint` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `total_price` decimal(10,2) DEFAULT NULL,
  `duration_hours` decimal(4,2) DEFAULT NULL,
  `hourly_rate_snapshot` decimal(10,2) DEFAULT NULL,
  `minimum_billable_hours_snapshot` decimal(3,1) DEFAULT NULL,
  `estimated_duration_hours` tinyint unsigned DEFAULT NULL,
  `estimated_labor_cost` decimal(10,2) DEFAULT NULL,
  `pricing_method` varchar(16) DEFAULT NULL,
  `actual_duration_hours` decimal(12,6) DEFAULT NULL,
  `requires_admin_review` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `customer_id` (`customer_id`),
  KEY `worker_id` (`worker_id`),
  KEY `category_id` (`category_id`),
  UNIQUE KEY `uq_booking_customer_request` (`customer_id`,`request_key`),
  KEY `idx_booking_worker_status_schedule` (`worker_id`,`status`,`scheduled_at`),
  CONSTRAINT `bookings_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`),
  CONSTRAINT `bookings_ibfk_2` FOREIGN KEY (`worker_id`) REFERENCES `users` (`id`),
  CONSTRAINT `bookings_ibfk_3` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_locations` (
  `worker_id` int(11) NOT NULL,
  `booking_id` int(11) DEFAULT NULL,
  `lat` decimal(10,8) NOT NULL,
  `lng` decimal(11,8) NOT NULL,
  `accuracy_m` decimal(8,2) DEFAULT NULL,
  `fix_timestamp_ms` bigint(20) unsigned DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`worker_id`),
  CONSTRAINT `worker_locations_ibfk_1` FOREIGN KEY (`worker_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_arrival_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `worker_id` int(11) NOT NULL,
  `reason` text NOT NULL,
  `gps_failure_details` text NOT NULL,
  `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  `resolved_by` int(11) DEFAULT NULL,
  `resolved_actor_role` enum('customer','admin','worker') DEFAULT NULL,
  `resolution_reason` text DEFAULT NULL,
  `independent_evidence` text DEFAULT NULL,
  `requested_at` datetime NOT NULL DEFAULT current_timestamp(),
  `resolved_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_arrival_request_booking` (`booking_id`,`status`,`requested_at`),
  KEY `worker_id` (`worker_id`),
  KEY `resolved_by` (`resolved_by`),
  CONSTRAINT `fk_arrival_request_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_arrival_request_worker` FOREIGN KEY (`worker_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_arrival_request_resolver` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_services` (
  `worker_id` int(11) NOT NULL,
  `category_id` int(11) NOT NULL,
  PRIMARY KEY (`worker_id`,`category_id`),
  KEY `category_id` (`category_id`),
  CONSTRAINT `worker_services_ibfk_1` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `worker_services_ibfk_2` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_schedule` (
  `worker_id` int(11) NOT NULL,
  `weekday` tinyint(3) unsigned NOT NULL COMMENT '0=Sunday through 6=Saturday',
  `is_working` tinyint(1) NOT NULL DEFAULT 1,
  `start_time` time NOT NULL DEFAULT '08:00:00',
  `end_time` time NOT NULL DEFAULT '22:00:00',
  PRIMARY KEY (`worker_id`,`weekday`),
  CONSTRAINT `fk_worker_schedule_profile` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_unavailable_dates` (
  `worker_id` int(11) NOT NULL,
  `unavailable_date` date NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`worker_id`,`unavailable_date`),
  CONSTRAINT `fk_worker_unavailable_profile` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_schedule_exceptions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `worker_id` int(11) NOT NULL,
  `unavailable_from` datetime NOT NULL,
  `unavailable_until` datetime NOT NULL,
  `reason` varchar(200) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_worker_schedule_exception_interval` (`worker_id`,`unavailable_from`,`unavailable_until`),
  CONSTRAINT `fk_worker_schedule_exception_profile` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_scheduling_preferences` (
  `booking_id` int(11) NOT NULL,
  `scheduling_mode` enum('specific','preferred_period','next_available','urgent') NOT NULL,
  `preferred_date` date DEFAULT NULL,
  `preferred_period` enum('morning','afternoon','anytime','evening') DEFAULT NULL,
  `requested_at` datetime DEFAULT NULL,
  `selected_suggestion_at` datetime NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`booking_id`),
  CONSTRAINT `fk_booking_schedule_preference_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_verifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `worker_id` int(11) NOT NULL,
  `document_type` varchar(50) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `submission_group` char(32) DEFAULT NULL,
  `evidence_kind` enum('front','back','selfie') DEFAULT NULL,
  `capture_method` enum('camera_claimed','manual_upload') DEFAULT NULL,
  `status` enum('pending','approved','rejected','archived') NOT NULL DEFAULT 'pending',
  `admin_notes` text DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `worker_id` (`worker_id`),
  UNIQUE KEY `uq_worker_identity_group_kind` (`worker_id`,`submission_group`,`evidence_kind`),
  KEY `reviewed_by` (`reviewed_by`),
  CONSTRAINT `worker_verifications_ibfk_1` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `worker_verifications_ibfk_2` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_identity_prechecks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `worker_id` int(11) NOT NULL,
  `submission_group` char(32) NOT NULL,
  `status` enum('pending','processing','ready_for_review','needs_resubmission') NOT NULL DEFAULT 'pending',
  `image_quality_results` longtext DEFAULT NULL,
  `ocr_results` longtext DEFAULT NULL,
  `name_comparison` enum('not_checked','match','mismatch','inconclusive') NOT NULL DEFAULT 'not_checked',
  `possible_duplicate` tinyint(1) DEFAULT NULL,
  `authenticity_status` enum('not_checked','unverified','requires_manual_review') NOT NULL DEFAULT 'not_checked',
  `recommendation` enum('none','review','resubmit') NOT NULL DEFAULT 'none',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_worker_identity_precheck_group` (`worker_id`,`submission_group`),
  CONSTRAINT `fk_identity_precheck_worker` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_identity_quality_json` CHECK (`image_quality_results` IS NULL OR JSON_VALID(`image_quality_results`)),
  CONSTRAINT `chk_identity_ocr_json` CHECK (`ocr_results` IS NULL OR JSON_VALID(`ocr_results`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_identity_precheck_events` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `precheck_id` int(11) NOT NULL,
  `old_status` varchar(32) NOT NULL,
  `new_status` varchar(32) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_identity_precheck_events` (`precheck_id`,`id`),
  CONSTRAINT `fk_identity_precheck_event` FOREIGN KEY (`precheck_id`) REFERENCES `worker_identity_prechecks` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_certifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `worker_id` int(11) NOT NULL,
  `category_id` int(11) DEFAULT NULL,
  `cert_name` varchar(150) NOT NULL,
  `issuing_body` varchar(150) DEFAULT NULL,
  `file_path` varchar(255) NOT NULL,
  `status` enum('pending','approved','rejected','archived') NOT NULL DEFAULT 'pending',
  `admin_notes` text DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `worker_id` (`worker_id`),
  KEY `category_id` (`category_id`),
  KEY `reviewed_by` (`reviewed_by`),
  CONSTRAINT `worker_certifications_ibfk_1` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `worker_certifications_ibfk_2` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL,
  CONSTRAINT `worker_certifications_ibfk_3` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `portfolio_images` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `worker_id` int(11) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `caption` varchar(200) DEFAULT NULL,
  `status` enum('pending','approved','rejected','archived') NOT NULL DEFAULT 'pending',
  `admin_notes` text DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `worker_id` (`worker_id`),
  KEY `reviewed_by` (`reviewed_by`),
  CONSTRAINT `portfolio_images_ibfk_1` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `portfolio_images_ibfk_2` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_status_history` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `from_status` varchar(40) DEFAULT NULL,
  `to_status` varchar(40) NOT NULL,
  `changed_by` int(11) DEFAULT NULL,
  `actor_role` varchar(20) NOT NULL,
  `reason` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_booking_history` (`booking_id`,`created_at`),
  KEY `changed_by` (`changed_by`),
  CONSTRAINT `booking_status_history_ibfk_1` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `booking_status_history_ibfk_2` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `messages` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `sender_id` int(11) NOT NULL,
  `receiver_id` int(11) NOT NULL,
  `message` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `read_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `booking_id` (`booking_id`),
  KEY `sender_id` (`sender_id`),
  KEY `receiver_id` (`receiver_id`),
  KEY `idx_messages_unread` (`receiver_id`, `read_at`, `booking_id`),
  CONSTRAINT `messages_ibfk_1` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `messages_ibfk_2` FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `messages_ibfk_3` FOREIGN KEY (`receiver_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reviews` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `customer_id` int(11) NOT NULL,
  `worker_id` int(11) NOT NULL,
  `reviewer_role` enum('customer','worker') NOT NULL DEFAULT 'customer',
  `rating` tinyint(4) NOT NULL CHECK (`rating` between 1 and 5),
  `comment` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `punctuality_rating` tinyint(4) DEFAULT NULL,
  `quality_rating` tinyint(4) DEFAULT NULL,
  `communication_rating` tinyint(4) DEFAULT NULL,
  `worker_reply` text DEFAULT NULL,
  `worker_replied_at` timestamp NULL DEFAULT NULL,
  `is_hidden` tinyint(1) DEFAULT 0,
  `is_published` tinyint(1) NOT NULL DEFAULT 1,
  `review_deadline_at` datetime DEFAULT NULL,
  `published_at` datetime DEFAULT NULL,
  `edited_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_5c_booking_reviewer` (`booking_id`,`reviewer_role`),
  KEY `customer_id` (`customer_id`),
  KEY `worker_id` (`worker_id`),
  KEY `idx_5c_worker_pub` (`worker_id`,`reviewer_role`,`is_published`,`is_hidden`),
  KEY `idx_5c_deadline` (`is_published`,`review_deadline_at`),
  CONSTRAINT `reviews_ibfk_1` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `reviews_ibfk_2` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`),
  CONSTRAINT `reviews_ibfk_3` FOREIGN KEY (`worker_id`) REFERENCES `users` (`id`),
  CONSTRAINT `ck_5c_review_pub` CHECK ((`is_published` = 0 and `published_at` is null) or `is_published` = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `review_reports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `review_id` int(11) NOT NULL,
  `reported_by` int(11) NOT NULL,
  `reason` varchar(255) NOT NULL,
  `status` enum('pending','dismissed','removed') NOT NULL DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `review_id` (`review_id`),
  KEY `reported_by` (`reported_by`),
  CONSTRAINT `review_reports_ibfk_1` FOREIGN KEY (`review_id`) REFERENCES `reviews` (`id`) ON DELETE CASCADE,
  CONSTRAINT `review_reports_ibfk_2` FOREIGN KEY (`reported_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `complaints` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `complainant_id` int(11) NOT NULL,
  `against_id` int(11) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `complaint_type` enum('ghosting','scam','other','worker_no_show','cash_discrepancy') NOT NULL DEFAULT 'other',
  `dispute_scope` enum('general','cash_discrepancy') NOT NULL DEFAULT 'general',
  `payment_acknowledgment_id` bigint(20) unsigned DEFAULT NULL,
  `description` text NOT NULL,
  `evidence_file` varchar(255) DEFAULT NULL,
  `status` enum('open','under_review','upheld','not_upheld','resolved','dismissed') NOT NULL DEFAULT 'open',
  `admin_notes` text DEFAULT NULL,
  `customer_reply` text DEFAULT NULL,
  `customer_replied_at` datetime DEFAULT NULL,
  `respondent_reply` text DEFAULT NULL,
  `respondent_replied_at` datetime DEFAULT NULL,
  `arrival_geofence_verified` tinyint(1) NOT NULL DEFAULT 0,
  `geofence_distance_m` decimal(10,2) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_complaint_booking_complainant` (`booking_id`,`complainant_id`,`dispute_scope`),
  KEY `complainant_id` (`complainant_id`),
  KEY `against_id` (`against_id`),
  KEY `idx_complaints_payment_ack` (`payment_acknowledgment_id`),
  CONSTRAINT `complaints_ibfk_1` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `complaints_ibfk_2` FOREIGN KEY (`complainant_id`) REFERENCES `users` (`id`),
  CONSTRAINT `complaints_ibfk_3` FOREIGN KEY (`against_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `title` varchar(200) NOT NULL,
  `message` text DEFAULT NULL,
  `type` varchar(50) DEFAULT 'info',
  `is_read` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `dedupe_key` varchar(190) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_notifications_dedupe_key` (`dedupe_key`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `account_deletion_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `requested_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `status` enum('pending','handled','declined') NOT NULL DEFAULT 'pending',
  `resolved_by` int(11) DEFAULT NULL,
  `resolved_at` timestamp NULL DEFAULT NULL,
  `resolution_note` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_account_deletion_user_status` (`user_id`,`status`),
  KEY `idx_account_deletion_status_time` (`status`,`requested_at`),
  CONSTRAINT `fk_account_deletion_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_account_deletion_resolver` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_verifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `token_hash` varchar(64) NOT NULL,
  `expires_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `used` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  KEY `idx_token_hash` (`token_hash`),
  CONSTRAINT `email_verifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_resets` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `token_hash` varchar(64) NOT NULL,
  `expires_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `used` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  KEY `idx_token_hash` (`token_hash`),
  CONSTRAINT `password_resets_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `admin_audit_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `action` varchar(80) NOT NULL,
  `target_type` varchar(40) NOT NULL,
  `target_id` bigint(20) unsigned NOT NULL,
  `reason` text DEFAULT NULL,
  `before_state` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`before_state`)),
  `after_state` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`after_state`)),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_admin_audit_target` (`target_type`,`target_id`,`created_at`),
  KEY `idx_admin_audit_admin` (`admin_id`,`created_at`),
  CONSTRAINT `fk_admin_audit_admin` FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(150) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `success` tinyint(1) NOT NULL DEFAULT 0,
  `attempted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_email_time` (`email`,`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_jobs` (
  `job_key` varchar(64) NOT NULL,
  `last_run_at` datetime DEFAULT NULL,
  `locked_until` datetime DEFAULT NULL,
  `lock_token` char(36) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`job_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `categories` (`name`, `icon`, `description`, `is_active`)
SELECT 'Plumbing', 'wrench', 'Pipe repairs, installations, and leak fixes', 1
WHERE NOT EXISTS (SELECT 1 FROM `categories` WHERE `name` = 'Plumbing');
INSERT INTO `categories` (`name`, `icon`, `description`, `is_active`)
SELECT 'Electrical', 'zap', 'Wiring, outlets, fixtures, and panel work', 1
WHERE NOT EXISTS (SELECT 1 FROM `categories` WHERE `name` = 'Electrical');
INSERT INTO `categories` (`name`, `icon`, `description`, `is_active`)
SELECT 'House Cleaning', 'broom', 'Deep cleaning, regular maintenance, and sanitizing', 1
WHERE NOT EXISTS (SELECT 1 FROM `categories` WHERE `name` = 'House Cleaning');
INSERT INTO `categories` (`name`, `icon`, `description`, `is_active`)
SELECT 'Carpentry', 'saw', 'Furniture assembly, repairs, and custom woodwork', 1
WHERE NOT EXISTS (SELECT 1 FROM `categories` WHERE `name` = 'Carpentry');
INSERT INTO `categories` (`name`, `icon`, `description`, `is_active`)
SELECT 'Painting', 'palette', 'Interior and exterior painting services', 1
WHERE NOT EXISTS (SELECT 1 FROM `categories` WHERE `name` = 'Painting');
INSERT INTO `categories` (`name`, `icon`, `description`, `is_active`)
SELECT 'Refrigeration & Air Conditioning', 'snowflake', 'Domestic refrigeration and air conditioning services', 1
WHERE NOT EXISTS (SELECT 1 FROM `categories` WHERE `name` = 'Refrigeration & Air Conditioning');
INSERT INTO `categories` (`name`, `icon`, `description`, `is_active`)
SELECT 'Gardening', 'plant', 'Lawn care, landscaping, and garden maintenance', 1
WHERE NOT EXISTS (SELECT 1 FROM `categories` WHERE `name` = 'Gardening');
INSERT INTO `categories` (`name`, `icon`, `description`, `is_active`)
SELECT 'Moving', 'package', 'Home and office moving and hauling services', 1
WHERE NOT EXISTS (SELECT 1 FROM `categories` WHERE `name` = 'Moving');


-- Combined category eligibility and service hourly pricing schema.
-- Keep these additive definitions in the fresh installer in migration order.
-- FixItPro — Service-Based Worker Eligibility with Skills Profiling (Category-Level)
-- Migration: db/migration_category_service_eligibility.sql
-- Revision: 3.1-hardened
-- Purpose: Schema extensions for Category-Level Eligibility, Structured Skills Profiling,
--          Multi-Part Regulatory Credential Scope, and Audited Credential Verification.
-- Safety Invariant: Safe & additive. Fails closed. Does NOT modify live database automatically.

-- 1. Extend `categories` table with eligibility classification and scope definitions
ALTER TABLE `categories`
  ADD COLUMN IF NOT EXISTS `eligibility_tier` ENUM('general','credential_restricted','unclassified') NOT NULL DEFAULT 'unclassified' AFTER `icon`,
  ADD COLUMN IF NOT EXISTS `required_credential_type` VARCHAR(100) DEFAULT NULL AFTER `eligibility_tier`,
  ADD COLUMN IF NOT EXISTS `permitted_scope` TEXT DEFAULT NULL AFTER `required_credential_type`,
  ADD COLUMN IF NOT EXISTS `excluded_scope` TEXT DEFAULT NULL AFTER `permitted_scope`;

-- Configure the 8 canonical categories
UPDATE `categories` SET
  `eligibility_tier` = 'credential_restricted',
  `required_credential_type` = 'prc_lmp_or_supervised_tesda_plumbing_nc2',
  `permitted_scope` = 'Surface fixture repairs/replacements (faucets, washers, aerators, sink strainers, flexible hoses, slip-joint P-traps), toilet tank mechanisms (flush valves, flappers, fill levers, wax ring resealing), drain clearing via manual plungers and drum augers (up to 25 ft), PPR heat fusion potable water lines, residential sanitary PVC sewer stacks.',
  `excluded_scope` = 'Central LPG/gas distribution piping, tankless gas water heater installations, municipal water main meter bypassing without BACIWA permit, structural septic vault demolition.'
WHERE `id` = 1;

UPDATE `categories` SET
  `eligibility_tier` = 'credential_restricted',
  `required_credential_type` = 'prc_rme_or_supervised_tesda_eim_nc2',
  `permitted_scope` = 'Portable appliance cord and plug repair, surface-mounted luminaire installations, residential single-phase 220V branch circuits in conduit, convenience outlets, switches, ceiling fans, distribution panels and miniature circuit breakers up to 100A.',
  `excluded_scope` = 'Three-phase 480V commercial/industrial service entrances, utility primary lines (CENECO coordination required), live busbar work without main service disconnect, electric meter tampering or bypassing.'
WHERE `id` = 2;

UPDATE `categories` SET
  `eligibility_tier` = 'general',
  `required_credential_type` = NULL,
  `permitted_scope` = 'Sweeping, vacuuming, mopping all residential floors, surface dusting, countertop sanitizing, deep kitchen degreasing, bathroom descaling, interior window/mirror washing, post-renovation dust cleaning, mattress/upholstery shampoo extraction.',
  `excluded_scope` = 'Asbestos or lead paint abatement, toxic chemical spill remediation, biohazard/medical waste cleanup, exterior multi-storey window washing above 2 storeys without scaffolding certification.'
WHERE `id` = 3;

UPDATE `categories` SET
  `eligibility_tier` = 'general',
  `required_credential_type` = NULL,
  `permitted_scope` = 'Flat-pack / knockdown furniture assembly and disassembly, interior door knobs, deadbolts, hinges, drawer slides, decorative floating wall shelves, measuring and cutting baseboards/trims, non-structural cabinet alignment.',
  `excluded_scope` = 'Structural timber framing, load-bearing partition wall removal or modification (Building Code PD 1096 / PCAB requirement), roof truss alterations, modular scaffolding erection over 3m.'
WHERE `id` = 4;

UPDATE `categories` SET
  `eligibility_tier` = 'general',
  `required_credential_type` = NULL,
  `permitted_scope` = 'Surface preparation, scraping, masonry puttying, drywall patching, sanding, interior latex/acrylic wall and ceiling painting, ground-level exterior walls and metal gates up to 8 ft.',
  `excluded_scope` = 'Multi-storey building facade painting requiring suspended scaffolding / swing stages (DOLE Work-at-Heights mandate), sandblasting, toxic chemical lead paint stripping.'
WHERE `id` = 5;

UPDATE `categories` SET
  `eligibility_tier` = 'credential_restricted',
  `required_credential_type` = 'tesda_rac_nc2_and_denr_emb',
  `permitted_scope` = 'Washable nylon mesh filter cleaning, condensate drain flushing, deep coil chemical washing with bib wash bags, split-unit AC installation, refrigerant diagnostics, vacuuming, leak repair, and precision charging of R-32 and R-410A refrigerants.',
  `excluded_scope` = 'Commercial centrifugal chiller plants, industrial ammonia refrigeration, central ducted building systems exceeding 10 tons capacity, atmospheric venting of fluorinated refrigerants (criminal violation under RA 8749 Clean Air Act).'
WHERE `id` = 6;

UPDATE `categories` SET
  `eligibility_tier` = 'general',
  `required_credential_type` = NULL,
  `permitted_scope` = 'Lawn mowing with push mowers or nylon string trimmers, lawn walkway edging, green-waste bagging, ornamental hedge and shrub trimming up to 8 ft, flower bed weeding, soil cultivation, mulching, minor drip emitter cleaning/replacement.',
  `excluded_scope` = 'Felling trees taller than 15 ft near CENECO overhead power lines, commercial brush clearing using circular steel saw blades near roads, restricted agricultural chemical pesticide fumigation.'
WHERE `id` = 7;

UPDATE `categories` SET
  `eligibility_tier` = 'general',
  `required_credential_type` = NULL,
  `permitted_scope` = 'Household goods box packing, fragile glassware wrapping, furniture moving-blanket padding, residential cargo loading/unloading, indoor appliance positioning via appliance hand trucks with straps.',
  `excluded_scope` = 'Commercial heavy machinery rigging, industrial manufacturing equipment moving, commercial bank safes exceeding 500 lbs up stairways, commercial transport of flammable bulk chemicals or hazardous materials.'
WHERE `id` = 8;


-- 2. Extend `worker_certifications` table with credential classification, regulatory scope, and multi-part authorizations
ALTER TABLE `worker_certifications`
  ADD COLUMN IF NOT EXISTS `credential_type` ENUM('prc_license','tesda_nc2','tesda_nc3','denr_emb_clearance','contractor_license','other_unclassified') DEFAULT NULL AFTER `category_id`,
  ADD COLUMN IF NOT EXISTS `regulatory_scope` VARCHAR(100) DEFAULT NULL AFTER `credential_type`,
  ADD COLUMN IF NOT EXISTS `certificate_number` VARCHAR(100) DEFAULT NULL AFTER `issuing_body`,
  ADD COLUMN IF NOT EXISTS `supervising_license_number` VARCHAR(100) DEFAULT NULL AFTER `certificate_number`,
  ADD COLUMN IF NOT EXISTS `supervision_status` ENUM('not_required','pending','verified','rejected') NOT NULL DEFAULT 'not_required' AFTER `supervising_license_number`,
  ADD COLUMN IF NOT EXISTS `accredited_entity_name` VARCHAR(150) DEFAULT NULL AFTER `supervision_status`,
  ADD COLUMN IF NOT EXISTS `environmental_clearance_status` ENUM('not_required','pending','verified','rejected') NOT NULL DEFAULT 'not_required' AFTER `accredited_entity_name`,
  ADD COLUMN IF NOT EXISTS `issued_date` DATE DEFAULT NULL AFTER `environmental_clearance_status`,
  ADD COLUMN IF NOT EXISTS `expiry_date` DATE DEFAULT NULL AFTER `issued_date`,
  ADD COLUMN IF NOT EXISTS `requires_expiry_date` TINYINT(1) NOT NULL DEFAULT 1 AFTER `expiry_date`,
  ADD COLUMN IF NOT EXISTS `verified_registry_url` VARCHAR(255) DEFAULT NULL AFTER `requires_expiry_date`,
  ADD COLUMN IF NOT EXISTS `rejection_reason` VARCHAR(255) DEFAULT NULL AFTER `admin_notes`,
  ADD KEY IF NOT EXISTS `idx_cert_expiry` (`expiry_date`),
  ADD KEY IF NOT EXISTS `idx_cert_type` (`credential_type`),
  ADD KEY IF NOT EXISTS `idx_cert_regulatory_scope` (`regulatory_scope`),
  ADD KEY IF NOT EXISTS `idx_cert_supervision` (`supervision_status`);


-- 3. Extend `worker_services` table with status, credential links, tool declarations, and safety pledges
ALTER TABLE `worker_services`
  ADD COLUMN IF NOT EXISTS `status` ENUM('incomplete','pending_review','eligible','correction_needed','not_eligible','suspended') NOT NULL DEFAULT 'incomplete' AFTER `category_id`,
  ADD COLUMN IF NOT EXISTS `approved_cert_id` INT(11) DEFAULT NULL AFTER `status`,
  ADD COLUMN IF NOT EXISTS `declared_skills` TEXT DEFAULT NULL AFTER `approved_cert_id`,
  ADD COLUMN IF NOT EXISTS `declared_tools` TEXT DEFAULT NULL AFTER `declared_skills`,
  ADD COLUMN IF NOT EXISTS `safety_pledged_at` DATETIME DEFAULT NULL AFTER `declared_tools`,
  ADD COLUMN IF NOT EXISTS `admin_notes` TEXT DEFAULT NULL AFTER `safety_pledged_at`,
  ADD COLUMN IF NOT EXISTS `reviewed_by` INT(11) DEFAULT NULL AFTER `admin_notes`,
  ADD COLUMN IF NOT EXISTS `reviewed_at` DATETIME DEFAULT NULL AFTER `reviewed_by`,
  ADD COLUMN IF NOT EXISTS `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  ADD KEY IF NOT EXISTS `idx_ws_status` (`status`),
  ADD KEY IF NOT EXISTS `fk_ws_cert` (`approved_cert_id`),
  ADD KEY IF NOT EXISTS `fk_ws_reviewer` (`reviewed_by`);

-- Add foreign key constraints if not present
SET @add_fk_ws_cert := (
  SELECT IF(
    NOT EXISTS(
      SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
      WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'worker_services'
        AND CONSTRAINT_NAME = 'fk_ws_cert'
    ),
    'ALTER TABLE `worker_services` ADD CONSTRAINT `fk_ws_cert` FOREIGN KEY (`approved_cert_id`) REFERENCES `worker_certifications` (`id`) ON DELETE SET NULL',
    'SELECT 1'
  )
);
PREPARE stmt_ws_cert FROM @add_fk_ws_cert;
EXECUTE stmt_ws_cert;
DEALLOCATE PREPARE stmt_ws_cert;

SET @add_fk_ws_rev := (
  SELECT IF(
    NOT EXISTS(
      SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
      WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'worker_services'
        AND CONSTRAINT_NAME = 'fk_ws_reviewer'
    ),
    'ALTER TABLE `worker_services` ADD CONSTRAINT `fk_ws_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL',
    'SELECT 1'
  )
);
PREPARE stmt_ws_rev FROM @add_fk_ws_rev;
EXECUTE stmt_ws_rev;
DEALLOCATE PREPARE stmt_ws_rev;


-- 4. Extend `worker_profiles` with structured resume, references, and privacy fields
ALTER TABLE `worker_profiles`
  ADD COLUMN IF NOT EXISTS `education_level` VARCHAR(50) DEFAULT NULL AFTER `experience_years`,
  ADD COLUMN IF NOT EXISTS `education_institution` VARCHAR(150) DEFAULT NULL AFTER `education_level`,
  ADD COLUMN IF NOT EXISTS `resume_file_path` VARCHAR(255) DEFAULT NULL AFTER `education_institution`,
  ADD COLUMN IF NOT EXISTS `work_history_json` JSON DEFAULT NULL COMMENT 'Array of [{job_title, employer, period, description}]' AFTER `resume_file_path`,
  ADD COLUMN IF NOT EXISTS `references_json` JSON DEFAULT NULL COMMENT 'Array of [{name, relation, phone}] - PRIVATE TO ADMIN' AFTER `work_history_json`,
  ADD COLUMN IF NOT EXISTS `tools_declared_json` JSON DEFAULT NULL COMMENT 'Aggregate tool checklist' AFTER `references_json`,
  ADD COLUMN IF NOT EXISTS `safety_pledge_agreed_at` DATETIME DEFAULT NULL AFTER `tools_declared_json`,
  ADD COLUMN IF NOT EXISTS `resume_completed_at` DATETIME DEFAULT NULL AFTER `safety_pledge_agreed_at`;

-- Service-specific hourly rates. Apply after the category eligibility migration.
ALTER TABLE worker_services ADD COLUMN IF NOT EXISTS hourly_rate DECIMAL(10,2) NULL;
UPDATE worker_services ws
JOIN worker_profiles wp ON wp.id = ws.worker_id
SET ws.hourly_rate = COALESCE(wp.hourly_rate, 0.00)
WHERE ws.hourly_rate IS NULL;
ALTER TABLE worker_services MODIFY COLUMN hourly_rate DECIMAL(10,2) NOT NULL;

/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Apply to the selected schema after booking receipts and notification deduplication.
-- Enrollment stays disabled until a reviewed policy is published.
CREATE TABLE IF NOT EXISTS booking_cancellation_policies (
  version VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  summary TEXT NOT NULL,
  policy_text TEXT NOT NULL,
  text_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  published_at DATETIME(3) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TRIGGER IF NOT EXISTS booking_policy_no_update
  BEFORE UPDATE ON booking_cancellation_policies FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Policy versions are immutable; publish a new version.';

CREATE TRIGGER IF NOT EXISTS booking_policy_no_delete
  BEFORE DELETE ON booking_cancellation_policies FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Policy versions are retained for booking history.';

ALTER TABLE bookings
  MODIFY COLUMN status ENUM('pending','accepted','arrived','in_progress','completed','cancelled','reschedule_requested','declined','overdue','ended_early','unavailable_conflict','expired') NOT NULL DEFAULT 'pending',
  ADD COLUMN IF NOT EXISTS cancellation_policy_version VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN IF NOT EXISTS proposed_policy_agreed_at DATETIME(3) NULL,
  ADD CONSTRAINT fk_booking_cancellation_policy FOREIGN KEY IF NOT EXISTS (cancellation_policy_version)
    REFERENCES booking_cancellation_policies(version);

CREATE TABLE IF NOT EXISTS booking_policy_acknowledgments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  actor_role ENUM('customer','worker') NOT NULL,
  booking_id INT NOT NULL,
  policy_version VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  text_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  accepted_at DATETIME(3) NOT NULL,
  customer_booking_id INT AS (CASE WHEN actor_role='customer' THEN booking_id ELSE NULL END) PERSISTENT,
  worker_user_id INT AS (CASE WHEN actor_role='worker' THEN user_id ELSE NULL END) PERSISTENT,
  UNIQUE KEY uq_customer_booking_agreement (customer_booking_id),
  UNIQUE KEY uq_worker_policy_agreement (worker_user_id,policy_version),
  CONSTRAINT fk_ack_booking FOREIGN KEY (booking_id) REFERENCES bookings(id),
  CONSTRAINT fk_ack_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_ack_policy FOREIGN KEY (policy_version) REFERENCES booking_cancellation_policies(version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS booking_cancellation_cases (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  booking_id INT NOT NULL,
  initiator_id INT NOT NULL,
  initiator_role ENUM('customer','worker','admin') NOT NULL,
  case_type ENUM('cancellation','early_termination') NOT NULL,
  state ENUM('pending_counterparty','pending_admin','resolved','withdrawn') NOT NULL,
  original_status VARCHAR(32) NOT NULL,
  scheduled_snapshot DATETIME NOT NULL,
  travel_snapshot DATETIME(3) NULL,
  travel_session_snapshot_ms BIGINT UNSIGNED NULL,
  arrival_snapshot DATETIME NULL,
  work_start_snapshot DATETIME NULL,
  reason VARCHAR(1000) NOT NULL,
  is_late TINYINT(1) NOT NULL,
  opened_at DATETIME(3) NOT NULL,
  reply_due_at DATETIME(3) NULL,
  escalation_attempts INT UNSIGNED NOT NULL DEFAULT 0,
  escalation_retry_at DATETIME(3) NULL,
  closed_at DATETIME(3) NULL,
  work_stopped_at DATETIME(3) NULL,
  elapsed_seconds BIGINT UNSIGNED NULL,
  reviewed_stop_at DATETIME(3) NULL,
  reviewed_elapsed_seconds BIGINT UNSIGNED NULL,
  resolution VARCHAR(32) NULL,
  complaint_id INT NULL,
  active_booking_id INT AS (CASE WHEN state IN ('pending_counterparty','pending_admin') THEN booking_id ELSE NULL END) PERSISTENT,
  UNIQUE KEY uq_booking_open_cancellation (active_booking_id),
  KEY idx_cancellation_booking (booking_id,id),
  KEY idx_cancellation_due (state,reply_due_at,id),
  KEY idx_cancellation_age (state,opened_at,id),
  CONSTRAINT fk_cancellation_booking FOREIGN KEY (booking_id) REFERENCES bookings(id),
  CONSTRAINT fk_cancellation_initiator FOREIGN KEY (initiator_id) REFERENCES users(id),
  CONSTRAINT fk_cancellation_complaint FOREIGN KEY (complaint_id) REFERENCES complaints(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS booking_cancellation_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  case_id BIGINT UNSIGNED NOT NULL,
  booking_id INT NOT NULL,
  actor_id INT NULL,
  actor_role ENUM('customer','worker','admin','system') NOT NULL,
  action VARCHAR(32) NOT NULL,
  request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  result VARCHAR(32) NOT NULL,
  note VARCHAR(2000) NOT NULL DEFAULT '',
  cash_reported DECIMAL(10,2) NULL,
  materials_reported DECIMAL(10,2) NULL,
  occurred_at DATETIME(3) NOT NULL,
  UNIQUE KEY uq_cancellation_request (booking_id,request_key),
  KEY idx_cancellation_event_case (case_id,id),
  CONSTRAINT fk_cancellation_event_case FOREIGN KEY (case_id) REFERENCES booking_cancellation_cases(id),
  CONSTRAINT fk_cancellation_event_booking FOREIGN KEY (booking_id) REFERENCES bookings(id),
  CONSTRAINT fk_cancellation_event_actor FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS booking_notification_outbox (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  recipient_id INT NOT NULL,
  title VARCHAR(255) NOT NULL,
  message TEXT NOT NULL,
  type VARCHAR(32) NOT NULL,
  dedupe_key VARCHAR(190) NOT NULL,
  next_attempt_at DATETIME(3) NOT NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  delivered_at DATETIME(3) NULL,
  last_error VARCHAR(40) NULL,
  created_at DATETIME(3) NOT NULL,
  UNIQUE KEY uq_booking_outbox_event (dedupe_key),
  KEY idx_booking_outbox_due (delivered_at,next_attempt_at,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_payment_acknowledgments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `worker_id` int(11) NOT NULL,
  `customer_id` int(11) NOT NULL,
  `status` enum('not_received','pending_customer','confirmed','disputed') NOT NULL DEFAULT 'pending_customer',
  `reported_amount` decimal(10,2) DEFAULT NULL,
  `confirmed_amount` decimal(10,2) DEFAULT NULL,
  `worker_note` varchar(500) DEFAULT NULL,
  `version` int(10) unsigned NOT NULL DEFAULT 1,
  `worker_submitted_at` datetime(3) NOT NULL,
  `customer_responded_at` datetime(3) DEFAULT NULL,
  `complaint_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payment_ack_booking` (`booking_id`),
  KEY `idx_payment_ack_worker_status` (`worker_id`,`status`,`customer_responded_at`),
  KEY `idx_payment_ack_customer_status` (`customer_id`,`status`),
  KEY `idx_payment_ack_complaint` (`complaint_id`),
  CONSTRAINT `fk_payment_ack_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_payment_ack_worker` FOREIGN KEY (`worker_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_payment_ack_customer` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_payment_ack_complaint` FOREIGN KEY (`complaint_id`) REFERENCES `complaints` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `booking_payment_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `payment_id` bigint(20) unsigned NOT NULL,
  `booking_id` int(11) NOT NULL,
  `actor_id` int(11) NOT NULL,
  `actor_role` enum('worker','customer','admin') NOT NULL,
  `event_type` enum('recorded_cash','updated_cash','marked_not_received','customer_confirmed','customer_disputed') NOT NULL,
  `previous_status` varchar(32) DEFAULT NULL,
  `new_status` varchar(32) NOT NULL,
  `previous_amount` decimal(10,2) DEFAULT NULL,
  `new_amount` decimal(10,2) DEFAULT NULL,
  `record_version` int(10) unsigned NOT NULL,
  `note` varchar(1000) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_payment_events_payment` (`payment_id`,`id`),
  KEY `idx_payment_events_booking` (`booking_id`,`id`),
  CONSTRAINT `fk_payment_events_payment` FOREIGN KEY (`payment_id`) REFERENCES `booking_payment_acknowledgments` (`id`),
  CONSTRAINT `fk_payment_events_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_payment_events_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Phase 2A: 20261125_01_service_catalog (fresh installs only).
-- Existing databases must use the tracked PHP migration; DDL implicitly commits.
-- Qualification classes are requirements, never worker ranks or DSS factors.
CREATE TABLE IF NOT EXISTS `service_catalog` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `service_code` varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `category_id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL,
  `description` text NOT NULL,
  `scope_limitations` text NOT NULL,
  `qualification_class` enum('practical_experience','technical_competency','professional_authorization') NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `available_for_new_bookings` tinyint(1) NOT NULL DEFAULT 0,
  `authorization_validation_status` enum('not_required','pending_external_validation','validated') NOT NULL DEFAULT 'pending_external_validation',
  `authorization_validation_notes` text DEFAULT NULL,
  `authorization_validated_by` int(11) DEFAULT NULL,
  `authorization_validated_at` datetime DEFAULT NULL,
  `reference_price_lower` decimal(10,2) DEFAULT NULL,
  `reference_price_upper` decimal(10,2) DEFAULT NULL,
  `reference_price_unit` varchar(80) DEFAULT NULL,
  `reference_currency` char(3) NOT NULL DEFAULT 'PHP',
  `reference_status` enum('pending_reference','preliminary_unvalidated','validated') NOT NULL DEFAULT 'pending_reference',
  `reference_source` text DEFAULT NULL,
  `reference_source_url` varchar(2048) DEFAULT NULL,
  `reference_validated_at` datetime DEFAULT NULL,
  `reference_validation_notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_service_code` (`service_code`),
  UNIQUE KEY `uq_service_category_name_bookable` (`category_id`,`name`,`available_for_new_bookings`),
  CONSTRAINT `fk_catalog_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_catalog_legal_reviewer` FOREIGN KEY (`authorization_validated_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `ck_catalog_active` CHECK (`is_active` IN (0,1)),
  CONSTRAINT `ck_catalog_available_for_new_bookings` CHECK (`available_for_new_bookings` IN (0,1)),
  CONSTRAINT `ck_catalog_reference` CHECK (
    (`reference_status` = 'pending_reference' AND `reference_price_lower` IS NULL AND `reference_price_upper` IS NULL AND `reference_validated_at` IS NULL)
    OR (`reference_status` IN ('preliminary_unvalidated','validated') AND `reference_price_lower` IS NOT NULL AND `reference_price_upper` IS NOT NULL
      AND `reference_price_lower` > 0 AND `reference_price_upper` >= `reference_price_lower` AND COALESCE(CHAR_LENGTH(TRIM(`reference_price_unit`)),0) > 0
      AND COALESCE(CHAR_LENGTH(TRIM(`reference_source`)),0) > 0
      AND ((`reference_status` = 'preliminary_unvalidated' AND `reference_validated_at` IS NULL)
        OR (`reference_status` = 'validated' AND `reference_validated_at` IS NOT NULL AND COALESCE(CHAR_LENGTH(TRIM(`reference_validation_notes`)),0) > 0)))),
  CONSTRAINT `ck_catalog_authorization` CHECK (
    (`qualification_class` <> 'professional_authorization' AND `authorization_validation_status` = 'not_required')
    OR (`qualification_class` = 'professional_authorization' AND (`authorization_validation_status` = 'pending_external_validation'
      OR (`authorization_validation_status` = 'validated' AND `authorization_validated_by` IS NOT NULL AND `authorization_validated_at` IS NOT NULL
        AND COALESCE(CHAR_LENGTH(TRIM(`authorization_validation_notes`)),0) > 0))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `worker_certifications` ADD UNIQUE KEY IF NOT EXISTS `uq_certification_owner` (`id`,`worker_id`);

CREATE TABLE IF NOT EXISTS `worker_specific_services` (
  `worker_id` int(11) NOT NULL COMMENT 'worker_profiles.id, not users.id',
  `service_id` int(11) NOT NULL,
  `starting_price` decimal(10,2) DEFAULT NULL COMMENT 'Worker defined; independent of advisory reference prices',
  `starting_price_unit` varchar(80) DEFAULT NULL,
  `approval_status` enum('incomplete','pending_review','approved','rejected','suspended') NOT NULL DEFAULT 'incomplete',
  `evidence_summary` text DEFAULT NULL,
  `review_notes` text DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `approval_valid_until` date DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`worker_id`,`service_id`),
  CONSTRAINT `fk_specific_worker` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_specific_service` FOREIGN KEY (`service_id`) REFERENCES `service_catalog` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_specific_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `ck_specific_price` CHECK ((`starting_price` IS NULL AND `starting_price_unit` IS NULL)
    OR (`starting_price` IS NOT NULL AND `starting_price` > 0 AND COALESCE(CHAR_LENGTH(TRIM(`starting_price_unit`)),0) > 0)),
  CONSTRAINT `ck_specific_approval` CHECK (`approval_status` <> 'approved' OR (`reviewed_by` IS NOT NULL AND `reviewed_at` IS NOT NULL
    AND COALESCE(CHAR_LENGTH(TRIM(`evidence_summary`)),0) > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `worker_specific_service_credentials` (
  `worker_id` int(11) NOT NULL,
  `service_id` int(11) NOT NULL,
  `certification_id` int(11) NOT NULL,
  `evidence_role` enum('practical_experience','technical_competency','professional_authorization') NOT NULL,
  `review_status` enum('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `review_notes` text DEFAULT NULL COMMENT 'Service relevance and applicable evidence basis; no automatic credential conversion',
  PRIMARY KEY (`worker_id`,`service_id`,`certification_id`,`evidence_role`),
  CONSTRAINT `fk_specific_evidence_service` FOREIGN KEY (`worker_id`,`service_id`) REFERENCES `worker_specific_services` (`worker_id`,`service_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_specific_evidence_owner` FOREIGN KEY (`certification_id`,`worker_id`) REFERENCES `worker_certifications` (`id`,`worker_id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_specific_evidence_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `ck_specific_evidence_review` CHECK (`review_status` <> 'verified' OR (`reviewed_by` IS NOT NULL AND `reviewed_at` IS NOT NULL
    AND COALESCE(CHAR_LENGTH(TRIM(`review_notes`)),0) > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE OR REPLACE SQL SECURITY INVOKER VIEW `worker_specific_service_eligibility` AS
SELECT ws.worker_id, ws.service_id,
  (ws.approval_status = 'approved' AND ws.reviewed_at <= CURRENT_TIMESTAMP
    AND (ws.approval_valid_until IS NULL OR ws.approval_valid_until >= CURRENT_DATE)
    AND s.is_active = 1 AND c.is_active = 1 AND u.is_active = 1 AND u.is_verified = 1 AND u.email_verified_at IS NOT NULL
    AND (s.qualification_class <> 'professional_authorization' OR s.authorization_validation_status = 'validated')
    AND EXISTS (
      SELECT 1 FROM worker_specific_service_credentials e JOIN worker_certifications wc ON wc.id = e.certification_id AND wc.worker_id = e.worker_id
      WHERE e.worker_id = ws.worker_id AND e.service_id = ws.service_id AND e.review_status = 'verified' AND e.reviewed_at <= CURRENT_TIMESTAMP
        AND e.evidence_role = IF(s.qualification_class = 'professional_authorization','technical_competency',s.qualification_class)
        AND wc.status = 'approved' AND wc.reviewed_by IS NOT NULL AND wc.reviewed_at IS NOT NULL AND wc.reviewed_at <= CURRENT_TIMESTAMP
        AND (wc.issued_date IS NULL OR wc.issued_date <= CURRENT_DATE)
        AND (wc.expiry_date >= CURRENT_DATE OR (wc.expiry_date IS NULL AND wc.requires_expiry_date = 0)))
    AND (s.qualification_class <> 'professional_authorization' OR EXISTS (
      SELECT 1 FROM worker_specific_service_credentials e JOIN worker_certifications wc ON wc.id = e.certification_id AND wc.worker_id = e.worker_id
      WHERE e.worker_id = ws.worker_id AND e.service_id = ws.service_id AND e.review_status = 'verified' AND e.reviewed_at <= CURRENT_TIMESTAMP
        AND e.evidence_role = 'professional_authorization' AND wc.status = 'approved' AND wc.reviewed_by IS NOT NULL AND wc.reviewed_at IS NOT NULL AND wc.reviewed_at <= CURRENT_TIMESTAMP
        AND wc.issued_date IS NOT NULL AND wc.issued_date <= CURRENT_DATE AND wc.expiry_date >= CURRENT_DATE))) AS is_eligible
FROM worker_specific_services ws JOIN service_catalog s ON s.id = ws.service_id JOIN categories c ON c.id = s.category_id
JOIN worker_profiles wp ON wp.id = ws.worker_id JOIN users u ON u.id = wp.user_id;

INSERT INTO service_catalog (service_code,category_id,name,description,scope_limitations,qualification_class,is_active,available_for_new_bookings,authorization_validation_status,reference_price_lower,reference_price_upper,reference_price_unit,reference_currency,reference_status,reference_source,reference_source_url,reference_validated_at,reference_validation_notes) VALUES
('catalog_2026_plumbing_repair',1,'Plumbing Repair','Faucets, valves, fittings and general household fixture repairs or replacements.','No major plumbing construction; do not duplicate separately quoted leak or toilet repairs.','technical_competency',1,1,'not_required',500,2500,'Job','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_declogging',1,'Declogging','Clearing accessible sink, toilet and household drain blockages.','No septic siphoning or major sewer work.','technical_competency',1,1,'not_required',800,3500,'Job','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_leak_repair',1,'Leak Repair','Repair of leaking accessible pipes, joints and connections.','No major excavation or concealed pipeline reconstruction.','technical_competency',1,1,'not_required',700,4000,'Job','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_toilet_repair_installation',1,'Toilet Repair & Installation','Flush mechanism repairs, fixture replacement and toilet installation.','No new sanitation system construction; applicable authorization must be verified for the work.','technical_competency',1,1,'not_required',700,3500,'Job','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_electrical_repair',2,'Electrical Repair','Assess and repair household electrical faults.','No industrial or high-voltage work; regulated work requires lawful authorization.','technical_competency',1,1,'not_required',600,3500,'Job','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_wiring_installation',2,'Wiring Installation','Manageable residential wiring installation or replacement.','No projects beyond safe individual capacity; applicable supervision and permits must be verified.','technical_competency',1,1,'not_required',3000,25000,'Job','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_outlets_switches',2,'Outlets & Switches','Install, replace or repair household outlets and switches.','No unrelated panel work; one point is one agreed outlet or switch location.','technical_competency',1,1,'not_required',400,1500,'Point','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_lighting_installation',2,'Lighting Installation','Install or replace residential lighting fixtures.','No industrial or large-scale systems; safe access is required.','technical_competency',1,1,'not_required',400,2500,'Fixture','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_general_cleaning',3,'General Cleaning','Routine sweeping, mopping, dusting and cleaning of agreed rooms, bathrooms and kitchens.','No hazardous waste or specialized upholstery cleaning.','practical_experience',1,1,'not_required',900,2500,'Visit','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_deep_cleaning',3,'Deep Cleaning','Intensive dirt and grease removal, hard-to-reach areas and manageable move-in or move-out cleaning.','No major post-construction or hazardous contamination cleanup; no team-sized jobs.','practical_experience',1,1,'not_required',2500,7000,'Visit','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_carpentry_repair',4,'Carpentry Repair','Minor wooden furniture, cabinet and household woodwork repairs.','No structural construction or duplicated door and window charges.','technical_competency',1,1,'not_required',800,4000,'Job','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_door_window_repair',4,'Door & Window Repair','Repair hinges, handles, locks, alignment and minor door or window frames.','No structural opening changes or unsafe glazing work.','technical_competency',1,1,'not_required',600,3500,'Job','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_ceiling_repair',4,'Ceiling Repair','Minor non-structural ceiling panel repairs and replacement.','No structural roof repairs, suspected hazardous materials or unsafe access.','technical_competency',1,1,'not_required',450,1100,'sqm','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_furniture_assembly',4,'Furniture Assembly','Assemble or disassemble beds, tables, shelves, desks and wardrobes.','No custom fabrication or items requiring an additional worker.','technical_competency',1,1,'not_required',500,2500,'Item','PHP','preliminary_unvalidated','T1 (Handyman) — benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_interior_painting',5,'Interior Painting','Indoor painting, repainting and ordinary surface preparation.','No structural repairs or hazardous coating removal.','technical_competency',1,1,'not_required',120,250,'sqm','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_exterior_painting',5,'Exterior Painting','Exterior wall, fence and gate painting with ordinary preparation.','No unsafe elevated work; appropriate access and fall protection are required.','technical_competency',1,1,'not_required',150,300,'sqm','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_waterproofing',5,'Waterproofing','Apply protective coatings to suitable accessible walls, bathrooms and agreed surfaces.','No structural water-damage reconstruction or unsafe roof work.','technical_competency',1,1,'not_required',350,900,'sqm','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_aircon_cleaning',6,'Aircon Cleaning','Clean domestic window or split-type filters, coils and drainage; chemical wash only when agreed and qualified.','No unrelated repair; equipment type must match verified competency.','technical_competency',1,1,'not_required',500,1800,'Unit','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_aircon_repair',6,'Aircon Repair','Diagnose and repair domestic cooling, leakage and component faults; refrigerant work only when needed and authorized.','No industrial or commercial systems and no unauthorized refrigerant work.','technical_competency',1,1,'not_required',800,5000,'Job','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_aircon_installation',6,'Aircon Installation','Install domestic window or split-type equipment with suitable mounting and connections.','No commercial systems, unsafe lifting or unauthorized electrical modifications.','technical_competency',1,1,'not_required',2500,8000,'Unit','PHP','preliminary_unvalidated','T1 — Tapos Philippines service-catalog benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_refrigerator_repair',6,'Refrigerator Repair','Diagnose and repair domestic cooling, freezer, thermostat and component faults.','No commercial or industrial refrigeration; refrigerant and electrical requirements apply.','technical_competency',1,1,'not_required',800,5000,'Job','PHP','preliminary_unvalidated','T1 (Appliance Repair) — benchmark cited by the owner-approved guide; local labor-only validation pending.',NULL,NULL,NULL),
('catalog_2026_garden_lawn_maintenance',7,'Garden & Lawn Maintenance','Grass cutting, weeding, small plant pruning, hedge trimming and garden-bed maintenance.','No large tree removal or major land clearing.','practical_experience',1,1,'not_required',300,1200,'Job','PHP','preliminary_unvalidated','G1 — Workermo gardening benchmarks; project-adapted range, not a verified Bacolod labor rate.',NULL,NULL,NULL),
('catalog_2026_full_yard_cleanup',7,'Full Yard Cleanup','Remove overgrowth, leaves and ordinary garden debris.','No hazardous waste, major land clearing or unsafe work.','practical_experience',1,1,'not_required',1000,2000,'Job','PHP','preliminary_unvalidated','G1 — Workermo gardening benchmarks; project-adapted range, not a verified Bacolod labor rate.',NULL,NULL,NULL),
('catalog_2026_moving_assistance',8,'Moving Assistance','Carry household items and furniture, rearrange furniture, and assist with loading or unloading.','No vehicle supply, transportation or items beyond safe individual lifting capacity.','practical_experience',1,1,'not_required',500,1500,'Job','PHP','preliminary_unvalidated','M1 — Kahon packing and moving labor benchmark; project estimate, not a provider fixed-rate quote.',NULL,NULL,NULL),
('catalog_2026_packing_unpacking_assistance',8,'Packing & Unpacking Assistance','Pack, label, organize and unpack household belongings.','No transport or hazardous materials.','practical_experience',1,1,'not_required',500,1000,'Job','PHP','preliminary_unvalidated','M1 — Kahon packing and moving labor benchmark; project estimate, not a provider fixed-rate quote.',NULL,NULL,NULL)
ON DUPLICATE KEY UPDATE service_code=VALUES(service_code);

-- Phase 2B staged management foundation. Existing installations use its tracked migration.
ALTER TABLE worker_specific_services ADD COLUMN IF NOT EXISTS is_active TINYINT(1) NOT NULL DEFAULT 0 CHECK (is_active IN (0,1));
ALTER TABLE worker_specific_service_credentials ADD COLUMN IF NOT EXISTS credential_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL;
ALTER TABLE service_catalog ADD COLUMN IF NOT EXISTS reference_researched_at DATE DEFAULT NULL;
UPDATE service_catalog SET reference_researched_at='2026-12-03' WHERE available_for_new_bookings=1 AND reference_researched_at IS NULL;

-- Phase 2C: explicit declarations only; legacy accounts receive no fabricated acceptance.
CREATE TABLE IF NOT EXISTS customer_declarations(user_id INT(11) NOT NULL PRIMARY KEY,policy_version VARCHAR(40) NOT NULL,declared_at DATETIME NOT NULL,CONSTRAINT fk_customer_declaration_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE RESTRICT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Phase 3A booking and quotation foundation (fresh installations only).
ALTER TABLE bookings
 MODIFY category_id INT(11) NULL,
 MODIFY status ENUM('pending','accepted','arrived','in_progress','completed','cancelled','reschedule_requested','declined','overdue','ended_early','unavailable_conflict','quotation_pending','expired') NOT NULL DEFAULT 'pending',
 ADD booking_model ENUM('legacy_hourly','specific_quote') NOT NULL DEFAULT 'legacy_hourly',
 ADD accepted_quotation_id BIGINT UNSIGNED NULL,
 ADD reservation_confirmed_at DATETIME NULL,
 ADD travel_buffer_minutes INT UNSIGNED NULL COMMENT 'NULL means not agreed; no permanent default buffer',
 ADD service_barangay VARCHAR(100) NULL,
 ADD service_street VARCHAR(500) NULL,
 ADD service_house_or_landmark VARCHAR(250) NULL,
 ADD recipient_name VARCHAR(150) NULL,
 ADD recipient_phone VARCHAR(30) NULL,
 ADD recipient_consent_at DATETIME NULL COMMENT 'Customer attests adult recipient consent and permission',
 ADD UNIQUE KEY uq_3a_booking_owner (id,customer_id,worker_id,booking_model),
 ADD UNIQUE KEY uq_3a_booking_model (id,booking_model),
 ADD CONSTRAINT ck_3a_model CHECK (booking_model IN ('legacy_hourly','specific_quote') AND
   ((booking_model='legacy_hourly' AND category_id IS NOT NULL AND accepted_quotation_id IS NULL AND reservation_confirmed_at IS NULL AND status<>'quotation_pending') OR
    (booking_model='specific_quote' AND category_id IS NULL AND hourly_rate_snapshot IS NULL AND minimum_billable_hours_snapshot IS NULL
     AND pricing_method IS NULL AND estimated_labor_cost IS NULL AND estimated_duration_hours IS NULL AND duration_hours IS NULL AND total_price IS NULL))),
 ADD CONSTRAINT ck_3a_reservation CHECK (reservation_confirmed_at IS NULL OR (accepted_quotation_id IS NOT NULL AND status<>'quotation_pending')),
 ADD CONSTRAINT ck_3a_recipient CHECK ((recipient_name IS NULL AND recipient_phone IS NULL AND recipient_consent_at IS NULL) OR
   (COALESCE(CHAR_LENGTH(TRIM(recipient_name)),0)>0 AND COALESCE(CHAR_LENGTH(TRIM(recipient_phone)),0)>0 AND recipient_consent_at IS NOT NULL));
CREATE TABLE booking_requested_services (
 booking_id INT(11) NOT NULL,
 booking_model ENUM('legacy_hourly','specific_quote') NOT NULL DEFAULT 'specific_quote' CHECK (booking_model='specific_quote'),
 service_id INT(11) NOT NULL,
 service_name_snapshot VARCHAR(150) NOT NULL,
 quantity DECIMAL(10,3) NOT NULL DEFAULT 1 CHECK (quantity>0),
 quantity_unit VARCHAR(80) NOT NULL,
 progress_status ENUM('requested','in_progress','completed','not_completed','cancelled') NOT NULL DEFAULT 'requested' CHECK (progress_status IN ('requested','in_progress','completed','not_completed','cancelled')),
 progress_notes TEXT NULL,
 completion_actual_quantity DECIMAL(10,3) NULL,
 completion_completed_scope TEXT NULL,
 completion_incomplete_scope TEXT NULL,
 completion_fixed_labor_adjustment DECIMAL(12,2) NULL,
 completed_at DATETIME NULL,
 PRIMARY KEY (booking_id,service_id),
 CONSTRAINT fk_3a_requested_booking FOREIGN KEY(booking_id,booking_model) REFERENCES bookings(id,booking_model) ON DELETE RESTRICT,
 CONSTRAINT fk_3a_requested_catalog FOREIGN KEY(service_id) REFERENCES service_catalog(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE booking_quotations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 booking_id INT(11) NOT NULL,
 customer_id INT(11) NOT NULL,
 worker_id INT(11) NOT NULL,
 booking_model ENUM('legacy_hourly','specific_quote') NOT NULL DEFAULT 'specific_quote' CHECK (booking_model='specific_quote'),
 supersedes_quotation_id BIGINT UNSIGNED NULL,
 version INT UNSIGNED NOT NULL CHECK (version>0),
 status ENUM('draft','offered','accepted','rejected','withdrawn','expired','superseded') NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','offered','accepted','rejected','withdrawn','expired','superseded')),
 total_amount DECIMAL(18,2) NOT NULL CHECK (total_amount>=0),
 currency CHAR(3) NOT NULL DEFAULT 'PHP' CHECK (currency='PHP'),
 estimated_duration_minutes INT UNSIGNED NOT NULL CHECK (estimated_duration_minutes>0),
 proposed_scheduled_at DATETIME NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NOT NULL,
 decided_at DATETIME NULL,
 accepted_at DATETIME NULL,
 accepted_by INT(11) NULL,
 decision_reason TEXT NULL,
 current_accepted_booking INT(11) GENERATED ALWAYS AS (CASE WHEN status='accepted' THEN booking_id ELSE NULL END) PERSISTENT,
 UNIQUE KEY uq_3a_quote_version (booking_id,version),
 UNIQUE KEY uq_3a_quote_booking (id,booking_id),
 UNIQUE KEY uq_3a_one_accepted (current_accepted_booking),
 KEY idx_3a_quote_expiry (status,expires_at),
 CONSTRAINT fk_3a_quote_owner FOREIGN KEY(booking_id,customer_id,worker_id,booking_model) REFERENCES bookings(id,customer_id,worker_id,booking_model) ON DELETE RESTRICT,
 CONSTRAINT ck_3a_quote_window CHECK (expires_at>created_at AND expires_at<=DATE_ADD(created_at,INTERVAL 24 HOUR) AND (expires_at<=proposed_scheduled_at OR supersedes_quotation_id IS NOT NULL)),
 CONSTRAINT ck_3a_quote_accept CHECK ((accepted_at IS NULL AND accepted_by IS NULL AND status<>'accepted') OR
   (accepted_at IS NOT NULL AND accepted_by IS NOT NULL AND accepted_by=customer_id AND accepted_at>=created_at AND accepted_at<expires_at AND status IN ('accepted','superseded')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE booking_quotation_items (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 quotation_id BIGINT UNSIGNED NOT NULL,
 booking_id INT(11) NOT NULL,
 service_id INT(11) NOT NULL,
 item_type ENUM('labor','material') NOT NULL CHECK (item_type IN ('labor','material')),
 pricing_method ENUM('unit_based','fixed') NULL,
 description VARCHAR(200) NOT NULL CHECK (CHAR_LENGTH(TRIM(description))>0),
 quantity DECIMAL(10,3) NOT NULL DEFAULT 1 CHECK (quantity>0),
 unit_amount DECIMAL(12,2) NOT NULL CHECK (unit_amount>=0),
 line_amount DECIMAL(22,2) GENERATED ALWAYS AS (ROUND(quantity*unit_amount,2)) PERSISTENT,
 labor_service INT(11) GENERATED ALWAYS AS (CASE WHEN item_type='labor' THEN service_id ELSE NULL END) PERSISTENT,
 UNIQUE KEY uq_3a_labor_service (quotation_id,labor_service),
 UNIQUE KEY uq_3a_item_identity (quotation_id,service_id,item_type,description),
 CONSTRAINT fk_3a_item_quote FOREIGN KEY(quotation_id,booking_id) REFERENCES booking_quotations(id,booking_id) ON DELETE RESTRICT,
 CONSTRAINT fk_3a_item_requested FOREIGN KEY(booking_id,service_id) REFERENCES booking_requested_services(booking_id,service_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE bookings ADD CONSTRAINT fk_3a_accepted_quote FOREIGN KEY(accepted_quotation_id,id) REFERENCES booking_quotations(id,booking_id) ON DELETE RESTRICT;
DELIMITER ;;
CREATE TRIGGER trg_3a_quote_update BEFORE UPDATE ON booking_quotations FOR EACH ROW
BEGIN
 IF OLD.status<>'draft' AND (NOT(NEW.id<=>OLD.id) OR NOT(NEW.booking_id<=>OLD.booking_id) OR NOT(NEW.customer_id<=>OLD.customer_id)
  OR NOT(NEW.worker_id<=>OLD.worker_id) OR NOT(NEW.booking_model<=>OLD.booking_model) OR NOT(NEW.version<=>OLD.version)
  OR NOT(NEW.total_amount<=>OLD.total_amount) OR NOT(NEW.currency<=>OLD.currency) OR NOT(NEW.estimated_duration_minutes<=>OLD.estimated_duration_minutes)
  OR NOT(NEW.proposed_scheduled_at<=>OLD.proposed_scheduled_at) OR NOT(NEW.created_at<=>OLD.created_at) OR NOT(NEW.expires_at<=>OLD.expires_at)
  OR NEW.status='draft') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation payload is immutable; create a new version.'; END IF;
 IF OLD.accepted_at IS NOT NULL AND (NOT(NEW.accepted_at<=>OLD.accepted_at) OR NOT(NEW.accepted_by<=>OLD.accepted_by) OR NEW.status NOT IN ('accepted','superseded'))
 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Historical quotation acceptance must be preserved.'; END IF;
END;;
DELIMITER ;

-- Fresh installations include the migration ledger for later incremental upgrades.
-- It starts empty because this installer already creates the canonical schema.
CREATE TABLE `schema_migrations` (
  `version` varchar(100) NOT NULL,
  `checksum` char(64) NOT NULL,
  `state` enum('running','failed','applied') NOT NULL,
  `completed_steps` longtext NOT NULL,
  `last_error` text DEFAULT NULL,
  `started_at` datetime NOT NULL,
  `applied_at` datetime DEFAULT NULL,
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Phase 4A specific-quote travel authorization, including corrective integrity rules.
CREATE TABLE booking_travel_authorizations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 booking_id INT(11) NOT NULL,
 quotation_id BIGINT UNSIGNED NOT NULL,
 worker_id INT(11) NOT NULL,
 customer_id INT(11) NOT NULL,
 status ENUM('requested','confirmed','departed','invalidated','withdrawn') NOT NULL DEFAULT 'requested',
 estimated_travel_minutes SMALLINT UNSIGNED NOT NULL,
 request_key CHAR(32) NOT NULL,
 request_fingerprint CHAR(64) NOT NULL,
 schedule_snapshot DATETIME NOT NULL,
 address_snapshot TEXT NOT NULL,
 lat_snapshot DECIMAL(10,8) NULL,
 lng_snapshot DECIMAL(11,8) NULL,
 recipient_readiness_confirmed TINYINT(1) NOT NULL DEFAULT 0,
 requested_at DATETIME NOT NULL,
 confirmed_at DATETIME NULL,
 confirmed_by INT(11) NULL,
 departed_at DATETIME NULL,
 departed_at_ms BIGINT NULL,
 invalidated_at DATETIME NULL,
 invalidated_by INT(11) NULL,
 invalidation_reason VARCHAR(255) NULL,
 withdrawn_at DATETIME NULL,
 withdrawn_by INT(11) NULL,
 withdrawal_reason VARCHAR(500) NULL,
 reported_expected_arrival_at DATETIME NULL,
 eta_updated_at DATETIME NULL,
 delay_notified_at DATETIME NULL,
 active_booking_id INT(11) GENERATED ALWAYS AS (CASE WHEN status IN ('requested','confirmed') THEN booking_id ELSE NULL END) PERSISTENT,
 worker_arrival_confirmed_at DATETIME NULL,
 worker_arrival_method ENUM('gps','manual') NULL,
 worker_arrival_reason VARCHAR(1000) NULL,
 worker_gps_failure VARCHAR(2000) NULL,
 worker_fix_lat DECIMAL(10,8) NULL,
 worker_fix_lng DECIMAL(11,8) NULL,
 worker_fix_accuracy_m DECIMAL(8,2) NULL,
 worker_fix_distance_m DECIMAL(10,2) NULL,
 worker_fix_timestamp_ms BIGINT NULL,
 customer_arrival_confirmed_at DATETIME NULL,
 arrival_verified_at DATETIME NULL,
 customer_safety_acknowledged_at DATETIME NULL,
 customer_safety_recipient_checked TINYINT(1) NOT NULL DEFAULT 0,
 worker_safety_acknowledged_at DATETIME NULL,
 safety_verified_at DATETIME NULL,
 work_started_at DATETIME NULL,
 completion_status ENUM('none','submitted','confirmed','disputed') NOT NULL DEFAULT 'none',
 worker_completion_submitted_at DATETIME NULL,
 worker_completion_notes TEXT NULL,
 worker_completion_evidence VARCHAR(255) NULL,
 customer_completion_confirmed_at DATETIME NULL,
 customer_completion_recipient_checked TINYINT(1) NOT NULL DEFAULT 0,
 customer_completion_disputed_at DATETIME NULL,
 customer_completion_dispute_reason TEXT NULL,
 completion_verified_at DATETIME NULL,
 PRIMARY KEY (id),
 UNIQUE KEY uq_4a_travel_req_key (booking_id, request_key),
 UNIQUE KEY uq_4a_active_booking (active_booking_id),
 KEY idx_4a_travel_booking_status (booking_id, status, id),
 CONSTRAINT fk_4a_travel_booking FOREIGN KEY (booking_id) REFERENCES bookings(id),
 CONSTRAINT fk_4a_travel_quote FOREIGN KEY (quotation_id, booking_id) REFERENCES booking_quotations(id, booking_id),
 CONSTRAINT fk_4a_travel_worker FOREIGN KEY (worker_id) REFERENCES users(id),
 CONSTRAINT fk_4a_travel_customer FOREIGN KEY (customer_id) REFERENCES users(id),
 CONSTRAINT ck_4a_eta CHECK (estimated_travel_minutes BETWEEN 1 AND 240 AND recipient_readiness_confirmed IN (0,1)),
 CONSTRAINT ck_4a_confirmation_pair CHECK ((confirmed_at IS NULL AND confirmed_by IS NULL) OR (confirmed_at IS NOT NULL AND confirmed_by=customer_id)),
 CONSTRAINT ck_4a_delay_report CHECK (
  (reported_expected_arrival_at IS NULL AND eta_updated_at IS NULL AND delay_notified_at IS NULL)
  OR (reported_expected_arrival_at IS NOT NULL AND eta_updated_at IS NOT NULL
      AND departed_at IS NOT NULL AND reported_expected_arrival_at >= eta_updated_at
      AND (delay_notified_at IS NULL OR delay_notified_at >= departed_at))
 ),
 CONSTRAINT ck_4b_worker_arrival CHECK (
  (worker_arrival_confirmed_at IS NULL AND worker_arrival_method IS NULL AND worker_arrival_reason IS NULL
   AND worker_gps_failure IS NULL AND worker_fix_lat IS NULL AND worker_fix_lng IS NULL
   AND worker_fix_accuracy_m IS NULL AND worker_fix_distance_m IS NULL AND worker_fix_timestamp_ms IS NULL)
  OR (worker_arrival_confirmed_at IS NOT NULL AND departed_at IS NOT NULL AND worker_arrival_confirmed_at >= departed_at
      AND worker_arrival_method IS NOT NULL
      AND ((worker_arrival_method='gps' AND worker_arrival_reason IS NULL AND worker_gps_failure IS NULL
            AND worker_fix_lat IS NOT NULL AND worker_fix_lng IS NOT NULL
            AND worker_fix_lat BETWEEN -90 AND 90 AND worker_fix_lng BETWEEN -180 AND 180
            AND worker_fix_accuracy_m IS NOT NULL AND worker_fix_accuracy_m>0
            AND worker_fix_distance_m IS NOT NULL AND worker_fix_distance_m>=0
            AND worker_fix_timestamp_ms IS NOT NULL AND worker_fix_timestamp_ms>=departed_at_ms)
       OR (worker_arrival_method='manual' AND worker_arrival_reason IS NOT NULL
            AND worker_gps_failure IS NOT NULL AND CHAR_LENGTH(TRIM(worker_arrival_reason))>=10
            AND CHAR_LENGTH(TRIM(worker_gps_failure))>=5 AND worker_fix_lat IS NULL AND worker_fix_lng IS NULL
            AND worker_fix_accuracy_m IS NULL AND worker_fix_distance_m IS NULL AND worker_fix_timestamp_ms IS NULL)))
 ),
 CONSTRAINT ck_4b_mutual_arrival CHECK (
  (customer_arrival_confirmed_at IS NULL OR (departed_at IS NOT NULL AND customer_arrival_confirmed_at>=departed_at))
  AND (arrival_verified_at IS NULL OR (worker_arrival_confirmed_at IS NOT NULL
      AND customer_arrival_confirmed_at IS NOT NULL AND arrival_verified_at>=worker_arrival_confirmed_at
      AND arrival_verified_at>=customer_arrival_confirmed_at))
 ),
 CONSTRAINT ck_4c_mutual_safety CHECK (
  customer_safety_recipient_checked IN (0,1)
  AND (customer_safety_acknowledged_at IS NULL OR (arrival_verified_at IS NOT NULL AND customer_safety_acknowledged_at>=arrival_verified_at))
  AND (worker_safety_acknowledged_at IS NULL OR (arrival_verified_at IS NOT NULL AND worker_safety_acknowledged_at>=arrival_verified_at))
  AND (safety_verified_at IS NULL OR (customer_safety_acknowledged_at IS NOT NULL
      AND worker_safety_acknowledged_at IS NOT NULL AND safety_verified_at>=customer_safety_acknowledged_at
      AND safety_verified_at>=worker_safety_acknowledged_at))
  AND (work_started_at IS NULL OR (safety_verified_at IS NOT NULL AND work_started_at>=safety_verified_at))
 ),
 CONSTRAINT ck_4d_mutual_completion CHECK (
  customer_completion_recipient_checked IN (0,1)
  AND (
   (completion_status='none' AND worker_completion_submitted_at IS NULL AND worker_completion_notes IS NULL
    AND worker_completion_evidence IS NULL AND customer_completion_confirmed_at IS NULL
    AND customer_completion_disputed_at IS NULL AND customer_completion_dispute_reason IS NULL AND completion_verified_at IS NULL)
   OR (completion_status='submitted' AND work_started_at IS NOT NULL AND worker_completion_submitted_at IS NOT NULL
       AND worker_completion_submitted_at>=work_started_at AND customer_completion_confirmed_at IS NULL
       AND customer_completion_disputed_at IS NULL AND completion_verified_at IS NULL)
   OR (completion_status='confirmed' AND work_started_at IS NOT NULL AND worker_completion_submitted_at IS NOT NULL
       AND customer_completion_confirmed_at IS NOT NULL AND completion_verified_at IS NOT NULL
       AND customer_completion_confirmed_at>=worker_completion_submitted_at
       AND completion_verified_at>=customer_completion_confirmed_at AND customer_completion_disputed_at IS NULL)
   OR (completion_status='disputed' AND work_started_at IS NOT NULL AND worker_completion_submitted_at IS NOT NULL
       AND customer_completion_disputed_at IS NOT NULL AND customer_completion_disputed_at>=worker_completion_submitted_at
       AND customer_completion_dispute_reason IS NOT NULL AND CHAR_LENGTH(TRIM(customer_completion_dispute_reason))>=10
       AND customer_completion_confirmed_at IS NULL AND completion_verified_at IS NULL)
  )
 ),
 CONSTRAINT ck_4a_auth_state CHECK (
  (status='requested' AND confirmed_at IS NULL AND departed_at IS NULL AND departed_at_ms IS NULL AND invalidated_at IS NULL AND withdrawn_at IS NULL)
  OR (status='confirmed' AND confirmed_at IS NOT NULL AND departed_at IS NULL AND departed_at_ms IS NULL AND invalidated_at IS NULL AND withdrawn_at IS NULL)
  OR (status='departed' AND confirmed_at IS NOT NULL AND departed_at IS NOT NULL AND departed_at_ms>0 AND departed_at>=confirmed_at AND invalidated_at IS NULL AND withdrawn_at IS NULL)
  OR (status='invalidated' AND invalidated_at IS NOT NULL AND departed_at IS NULL AND departed_at_ms IS NULL AND withdrawn_at IS NULL)
  OR (status='withdrawn' AND withdrawn_at IS NOT NULL AND withdrawn_by IS NOT NULL AND invalidated_at IS NULL
      AND ((departed_at IS NULL AND departed_at_ms IS NULL) OR (departed_at IS NOT NULL AND departed_at_ms>0 AND confirmed_at IS NOT NULL AND withdrawn_at>=departed_at)))
 )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
DELIMITER ;;
CREATE TRIGGER trg_3a_quote_delete BEFORE DELETE ON booking_quotations FOR EACH ROW
BEGIN
 IF OLD.status<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation history cannot be deleted.'; END IF;
END;;
DELIMITER ;
DELIMITER ;;
CREATE TRIGGER trg_3a_quote_insert BEFORE INSERT ON booking_quotations FOR EACH ROW
BEGIN
 IF NEW.status<>'draft' OR NEW.accepted_at IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Create a draft before publishing a quotation.'; END IF;
END;;
DELIMITER ;
DELIMITER ;;
CREATE TRIGGER trg_3a_item_insert BEFORE INSERT ON booking_quotation_items FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20);  SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=NEW.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF; END;;
DELIMITER ;
DELIMITER ;;
CREATE TRIGGER trg_3a_item_update BEFORE UPDATE ON booking_quotation_items FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20);  SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=LEAST(OLD.quotation_id,NEW.quotation_id) FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF; SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=GREATEST(OLD.quotation_id,NEW.quotation_id) FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF; END;;
DELIMITER ;
DELIMITER ;;
CREATE TRIGGER trg_3a_item_delete BEFORE DELETE ON booking_quotation_items FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20);  SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF; END;;
DELIMITER ;

-- Phase 3B quotation material units and supply responsibility.
ALTER TABLE booking_quotation_items
 ADD unit_label VARCHAR(80) NULL,
 ADD supplied_by ENUM('worker','customer') NOT NULL DEFAULT 'worker',
 ADD CONSTRAINT ck_3b_material_supply CHECK (supplied_by IN ('worker','customer') AND (supplied_by='worker' OR (item_type='material' AND unit_amount=0))),
 ADD CONSTRAINT ck_3b_material_unit CHECK (unit_label IS NULL OR CHAR_LENGTH(TRIM(unit_label))>0);

-- Phase 3D quotation revisions, address snapshots and immutability triggers.
ALTER TABLE booking_requested_services
 MODIFY COLUMN progress_status ENUM('requested','staged','in_progress','completed','not_completed','cancelled') NOT NULL DEFAULT 'requested';

ALTER TABLE booking_quotations
 ADD proposed_address TEXT NULL AFTER proposed_scheduled_at,
 ADD proposed_barangay VARCHAR(100) NULL AFTER proposed_address,
 ADD proposed_street VARCHAR(500) NULL AFTER proposed_barangay,
 ADD proposed_house_or_landmark VARCHAR(250) NULL AFTER proposed_street,
 ADD proposed_lat DECIMAL(10,8) NULL AFTER proposed_house_or_landmark,
 ADD proposed_lng DECIMAL(11,8) NULL AFTER proposed_lat,
 ADD revision_note TEXT NULL AFTER decision_reason,
 ADD CONSTRAINT fk_3d_supersedes_quote FOREIGN KEY (supersedes_quotation_id) REFERENCES booking_quotations(id),
 ADD CONSTRAINT ck_3d_proposed_coords CHECK ((proposed_lat IS NULL AND proposed_lng IS NULL) OR (proposed_lat IS NOT NULL AND proposed_lng IS NOT NULL AND proposed_address IS NOT NULL));

CREATE TABLE booking_quotation_services (
 quotation_id BIGINT UNSIGNED NOT NULL,
 booking_id INT(11) NOT NULL,
 service_id INT(11) NOT NULL,
 service_name_snapshot VARCHAR(150) NOT NULL,
 requested_quantity DECIMAL(10,3) NULL CHECK (requested_quantity IS NULL OR requested_quantity > 0),
 quantity DECIMAL(10,3) NOT NULL DEFAULT 1.000 CHECK (quantity > 0),
 quantity_unit VARCHAR(80) NOT NULL,
 included_work_snapshot TEXT NULL,
 scope_limitations_snapshot TEXT NULL,
 scope_note TEXT NULL,
 PRIMARY KEY (quotation_id, service_id),
 KEY idx_3d_qsvc_booking (booking_id, service_id),
 CONSTRAINT fk_3d_qsvc_quote FOREIGN KEY (quotation_id, booking_id) REFERENCES booking_quotations(id, booking_id),
 CONSTRAINT fk_3d_qsvc_catalog FOREIGN KEY (service_id) REFERENCES service_catalog(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER ;;
CREATE TRIGGER trg_3d_quote_rev_update BEFORE UPDATE ON booking_quotations FOR EACH ROW
BEGIN
 IF OLD.status<>'draft' AND (NOT(NEW.supersedes_quotation_id<=>OLD.supersedes_quotation_id)
  OR NOT(NEW.proposed_address<=>OLD.proposed_address) OR NOT(NEW.proposed_barangay<=>OLD.proposed_barangay)
  OR NOT(NEW.proposed_street<=>OLD.proposed_street) OR NOT(NEW.proposed_house_or_landmark<=>OLD.proposed_house_or_landmark)
  OR NOT(NEW.proposed_lat<=>OLD.proposed_lat) OR NOT(NEW.proposed_lng<=>OLD.proposed_lng)
  OR NOT(NEW.revision_note<=>OLD.revision_note)) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation revision payload is immutable; create a new version.';
 END IF;
END;;
CREATE TRIGGER trg_3d_qsvc_insert BEFORE INSERT ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=NEW.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots are immutable.'; END IF; END;;
CREATE TRIGGER trg_3d_qsvc_update BEFORE UPDATE ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=LEAST(OLD.quotation_id,NEW.quotation_id) FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots are immutable.'; END IF; SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=GREATEST(OLD.quotation_id,NEW.quotation_id) FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots are immutable.'; END IF; IF NOT(NEW.quotation_id<=>OLD.quotation_id) OR NOT(NEW.booking_id<=>OLD.booking_id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Quotation service snapshots cannot move across quotations.'; END IF; END;;
CREATE TRIGGER trg_3d_qsvc_delete BEFORE DELETE ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots cannot be deleted.'; END IF; END;;
DELIMITER ;

-- Phase 5A two-way cancellation, no-show and 30-day rolling accountability.
CREATE TABLE booking_accountability_incidents (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 booking_id INT(11) NOT NULL,
 user_id INT(11) NOT NULL,
 user_role ENUM('customer','worker') NOT NULL,
 reported_by_id INT(11) NOT NULL,
 reported_by_role ENUM('customer','worker','system') NOT NULL,
 incident_type ENUM('late_cancellation','customer_no_show','worker_no_show','false_arrival') NOT NULL,
 status ENUM('reported','disputed','confirmed_qualifying','justified_excluded','dismissed') NOT NULL DEFAULT 'reported',
 dedupe_key VARCHAR(120) NOT NULL,
 reason TEXT NOT NULL,
 evidence_summary TEXT NULL,
 dispute_text TEXT NULL,
 disputed_at DATETIME NULL,
 admin_id INT(11) NULL,
 admin_notes TEXT NULL,
 resolved_at DATETIME NULL,
 rolling_30d_count TINYINT UNSIGNED NULL,
 threshold_action ENUM('none','reminder','warning','admin_review','case_updated') NOT NULL DEFAULT 'none',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_5a_incident_dedupe (dedupe_key),
 KEY idx_5a_booking (booking_id, status),
 KEY idx_5a_user_rolling (user_id, status, created_at),
 CONSTRAINT fk_5a_inc_booking FOREIGN KEY (booking_id) REFERENCES bookings(id),
 CONSTRAINT fk_5a_inc_user FOREIGN KEY (user_id) REFERENCES users(id),
 CONSTRAINT fk_5a_inc_reporter FOREIGN KEY (reported_by_id) REFERENCES users(id),
 CONSTRAINT ck_5a_incident_state CHECK (
  CHAR_LENGTH(TRIM(reason)) >= 5
  AND (disputed_at IS NULL OR (dispute_text IS NOT NULL AND CHAR_LENGTH(TRIM(dispute_text)) >= 5))
  AND (status <> 'confirmed_qualifying' OR resolved_at IS NOT NULL)
  AND (status NOT IN ('justified_excluded','dismissed') OR resolved_at IS NOT NULL)
 )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Phase 5B mutually approved cash settlements and independent customer-paid tracking.
CREATE TABLE booking_settlements (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 booking_id INT(11) NOT NULL,
 accepted_quotation_id BIGINT UNSIGNED NOT NULL,
 agreed_quote_total DECIMAL(12,2) NOT NULL,
 proposed_settlement_amount DECIMAL(12,2) NOT NULL,
 approved_settlement_amount DECIMAL(12,2) NULL,
 settlement_type ENUM('full','partial','disputed_adjustment','withdrawal_adjustment') NOT NULL,
 status ENUM('proposed','approved','rejected','disputed','admin_resolved') NOT NULL DEFAULT 'proposed',
 proposed_by_id INT(11) NOT NULL,
 proposed_by_role ENUM('customer','worker','admin') NOT NULL,
 adjustment_notes TEXT NOT NULL,
 itemized_breakdown_json LONGTEXT NOT NULL,
 customer_decided_by INT(11) NULL,
 customer_decided_at DATETIME NULL,
 worker_decided_by INT(11) NULL,
 worker_decided_at DATETIME NULL,
 dispute_reason TEXT NULL,
 disputed_at DATETIME NULL,
 admin_id INT(11) NULL,
 admin_notes TEXT NULL,
 admin_resolved_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 KEY idx_5b_settlement_booking (booking_id, status),
 CONSTRAINT fk_5b_set_booking FOREIGN KEY (booking_id) REFERENCES bookings(id),
 CONSTRAINT fk_5b_set_quote FOREIGN KEY (accepted_quotation_id, booking_id) REFERENCES booking_quotations(id, booking_id),
 CONSTRAINT fk_5b_set_proposer FOREIGN KEY (proposed_by_id) REFERENCES users(id),
 CONSTRAINT ck_5b_settlement CHECK (
  agreed_quote_total >= 0
  AND proposed_settlement_amount >= 0
  AND (approved_settlement_amount IS NULL OR approved_settlement_amount >= 0)
  AND CHAR_LENGTH(TRIM(adjustment_notes)) >= 5
  AND (status <> 'approved' OR (approved_settlement_amount IS NOT NULL AND approved_settlement_amount = proposed_settlement_amount))
  AND (status <> 'disputed' OR (disputed_at IS NOT NULL AND dispute_reason IS NOT NULL AND CHAR_LENGTH(TRIM(dispute_reason)) >= 10))
  AND (status <> 'admin_resolved' OR (admin_id IS NOT NULL AND admin_resolved_at IS NOT NULL AND approved_settlement_amount IS NOT NULL))
 )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE booking_payment_acknowledgments
 ADD customer_reported_amount DECIMAL(10,2) NULL AFTER confirmed_amount,
 ADD customer_reported_at DATETIME(3) NULL AFTER customer_responded_at,
 ADD customer_payment_note VARCHAR(500) NULL AFTER customer_reported_at;

CREATE TABLE IF NOT EXISTS booking_work_days (
    id INT AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    quotation_id BIGINT UNSIGNED NULL,
    version_key BIGINT UNSIGNED AS (COALESCE(quotation_id,0)) PERSISTENT,
    scheduled_at DATETIME NOT NULL,
    duration_minutes SMALLINT UNSIGNED NOT NULL CHECK (duration_minutes BETWEEN 1 AND 480),
    travel_id BIGINT UNSIGNED NULL,
    progress_notes VARCHAR(1000) NULL,
    completed_at DATETIME NULL,
    UNIQUE KEY work_day_version (booking_id,version_key,scheduled_at),
    KEY work_day_window (scheduled_at,booking_id),
    FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    FOREIGN KEY (quotation_id,booking_id) REFERENCES booking_quotations(id,booking_id) ON DELETE CASCADE,
    FOREIGN KEY (travel_id) REFERENCES booking_travel_authorizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
