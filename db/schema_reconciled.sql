-- MariaDB dump 10.19  Distrib 10.4.32-MariaDB, for Win64 (AMD64)
--
-- Host: 127.0.0.1    Database: skilledworker_backupdb
-- ------------------------------------------------------
-- Server version	10.4.32-MariaDB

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

--
-- Table structure for table `account_deletion_requests`
--

DROP TABLE IF EXISTS `account_deletion_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `account_deletion_requests` (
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
  KEY `fk_account_deletion_resolver` (`resolved_by`),
  CONSTRAINT `fk_account_deletion_resolver` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_account_deletion_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `admin_audit_log`
--

DROP TABLE IF EXISTS `admin_audit_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `admin_audit_log` (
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
) ENGINE=InnoDB AUTO_INCREMENT=70 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_accountability_incidents`
--

DROP TABLE IF EXISTS `booking_accountability_incidents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_accountability_incidents` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `user_id` int(11) NOT NULL,
  `user_role` enum('customer','worker') NOT NULL,
  `reported_by_id` int(11) NOT NULL,
  `reported_by_role` enum('customer','worker','system') NOT NULL,
  `incident_type` enum('late_cancellation','customer_no_show','worker_no_show','false_arrival') NOT NULL,
  `status` enum('reported','disputed','confirmed_qualifying','justified_excluded','dismissed') NOT NULL DEFAULT 'reported',
  `dedupe_key` varchar(120) NOT NULL,
  `reason` text NOT NULL,
  `evidence_summary` text DEFAULT NULL,
  `dispute_text` text DEFAULT NULL,
  `disputed_at` datetime DEFAULT NULL,
  `admin_id` int(11) DEFAULT NULL,
  `admin_notes` text DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `rolling_30d_count` tinyint(3) unsigned DEFAULT NULL,
  `threshold_action` enum('none','reminder','warning','admin_review','case_updated') NOT NULL DEFAULT 'none',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_5a_incident_dedupe` (`dedupe_key`),
  KEY `idx_5a_booking` (`booking_id`,`status`),
  KEY `idx_5a_user_rolling` (`user_id`,`status`,`created_at`),
  KEY `fk_5a_inc_reporter` (`reported_by_id`),
  CONSTRAINT `fk_5a_inc_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_5a_inc_reporter` FOREIGN KEY (`reported_by_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_5a_inc_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `ck_5a_incident_state` CHECK (char_length(trim(`reason`)) >= 5 and (`disputed_at` is null or `dispute_text` is not null and char_length(trim(`dispute_text`)) >= 5) and (`status` <> 'confirmed_qualifying' or `resolved_at` is not null) and (`status` not in ('justified_excluded','dismissed') or `resolved_at` is not null))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_arrival_requests`
--

DROP TABLE IF EXISTS `booking_arrival_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_arrival_requests` (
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
  CONSTRAINT `fk_arrival_request_resolver` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_arrival_request_worker` FOREIGN KEY (`worker_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_cancellation_cases`
--

DROP TABLE IF EXISTS `booking_cancellation_cases`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_cancellation_cases` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `initiator_id` int(11) NOT NULL,
  `initiator_role` enum('customer','worker','admin') NOT NULL,
  `case_type` enum('cancellation','early_termination') NOT NULL,
  `state` enum('pending_counterparty','pending_admin','resolved','withdrawn') NOT NULL,
  `original_status` varchar(32) NOT NULL,
  `scheduled_snapshot` datetime NOT NULL,
  `travel_snapshot` datetime(3) DEFAULT NULL,
  `travel_session_snapshot_ms` bigint(20) unsigned DEFAULT NULL,
  `arrival_snapshot` datetime DEFAULT NULL,
  `work_start_snapshot` datetime DEFAULT NULL,
  `reason` varchar(1000) NOT NULL,
  `is_late` tinyint(1) NOT NULL,
  `opened_at` datetime(3) NOT NULL,
  `reply_due_at` datetime(3) DEFAULT NULL,
  `escalation_attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `escalation_retry_at` datetime(3) DEFAULT NULL,
  `closed_at` datetime(3) DEFAULT NULL,
  `work_stopped_at` datetime(3) DEFAULT NULL,
  `elapsed_seconds` bigint(20) unsigned DEFAULT NULL,
  `reviewed_stop_at` datetime(3) DEFAULT NULL,
  `reviewed_elapsed_seconds` bigint(20) unsigned DEFAULT NULL,
  `resolution` varchar(32) DEFAULT NULL,
  `complaint_id` int(11) DEFAULT NULL,
  `active_booking_id` int(11) GENERATED ALWAYS AS (case when `state` in ('pending_counterparty','pending_admin') then `booking_id` else NULL end) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_booking_open_cancellation` (`active_booking_id`),
  KEY `idx_cancellation_booking` (`booking_id`,`id`),
  KEY `idx_cancellation_due` (`state`,`reply_due_at`,`id`),
  KEY `idx_cancellation_age` (`state`,`opened_at`,`id`),
  KEY `fk_cancellation_initiator` (`initiator_id`),
  KEY `fk_cancellation_complaint` (`complaint_id`),
  CONSTRAINT `fk_cancellation_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_cancellation_complaint` FOREIGN KEY (`complaint_id`) REFERENCES `complaints` (`id`),
  CONSTRAINT `fk_cancellation_initiator` FOREIGN KEY (`initiator_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=20 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_cancellation_events`
--

DROP TABLE IF EXISTS `booking_cancellation_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_cancellation_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` bigint(20) unsigned NOT NULL,
  `booking_id` int(11) NOT NULL,
  `actor_id` int(11) DEFAULT NULL,
  `actor_role` enum('customer','worker','admin','system') NOT NULL,
  `action` varchar(32) NOT NULL,
  `request_key` char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `fingerprint` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `result` varchar(32) NOT NULL,
  `note` varchar(2000) NOT NULL DEFAULT '',
  `cash_reported` decimal(10,2) DEFAULT NULL,
  `materials_reported` decimal(10,2) DEFAULT NULL,
  `occurred_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cancellation_request` (`booking_id`,`request_key`),
  KEY `idx_cancellation_event_case` (`case_id`,`id`),
  KEY `fk_cancellation_event_actor` (`actor_id`),
  CONSTRAINT `fk_cancellation_event_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_cancellation_event_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_cancellation_event_case` FOREIGN KEY (`case_id`) REFERENCES `booking_cancellation_cases` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=27 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_cancellation_policies`
--

DROP TABLE IF EXISTS `booking_cancellation_policies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_cancellation_policies` (
  `version` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `summary` text NOT NULL,
  `policy_text` text NOT NULL,
  `text_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `published_at` datetime(3) NOT NULL,
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER IF NOT EXISTS booking_policy_no_update
  BEFORE UPDATE ON booking_cancellation_policies FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Policy versions are immutable; publish a new version.' */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER IF NOT EXISTS booking_policy_no_delete
  BEFORE DELETE ON booking_cancellation_policies FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Policy versions are retained for booking history.' */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `booking_notification_outbox`
--

DROP TABLE IF EXISTS `booking_notification_outbox`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_notification_outbox` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `recipient_id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `type` varchar(32) NOT NULL,
  `dedupe_key` varchar(190) NOT NULL,
  `next_attempt_at` datetime(3) NOT NULL,
  `attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `delivered_at` datetime(3) DEFAULT NULL,
  `last_error` varchar(40) DEFAULT NULL,
  `created_at` datetime(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_booking_outbox_event` (`dedupe_key`),
  KEY `idx_booking_outbox_due` (`delivered_at`,`next_attempt_at`,`id`)
) ENGINE=InnoDB AUTO_INCREMENT=372 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_payment_acknowledgments`
--

DROP TABLE IF EXISTS `booking_payment_acknowledgments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_payment_acknowledgments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `worker_id` int(11) NOT NULL,
  `customer_id` int(11) NOT NULL,
  `status` enum('not_received','pending_customer','confirmed','disputed') NOT NULL DEFAULT 'pending_customer',
  `reported_amount` decimal(10,2) DEFAULT NULL,
  `confirmed_amount` decimal(10,2) DEFAULT NULL,
  `customer_reported_amount` decimal(10,2) DEFAULT NULL,
  `worker_note` varchar(500) DEFAULT NULL,
  `version` int(10) unsigned NOT NULL DEFAULT 1,
  `worker_submitted_at` datetime(3) NOT NULL,
  `customer_responded_at` datetime(3) DEFAULT NULL,
  `customer_reported_at` datetime(3) DEFAULT NULL,
  `customer_payment_note` varchar(500) DEFAULT NULL,
  `complaint_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payment_ack_booking` (`booking_id`),
  KEY `idx_payment_ack_worker_status` (`worker_id`,`status`,`customer_responded_at`),
  KEY `idx_payment_ack_customer_status` (`customer_id`,`status`),
  KEY `idx_payment_ack_complaint` (`complaint_id`),
  CONSTRAINT `fk_payment_ack_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_payment_ack_complaint` FOREIGN KEY (`complaint_id`) REFERENCES `complaints` (`id`),
  CONSTRAINT `fk_payment_ack_customer` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_payment_ack_worker` FOREIGN KEY (`worker_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=27 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_payment_events`
--

DROP TABLE IF EXISTS `booking_payment_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_payment_events` (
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
  KEY `fk_payment_events_actor` (`actor_id`),
  CONSTRAINT `fk_payment_events_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_payment_events_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_payment_events_payment` FOREIGN KEY (`payment_id`) REFERENCES `booking_payment_acknowledgments` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=43 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_policy_acknowledgments`
--

DROP TABLE IF EXISTS `booking_policy_acknowledgments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_policy_acknowledgments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `actor_role` enum('customer','worker') NOT NULL,
  `booking_id` int(11) NOT NULL,
  `policy_version` varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `text_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `accepted_at` datetime(3) NOT NULL,
  `customer_booking_id` int(11) GENERATED ALWAYS AS (case when `actor_role` = 'customer' then `booking_id` else NULL end) STORED,
  `worker_user_id` int(11) GENERATED ALWAYS AS (case when `actor_role` = 'worker' then `user_id` else NULL end) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_customer_booking_agreement` (`customer_booking_id`),
  UNIQUE KEY `uq_worker_policy_agreement` (`worker_user_id`,`policy_version`),
  KEY `fk_ack_booking` (`booking_id`),
  KEY `fk_ack_user` (`user_id`),
  KEY `fk_ack_policy` (`policy_version`),
  CONSTRAINT `fk_ack_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_ack_policy` FOREIGN KEY (`policy_version`) REFERENCES `booking_cancellation_policies` (`version`),
  CONSTRAINT `fk_ack_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=100 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_quotation_items`
--

DROP TABLE IF EXISTS `booking_quotation_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_quotation_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `quotation_id` bigint(20) unsigned NOT NULL,
  `booking_id` int(11) NOT NULL,
  `service_id` int(11) NOT NULL,
  `item_type` enum('labor','material') NOT NULL CHECK (`item_type` in ('labor','material')),
  `description` varchar(200) NOT NULL CHECK (char_length(trim(`description`)) > 0),
  `quantity` decimal(10,3) NOT NULL DEFAULT 1.000 CHECK (`quantity` > 0),
  `unit_amount` decimal(12,2) NOT NULL CHECK (`unit_amount` >= 0),
  `line_amount` decimal(22,2) GENERATED ALWAYS AS (round(`quantity` * `unit_amount`,2)) STORED,
  `labor_service` int(11) GENERATED ALWAYS AS (case when `item_type` = 'labor' then `service_id` else NULL end) STORED,
  `unit_label` varchar(80) DEFAULT NULL,
  `supplied_by` enum('worker','customer') NOT NULL DEFAULT 'worker',
  `pricing_method` enum('unit_based','fixed') DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_3a_item_identity` (`quotation_id`,`service_id`,`item_type`,`description`),
  UNIQUE KEY `uq_3a_labor_service` (`quotation_id`,`labor_service`),
  KEY `fk_3a_item_quote` (`quotation_id`,`booking_id`),
  KEY `fk_3a_item_requested` (`booking_id`,`service_id`),
  CONSTRAINT `fk_3a_item_quote` FOREIGN KEY (`quotation_id`, `booking_id`) REFERENCES `booking_quotations` (`id`, `booking_id`),
  CONSTRAINT `fk_3a_item_requested` FOREIGN KEY (`booking_id`, `service_id`) REFERENCES `booking_requested_services` (`booking_id`, `service_id`),
  CONSTRAINT `ck_3b_material_supply` CHECK (`supplied_by` in ('worker','customer') and (`supplied_by` = 'worker' or `item_type` = 'material' and `unit_amount` = 0)),
  CONSTRAINT `ck_3b_material_unit` CHECK (`unit_label` is null or char_length(trim(`unit_label`)) > 0)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER trg_3a_item_insert BEFORE INSERT ON booking_quotation_items FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20);  SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=NEW.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF; END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER trg_3a_item_update BEFORE UPDATE ON booking_quotation_items FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20);  SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=LEAST(OLD.quotation_id,NEW.quotation_id) FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF; SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=GREATEST(OLD.quotation_id,NEW.quotation_id) FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF; END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER trg_3a_item_delete BEFORE DELETE ON booking_quotation_items FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20);  SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation items are immutable.'; END IF; END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `booking_quotation_services`
--

DROP TABLE IF EXISTS `booking_quotation_services`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_quotation_services` (
  `quotation_id` bigint(20) unsigned NOT NULL,
  `booking_id` int(11) NOT NULL,
  `service_id` int(11) NOT NULL,
  `service_name_snapshot` varchar(150) NOT NULL,
  `quantity` decimal(10,3) NOT NULL DEFAULT 1.000 CHECK (`quantity` > 0),
  `quantity_unit` varchar(80) NOT NULL,
  `requested_quantity` decimal(10,3) DEFAULT NULL,
  `included_work_snapshot` text DEFAULT NULL,
  `scope_limitations_snapshot` text DEFAULT NULL,
  `scope_note` text DEFAULT NULL,
  PRIMARY KEY (`quotation_id`,`service_id`),
  KEY `idx_3d_qsvc_booking` (`booking_id`,`service_id`),
  KEY `fk_3d_qsvc_quote` (`quotation_id`,`booking_id`),
  KEY `fk_3d_qsvc_catalog` (`service_id`),
  CONSTRAINT `fk_3d_qsvc_catalog` FOREIGN KEY (`service_id`) REFERENCES `service_catalog` (`id`),
  CONSTRAINT `fk_3d_qsvc_quote` FOREIGN KEY (`quotation_id`, `booking_id`) REFERENCES `booking_quotations` (`id`, `booking_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER trg_3d_qsvc_insert BEFORE INSERT ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=NEW.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots are immutable.'; END IF; END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER trg_3d_qsvc_update BEFORE UPDATE ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=LEAST(OLD.quotation_id,NEW.quotation_id) FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots are immutable.'; END IF; SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=GREATEST(OLD.quotation_id,NEW.quotation_id) FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots are immutable.'; END IF; IF NOT(NEW.quotation_id<=>OLD.quotation_id) OR NOT(NEW.booking_id<=>OLD.booking_id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Quotation service snapshots cannot move across quotations.'; END IF; END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER trg_3d_qsvc_delete BEFORE DELETE ON booking_quotation_services FOR EACH ROW BEGIN DECLARE quote_state VARCHAR(20); SET quote_state=NULL; SELECT status INTO quote_state FROM booking_quotations WHERE id=OLD.quotation_id FOR UPDATE; IF quote_state<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation service snapshots cannot be deleted.'; END IF; END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `booking_quotations`
--

DROP TABLE IF EXISTS `booking_quotations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_quotations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `customer_id` int(11) NOT NULL,
  `worker_id` int(11) NOT NULL,
  `booking_model` enum('legacy_hourly','specific_quote') NOT NULL DEFAULT 'specific_quote' CHECK (`booking_model` = 'specific_quote'),
  `supersedes_quotation_id` bigint(20) unsigned DEFAULT NULL,
  `version` int(10) unsigned NOT NULL CHECK (`version` > 0),
  `status` enum('draft','offered','accepted','rejected','withdrawn','expired','superseded') NOT NULL DEFAULT 'draft' CHECK (`status` in ('draft','offered','accepted','rejected','withdrawn','expired','superseded')),
  `total_amount` decimal(18,2) NOT NULL CHECK (`total_amount` >= 0),
  `currency` char(3) NOT NULL DEFAULT 'PHP' CHECK (`currency` = 'PHP'),
  `estimated_duration_minutes` int(10) unsigned NOT NULL CHECK (`estimated_duration_minutes` > 0),
  `proposed_scheduled_at` datetime NOT NULL,
  `proposed_address` text DEFAULT NULL,
  `proposed_barangay` varchar(100) DEFAULT NULL,
  `proposed_street` varchar(500) DEFAULT NULL,
  `proposed_house_or_landmark` varchar(250) DEFAULT NULL,
  `proposed_lat` decimal(10,8) DEFAULT NULL,
  `proposed_lng` decimal(11,8) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime NOT NULL,
  `decided_at` datetime DEFAULT NULL,
  `accepted_at` datetime DEFAULT NULL,
  `accepted_by` int(11) DEFAULT NULL,
  `decision_reason` text DEFAULT NULL,
  `revision_note` text DEFAULT NULL,
  `current_accepted_booking` int(11) GENERATED ALWAYS AS (case when `status` = 'accepted' then `booking_id` else NULL end) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_3a_quote_version` (`booking_id`,`version`),
  UNIQUE KEY `uq_3a_quote_booking` (`id`,`booking_id`),
  UNIQUE KEY `uq_3a_one_accepted` (`current_accepted_booking`),
  KEY `idx_3a_quote_expiry` (`status`,`expires_at`),
  KEY `fk_3a_quote_owner` (`booking_id`,`customer_id`,`worker_id`,`booking_model`),
  KEY `fk_3d_supersedes_quote` (`supersedes_quotation_id`),
  CONSTRAINT `fk_3a_quote_owner` FOREIGN KEY (`booking_id`, `customer_id`, `worker_id`, `booking_model`) REFERENCES `bookings` (`id`, `customer_id`, `worker_id`, `booking_model`),
  CONSTRAINT `fk_3d_supersedes_quote` FOREIGN KEY (`supersedes_quotation_id`) REFERENCES `booking_quotations` (`id`),
  CONSTRAINT `ck_3a_quote_accept` CHECK (`accepted_at` is null and `accepted_by` is null and `status` <> 'accepted' or `accepted_at` is not null and `accepted_by` is not null and `accepted_by` = `customer_id` and `accepted_at` >= `created_at` and `accepted_at` < `expires_at` and `status` in ('accepted','superseded')),
  CONSTRAINT `ck_3d_proposed_coords` CHECK (`proposed_lat` is null and `proposed_lng` is null or `proposed_lat` is not null and `proposed_lng` is not null and `proposed_address` is not null),
  CONSTRAINT `ck_3a_quote_window` CHECK (`expires_at` > `created_at` and `expires_at` <= `created_at` + interval 24 hour and (`expires_at` <= `proposed_scheduled_at` or `supersedes_quotation_id` is not null))
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER trg_3a_quote_insert BEFORE INSERT ON booking_quotations FOR EACH ROW
BEGIN
 IF NEW.status<>'draft' OR NEW.accepted_at IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Create a draft before publishing a quotation.'; END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER trg_3a_quote_update BEFORE UPDATE ON booking_quotations FOR EACH ROW
BEGIN
 IF OLD.status<>'draft' AND (NOT(NEW.id<=>OLD.id) OR NOT(NEW.booking_id<=>OLD.booking_id) OR NOT(NEW.customer_id<=>OLD.customer_id)
  OR NOT(NEW.worker_id<=>OLD.worker_id) OR NOT(NEW.booking_model<=>OLD.booking_model) OR NOT(NEW.version<=>OLD.version)
  OR NOT(NEW.total_amount<=>OLD.total_amount) OR NOT(NEW.currency<=>OLD.currency) OR NOT(NEW.estimated_duration_minutes<=>OLD.estimated_duration_minutes)
  OR NOT(NEW.proposed_scheduled_at<=>OLD.proposed_scheduled_at) OR NOT(NEW.created_at<=>OLD.created_at) OR NOT(NEW.expires_at<=>OLD.expires_at)
  OR NEW.status='draft') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation payload is immutable; create a new version.'; END IF;
 IF OLD.accepted_at IS NOT NULL AND (NOT(NEW.accepted_at<=>OLD.accepted_at) OR NOT(NEW.accepted_by<=>OLD.accepted_by) OR NEW.status NOT IN ('accepted','superseded'))
 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Historical quotation acceptance must be preserved.'; END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER trg_3d_quote_rev_update BEFORE UPDATE ON booking_quotations FOR EACH ROW
BEGIN
 IF OLD.status<>'draft' AND (NOT(NEW.supersedes_quotation_id<=>OLD.supersedes_quotation_id)
  OR NOT(NEW.proposed_address<=>OLD.proposed_address) OR NOT(NEW.proposed_barangay<=>OLD.proposed_barangay)
  OR NOT(NEW.proposed_street<=>OLD.proposed_street) OR NOT(NEW.proposed_house_or_landmark<=>OLD.proposed_house_or_landmark)
  OR NOT(NEW.proposed_lat<=>OLD.proposed_lat) OR NOT(NEW.proposed_lng<=>OLD.proposed_lng)
  OR NOT(NEW.revision_note<=>OLD.revision_note)) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation revision payload is immutable; create a new version.';
 END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER trg_3a_quote_delete BEFORE DELETE ON booking_quotations FOR EACH ROW
BEGIN
 IF OLD.status<>'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published quotation history cannot be deleted.'; END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `booking_requested_services`
--

DROP TABLE IF EXISTS `booking_requested_services`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_requested_services` (
  `booking_id` int(11) NOT NULL,
  `booking_model` enum('legacy_hourly','specific_quote') NOT NULL DEFAULT 'specific_quote' CHECK (`booking_model` = 'specific_quote'),
  `service_id` int(11) NOT NULL,
  `service_name_snapshot` varchar(150) NOT NULL,
  `quantity` decimal(10,3) NOT NULL DEFAULT 1.000 CHECK (`quantity` > 0),
  `quantity_unit` varchar(80) NOT NULL,
  `progress_status` enum('requested','staged','in_progress','completed','not_completed','cancelled') NOT NULL DEFAULT 'requested',
  `progress_notes` text DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `completion_actual_quantity` decimal(10,3) DEFAULT NULL,
  `completion_completed_scope` text DEFAULT NULL,
  `completion_incomplete_scope` text DEFAULT NULL,
  `completion_fixed_labor_adjustment` decimal(12,2) DEFAULT NULL,
  PRIMARY KEY (`booking_id`,`service_id`),
  KEY `fk_3a_requested_booking` (`booking_id`,`booking_model`),
  KEY `fk_3a_requested_catalog` (`service_id`),
  CONSTRAINT `fk_3a_requested_booking` FOREIGN KEY (`booking_id`, `booking_model`) REFERENCES `bookings` (`id`, `booking_model`),
  CONSTRAINT `fk_3a_requested_catalog` FOREIGN KEY (`service_id`) REFERENCES `service_catalog` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_scheduling_preferences`
--

DROP TABLE IF EXISTS `booking_scheduling_preferences`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_scheduling_preferences` (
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
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_settlements`
--

DROP TABLE IF EXISTS `booking_settlements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_settlements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `accepted_quotation_id` bigint(20) unsigned NOT NULL,
  `agreed_quote_total` decimal(12,2) NOT NULL,
  `proposed_settlement_amount` decimal(12,2) NOT NULL,
  `approved_settlement_amount` decimal(12,2) DEFAULT NULL,
  `settlement_type` enum('full','partial','disputed_adjustment','withdrawal_adjustment') NOT NULL,
  `status` enum('proposed','approved','rejected','disputed','admin_resolved') NOT NULL DEFAULT 'proposed',
  `proposed_by_id` int(11) NOT NULL,
  `proposed_by_role` enum('customer','worker','admin') NOT NULL,
  `adjustment_notes` text NOT NULL,
  `itemized_breakdown_json` longtext NOT NULL,
  `customer_decided_by` int(11) DEFAULT NULL,
  `customer_decided_at` datetime DEFAULT NULL,
  `worker_decided_by` int(11) DEFAULT NULL,
  `worker_decided_at` datetime DEFAULT NULL,
  `dispute_reason` text DEFAULT NULL,
  `disputed_at` datetime DEFAULT NULL,
  `admin_id` int(11) DEFAULT NULL,
  `admin_notes` text DEFAULT NULL,
  `admin_resolved_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_5b_settlement_booking` (`booking_id`,`status`),
  KEY `fk_5b_set_quote` (`accepted_quotation_id`,`booking_id`),
  KEY `fk_5b_set_proposer` (`proposed_by_id`),
  CONSTRAINT `fk_5b_set_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_5b_set_proposer` FOREIGN KEY (`proposed_by_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_5b_set_quote` FOREIGN KEY (`accepted_quotation_id`, `booking_id`) REFERENCES `booking_quotations` (`id`, `booking_id`),
  CONSTRAINT `ck_5b_settlement` CHECK (`agreed_quote_total` >= 0 and `proposed_settlement_amount` >= 0 and (`approved_settlement_amount` is null or `approved_settlement_amount` >= 0) and char_length(trim(`adjustment_notes`)) >= 5 and (`status` <> 'approved' or `approved_settlement_amount` is not null and `approved_settlement_amount` = `proposed_settlement_amount`) and (`status` <> 'disputed' or `disputed_at` is not null and `dispute_reason` is not null and char_length(trim(`dispute_reason`)) >= 10) and (`status` <> 'admin_resolved' or `admin_id` is not null and `admin_resolved_at` is not null and `approved_settlement_amount` is not null))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_status_history`
--

DROP TABLE IF EXISTS `booking_status_history`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_status_history` (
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
) ENGINE=InnoDB AUTO_INCREMENT=334 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_travel_authorizations`
--

DROP TABLE IF EXISTS `booking_travel_authorizations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `booking_travel_authorizations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` int(11) NOT NULL,
  `quotation_id` bigint(20) unsigned NOT NULL,
  `worker_id` int(11) NOT NULL,
  `customer_id` int(11) NOT NULL,
  `status` enum('requested','confirmed','departed','invalidated','withdrawn') NOT NULL DEFAULT 'requested',
  `estimated_travel_minutes` smallint(5) unsigned NOT NULL,
  `request_key` char(32) NOT NULL,
  `request_fingerprint` char(64) NOT NULL,
  `schedule_snapshot` datetime NOT NULL,
  `address_snapshot` text NOT NULL,
  `lat_snapshot` decimal(10,8) DEFAULT NULL,
  `lng_snapshot` decimal(11,8) DEFAULT NULL,
  `recipient_readiness_confirmed` tinyint(1) NOT NULL DEFAULT 0,
  `requested_at` datetime NOT NULL,
  `confirmed_at` datetime DEFAULT NULL,
  `confirmed_by` int(11) DEFAULT NULL,
  `departed_at` datetime DEFAULT NULL,
  `departed_at_ms` bigint(20) DEFAULT NULL,
  `invalidated_at` datetime DEFAULT NULL,
  `invalidated_by` int(11) DEFAULT NULL,
  `invalidation_reason` varchar(255) DEFAULT NULL,
  `withdrawn_at` datetime DEFAULT NULL,
  `withdrawn_by` int(11) DEFAULT NULL,
  `withdrawal_reason` varchar(500) DEFAULT NULL,
  `active_booking_id` int(11) GENERATED ALWAYS AS (case when `status` in ('requested','confirmed') then `booking_id` else NULL end) STORED,
  `reported_expected_arrival_at` datetime DEFAULT NULL,
  `eta_updated_at` datetime DEFAULT NULL,
  `delay_notified_at` datetime DEFAULT NULL,
  `worker_arrival_confirmed_at` datetime DEFAULT NULL,
  `worker_arrival_method` enum('gps','manual') DEFAULT NULL,
  `worker_arrival_reason` varchar(1000) DEFAULT NULL,
  `worker_gps_failure` varchar(2000) DEFAULT NULL,
  `worker_fix_lat` decimal(10,8) DEFAULT NULL,
  `worker_fix_lng` decimal(11,8) DEFAULT NULL,
  `worker_fix_accuracy_m` decimal(8,2) DEFAULT NULL,
  `worker_fix_distance_m` decimal(10,2) DEFAULT NULL,
  `worker_fix_timestamp_ms` bigint(20) DEFAULT NULL,
  `customer_arrival_confirmed_at` datetime DEFAULT NULL,
  `arrival_verified_at` datetime DEFAULT NULL,
  `customer_safety_acknowledged_at` datetime DEFAULT NULL,
  `customer_safety_recipient_checked` tinyint(1) NOT NULL DEFAULT 0,
  `worker_safety_acknowledged_at` datetime DEFAULT NULL,
  `safety_verified_at` datetime DEFAULT NULL,
  `work_started_at` datetime DEFAULT NULL,
  `completion_status` enum('none','submitted','confirmed','disputed') NOT NULL DEFAULT 'none',
  `worker_completion_submitted_at` datetime DEFAULT NULL,
  `worker_completion_notes` text DEFAULT NULL,
  `worker_completion_evidence` varchar(255) DEFAULT NULL,
  `customer_completion_confirmed_at` datetime DEFAULT NULL,
  `customer_completion_recipient_checked` tinyint(1) NOT NULL DEFAULT 0,
  `customer_completion_disputed_at` datetime DEFAULT NULL,
  `customer_completion_dispute_reason` text DEFAULT NULL,
  `completion_verified_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_4a_travel_req_key` (`booking_id`,`request_key`),
  UNIQUE KEY `uq_4a_active_booking` (`active_booking_id`),
  KEY `idx_4a_travel_booking_status` (`booking_id`,`status`,`id`),
  KEY `fk_4a_travel_quote` (`quotation_id`,`booking_id`),
  KEY `fk_4a_travel_worker` (`worker_id`),
  KEY `fk_4a_travel_customer` (`customer_id`),
  CONSTRAINT `fk_4a_travel_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`),
  CONSTRAINT `fk_4a_travel_customer` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_4a_travel_quote` FOREIGN KEY (`quotation_id`, `booking_id`) REFERENCES `booking_quotations` (`id`, `booking_id`),
  CONSTRAINT `fk_4a_travel_worker` FOREIGN KEY (`worker_id`) REFERENCES `users` (`id`),
  CONSTRAINT `ck_4a_eta` CHECK (`estimated_travel_minutes` between 1 and 240 and `recipient_readiness_confirmed` in (0,1)),
  CONSTRAINT `ck_4a_confirmation_pair` CHECK (`confirmed_at` is null and `confirmed_by` is null or `confirmed_at` is not null and `confirmed_by` = `customer_id`),
  CONSTRAINT `ck_4a_auth_state` CHECK (`status` = 'requested' and `confirmed_at` is null and `departed_at` is null and `departed_at_ms` is null and `invalidated_at` is null and `withdrawn_at` is null or `status` = 'confirmed' and `confirmed_at` is not null and `departed_at` is null and `departed_at_ms` is null and `invalidated_at` is null and `withdrawn_at` is null or `status` = 'departed' and `confirmed_at` is not null and `departed_at` is not null and `departed_at_ms` > 0 and `departed_at` >= `confirmed_at` and `invalidated_at` is null and `withdrawn_at` is null or `status` = 'invalidated' and `invalidated_at` is not null and `departed_at` is null and `departed_at_ms` is null and `withdrawn_at` is null or `status` = 'withdrawn' and `withdrawn_at` is not null and `withdrawn_by` is not null and `invalidated_at` is null and (`departed_at` is null and `departed_at_ms` is null or `departed_at` is not null and `departed_at_ms` > 0 and `confirmed_at` is not null and `withdrawn_at` >= `departed_at`)),
  CONSTRAINT `ck_4a_delay_report` CHECK (`reported_expected_arrival_at` is null and `eta_updated_at` is null and `delay_notified_at` is null or `reported_expected_arrival_at` is not null and `eta_updated_at` is not null and `departed_at` is not null and `reported_expected_arrival_at` >= `eta_updated_at` and (`delay_notified_at` is null or `delay_notified_at` >= `departed_at`)),
  CONSTRAINT `ck_4b_worker_arrival` CHECK (`worker_arrival_confirmed_at` is null and `worker_arrival_method` is null and `worker_arrival_reason` is null and `worker_gps_failure` is null and `worker_fix_lat` is null and `worker_fix_lng` is null and `worker_fix_accuracy_m` is null and `worker_fix_distance_m` is null and `worker_fix_timestamp_ms` is null or `worker_arrival_confirmed_at` is not null and `departed_at` is not null and `worker_arrival_confirmed_at` >= `departed_at` and `worker_arrival_method` is not null and (`worker_arrival_method` = 'gps' and `worker_arrival_reason` is null and `worker_gps_failure` is null and `worker_fix_lat` is not null and `worker_fix_lng` is not null and `worker_fix_lat` between -90 and 90 and `worker_fix_lng` between -180 and 180 and `worker_fix_accuracy_m` is not null and `worker_fix_accuracy_m` > 0 and `worker_fix_distance_m` is not null and `worker_fix_distance_m` >= 0 and `worker_fix_timestamp_ms` is not null and `worker_fix_timestamp_ms` >= `departed_at_ms` or `worker_arrival_method` = 'manual' and `worker_arrival_reason` is not null and `worker_gps_failure` is not null and char_length(trim(`worker_arrival_reason`)) >= 10 and char_length(trim(`worker_gps_failure`)) >= 5 and `worker_fix_lat` is null and `worker_fix_lng` is null and `worker_fix_accuracy_m` is null and `worker_fix_distance_m` is null and `worker_fix_timestamp_ms` is null)),
  CONSTRAINT `ck_4b_mutual_arrival` CHECK ((`customer_arrival_confirmed_at` is null or `departed_at` is not null and `customer_arrival_confirmed_at` >= `departed_at`) and (`arrival_verified_at` is null or `worker_arrival_confirmed_at` is not null and `customer_arrival_confirmed_at` is not null and `arrival_verified_at` >= `worker_arrival_confirmed_at` and `arrival_verified_at` >= `customer_arrival_confirmed_at`)),
  CONSTRAINT `ck_4c_mutual_safety` CHECK (`customer_safety_recipient_checked` in (0,1) and (`customer_safety_acknowledged_at` is null or `arrival_verified_at` is not null and `customer_safety_acknowledged_at` >= `arrival_verified_at`) and (`worker_safety_acknowledged_at` is null or `arrival_verified_at` is not null and `worker_safety_acknowledged_at` >= `arrival_verified_at`) and (`safety_verified_at` is null or `customer_safety_acknowledged_at` is not null and `worker_safety_acknowledged_at` is not null and `safety_verified_at` >= `customer_safety_acknowledged_at` and `safety_verified_at` >= `worker_safety_acknowledged_at`) and (`work_started_at` is null or `safety_verified_at` is not null and `work_started_at` >= `safety_verified_at`)),
  CONSTRAINT `ck_4d_mutual_completion` CHECK (`customer_completion_recipient_checked` in (0,1) and (`completion_status` = 'none' and `worker_completion_submitted_at` is null and `worker_completion_notes` is null and `worker_completion_evidence` is null and `customer_completion_confirmed_at` is null and `customer_completion_disputed_at` is null and `customer_completion_dispute_reason` is null and `completion_verified_at` is null or `completion_status` = 'submitted' and `work_started_at` is not null and `worker_completion_submitted_at` is not null and `worker_completion_submitted_at` >= `work_started_at` and `customer_completion_confirmed_at` is null and `customer_completion_disputed_at` is null and `completion_verified_at` is null or `completion_status` = 'confirmed' and `work_started_at` is not null and `worker_completion_submitted_at` is not null and `customer_completion_confirmed_at` is not null and `completion_verified_at` is not null and `customer_completion_confirmed_at` >= `worker_completion_submitted_at` and `completion_verified_at` >= `customer_completion_confirmed_at` and `customer_completion_disputed_at` is null or `completion_status` = 'disputed' and `work_started_at` is not null and `worker_completion_submitted_at` is not null and `customer_completion_disputed_at` is not null and `customer_completion_disputed_at` >= `worker_completion_submitted_at` and `customer_completion_dispute_reason` is not null and char_length(trim(`customer_completion_dispute_reason`)) >= 10 and `customer_completion_confirmed_at` is null and `completion_verified_at` is null))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bookings`
--

DROP TABLE IF EXISTS `bookings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `bookings` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `customer_id` int(11) NOT NULL,
  `worker_id` int(11) NOT NULL,
  `category_id` int(11) DEFAULT NULL,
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
  `status` enum('pending','accepted','arrived','in_progress','completed','cancelled','reschedule_requested','declined','overdue','ended_early','unavailable_conflict','quotation_pending','expired') NOT NULL DEFAULT 'pending',
  `cancelled_by` enum('customer','worker','admin','system') DEFAULT NULL,
  `is_advance_booking` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = booking was submitted while worker was offline (advance booking)',
  `started_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `proof_image` varchar(255) DEFAULT NULL,
  `job_photo` varchar(255) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `total_price` decimal(10,2) DEFAULT NULL,
  `duration_hours` decimal(4,2) DEFAULT NULL,
  `requires_admin_review` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `hourly_rate_snapshot` decimal(10,2) DEFAULT NULL,
  `minimum_billable_hours_snapshot` decimal(3,1) DEFAULT NULL,
  `estimated_duration_hours` tinyint(3) unsigned DEFAULT NULL,
  `estimated_labor_cost` decimal(10,2) DEFAULT NULL,
  `pricing_method` varchar(16) DEFAULT NULL,
  `actual_duration_hours` decimal(12,6) DEFAULT NULL,
  `request_key` char(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `request_fingerprint` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `cancellation_policy_version` varchar(40) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `proposed_policy_agreed_at` datetime(3) DEFAULT NULL,
  `booking_model` enum('legacy_hourly','specific_quote') NOT NULL DEFAULT 'legacy_hourly',
  `accepted_quotation_id` bigint(20) unsigned DEFAULT NULL,
  `reservation_confirmed_at` datetime DEFAULT NULL,
  `travel_buffer_minutes` int(10) unsigned DEFAULT NULL COMMENT 'NULL means not agreed; no permanent default buffer',
  `service_barangay` varchar(100) DEFAULT NULL,
  `service_street` varchar(500) DEFAULT NULL,
  `service_house_or_landmark` varchar(250) DEFAULT NULL,
  `recipient_name` varchar(150) DEFAULT NULL,
  `recipient_phone` varchar(30) DEFAULT NULL,
  `recipient_consent_at` datetime DEFAULT NULL COMMENT 'Customer attests adult recipient consent and permission',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_3a_booking_owner` (`id`,`customer_id`,`worker_id`,`booking_model`),
  UNIQUE KEY `uq_3a_booking_model` (`id`,`booking_model`),
  UNIQUE KEY `uq_booking_customer_request` (`customer_id`,`request_key`),
  KEY `customer_id` (`customer_id`),
  KEY `worker_id` (`worker_id`),
  KEY `category_id` (`category_id`),
  KEY `idx_booking_worker_status_schedule` (`worker_id`,`status`,`scheduled_at`),
  KEY `fk_booking_cancellation_policy` (`cancellation_policy_version`),
  KEY `fk_3a_accepted_quote` (`accepted_quotation_id`,`id`),
  CONSTRAINT `bookings_ibfk_1` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`),
  CONSTRAINT `bookings_ibfk_2` FOREIGN KEY (`worker_id`) REFERENCES `users` (`id`),
  CONSTRAINT `bookings_ibfk_3` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`),
  CONSTRAINT `fk_3a_accepted_quote` FOREIGN KEY (`accepted_quotation_id`, `id`) REFERENCES `booking_quotations` (`id`, `booking_id`),
  CONSTRAINT `fk_booking_cancellation_policy` FOREIGN KEY (`cancellation_policy_version`) REFERENCES `booking_cancellation_policies` (`version`),
  CONSTRAINT `ck_3a_model` CHECK (`booking_model` in ('legacy_hourly','specific_quote') and (`booking_model` = 'legacy_hourly' and `category_id` is not null and `accepted_quotation_id` is null and `reservation_confirmed_at` is null and `status` <> 'quotation_pending' or `booking_model` = 'specific_quote' and `category_id` is null and `hourly_rate_snapshot` is null and `minimum_billable_hours_snapshot` is null and `pricing_method` is null and `estimated_labor_cost` is null and `estimated_duration_hours` is null and `duration_hours` is null and `total_price` is null)),
  CONSTRAINT `ck_3a_reservation` CHECK (`reservation_confirmed_at` is null or `accepted_quotation_id` is not null and `status` <> 'quotation_pending'),
  CONSTRAINT `ck_3a_recipient` CHECK (`recipient_name` is null and `recipient_phone` is null and `recipient_consent_at` is null or coalesce(char_length(trim(`recipient_name`)),0) > 0 and coalesce(char_length(trim(`recipient_phone`)),0) > 0 and `recipient_consent_at` is not null)
) ENGINE=InnoDB AUTO_INCREMENT=119 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `categories`
--

DROP TABLE IF EXISTS `categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `categories` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `icon` varchar(10) DEFAULT '?',
  `eligibility_tier` enum('general','credential_restricted','unclassified') NOT NULL DEFAULT 'unclassified',
  `required_credential_type` varchar(100) DEFAULT NULL,
  `permitted_scope` text DEFAULT NULL,
  `excluded_scope` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `suggested_min_rate` decimal(10,2) DEFAULT 0.00,
  `suggested_max_rate` decimal(10,2) DEFAULT 0.00,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `complaints`
--

DROP TABLE IF EXISTS `complaints`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `complaints` (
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
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `customer_declarations`
--

DROP TABLE IF EXISTS `customer_declarations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `customer_declarations` (
  `user_id` int(11) NOT NULL,
  `policy_version` varchar(40) NOT NULL,
  `declared_at` datetime NOT NULL,
  PRIMARY KEY (`user_id`),
  CONSTRAINT `fk_customer_declaration_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `email_verifications`
--

DROP TABLE IF EXISTS `email_verifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `email_verifications` (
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
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `login_attempts`
--

DROP TABLE IF EXISTS `login_attempts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(150) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `success` tinyint(1) NOT NULL DEFAULT 0,
  `attempted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_email_time` (`email`,`attempted_at`)
) ENGINE=InnoDB AUTO_INCREMENT=394 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `messages`
--

DROP TABLE IF EXISTS `messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `messages` (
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
  KEY `idx_messages_unread` (`receiver_id`,`read_at`,`booking_id`),
  CONSTRAINT `messages_ibfk_1` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `messages_ibfk_2` FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `messages_ibfk_3` FOREIGN KEY (`receiver_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=18 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `notifications`
--

DROP TABLE IF EXISTS `notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `notifications` (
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
) ENGINE=InnoDB AUTO_INCREMENT=2986 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `password_resets`
--

DROP TABLE IF EXISTS `password_resets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `password_resets` (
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
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `portfolio_images`
--

DROP TABLE IF EXISTS `portfolio_images`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `portfolio_images` (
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
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `review_reports`
--

DROP TABLE IF EXISTS `review_reports`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `review_reports` (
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
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `reviews`
--

DROP TABLE IF EXISTS `reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `reviews` (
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
  CONSTRAINT `ck_5c_review_pub` CHECK (`is_published` = 0 and `published_at` is null or `is_published` = 1)
) ENGINE=InnoDB AUTO_INCREMENT=21 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `schema_migrations`
--

DROP TABLE IF EXISTS `schema_migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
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
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `service_catalog`
--

DROP TABLE IF EXISTS `service_catalog`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `service_catalog` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `service_code` varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `category_id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL,
  `description` text NOT NULL,
  `scope_limitations` text NOT NULL,
  `qualification_class` enum('practical_experience','technical_competency','professional_authorization') NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `available_for_new_bookings` tinyint(1) NOT NULL DEFAULT 0 CHECK (`available_for_new_bookings` in (0,1)),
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
  `reference_researched_at` date DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_service_code` (`service_code`),
  UNIQUE KEY `uq_service_category_name_bookable` (`category_id`,`name`,`available_for_new_bookings`),
  KEY `fk_catalog_legal_reviewer` (`authorization_validated_by`),
  CONSTRAINT `fk_catalog_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`),
  CONSTRAINT `fk_catalog_legal_reviewer` FOREIGN KEY (`authorization_validated_by`) REFERENCES `users` (`id`),
  CONSTRAINT `ck_catalog_active` CHECK (`is_active` in (0,1)),
  CONSTRAINT `ck_catalog_reference` CHECK (`reference_status` = 'pending_reference' and `reference_price_lower` is null and `reference_price_upper` is null and `reference_validated_at` is null or `reference_status` in ('preliminary_unvalidated','validated') and `reference_price_lower` is not null and `reference_price_upper` is not null and `reference_price_lower` > 0 and `reference_price_upper` >= `reference_price_lower` and coalesce(char_length(trim(`reference_price_unit`)),0) > 0 and coalesce(char_length(trim(`reference_source`)),0) > 0 and (`reference_status` = 'preliminary_unvalidated' and `reference_validated_at` is null or `reference_status` = 'validated' and `reference_validated_at` is not null and coalesce(char_length(trim(`reference_validation_notes`)),0) > 0)),
  CONSTRAINT `ck_catalog_authorization` CHECK (`qualification_class` <> 'professional_authorization' and `authorization_validation_status` = 'not_required' or `qualification_class` = 'professional_authorization' and (`authorization_validation_status` = 'pending_external_validation' or `authorization_validation_status` = 'validated' and `authorization_validated_by` is not null and `authorization_validated_at` is not null and coalesce(char_length(trim(`authorization_validation_notes`)),0) > 0))
) ENGINE=InnoDB AUTO_INCREMENT=54 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `system_jobs`
--

DROP TABLE IF EXISTS `system_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `system_jobs` (
  `job_key` varchar(64) NOT NULL,
  `last_run_at` datetime DEFAULT NULL,
  `locked_until` datetime DEFAULT NULL,
  `lock_token` char(36) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`job_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `users` (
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
) ENGINE=InnoDB AUTO_INCREMENT=49 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `worker_certifications`
--

DROP TABLE IF EXISTS `worker_certifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `worker_certifications` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `worker_id` int(11) NOT NULL,
  `category_id` int(11) DEFAULT NULL,
  `credential_type` enum('prc_license','tesda_nc2','tesda_nc3','denr_emb_clearance','contractor_license','other_unclassified') DEFAULT NULL,
  `regulatory_scope` varchar(100) DEFAULT NULL,
  `cert_name` varchar(150) NOT NULL,
  `issuing_body` varchar(150) DEFAULT NULL,
  `certificate_number` varchar(100) DEFAULT NULL,
  `supervising_license_number` varchar(100) DEFAULT NULL,
  `supervision_status` enum('not_required','pending','verified','rejected') NOT NULL DEFAULT 'not_required',
  `accredited_entity_name` varchar(150) DEFAULT NULL,
  `environmental_clearance_status` enum('not_required','pending','verified','rejected') NOT NULL DEFAULT 'not_required',
  `issued_date` date DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
  `requires_expiry_date` tinyint(1) NOT NULL DEFAULT 1,
  `verified_registry_url` varchar(255) DEFAULT NULL,
  `file_path` varchar(255) NOT NULL,
  `status` enum('pending','approved','rejected','archived') NOT NULL DEFAULT 'pending',
  `admin_notes` text DEFAULT NULL,
  `rejection_reason` varchar(255) DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_certification_owner` (`id`,`worker_id`),
  KEY `worker_id` (`worker_id`),
  KEY `category_id` (`category_id`),
  KEY `reviewed_by` (`reviewed_by`),
  KEY `idx_cert_expiry` (`expiry_date`),
  KEY `idx_cert_type` (`credential_type`),
  KEY `idx_cert_regulatory_scope` (`regulatory_scope`),
  KEY `idx_cert_supervision` (`supervision_status`),
  CONSTRAINT `worker_certifications_ibfk_1` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `worker_certifications_ibfk_2` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL,
  CONSTRAINT `worker_certifications_ibfk_3` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `worker_identity_precheck_events`
--

DROP TABLE IF EXISTS `worker_identity_precheck_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `worker_identity_precheck_events` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `precheck_id` int(11) NOT NULL,
  `old_status` varchar(32) NOT NULL,
  `new_status` varchar(32) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_identity_precheck_events` (`precheck_id`,`id`),
  CONSTRAINT `fk_identity_precheck_event` FOREIGN KEY (`precheck_id`) REFERENCES `worker_identity_prechecks` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `worker_identity_prechecks`
--

DROP TABLE IF EXISTS `worker_identity_prechecks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `worker_identity_prechecks` (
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
  CONSTRAINT `chk_identity_quality_json` CHECK (`image_quality_results` is null or json_valid(`image_quality_results`)),
  CONSTRAINT `chk_identity_ocr_json` CHECK (`ocr_results` is null or json_valid(`ocr_results`))
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `worker_locations`
--

DROP TABLE IF EXISTS `worker_locations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `worker_locations` (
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
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `worker_profiles`
--

DROP TABLE IF EXISTS `worker_profiles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `worker_profiles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `id_document` varchar(255) DEFAULT NULL,
  `bio` text DEFAULT NULL,
  `availability_note` text DEFAULT NULL,
  `hourly_rate` decimal(10,2) DEFAULT 0.00,
  `experience_years` int(11) NOT NULL DEFAULT 0,
  `education_level` varchar(50) DEFAULT NULL,
  `education_institution` varchar(150) DEFAULT NULL,
  `resume_file_path` varchar(255) DEFAULT NULL,
  `work_history_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'Array of [{job_title, employer, period, description}]' CHECK (json_valid(`work_history_json`)),
  `references_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'Array of [{name, relation, phone}] - PRIVATE TO ADMIN' CHECK (json_valid(`references_json`)),
  `tools_declared_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'Aggregate tool checklist' CHECK (json_valid(`tools_declared_json`)),
  `safety_pledge_agreed_at` datetime DEFAULT NULL,
  `resume_completed_at` datetime DEFAULT NULL,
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
  `minimum_billable_hours` decimal(3,1) NOT NULL DEFAULT 1.0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_id` (`user_id`),
  CONSTRAINT `worker_profiles_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=26 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `worker_schedule`
--

DROP TABLE IF EXISTS `worker_schedule`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `worker_schedule` (
  `worker_id` int(11) NOT NULL,
  `weekday` tinyint(3) unsigned NOT NULL COMMENT '0=Sunday through 6=Saturday',
  `is_working` tinyint(1) NOT NULL DEFAULT 1,
  `start_time` time NOT NULL DEFAULT '08:00:00',
  `end_time` time NOT NULL DEFAULT '18:00:00',
  PRIMARY KEY (`worker_id`,`weekday`),
  CONSTRAINT `fk_worker_schedule_profile` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `worker_schedule_exceptions`
--

DROP TABLE IF EXISTS `worker_schedule_exceptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `worker_schedule_exceptions` (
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
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `worker_services`
--

DROP TABLE IF EXISTS `worker_services`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `worker_services` (
  `worker_id` int(11) NOT NULL,
  `category_id` int(11) NOT NULL,
  `status` enum('incomplete','pending_review','eligible','correction_needed','not_eligible','suspended') NOT NULL DEFAULT 'incomplete',
  `approved_cert_id` int(11) DEFAULT NULL,
  `declared_skills` text DEFAULT NULL,
  `declared_tools` text DEFAULT NULL,
  `safety_pledged_at` datetime DEFAULT NULL,
  `admin_notes` text DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `hourly_rate` decimal(10,2) NOT NULL,
  PRIMARY KEY (`worker_id`,`category_id`),
  KEY `category_id` (`category_id`),
  KEY `idx_ws_status` (`status`),
  KEY `fk_ws_cert` (`approved_cert_id`),
  KEY `fk_ws_reviewer` (`reviewed_by`),
  CONSTRAINT `fk_ws_cert` FOREIGN KEY (`approved_cert_id`) REFERENCES `worker_certifications` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ws_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `worker_services_ibfk_1` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `worker_services_ibfk_2` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `worker_specific_service_credentials`
--

DROP TABLE IF EXISTS `worker_specific_service_credentials`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `worker_specific_service_credentials` (
  `worker_id` int(11) NOT NULL,
  `service_id` int(11) NOT NULL,
  `certification_id` int(11) NOT NULL,
  `evidence_role` enum('practical_experience','technical_competency','professional_authorization') NOT NULL,
  `review_status` enum('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `review_notes` text DEFAULT NULL COMMENT 'Service relevance and applicable evidence basis; no automatic credential conversion',
  `credential_fingerprint` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY (`worker_id`,`service_id`,`certification_id`,`evidence_role`),
  KEY `fk_specific_evidence_owner` (`certification_id`,`worker_id`),
  KEY `fk_specific_evidence_reviewer` (`reviewed_by`),
  CONSTRAINT `fk_specific_evidence_owner` FOREIGN KEY (`certification_id`, `worker_id`) REFERENCES `worker_certifications` (`id`, `worker_id`),
  CONSTRAINT `fk_specific_evidence_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_specific_evidence_service` FOREIGN KEY (`worker_id`, `service_id`) REFERENCES `worker_specific_services` (`worker_id`, `service_id`),
  CONSTRAINT `ck_specific_evidence_review` CHECK (`review_status` <> 'verified' or `reviewed_by` is not null and `reviewed_at` is not null and coalesce(char_length(trim(`review_notes`)),0) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Temporary table structure for view `worker_specific_service_eligibility`
--

DROP TABLE IF EXISTS `worker_specific_service_eligibility`;
/*!50001 DROP VIEW IF EXISTS `worker_specific_service_eligibility`*/;
SET @saved_cs_client     = @@character_set_client;
SET character_set_client = utf8;
/*!50001 CREATE VIEW `worker_specific_service_eligibility` AS SELECT
 1 AS `worker_id`,
  1 AS `service_id`,
  1 AS `is_eligible` */;
SET character_set_client = @saved_cs_client;

--
-- Table structure for table `worker_specific_services`
--

DROP TABLE IF EXISTS `worker_specific_services`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `worker_specific_services` (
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
  `is_active` tinyint(1) NOT NULL DEFAULT 0 CHECK (`is_active` in (0,1)),
  PRIMARY KEY (`worker_id`,`service_id`),
  KEY `fk_specific_service` (`service_id`),
  KEY `fk_specific_reviewer` (`reviewed_by`),
  CONSTRAINT `fk_specific_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_specific_service` FOREIGN KEY (`service_id`) REFERENCES `service_catalog` (`id`),
  CONSTRAINT `fk_specific_worker` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`),
  CONSTRAINT `ck_specific_price` CHECK (`starting_price` is null and `starting_price_unit` is null or `starting_price` is not null and `starting_price` > 0 and coalesce(char_length(trim(`starting_price_unit`)),0) > 0),
  CONSTRAINT `ck_specific_approval` CHECK (`approval_status` <> 'approved' or `reviewed_by` is not null and `reviewed_at` is not null and coalesce(char_length(trim(`evidence_summary`)),0) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `worker_unavailable_dates`
--

DROP TABLE IF EXISTS `worker_unavailable_dates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `worker_unavailable_dates` (
  `worker_id` int(11) NOT NULL,
  `unavailable_date` date NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`worker_id`,`unavailable_date`),
  CONSTRAINT `fk_worker_unavailable_profile` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `worker_verifications`
--

DROP TABLE IF EXISTS `worker_verifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `worker_verifications` (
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
  UNIQUE KEY `uq_worker_identity_group_kind` (`worker_id`,`submission_group`,`evidence_kind`),
  KEY `worker_id` (`worker_id`),
  KEY `reviewed_by` (`reviewed_by`),
  CONSTRAINT `worker_verifications_ibfk_1` FOREIGN KEY (`worker_id`) REFERENCES `worker_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `worker_verifications_ibfk_2` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping routines for database 'skilledworker_backupdb'
--

--
-- Final view structure for view `worker_specific_service_eligibility`
--

/*!50001 DROP VIEW IF EXISTS `worker_specific_service_eligibility`*/;
/*!50001 SET @saved_cs_client          = @@character_set_client */;
/*!50001 SET @saved_cs_results         = @@character_set_results */;
/*!50001 SET @saved_col_connection     = @@collation_connection */;
/*!50001 SET character_set_client      = utf8mb4 */;
/*!50001 SET character_set_results     = utf8mb4 */;
/*!50001 SET collation_connection      = utf8mb4_general_ci */;
/*!50001 CREATE ALGORITHM=UNDEFINED */
/*!50013 DEFINER=`root`@`localhost` SQL SECURITY INVOKER */
/*!50001 VIEW `worker_specific_service_eligibility` AS select `ws`.`worker_id` AS `worker_id`,`ws`.`service_id` AS `service_id`,`ws`.`approval_status` = 'approved' and `ws`.`reviewed_at` <= current_timestamp() and (`ws`.`approval_valid_until` is null or `ws`.`approval_valid_until` >= curdate()) and `s`.`is_active` = 1 and `c`.`is_active` = 1 and `u`.`is_active` = 1 and `u`.`is_verified` = 1 and `u`.`email_verified_at` is not null and (`s`.`qualification_class` <> 'professional_authorization' or `s`.`authorization_validation_status` = 'validated') and exists(select 1 from (`worker_specific_service_credentials` `e` join `worker_certifications` `wc` on(`wc`.`id` = `e`.`certification_id` and `wc`.`worker_id` = `e`.`worker_id`)) where `e`.`worker_id` = `ws`.`worker_id` and `e`.`service_id` = `ws`.`service_id` and `e`.`review_status` = 'verified' and `e`.`reviewed_at` <= current_timestamp() and `e`.`evidence_role` = if(`s`.`qualification_class` = 'professional_authorization','technical_competency',`s`.`qualification_class`) and `wc`.`status` = 'approved' and `wc`.`reviewed_by` is not null and `wc`.`reviewed_at` is not null and `wc`.`reviewed_at` <= current_timestamp() and (`wc`.`issued_date` is null or `wc`.`issued_date` <= curdate()) and (`wc`.`expiry_date` >= curdate() or `wc`.`expiry_date` is null and `wc`.`requires_expiry_date` = 0) limit 1) and (`s`.`qualification_class` <> 'professional_authorization' or exists(select 1 from (`worker_specific_service_credentials` `e` join `worker_certifications` `wc` on(`wc`.`id` = `e`.`certification_id` and `wc`.`worker_id` = `e`.`worker_id`)) where `e`.`worker_id` = `ws`.`worker_id` and `e`.`service_id` = `ws`.`service_id` and `e`.`review_status` = 'verified' and `e`.`reviewed_at` <= current_timestamp() and `e`.`evidence_role` = 'professional_authorization' and `wc`.`status` = 'approved' and `wc`.`reviewed_by` is not null and `wc`.`reviewed_at` is not null and `wc`.`reviewed_at` <= current_timestamp() and `wc`.`issued_date` is not null and `wc`.`issued_date` <= curdate() and `wc`.`expiry_date` >= curdate() limit 1)) AS `is_eligible` from ((((`worker_specific_services` `ws` join `service_catalog` `s` on(`s`.`id` = `ws`.`service_id`)) join `categories` `c` on(`c`.`id` = `s`.`category_id`)) join `worker_profiles` `wp` on(`wp`.`id` = `ws`.`worker_id`)) join `users` `u` on(`u`.`id` = `wp`.`user_id`)) */;
/*!50001 SET character_set_client      = @saved_cs_client */;
/*!50001 SET character_set_results     = @saved_cs_results */;
/*!50001 SET collation_connection      = @saved_col_connection */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-12-08 19:11:46
