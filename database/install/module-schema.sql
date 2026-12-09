-- POKEMON: fresh empty module database only. Prepared by Codex.
-- Choose a NEW EMPTY database explicitly in the SQL client before import.
-- 36 tables, 202 columns, 40 foreign keys; migrations 001-018 already represented.
-- No DROP/USE/CREATE DATABASE, no source AUTO_INCREMENT counters, no personal rows.
-- Generic CHECK names are table-prefixed for MySQL schema-wide uniqueness.
-- Target: MySQL 8.0.16+ / MariaDB 10.11; native MySQL execution not yet verified.
-- Existing databases must be upgraded by their migration process, never by this file.

CREATE TABLE `account_access_attempts` (
  `bucket` char(64) NOT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `window_started` bigint(20) NOT NULL,
  PRIMARY KEY (`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `account_access_tokens` (
  `user_id` varchar(36) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `purpose` varchar(10) NOT NULL,
  `session_version` int(11) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `token_hash` (`token_hash`),
  CONSTRAINT `account_access_tokens_constraint_1` CHECK (`purpose` in ('activation','reset'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `command_mutex` (
  `id` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `directory_groups` (
  `provider_id` varchar(64) NOT NULL,
  `external_id` varchar(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `group_id` varchar(36) NOT NULL,
  `source_hash` char(64) NOT NULL,
  `last_seen_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`provider_id`,`external_id`),
  UNIQUE KEY `group_id` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `directory_sources` (
  `id` varchar(64) NOT NULL,
  `label` varchar(160) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `directory_sync_runs` (
  `id` varchar(36) NOT NULL,
  `provider_id` varchar(64) NOT NULL,
  `snapshot_id` varchar(120) NOT NULL,
  `payload_hash` char(64) NOT NULL,
  `summary_json` text NOT NULL,
  `created_by` varchar(36) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `generated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `provider_id` (`provider_id`,`snapshot_id`),
  KEY `created_by` (`created_by`),
  CONSTRAINT `directory_sync_runs_constraint_1` CHECK (json_valid(`summary_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `directory_users` (
  `provider_id` varchar(64) NOT NULL,
  `external_id` varchar(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `login_id` varchar(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `source_hash` char(64) NOT NULL,
  `last_seen_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`provider_id`,`external_id`),
  UNIQUE KEY `user_id` (`user_id`),
  UNIQUE KEY `provider_id` (`provider_id`,`login_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `email_outbox` (
  `id` varchar(36) NOT NULL,
  `dispatch_order` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_key` varchar(180) NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `notification_id` varchar(36) NOT NULL,
  `recipient_email` varchar(254) NOT NULL,
  `state` varchar(12) NOT NULL DEFAULT 'pending',
  `attempts` int(11) NOT NULL DEFAULT 0,
  `available_at` datetime NOT NULL DEFAULT current_timestamp(),
  `lease_until` datetime DEFAULT NULL,
  `last_error` varchar(80) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `sent_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `dispatch_order` (`dispatch_order`),
  UNIQUE KEY `event_key` (`event_key`),
  UNIQUE KEY `notification_id` (`notification_id`),
  KEY `user_id` (`user_id`),
  KEY `state` (`state`,`available_at`,`dispatch_order`),
  CONSTRAINT `email_outbox_constraint_1` CHECK (`state` in ('pending','sending','sent','failed','cancelled','uncertain'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `email_quota_accounts` (
  `account_key` char(64) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`account_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `email_quota_usage` (
  `id` varchar(36) NOT NULL,
  `account_key` char(64) NOT NULL,
  `attempt_key` varchar(180) NOT NULL,
  `outbox_id` varchar(36) DEFAULT NULL,
  `attempt_number` int(11) DEFAULT NULL,
  `state` varchar(12) NOT NULL,
  `counted_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `finalized_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `account_key` (`account_key`,`attempt_key`),
  KEY `account_key_2` (`account_key`,`state`,`counted_at`),
  KEY `outbox_id` (`outbox_id`,`state`),
  CONSTRAINT `email_quota_usage_constraint_1` CHECK (`state` in ('reserved','accepted','uncertain','released')),
  CONSTRAINT `email_quota_usage_constraint_2` CHECK (`attempt_number` is null or `attempt_number` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `feedback` (
  `id` varchar(36) NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `kind` varchar(12) NOT NULL,
  `rating` tinyint(4) DEFAULT NULL,
  `message` text NOT NULL,
  `context` varchar(40) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `created_at` (`created_at`,`id`),
  KEY `user_id` (`user_id`,`created_at`),
  CONSTRAINT `feedback_constraint_1` CHECK (`kind` in ('issue','suggestion','review')),
  CONSTRAINT `feedback_constraint_2` CHECK (`rating` is null or `rating` between 1 and 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `group_approvals` (
  `id` varchar(36) NOT NULL,
  `request_id` varchar(36) NOT NULL,
  `group_id` varchar(36) NOT NULL,
  `decision` varchar(10) NOT NULL DEFAULT 'pending',
  `decided_by` varchar(36) DEFAULT NULL,
  `decided_role` varchar(8) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `request_id` (`request_id`,`group_id`),
  KEY `group_id` (`group_id`),
  KEY `decided_by` (`decided_by`),
  CONSTRAINT `group_approvals_constraint_1` CHECK (`decision` in ('pending','approved','rejected'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `group_memberships` (
  `user_id` varchar(36) NOT NULL,
  `group_id` varchar(36) NOT NULL,
  PRIMARY KEY (`user_id`),
  KEY `group_id` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `group_schedules` (
  `group_id` varchar(36) NOT NULL,
  `revision` int(11) NOT NULL,
  `status` varchar(12) NOT NULL,
  `valid_from` date NOT NULL,
  `valid_to` date NOT NULL,
  `document_json` mediumtext NOT NULL,
  `updated_by` varchar(36) NOT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`group_id`),
  KEY `updated_by` (`updated_by`),
  KEY `status` (`status`,`valid_from`,`valid_to`),
  CONSTRAINT `group_schedules_constraint_1` CHECK (`status` in ('draft','published')),
  CONSTRAINT `group_schedules_constraint_2` CHECK (`valid_to` >= `valid_from`),
  CONSTRAINT `group_schedules_constraint_3` CHECK (json_valid(`document_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `idempotency_results` (
  `user_id` varchar(36) NOT NULL,
  `operation_key` varchar(128) NOT NULL,
  `signature` char(64) NOT NULL,
  `http_status` int(11) NOT NULL,
  `result_json` mediumtext NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`,`operation_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `integration_receipts` (
  `provider_id` varchar(64) NOT NULL,
  `operation_key` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `external_id` varchar(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `payload_hash` char(64) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`provider_id`,`operation_key`),
  KEY `provider_id` (`provider_id`,`external_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `integration_requests` (
  `provider_id` varchar(64) NOT NULL,
  `external_id` varchar(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `payload_hash` char(64) NOT NULL,
  `request_id` varchar(36) NOT NULL,
  `instructor_external_id` varchar(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`provider_id`,`external_id`),
  UNIQUE KEY `request_id` (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `invitations` (
  `id` varchar(36) NOT NULL,
  `request_id` varchar(36) NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `group_id` varchar(36) NOT NULL,
  `response` varchar(10) NOT NULL DEFAULT 'pending',
  `reserved_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `request_id` (`request_id`,`user_id`),
  KEY `group_id` (`group_id`),
  KEY `user_id` (`user_id`,`response`),
  KEY `invitations_reserve_fifo` (`request_id`,`response`,`reserved_at`,`id`),
  CONSTRAINT `invitations_response` CHECK (`response` in ('pending','accepted','declined','withdrawn','reserved'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `login_attempts` (
  `bucket` char(64) NOT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `window_started` bigint(20) NOT NULL,
  PRIMARY KEY (`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `max_bot_confirmations` (
  `max_user_id` varchar(32) NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `expires_at` datetime NOT NULL,
  PRIMARY KEY (`max_user_id`),
  UNIQUE KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `max_link_codes` (
  `user_id` varchar(36) NOT NULL,
  `code_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `code_hash` (`code_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `max_links` (
  `user_id` varchar(36) NOT NULL,
  `max_user_id` varchar(32) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  `linked_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `max_user_id` (`max_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `max_outbox` (
  `id` varchar(36) NOT NULL,
  `event_key` varchar(128) NOT NULL,
  `user_id` varchar(36) DEFAULT NULL,
  `notification_id` varchar(36) DEFAULT NULL,
  `max_user_id` varchar(32) NOT NULL,
  `text` text NOT NULL,
  `state` varchar(12) NOT NULL DEFAULT 'pending',
  `attempts` int(11) NOT NULL DEFAULT 0,
  `available_at` datetime NOT NULL DEFAULT current_timestamp(),
  `lease_until` datetime DEFAULT NULL,
  `last_error` varchar(80) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `sent_at` datetime DEFAULT NULL,
  `attachments_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`attachments_json`)),
  `dispatch_order` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`id`),
  UNIQUE KEY `event_key` (`event_key`),
  UNIQUE KEY `dispatch_order` (`dispatch_order`),
  KEY `user_id` (`user_id`),
  KEY `notification_id` (`notification_id`),
  KEY `state` (`state`,`available_at`),
  CONSTRAINT `max_outbox_constraint_1` CHECK (`state` in ('pending','sending','sent','failed','cancelled','uncertain'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `max_processed_updates` (
  `event_key` char(64) NOT NULL,
  `processed_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`event_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `max_rate_limits` (
  `bucket` char(64) NOT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `window_started` bigint(20) NOT NULL,
  PRIMARY KEY (`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `max_worker_state` (
  `name` varchar(40) NOT NULL,
  `value` varchar(128) DEFAULT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `notification_preferences` (
  `user_id` varchar(36) NOT NULL,
  `channel` varchar(8) NOT NULL DEFAULT 'email',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`),
  CONSTRAINT `notification_preferences_constraint_1` CHECK (`channel` in ('email','max','none'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `notifications` (
  `id` varchar(36) NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `request_id` varchar(36) DEFAULT NULL,
  `event_key` varchar(128) NOT NULL,
  `title` varchar(160) NOT NULL,
  `text` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_id` (`user_id`,`event_key`),
  KEY `request_id` (`request_id`),
  KEY `user_id_2` (`user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `onec_teacher_identities` (
  `source_id` varchar(64) NOT NULL,
  `platform_user_id` varchar(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `identity_kind` varchar(12) NOT NULL DEFAULT 'uuid',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `origin_owned` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`source_id`,`platform_user_id`),
  KEY `user_id` (`user_id`,`source_id`),
  CONSTRAINT `onec_teacher_identities_constraint_1` CHECK (`identity_kind` in ('uuid','adapter'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `requests` (
  `id` varchar(36) NOT NULL,
  `author_id` varchar(36) NOT NULL,
  `title` varchar(160) NOT NULL,
  `description` text NOT NULL,
  `type` varchar(8) NOT NULL,
  `location` varchar(255) NOT NULL,
  `starts_at` datetime NOT NULL,
  `ends_at` datetime NOT NULL,
  `audience` varchar(8) NOT NULL,
  `participant_limit` int(11) DEFAULT NULL,
  `lifecycle` varchar(12) NOT NULL DEFAULT 'active',
  `needs_refill` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `workflow` varchar(10) NOT NULL DEFAULT 'approval',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `author_id` (`author_id`,`created_at`),
  KEY `starts_at` (`starts_at`,`ends_at`),
  CONSTRAINT `requests_constraint_1` CHECK (`type` in ('help','event')),
  CONSTRAINT `requests_constraint_2` CHECK (`audience` in ('selected','all','free')),
  CONSTRAINT `requests_constraint_3` CHECK (`lifecycle` in ('active','cancelled','completed')),
  CONSTRAINT `requests_constraint_4` CHECK (`ends_at` > `starts_at`),
  CONSTRAINT `requests_constraint_5` CHECK (`participant_limit` is null or `participant_limit` > 0),
  CONSTRAINT `chk_requests_workflow` CHECK (`workflow` in ('approval','direct'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `schedule_settings` (
  `id` int(11) NOT NULL,
  `revision` int(11) NOT NULL DEFAULT 0,
  `settings_json` mediumtext NOT NULL,
  `updated_by` varchar(36) DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `updated_by` (`updated_by`),
  CONSTRAINT `schedule_settings_constraint_1` CHECK (`id` = 1),
  CONSTRAINT `schedule_settings_constraint_2` CHECK (json_valid(`settings_json`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `schema_migrations` (
  `version` varchar(100) NOT NULL,
  `checksum` char(64) NOT NULL,
  `applied_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `source_student_identities` (
  `source` varchar(64) NOT NULL,
  `student_number` varchar(45) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `source_row_id` bigint(20) unsigned NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `origin_owned` tinyint(1) NOT NULL DEFAULT 0,
  `notification_email` varchar(254) DEFAULT NULL,
  `managed_group_id` varchar(36) DEFAULT NULL,
  `source_hash` char(64) NOT NULL,
  `last_seen_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`source`,`student_number`),
  UNIQUE KEY `user_id` (`user_id`),
  UNIQUE KEY `source` (`source`,`source_row_id`),
  KEY `managed_group_id` (`managed_group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `study_groups` (
  `id` varchar(36) NOT NULL,
  `name` varchar(60) NOT NULL,
  `faculty` varchar(160) NOT NULL DEFAULT '',
  `curator_id` varchar(36) DEFAULT NULL,
  `leader_id` varchar(36) DEFAULT NULL,
  `status` varchar(8) NOT NULL DEFAULT 'draft',
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`),
  KEY `curator_id` (`curator_id`),
  KEY `leader_id` (`leader_id`),
  CONSTRAINT `study_group_status` CHECK (`status` in ('draft','active')),
  CONSTRAINT `active_group_has_leader` CHECK (`status` <> 'active' or `leader_id` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `user_roles` (
  `user_id` varchar(36) NOT NULL,
  `role` varchar(16) NOT NULL,
  PRIMARY KEY (`user_id`,`role`),
  CONSTRAINT `user_roles_constraint_1` CHECK (`role` in ('teacher','curator','leader','student','admin'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `users` (
  `id` varchar(36) NOT NULL,
  `name` varchar(120) NOT NULL,
  `email` varchar(254) DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `session_version` int(11) NOT NULL DEFAULT 1,
  `directory_enabled` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Foreign keys: all tables already exist.

ALTER TABLE `account_access_tokens` ADD CONSTRAINT `account_access_tokens_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `directory_groups` ADD CONSTRAINT `directory_groups_ibfk_1` FOREIGN KEY (`provider_id`) REFERENCES `directory_sources` (`id`);
ALTER TABLE `directory_groups` ADD CONSTRAINT `directory_groups_ibfk_2` FOREIGN KEY (`group_id`) REFERENCES `study_groups` (`id`);
ALTER TABLE `directory_sync_runs` ADD CONSTRAINT `directory_sync_runs_ibfk_1` FOREIGN KEY (`provider_id`) REFERENCES `directory_sources` (`id`);
ALTER TABLE `directory_sync_runs` ADD CONSTRAINT `directory_sync_runs_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`);
ALTER TABLE `directory_users` ADD CONSTRAINT `directory_users_ibfk_1` FOREIGN KEY (`provider_id`) REFERENCES `directory_sources` (`id`);
ALTER TABLE `directory_users` ADD CONSTRAINT `directory_users_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `email_outbox` ADD CONSTRAINT `email_outbox_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `email_outbox` ADD CONSTRAINT `email_outbox_ibfk_2` FOREIGN KEY (`notification_id`) REFERENCES `notifications` (`id`);
ALTER TABLE `feedback` ADD CONSTRAINT `feedback_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `group_approvals` ADD CONSTRAINT `group_approvals_ibfk_1` FOREIGN KEY (`request_id`) REFERENCES `requests` (`id`);
ALTER TABLE `group_approvals` ADD CONSTRAINT `group_approvals_ibfk_2` FOREIGN KEY (`group_id`) REFERENCES `study_groups` (`id`);
ALTER TABLE `group_approvals` ADD CONSTRAINT `group_approvals_ibfk_3` FOREIGN KEY (`decided_by`) REFERENCES `users` (`id`);
ALTER TABLE `group_memberships` ADD CONSTRAINT `group_memberships_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `group_memberships` ADD CONSTRAINT `group_memberships_ibfk_2` FOREIGN KEY (`group_id`) REFERENCES `study_groups` (`id`);
ALTER TABLE `group_schedules` ADD CONSTRAINT `group_schedules_ibfk_1` FOREIGN KEY (`group_id`) REFERENCES `study_groups` (`id`);
ALTER TABLE `group_schedules` ADD CONSTRAINT `group_schedules_ibfk_2` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);
ALTER TABLE `idempotency_results` ADD CONSTRAINT `idempotency_results_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `integration_receipts` ADD CONSTRAINT `integration_receipts_ibfk_1` FOREIGN KEY (`provider_id`, `external_id`) REFERENCES `integration_requests` (`provider_id`, `external_id`);
ALTER TABLE `integration_requests` ADD CONSTRAINT `integration_requests_ibfk_1` FOREIGN KEY (`request_id`) REFERENCES `requests` (`id`);
ALTER TABLE `invitations` ADD CONSTRAINT `invitations_ibfk_1` FOREIGN KEY (`request_id`) REFERENCES `requests` (`id`);
ALTER TABLE `invitations` ADD CONSTRAINT `invitations_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `invitations` ADD CONSTRAINT `invitations_ibfk_3` FOREIGN KEY (`group_id`) REFERENCES `study_groups` (`id`);
ALTER TABLE `max_bot_confirmations` ADD CONSTRAINT `max_bot_confirmations_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `max_link_codes` ADD CONSTRAINT `max_link_codes_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `max_links` ADD CONSTRAINT `max_links_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `max_outbox` ADD CONSTRAINT `max_outbox_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `max_outbox` ADD CONSTRAINT `max_outbox_ibfk_2` FOREIGN KEY (`notification_id`) REFERENCES `notifications` (`id`);
ALTER TABLE `notification_preferences` ADD CONSTRAINT `notification_preferences_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `notifications` ADD CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `notifications` ADD CONSTRAINT `notifications_ibfk_2` FOREIGN KEY (`request_id`) REFERENCES `requests` (`id`);
ALTER TABLE `onec_teacher_identities` ADD CONSTRAINT `onec_teacher_identities_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `requests` ADD CONSTRAINT `requests_ibfk_1` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`);
ALTER TABLE `schedule_settings` ADD CONSTRAINT `schedule_settings_ibfk_1` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`);
ALTER TABLE `source_student_identities` ADD CONSTRAINT `source_student_identities_ibfk_1` FOREIGN KEY (`source`) REFERENCES `directory_sources` (`id`);
ALTER TABLE `source_student_identities` ADD CONSTRAINT `source_student_identities_ibfk_2` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);
ALTER TABLE `source_student_identities` ADD CONSTRAINT `source_student_identities_ibfk_3` FOREIGN KEY (`managed_group_id`) REFERENCES `study_groups` (`id`);
ALTER TABLE `study_groups` ADD CONSTRAINT `study_groups_ibfk_1` FOREIGN KEY (`curator_id`) REFERENCES `users` (`id`);
ALTER TABLE `study_groups` ADD CONSTRAINT `study_groups_ibfk_2` FOREIGN KEY (`leader_id`) REFERENCES `users` (`id`);
ALTER TABLE `user_roles` ADD CONSTRAINT `user_roles_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`);

-- Only fixed technical seeds, no users or invitation data.
START TRANSACTION;
INSERT INTO `command_mutex` (`id`) VALUES (1);
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('001_core.sql', '3eacc686884f4231556caf3dba9b33b3a03e84a6af1c078af0bc2fca2935b11a');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('002_request_updated_at.sql', '67f33cfdf8200c1efdea4109d210171b7d788a423a0fe9374dcedf4df802319e');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('003_admin_workflow.sql', '55ea39a0fe2f05cfc1b4697d44a830c1f224fb678242c4f9952cdd5d7142a59d');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('004_max_notifications.sql', '5d3f945650b215547aaaa4f10512003ecaf4ace6e72b9ab0ce36e0e22c3f62e7');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('005_feedback.sql', '25efa9c4be3fe8632d64f021466f39dd182d18ce37542e4cac3ab50f650af662');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('006_max_bot_menu.sql', '40439a17bce3c97dacd6041733cadd13762f96ea342748bf9bd82cbd2cf5a628');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('007_account_access.sql', '44f892d4c3a5f1b259c9fd046cbbebf883b0951362969db0e28ede59c44f0f01');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('008_approval_audit.sql', '8ec565b8c37ba33f2489d4166aaac59d75cb68c20b686e0b96575057baf05941');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('009_email_notifications.sql', 'fcc9f9bf35439f969798e259a4a594e95547285ff7ea2424af203b20e8853f75');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('010_reservation_queue.sql', '515f2d1248887d9ee6cd1df7c4df07b1ac228f3a21a336ecddff27f525959e70');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('011_schedule.sql', 'a74900aa550cf960b13bbcd0bf2b20c649ae8f0b540286a1cf95ed5d8a527715');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('012_email_quota.sql', '93463c153cdc8a6f68f254fad1f05e352fc2a26bd0c56fb2858ff7120dc95053');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('013_institutional_integrations.sql', '468aa849b42e84f1eaa65388189283007f1468301ffea87282ed5f50cf3d502c');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('014_directory_snapshot_order.sql', 'ab16fb80eccfc59b0a4231bf0e187d9c3780c35fec3e605e7f0c56fb150b4f69');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('015_onec_teacher_identities.sql', '0816fd37cc0baea698e6cd8ff005029dc89f96ceb3bf67de421af897765e267b');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('016_onec_external_authors.sql', '63015c141af5b67576b0d2922f66056d4223d07e0bb2ea2fb2fc580127e3fcfb');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('017_direct_group_workflow.sql', '5df746dd89ba020b58a57611b07096de93d281ad61518fa6ee08eac2664f66cd');
INSERT INTO `schema_migrations` (`version`, `checksum`) VALUES ('018_source_student_identities.sql', '97cae7a3ca7846155adad2a1b49998ba3ff13f7138ec98fabcb3cad3d2b08b66');
COMMIT;
