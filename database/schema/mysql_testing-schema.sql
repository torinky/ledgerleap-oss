/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
DROP TABLE IF EXISTS `activity_group_reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `activity_group_reviews` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_uuid` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `decision` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `decided_by` bigint unsigned NOT NULL,
  `decided_at` timestamp NOT NULL,
  `comment` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_activity_group_review_unique` (`tenant_id`,`group_uuid`),
  KEY `activity_group_reviews_decided_by_foreign` (`decided_by`),
  KEY `idx_activity_group_review_tenant_date` (`tenant_id`,`decided_at`),
  CONSTRAINT `activity_group_reviews_decided_by_foreign` FOREIGN KEY (`decided_by`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `activity_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `activity_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `log_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `subject_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `event` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `subject_id` bigint unsigned DEFAULT NULL,
  `causer_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `causer_id` bigint unsigned DEFAULT NULL,
  `attribute_changes` json DEFAULT NULL,
  `properties` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `subject` (`subject_type`,`subject_id`),
  KEY `causer` (`causer_type`,`causer_id`),
  KEY `activity_log_log_name_index` (`log_name`),
  KEY `activity_log_tenant_id_index` (`tenant_id`),
  KEY `idx_tenant_created` (`tenant_id`,`created_at`),
  KEY `idx_activity_for_scoring` (`tenant_id`,`subject_type`,`subject_id`,`created_at`),
  KEY `idx_activity_log_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `admin_announcements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `admin_announcements` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `creator_id` bigint unsigned DEFAULT NULL,
  `modifier_id` bigint unsigned DEFAULT NULL,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `body` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `level` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'info',
  `status` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
  `scope` json DEFAULT NULL,
  `sticky` tinyint(1) NOT NULL DEFAULT '0',
  `priority` int unsigned NOT NULL DEFAULT '0',
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `published_at` timestamp NULL DEFAULT NULL,
  `links` json DEFAULT NULL,
  `revision` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `admin_announcements_creator_id_foreign` (`creator_id`),
  KEY `admin_announcements_modifier_id_foreign` (`modifier_id`),
  CONSTRAINT `admin_announcements_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `admin_announcements_modifier_id_foreign` FOREIGN KEY (`modifier_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `attached_files`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `attached_files` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ledger_id` bigint unsigned NOT NULL,
  `ledger_define_id` bigint unsigned NOT NULL,
  `column_id` int unsigned NOT NULL,
  `filename` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `hashedbasename` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contain_content` tinyint(1) NOT NULL,
  `optimized` tinyint(1) NOT NULL,
  `mime` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `path` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `original_file_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tika_processed_at` timestamp NULL DEFAULT NULL COMMENT 'Tika処理完了日時',
  `vlm_failed_at` timestamp NULL DEFAULT NULL COMMENT 'VLM処理失敗日時',
  `ocr_processed_at` timestamp NULL DEFAULT NULL COMMENT 'OCR処理完了日時',
  `ocr_failed_at` timestamp NULL DEFAULT NULL COMMENT 'OCR処理失敗日時',
  `processing_finalized_at` timestamp NULL DEFAULT NULL COMMENT '最終化処理完了日時',
  `finalized_source` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '最終化時の採用ソース（vlm/ocr/tika）',
  `vlm_markdown` longtext COLLATE utf8mb4_unicode_ci COMMENT 'VLM抽出Markdown結果（RAG用）',
  `vlm_structured_data` json DEFAULT NULL COMMENT 'VLM構造化データ（エンティティ、テーブル等）',
  `vlm_model` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '使用VLMモデル名',
  `vlm_confidence` decimal(4,3) DEFAULT NULL COMMENT 'VLM処理信頼度（0.000-1.000）',
  `vlm_consensus_score` decimal(4,3) DEFAULT NULL COMMENT '信頼度null時のMinerU突合による一致度（0.000-1.000）',
  `vlm_processing_time_ms` int unsigned DEFAULT NULL COMMENT 'VLM処理時間（ミリ秒）',
  `vlm_processed_at` timestamp NULL DEFAULT NULL COMMENT 'VLM処理完了日時',
  `original_mime_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `size` bigint unsigned DEFAULT NULL,
  `creator_id` int unsigned NOT NULL,
  `modifier_id` int unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `retry_count` int unsigned NOT NULL DEFAULT '0' COMMENT '自動リカバリの再投入回数',
  `last_retried_at` timestamp NULL DEFAULT NULL COMMENT '最終再投入日時',
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `attached_files_hashedbasename_unique` (`hashedbasename`),
  KEY `attached_files_ledger_id_index` (`ledger_id`),
  KEY `attached_files_ledger_define_id_index` (`ledger_define_id`),
  KEY `attached_files_column_id_index` (`column_id`),
  KEY `attached_files_filename_index` (`filename`),
  KEY `attached_files_status_index` (`status`),
  KEY `attached_files_contain_content_index` (`contain_content`),
  KEY `attached_files_optimized_index` (`optimized`),
  KEY `attached_files_mime_index` (`mime`),
  KEY `attached_files_creator_id_index` (`creator_id`),
  KEY `attached_files_modifier_id_index` (`modifier_id`),
  KEY `idx_tenant_ledger` (`tenant_id`,`ledger_id`),
  KEY `idx_vlm_model` (`vlm_model`),
  KEY `idx_vlm_processed_at` (`vlm_processed_at`),
  KEY `idx_status_vlm_processed` (`status`,`vlm_processed_at`),
  KEY `idx_processing_finalized_at` (`processing_finalized_at`),
  KEY `idx_ready_for_finalization` (`tika_processed_at`,`processing_finalized_at`),
  CONSTRAINT `attached_files_tenant_id_foreign` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `auto_link_scopes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `auto_link_scopes` (
  `auto_link_id` bigint unsigned NOT NULL,
  `scopeable_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `scopeable_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`auto_link_id`,`scopeable_id`,`scopeable_type`),
  KEY `auto_link_scopes_scopeable_type_scopeable_id_index` (`scopeable_type`,`scopeable_id`),
  CONSTRAINT `auto_link_scopes_auto_link_id_foreign` FOREIGN KEY (`auto_link_id`) REFERENCES `auto_links` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `auto_links`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `auto_links` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `label` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `pattern` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `url_template` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `priority` int NOT NULL DEFAULT '0',
  `is_enabled` tinyint(1) NOT NULL DEFAULT '1',
  `open_in_new_tab` tinyint(1) NOT NULL DEFAULT '1',
  `link_type` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `creator_id` bigint unsigned DEFAULT NULL,
  `modifier_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `auto_links_creator_id_foreign` (`creator_id`),
  KEY `auto_links_modifier_id_foreign` (`modifier_id`),
  KEY `auto_links_tenant_id_index` (`tenant_id`),
  CONSTRAINT `auto_links_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `auto_links_modifier_id_foreign` FOREIGN KEY (`modifier_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `auto_links_tenant_id_foreign` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `bi_activity_transfer_watermarks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `bi_activity_transfer_watermarks` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `last_counted_activity_log_id` bigint unsigned DEFAULT NULL,
  `cumulative_activity_log_count` bigint unsigned NOT NULL DEFAULT '0',
  `last_counted_file_date` date DEFAULT NULL,
  `cumulative_log_line_count` bigint unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `domains`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `domains` (
  `id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `domain` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `domains_tenant_id_foreign` (`tenant_id`),
  CONSTRAINT `domains_tenant_id_foreign` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `failed_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `failed_jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `connection` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `queue` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `exception` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `favorite_folders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `favorite_folders` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` bigint unsigned NOT NULL,
  `folder_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_favorite_folder_unique` (`tenant_id`,`user_id`,`folder_id`),
  KEY `favorite_folders_user_id_foreign` (`user_id`),
  KEY `favorite_folders_folder_id_foreign` (`folder_id`),
  KEY `idx_favorite_folder_nav` (`tenant_id`,`user_id`,`created_at`),
  CONSTRAINT `favorite_folders_folder_id_foreign` FOREIGN KEY (`folder_id`) REFERENCES `folders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `favorite_folders_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `folder_required_roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `folder_required_roles` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `folder_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `type` enum('inspector','approver') COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '必須ロールのタイプ',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `folder_required_roles_folder_id_role_id_type_unique` (`folder_id`,`role_id`,`type`),
  KEY `folder_required_roles_role_id_foreign` (`role_id`),
  CONSTRAINT `folder_required_roles_folder_id_foreign` FOREIGN KEY (`folder_id`) REFERENCES `folders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `folder_required_roles_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `folder_view_histories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `folder_view_histories` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` bigint unsigned NOT NULL,
  `folder_id` bigint unsigned NOT NULL,
  `viewed_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_folder_view_history_unique` (`tenant_id`,`user_id`,`folder_id`),
  KEY `folder_view_histories_user_id_foreign` (`user_id`),
  KEY `folder_view_histories_folder_id_foreign` (`folder_id`),
  KEY `idx_folder_view_history_recent` (`tenant_id`,`user_id`,`viewed_at`),
  CONSTRAINT `folder_view_histories_folder_id_foreign` FOREIGN KEY (`folder_id`) REFERENCES `folders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `folder_view_histories_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `folders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `folders` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `title` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `confidentiality_level` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `confidentiality_scopes` json DEFAULT NULL,
  `bi_transfer_enabled` tinyint(1) DEFAULT NULL,
  `creator_id` int unsigned NOT NULL,
  `modifier_id` int unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `_lft` int unsigned NOT NULL DEFAULT '0',
  `_rgt` int unsigned NOT NULL DEFAULT '0',
  `parent_id` int unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `folders__lft__rgt_parent_id_index` (`_lft`,`_rgt`,`parent_id`),
  KEY `folders_title_index` (`title`),
  KEY `folders_creator_id_index` (`creator_id`),
  KEY `folders_modifier_id_index` (`modifier_id`),
  KEY `folders_tenant_id_foreign` (`tenant_id`),
  CONSTRAINT `folders_tenant_id_foreign` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `job_batches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_batches` (
  `id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `total_jobs` int NOT NULL,
  `pending_jobs` int NOT NULL,
  `failed_jobs` int NOT NULL,
  `failed_job_ids` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `options` mediumtext COLLATE utf8mb4_unicode_ci,
  `cancelled_at` int DEFAULT NULL,
  `created_at` int NOT NULL,
  `finished_at` int DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `queue` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `attempts` tinyint unsigned NOT NULL,
  `reserved_at` int unsigned DEFAULT NULL,
  `available_at` int unsigned NOT NULL,
  `created_at` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `jobs_queue_index` (`queue`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ledger_chunks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ledger_chunks` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `ledger_id` bigint unsigned NOT NULL,
  `ledger_define_id` bigint unsigned NOT NULL,
  `folder_id` bigint unsigned NOT NULL,
  `attached_file_id` bigint unsigned DEFAULT NULL COMMENT 'Source attached file ID (NULL if from ledger content)',
  `chunk_index` int unsigned NOT NULL,
  `chunk_text` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `embedding` longtext COLLATE utf8mb4_unicode_ci COMMENT 'flags "COLUMN_VECTOR", type "Float"',
  PRIMARY KEY (`id`),
  KEY `ledger_chunks_ledger_id_chunk_index_index` (`ledger_id`,`chunk_index`),
  KEY `ledger_chunks_ledger_id_index` (`ledger_id`),
  KEY `ledger_chunks_ledger_define_id_index` (`ledger_define_id`),
  KEY `ledger_chunks_folder_id_index` (`folder_id`),
  KEY `ledger_chunks_attached_file_id_index` (`attached_file_id`),
  FULLTEXT KEY `ledger_chunks_chunk_text_fulltext` (`chunk_text`)
) ENGINE=Mroonga DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ledger_defines`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ledger_defines` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `folder_id` int unsigned NOT NULL,
  `title` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `confidentiality_level` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `confidentiality_scopes` json DEFAULT NULL,
  `bi_transfer_enabled` tinyint(1) DEFAULT NULL,
  `column_define` json NOT NULL,
  `next_column_id` int unsigned DEFAULT NULL,
  `create_description` text COLLATE utf8mb4_unicode_ci,
  `list_description` text COLLATE utf8mb4_unicode_ci,
  `detail_description` text COLLATE utf8mb4_unicode_ci,
  `version` int unsigned NOT NULL DEFAULT '1',
  `workflow_enabled` tinyint(1) NOT NULL DEFAULT '0',
  `recommended_inspector_id` bigint unsigned DEFAULT NULL,
  `recommended_approver_id` bigint unsigned DEFAULT NULL,
  `recommended_inspector_role_id` bigint unsigned DEFAULT NULL,
  `recommended_approver_role_id` bigint unsigned DEFAULT NULL,
  `creator_id` int unsigned NOT NULL,
  `modifier_id` int unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ledger_defines_id_folder_id_index` (`id`,`folder_id`),
  KEY `ledger_defines_folder_id_index` (`folder_id`),
  KEY `ledger_defines_title_index` (`title`),
  KEY `ledger_defines_recommended_inspector_id_index` (`recommended_inspector_id`),
  KEY `ledger_defines_recommended_approver_id_index` (`recommended_approver_id`),
  KEY `ledger_defines_recommended_inspector_role_id_index` (`recommended_inspector_role_id`),
  KEY `ledger_defines_recommended_approver_role_id_index` (`recommended_approver_role_id`),
  KEY `ledger_defines_creator_id_index` (`creator_id`),
  KEY `ledger_defines_modifier_id_index` (`modifier_id`),
  KEY `ledger_defines_tenant_id_foreign` (`tenant_id`),
  CONSTRAINT `ledger_defines_tenant_id_foreign` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ledger_deletions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ledger_deletions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ledger_id` bigint unsigned NOT NULL,
  `ledger_define_id` bigint unsigned NOT NULL,
  `deleted_reason` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'define_cascade / manual',
  `deleted_at` timestamp(6) NOT NULL,
  `completed_at` timestamp NULL DEFAULT NULL COMMENT '物理削除まで終えた時刻。NULL は中断を表す',
  `ledger_snapshot` longtext COLLATE utf8mb4_unicode_ci COMMENT 'ledgers 行の生の列値。Eloquent のキャストを通さない',
  `diffs_snapshot` longtext COLLATE utf8mb4_unicode_ci COMMENT 'ledger_diffs 全履歴の生の列値',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_deletions_restore` (`tenant_id`,`ledger_define_id`,`deleted_reason`),
  KEY `ledger_deletions_tenant_id_index` (`tenant_id`),
  KEY `ledger_deletions_ledger_id_index` (`ledger_id`),
  KEY `ledger_deletions_ledger_define_id_index` (`ledger_define_id`),
  KEY `ledger_deletions_deleted_reason_index` (`deleted_reason`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ledger_diffs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ledger_diffs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ledger_id` bigint unsigned NOT NULL,
  `version` int unsigned NOT NULL DEFAULT '1',
  `ledger_define_id` int unsigned NOT NULL,
  `creator_id` int unsigned NOT NULL,
  `modifier_id` int unsigned NOT NULL,
  `column_define` json NOT NULL,
  `status` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
  `inspector_id` bigint unsigned DEFAULT NULL,
  `approver_id` bigint unsigned DEFAULT NULL,
  `requested_at` timestamp NULL DEFAULT NULL,
  `inspected_at` timestamp NULL DEFAULT NULL,
  `approved_at` timestamp NULL DEFAULT NULL,
  `returned_at` timestamp NULL DEFAULT NULL,
  `comments` text COLLATE utf8mb4_unicode_ci,
  `change_source` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'edit' COMMENT '版を作った経路。edit は画面での編集、それ以外は取り込み（#498 §2.3）',
  `ledger_import_id` bigint unsigned NOT NULL DEFAULT '0' COMMENT '取り込みの ID。0 は取り込み以外で作られた版',
  `import_row` int unsigned NOT NULL DEFAULT '0' COMMENT 'CSV の行番号。取り込みのやり直し判定に使う',
  `source_updated_at` datetime NOT NULL DEFAULT '1970-01-01 00:00:01' COMMENT 'CSV 上の更新日時。既定値は「無し」を表す',
  `completed_inspector_role_ids` json NOT NULL COMMENT 'このDiff作成時点で内容に対し点検完了した必須点検ロールIDの配列',
  `completed_approver_role_ids` json NOT NULL COMMENT 'このDiff作成時点で内容に対し承認完了した必須承認ロールIDの配列',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `content` longtext COLLATE utf8mb4_unicode_ci COMMENT 'flags "COLUMN_VECTOR"',
  PRIMARY KEY (`id`),
  KEY `ledger_diffs_ledger_id_ledger_define_id_index` (`ledger_id`,`ledger_define_id`),
  KEY `ledger_diffs_version_index` (`version`),
  KEY `ledger_diffs_ledger_define_id_index` (`ledger_define_id`),
  KEY `ledger_diffs_creator_id_index` (`creator_id`),
  KEY `ledger_diffs_modifier_id_index` (`modifier_id`),
  KEY `ledger_diffs_status_index` (`status`),
  KEY `ledger_diffs_inspector_id_index` (`inspector_id`),
  KEY `ledger_diffs_approver_id_index` (`approver_id`),
  KEY `ledger_diffs_tenant_id_index` (`tenant_id`),
  KEY `idx_tenant_ledger` (`tenant_id`,`ledger_id`),
  FULLTEXT KEY `content` (`content`) COMMENT 'tokenizer "TokenBigramSplitSymbolAlphaDigit", index_flags "WITH_SECTION|WITH_POSITION"'
) ENGINE=Mroonga DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ledger_identity_terms`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ledger_identity_terms` (
  `term` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`term`)
) ENGINE=Mroonga DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ledger_identity_values`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ledger_identity_values` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ledger_define_id` bigint unsigned NOT NULL,
  `ledger_id` bigint unsigned NOT NULL,
  `column_id` bigint unsigned NOT NULL,
  `value` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_identity_values_tenant_value` (`tenant_id`,`value`),
  KEY `idx_identity_values_ledger` (`ledger_id`),
  KEY `idx_identity_values_define` (`ledger_define_id`),
  KEY `idx_identity_values_value` (`value`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ledger_import_attachments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ledger_import_attachments` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ledger_import_id` bigint unsigned NOT NULL,
  `ledger_id` bigint unsigned NOT NULL,
  `column_id` int unsigned NOT NULL,
  `filename` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending' COMMENT 'pending / attached / missing / duplicate',
  `attached_file_id` bigint unsigned NOT NULL DEFAULT '0' COMMENT '作った添付。0 は未作成',
  `source_attached_file_id` bigint unsigned NOT NULL DEFAULT '0' COMMENT '付け直しの複製元。0 は添付待ち（複製元を持たない）',
  `hashedbasename` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '付け直しで新しく割り当てるハッシュ名の控え',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_import_attachments_tenant_import_status` (`tenant_id`,`ledger_import_id`,`status`),
  KEY `ledger_import_attachments_ledger_import_id_index` (`ledger_import_id`),
  KEY `ledger_import_attachments_ledger_id_index` (`ledger_id`),
  KEY `ledger_import_attachments_status_index` (`status`),
  CONSTRAINT `ledger_import_attachments_tenant_id_foreign` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ledger_imports`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ledger_imports` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ledger_define_id` bigint unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `mode` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'overwrite / create / replace',
  `original_filename` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stored_path` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'queued' COMMENT 'queued / running / completed / failed',
  `acknowledgements` json DEFAULT NULL COMMENT '作成者の書き換え、承認済みの書き換えへの確認',
  `preflight` json DEFAULT NULL COMMENT '点検の件数',
  `result` json DEFAULT NULL COMMENT '結果の件数',
  `rag_batch_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `error` text COLLATE utf8mb4_unicode_ci,
  `total_rows` int unsigned NOT NULL DEFAULT '0',
  `processed_rows` int unsigned NOT NULL DEFAULT '0',
  `started_at` timestamp NULL DEFAULT NULL,
  `finished_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_imports_tenant_define_status` (`tenant_id`,`ledger_define_id`,`status`),
  KEY `ledger_imports_ledger_define_id_index` (`ledger_define_id`),
  KEY `ledger_imports_user_id_index` (`user_id`),
  KEY `ledger_imports_status_index` (`status`),
  CONSTRAINT `ledger_imports_tenant_id_foreign` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ledgers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ledgers` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ledger_define_id` bigint unsigned NOT NULL,
  `creator_id` int unsigned NOT NULL,
  `modifier_id` int unsigned NOT NULL,
  `status` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'none',
  `latest_diff_id` bigint unsigned DEFAULT NULL,
  `version` int unsigned NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `changed_at` datetime(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `content` longtext COLLATE utf8mb4_unicode_ci COMMENT 'flags "COLUMN_VECTOR"',
  `default_sort_value` varchar(512) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `content_attached` longtext COLLATE utf8mb4_unicode_ci COMMENT 'flags "COLUMN_VECTOR"',
  `activity_score` int NOT NULL DEFAULT '0',
  `composite_score` decimal(10,4) NOT NULL DEFAULT '0.0000',
  PRIMARY KEY (`id`),
  KEY `ledgers_id_ledger_define_id_index` (`id`,`ledger_define_id`),
  KEY `ledgers_ledger_define_id_index` (`ledger_define_id`),
  KEY `ledgers_creator_id_index` (`creator_id`),
  KEY `ledgers_modifier_id_index` (`modifier_id`),
  KEY `ledgers_status_index` (`status`),
  KEY `ledgers_tenant_id_index` (`tenant_id`),
  KEY `idx_tenant_created` (`tenant_id`,`created_at`),
  KEY `idx_tenant_status` (`tenant_id`,`status`),
  KEY `ledgers_composite_score_index` (`composite_score`),
  KEY `ledgers_ledger_define_id_default_sort_value_index` (`ledger_define_id`,`default_sort_value`),
  KEY `idx_ledgers_tenant_changed_at` (`tenant_id`,`changed_at`),
  KEY `idx_ledgers_define_tenant_status` (`ledger_define_id`,`tenant_id`,`status`,`latest_diff_id`),
  KEY `idx_ledgers_define_tenant_score` (`ledger_define_id`,`tenant_id`,`composite_score`),
  KEY `idx_ledgers_define_tenant_created` (`ledger_define_id`,`tenant_id`,`created_at`),
  KEY `idx_ledgers_define_tenant_updated` (`ledger_define_id`,`tenant_id`,`updated_at`),
  FULLTEXT KEY `content` (`content`) COMMENT 'tokenizer "TokenBigramSplitSymbolAlphaDigit", index_flags "WITH_SECTION|WITH_POSITION"',
  FULLTEXT KEY `content_attached` (`content_attached`) COMMENT 'tokenizer "TokenBigramSplitSymbolAlphaDigit", index_flags "WITH_SECTION|WITH_POSITION"',
  FULLTEXT KEY `content_2` (`content`,`content_attached`) COMMENT 'tokenizer "TokenBigramSplitSymbolAlphaDigit", index_flags "WITH_SECTION|WITH_POSITION"'
) ENGINE=Mroonga DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `migrations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `batch` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `model_has_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `model_has_permissions` (
  `permission_id` bigint unsigned NOT NULL,
  `model_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `model_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`permission_id`,`model_id`,`model_type`),
  KEY `model_has_permissions_model_id_model_type_index` (`model_id`,`model_type`),
  CONSTRAINT `model_has_permissions_permission_id_foreign` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `model_has_roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `model_has_roles` (
  `role_id` bigint unsigned NOT NULL,
  `model_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `model_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`role_id`,`model_id`,`model_type`),
  KEY `model_has_roles_model_id_model_type_index` (`model_id`,`model_type`),
  CONSTRAINT `model_has_roles_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `notification_types`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `notification_types` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `model` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `route` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `folder_relation` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `event` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `default_notify` tinyint(1) NOT NULL DEFAULT '1',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `notification_types_name_unique` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `notification_user`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `notification_user` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `notification_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` bigint unsigned NOT NULL,
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `notification_user_notification_id_user_id_unique` (`notification_id`,`user_id`),
  KEY `notification_user_user_id_foreign` (`user_id`),
  CONSTRAINT `notification_user_notification_id_foreign` FOREIGN KEY (`notification_id`) REFERENCES `notifications` (`id`) ON DELETE CASCADE,
  CONSTRAINT `notification_user_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `notifications` (
  `id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `notifiable_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `notifiable_id` bigint unsigned NOT NULL,
  `data` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `notifications_notifiable_type_notifiable_id_index` (`notifiable_type`,`notifiable_id`),
  KEY `notifications_tenant_id_index` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `organizations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `organizations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `org_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '組織ID (ユーザー入力 / AD/LDAP識別子)',
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `abbreviation` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sort_order` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ad_last_synced_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `_lft` int unsigned NOT NULL DEFAULT '0',
  `_rgt` int unsigned NOT NULL DEFAULT '0',
  `parent_id` int unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `organizations_org_id_unique` (`org_id`),
  KEY `organizations__lft__rgt_parent_id_index` (`_lft`,`_rgt`,`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `password_reset_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `password_reset_tokens` (
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `permissions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `guard_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `permissions_name_guard_name_unique` (`name`,`guard_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `personal_access_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `personal_access_tokens` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tokenable_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tokenable_id` bigint unsigned NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `abilities` text COLLATE utf8mb4_unicode_ci,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `issued_by` bigint unsigned DEFAULT NULL,
  `stopped_at` timestamp NULL DEFAULT NULL,
  `stopped_by` bigint unsigned DEFAULT NULL,
  `stop_reason` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `personal_access_tokens_token_unique` (`token`),
  KEY `personal_access_tokens_tokenable_type_tokenable_id_index` (`tokenable_type`,`tokenable_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `role_folder_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `role_folder_permissions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `role_id` bigint unsigned NOT NULL,
  `folder_id` bigint unsigned NOT NULL,
  `modifier_id` bigint unsigned DEFAULT NULL,
  `permission` enum('read','write','inspect','approve','admin','notify_on','notify_off') COLLATE utf8mb4_unicode_ci NOT NULL,
  `notification_type_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_role_folder_notification_permission` (`role_id`,`folder_id`,`notification_type_id`,`permission`),
  KEY `role_folder_permissions_folder_id_foreign` (`folder_id`),
  KEY `role_folder_permissions_modifier_id_foreign` (`modifier_id`),
  KEY `role_folder_permissions_notification_type_id_foreign` (`notification_type_id`),
  CONSTRAINT `role_folder_permissions_folder_id_foreign` FOREIGN KEY (`folder_id`) REFERENCES `folders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `role_folder_permissions_modifier_id_foreign` FOREIGN KEY (`modifier_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `role_folder_permissions_notification_type_id_foreign` FOREIGN KEY (`notification_type_id`) REFERENCES `notification_types` (`id`) ON DELETE SET NULL,
  CONSTRAINT `role_folder_permissions_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `role_has_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `role_has_permissions` (
  `permission_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`permission_id`,`role_id`),
  KEY `role_has_permissions_role_id_foreign` (`role_id`),
  CONSTRAINT `role_has_permissions_permission_id_foreign` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `role_has_permissions_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `role_tag`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `role_tag` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `role_id` bigint unsigned NOT NULL,
  `tag_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `role_tag_role_id_tag_id_unique` (`role_id`,`tag_id`),
  KEY `role_tag_tag_id_foreign` (`tag_id`),
  CONSTRAINT `role_tag_role_id_foreign` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `role_tag_tag_id_foreign` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `roles` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `guard_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `abbreviation` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `roles_name_guard_name_unique` (`name`,`guard_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `saved_searches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `saved_searches` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` bigint unsigned NOT NULL,
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `conditions` json NOT NULL,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_saved_search_name` (`tenant_id`,`user_id`,`name`),
  KEY `saved_searches_user_id_foreign` (`user_id`),
  KEY `idx_saved_search_owner` (`tenant_id`,`user_id`),
  CONSTRAINT `saved_searches_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `search_keywords`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `search_keywords` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `keyword` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `lemma` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reading` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pos` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pos_sub` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `is_proper_noun` tinyint(1) NOT NULL DEFAULT '0',
  `search_count` int unsigned NOT NULL DEFAULT '1',
  `user_count` int unsigned NOT NULL DEFAULT '1',
  `last_searched_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_tenant_keyword` (`tenant_id`,`keyword`),
  KEY `idx_tenant_pos` (`tenant_id`,`pos`,`pos_sub`),
  KEY `idx_tenant_proper_noun` (`tenant_id`,`is_proper_noun`,`search_count`),
  KEY `idx_tenant_count` (`tenant_id`,`search_count`),
  FULLTEXT KEY `ft_keyword` (`keyword`) COMMENT 'tokenizer "TokenBigramSplitSymbolAlphaDigit", index_flags "WITH_SECTION|WITH_POSITION"'
) ENGINE=Mroonga DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `search_queries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `search_queries` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `query_text` varchar(512) COLLATE utf8mb4_unicode_ci NOT NULL,
  `embedding` blob,
  `search_count` int unsigned NOT NULL DEFAULT '1',
  `user_count` int unsigned NOT NULL DEFAULT '1',
  `last_searched_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_tenant_query` (`tenant_id`,`query_text`),
  KEY `idx_tenant_count` (`tenant_id`,`search_count`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `search_query_words`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `search_query_words` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `query_id` bigint unsigned NOT NULL,
  `word` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sqw_query` (`query_id`),
  KEY `idx_word_query` (`word`,`query_id`),
  FULLTEXT KEY `ft_word` (`word`) COMMENT 'tokenizer "TokenBigramSplitSymbolAlphaDigit", index_flags "WITH_SECTION|WITH_POSITION"'
) ENGINE=Mroonga DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tags`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tags` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ledger_define_id` int unsigned NOT NULL,
  `folder_id` int unsigned NOT NULL,
  `creator_id` int unsigned NOT NULL,
  `modifier_id` int unsigned NOT NULL,
  `name` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `source` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'user',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `tags_ledger_define_id_index` (`ledger_define_id`),
  KEY `tags_folder_id_index` (`folder_id`),
  KEY `tags_creator_id_index` (`creator_id`),
  KEY `tags_modifier_id_index` (`modifier_id`),
  KEY `tags_name_index` (`name`),
  KEY `tags_tenant_id_foreign` (`tenant_id`),
  KEY `tags_define_source_index` (`ledger_define_id`,`source`),
  CONSTRAINT `tags_tenant_id_foreign` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `technical_term_groups`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `technical_term_groups` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `synonyms` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `creator_id` int unsigned NOT NULL,
  `modifier_id` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `synonyms_index` (`synonyms`(100)),
  KEY `technical_term_groups_creator_id_index` (`creator_id`),
  KEY `technical_term_groups_modifier_id_index` (`modifier_id`),
  FULLTEXT KEY `synonyms` (`synonyms`) COMMENT 'tokenizer "TokenBigramSplitSymbolAlphaDigit", index_flags "WITH_SECTION|WITH_POSITION"'
) ENGINE=Mroonga DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tenants`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tenants` (
  `id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `data` json DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `user_organizations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `user_organizations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `organization_id` bigint unsigned NOT NULL,
  `is_primary` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_organizations_user_id_organization_id_unique` (`user_id`,`organization_id`),
  KEY `user_organizations_organization_id_foreign` (`organization_id`),
  CONSTRAINT `user_organizations_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `user_organizations_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `objectguid` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `chat_link` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ui_preferences` json DEFAULT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `remember_token` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `login_landing_page` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'my_portal',
  `pending_inspection_count` int unsigned NOT NULL DEFAULT '0',
  `pending_approval_count` int unsigned NOT NULL DEFAULT '0',
  `ad_last_synced_at` timestamp NULL DEFAULT NULL,
  `ignore_ad_org_sync_until` timestamp NULL DEFAULT NULL,
  `manual_sync_reason` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_unique` (`email`),
  UNIQUE KEY `users_objectguid_unique` (`objectguid`),
  KEY `users_pending_inspection_count_index` (`pending_inspection_count`),
  KEY `users_pending_approval_count_index` (`pending_approval_count`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (1,'2014_10_12_000000_create_users_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (2,'2014_10_12_100000_create_password_reset_tokens_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (3,'2019_08_19_000000_create_failed_jobs_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (4,'2019_09_15_000010_create_tenants_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (5,'2019_09_15_000020_create_domains_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (6,'2019_12_14_000001_create_personal_access_tokens_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (7,'2022_05_08_100514_create_ledgers_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (8,'2022_07_19_182854_create_ledger_defines_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (9,'2022_11_05_150517_create_folders_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (10,'2023_01_06_183200_create_ledger_diffs_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (11,'2023_01_17_201533_create_tags_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (12,'2023_09_24_101151_create_job_batches_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (13,'2024_01_21_015531_create_attached_files_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (14,'2024_06_02_120522_create_jobs_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (15,'2024_06_16_113911_create_technical_term_groups_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (16,'2024_06_30_115527_create_permission_tables',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (17,'2024_07_07_042920_create_organizations_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (18,'2024_07_07_044357_create_user_organizations_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (19,'2024_07_14_223116_create_role_tag_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (20,'2024_07_21_073339_update_model_has_roles_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (21,'2024_10_27_120147_add_description_to_permissions_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (22,'2024_10_27_120428_add_description_to_roles_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (23,'2025_01_01_220040_create_notification_types_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (24,'2025_01_01_220041_create_role_folder_permissions_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (25,'2025_02_02_112730_create_activity_log_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (26,'2025_02_02_112731_add_event_column_to_activity_log_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (27,'2025_02_02_112732_add_batch_uuid_column_to_activity_log_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (28,'2025_02_08_064448_create_notifications_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (29,'2025_02_08_064833_create_notification_user_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (30,'2025_04_28_083403_add_pending_counts_to_users_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (31,'2025_05_24_222437_create_folder_required_roles_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (32,'2025_07_28_105234_create_auto_links_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (33,'2025_07_28_105305_create_auto_link_scopes_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (34,'2025_08_30_063606_add_tenant_id_to_tenant_tables',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (35,'2025_10_11_000001_add_composite_indexes_for_tenant_queries',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (36,'2025_10_12_023802_add_scoring_features_to_tables',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (37,'2025_10_18_034730_create_ledger_chunks_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (38,'2025_11_03_014829_add_vlm_columns_to_attached_files_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (39,'2026_01_11_104237_add_chat_link_to_users_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (40,'2026_02_01_110937_add_default_sort_value_to_ledgers_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (41,'2026_02_23_001341_add_created_at_index_to_activity_log',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (42,'2026_04_28_000001_create_admin_announcements_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (43,'2026_05_01_000001_add_abbreviation_to_organizations_and_roles',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (44,'2026_05_01_000002_add_confidentiality_to_folders_and_ledger_defines',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (45,'2026_06_13_000001_create_search_keywords_tables',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (46,'2026_07_07_124813_add_embedding_to_search_queries',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (47,'2026_07_12_012016_create_saved_searches_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (48,'2026_07_16_000001_create_folder_view_histories_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (49,'2026_07_18_000001_create_favorite_folders_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (50,'2026_07_18_193100_add_tenant_id_to_notifications_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (51,'2026_07_24_235620_update_activity_log_for_v5',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (52,'2026_07_29_124628_create_activity_group_reviews_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (53,'2026_08_15_000001_add_retry_columns_to_attached_files_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (54,'2026_08_29_000001_add_vlm_consensus_score_to_attached_files_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (55,'2026_08_30_120000_create_bi_activity_transfer_watermarks_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (56,'2026_09_04_000001_create_ledger_deletions_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (57,'2026_09_23_000001_purge_public_ledger_export_files',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (58,'2026_09_23_000002_repurpose_view_activity_logs_as_audit',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (59,'2026_09_25_000001_add_ledger_transfer_settings',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (60,'2026_09_27_000001_add_changed_at_to_ledgers',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (61,'2026_09_27_000002_alter_ledger_deletions_deleted_at_precision',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (62,'2026_09_27_000003_add_import_columns_to_ledger_diffs',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (63,'2026_09_27_000004_create_ledger_imports_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (64,'2026_09_27_000005_create_ledger_import_attachments_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (65,'2026_09_27_000006_add_progress_columns_to_ledger_imports',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (66,'2026_09_27_000007_add_import_notification_types',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (67,'2026_09_27_000008_add_rag_batch_id_to_ledger_imports',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (68,'2026_09_28_000001_add_reuse_columns_to_ledger_import_attachments',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (69,'2026_10_03_000001_add_import_attach_notification_type',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (70,'2026_10_04_000001_add_ui_preferences_to_users_table',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (71,'2026_10_25_000001_add_choices_to_ledger_define_columns',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (72,'2026_11_03_000001_add_next_column_id_to_ledger_defines',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (73,'2026_12_05_000001_add_define_tenant_indexes_to_ledgers',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (74,'2026_12_12_000001_create_ledger_identity_values_tables',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (75,'2026_12_26_000001_add_issue_and_stop_to_personal_access_tokens_table',1);
