-- Subcontract SCI: schema MySQL/MariaDB untuk impor phpMyAdmin.
-- Pilih database BARU yang masih kosong di phpMyAdmin, lalu gunakan menu Import.
-- Untuk database yang sudah dipakai, jangan impor file ini; biarkan Laravel menjalankan migrasi.
-- Dibangkitkan dari database/migrations/*.php (InnoDB, utf8mb4).
-- Workflow deploy akan menjalankan ProductionBootstrapSeeder untuk akun admin dan data referensi.

SET NAMES utf8mb4;

create table `users` (`id` bigint unsigned not null auto_increment primary key, `name` varchar(255) not null, `email` varchar(255) not null, `email_verified_at` timestamp null, `password` varchar(255) not null, `remember_token` varchar(100) null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `password_reset_tokens` (`email` varchar(255) not null, `token` varchar(255) not null, `created_at` timestamp null, primary key (`email`)) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `sessions` (`id` varchar(255) not null, `user_id` bigint unsigned null, `ip_address` varchar(45) null, `user_agent` text null, `payload` longtext not null, `last_activity` int not null, primary key (`id`)) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `cache` (`key` varchar(255) not null, `value` mediumtext not null, `expiration` bigint not null, primary key (`key`)) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `cache_locks` (`key` varchar(255) not null, `owner` varchar(255) not null, `expiration` bigint not null, primary key (`key`)) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `jobs` (`id` bigint unsigned not null auto_increment primary key, `queue` varchar(255) not null, `payload` longtext not null, `attempts` smallint unsigned not null, `reserved_at` int unsigned null, `available_at` int unsigned not null, `created_at` int unsigned not null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `job_batches` (`id` varchar(255) not null, `name` varchar(255) not null, `total_jobs` int not null, `pending_jobs` int not null, `failed_jobs` int not null, `failed_job_ids` longtext not null, `options` mediumtext null, `cancelled_at` int null, `created_at` int not null, `finished_at` int null, primary key (`id`)) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `failed_jobs` (`id` bigint unsigned not null auto_increment primary key, `uuid` varchar(255) not null, `connection` varchar(255) not null, `queue` varchar(255) not null, `payload` longtext not null, `exception` longtext not null, `failed_at` timestamp not null default CURRENT_TIMESTAMP) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `personal_access_tokens` (`id` bigint unsigned not null auto_increment primary key, `tokenable_type` varchar(255) not null, `tokenable_id` bigint unsigned not null, `name` text not null, `token` varchar(64) not null, `abilities` text null, `last_used_at` timestamp null, `expires_at` timestamp null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `vendors` (`id` bigint unsigned not null auto_increment primary key, `code` varchar(255) not null, `name` varchar(255) not null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `components` (`id` bigint unsigned not null auto_increment primary key, `code` varchar(255) not null, `name` varchar(255) not null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `vendor_components` (`id` bigint unsigned not null auto_increment primary key, `vendor_id` bigint unsigned not null, `component_id` bigint unsigned not null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `import_batches` (`id` bigint unsigned not null auto_increment primary key, `kind` varchar(255) not null, `status` varchar(255) not null default 'preview', `file_name` varchar(255) not null, `file_hash` varchar(64) not null, `user_id` bigint unsigned null, `preview_data` json not null, `summary` json null, `approved_at` timestamp null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `orders` (`id` bigint unsigned not null auto_increment primary key, `vendor_id` bigint unsigned not null, `component_id` bigint unsigned not null, `psheet` varchar(255) not null, `source_sheet` varchar(255) not null, `source_row` int unsigned not null, `barcode` varchar(255) null, `tooling` varchar(255) null, `style_code` varchar(255) null, `model` varchar(255) null, `style_name` varchar(255) null, `product_color` varchar(255) null, `component_color` varchar(255) null, `rp_week` varchar(255) null, `psd` varchar(255) null, `process` varchar(255) null, `compound_formula` varchar(255) null, `contract_ref` varchar(255) null, `import_batch_id` bigint unsigned not null, `active` tinyint(1) not null default '1', `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `order_sizes` (`id` bigint unsigned not null auto_increment primary key, `order_id` bigint unsigned not null, `size_code` varchar(255) not null, `header_aliases` json null, `original_qty` int unsigned null, `balance_qty` int unsigned null, `balance_state` varchar(255) not null default 'numeric', `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `compound_requirements` (`id` bigint unsigned not null auto_increment primary key, `import_batch_id` bigint unsigned not null, `vendor_id` bigint unsigned not null, `component_id` bigint unsigned not null, `tooling` varchar(255) null, `formula` varchar(255) null, `model` varchar(255) null, `color` varchar(255) null, `pairs` int unsigned null, `required_kg` decimal(12, 3) null, `source_row` int unsigned not null, `calculation_trace` json null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `compound_movements` (`id` bigint unsigned not null auto_increment primary key, `vendor_id` bigint unsigned not null, `component_id` bigint unsigned not null, `compound_requirement_id` bigint unsigned null, `movement_type` varchar(255) not null, `tooling` varchar(255) null, `formula` varchar(255) null, `model` varchar(255) null, `color` varchar(255) null, `quantity_kg` decimal(12, 3) not null, `movement_date` date not null, `reference` varchar(255) null, `notes` text null, `user_id` bigint unsigned null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `audit_logs` (`id` bigint unsigned not null auto_increment primary key, `user_id` bigint unsigned null, `action` varchar(255) not null, `entity_type` varchar(255) not null, `entity_id` bigint unsigned null, `details` json null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `order_versions` (`id` bigint unsigned not null auto_increment primary key, `order_id` bigint unsigned not null, `import_batch_id` bigint unsigned not null, `source_sheet` varchar(255) not null, `source_row` int unsigned not null, `metadata` json not null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `order_version_sizes` (`id` bigint unsigned not null auto_increment primary key, `order_version_id` bigint unsigned not null, `size_code` varchar(255) not null, `header_aliases` json null, `original_qty` int unsigned null, `balance_qty` int unsigned null, `balance_state` varchar(255) not null, `source_cells` json null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `product_models` (`id` bigint unsigned not null auto_increment primary key, `name` varchar(255) not null, `normalized_name` varchar(255) not null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `catalog_colors` (`id` bigint unsigned not null auto_increment primary key, `name` varchar(255) not null, `normalized_name` varchar(255) not null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `subcontract_contracts` (`id` bigint unsigned not null auto_increment primary key, `vendor_id` bigint unsigned not null, `component_id` bigint unsigned not null, `contract_code` varchar(255) not null, `contract_number` int unsigned null, `contract_year` smallint unsigned null, `source_reference` varchar(255) null, `status` varchar(255) not null default 'active', `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `vendor_production_records` (`id` bigint unsigned not null auto_increment primary key, `vendor_id` bigint unsigned not null, `contract_id` bigint unsigned null, `component_id` bigint unsigned not null, `model` varchar(255) not null, `color` varchar(255) not null, `status` varchar(255) not null default 'Waiting', `planned_quantity` int unsigned null, `actual_quantity` int unsigned null, `production_start_date` date null, `expected_completion_date` date null, `notes` text null, `updated_by` bigint unsigned null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `vendor_production_history` (`id` bigint unsigned not null auto_increment primary key, `production_record_id` bigint unsigned not null, `old_status` varchar(255) null, `new_status` varchar(255) not null, `actual_quantity` int unsigned null, `notes` text null, `user_id` bigint unsigned null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `vendor_daily_plans` (`id` bigint unsigned not null auto_increment primary key, `vendor_id` bigint unsigned not null, `contract_id` bigint unsigned null, `component_id` bigint unsigned not null, `model` varchar(255) not null, `color` varchar(255) not null, `plan_date` date not null, `plan_type` varchar(255) not null default 'tomorrow', `planned_quantity` int unsigned null, `priority` varchar(255) not null default 'Normal', `status` varchar(255) not null default 'Planned', `activity` text null, `notes` text null, `created_by` bigint unsigned null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `production_priorities` (`id` bigint unsigned not null auto_increment primary key, `plan_id` bigint unsigned not null, `original_priority` varchar(255) not null, `assigned_priority` varchar(255) not null, `reason` text not null, `vendor_response` text null, `responded_at` timestamp null, `assigned_by` bigint unsigned null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `compound_formulas` (`id` bigint unsigned not null auto_increment primary key, `formula_code` varchar(255) not null, `normalized_code` varchar(255) not null, `name` varchar(255) null, `active` tinyint(1) not null default '1', `notes` text null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `compound_colors` (`id` bigint unsigned not null auto_increment primary key, `name` varchar(255) not null, `normalized_name` varchar(255) not null, `active` tinyint(1) not null default '1', `notes` text null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

create table `login_attempts` (`id` bigint unsigned not null auto_increment primary key, `email` varchar(190) not null, `ip_address` varchar(45) not null, `attempts` tinyint unsigned not null default '0', `blocked_until` timestamp null, `locked_at` timestamp null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci' engine=InnoDB;

-- Tabel repository Laravel agar deploy tidak membuat ulang tabel.
CREATE TABLE `migrations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) NOT NULL,
  `batch` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kolom tambahan, indeks, dan foreign key dari migrasi.

alter table `users` add unique `users_email_unique`(`email`);

alter table `sessions` add index `sessions_user_id_index`(`user_id`);

alter table `sessions` add index `sessions_last_activity_index`(`last_activity`);

alter table `cache` add index `cache_expiration_index`(`expiration`);

alter table `cache_locks` add index `cache_locks_expiration_index`(`expiration`);

alter table `jobs` add index `jobs_queue_index`(`queue`);

alter table `failed_jobs` add index `failed_jobs_connection_queue_failed_at_index`(`connection`, `queue`, `failed_at`);

alter table `failed_jobs` add unique `failed_jobs_uuid_unique`(`uuid`);

alter table `personal_access_tokens` add index `personal_access_tokens_tokenable_type_tokenable_id_index`(`tokenable_type`, `tokenable_id`);

alter table `personal_access_tokens` add unique `personal_access_tokens_token_unique`(`token`);

alter table `personal_access_tokens` add index `personal_access_tokens_expires_at_index`(`expires_at`);

alter table `vendors` add unique `vendors_code_unique`(`code`);

alter table `components` add unique `components_code_unique`(`code`);

alter table `users` add `role` varchar(255) not null default 'read' after `password`;

alter table `users` add `vendor_id` bigint unsigned null;

alter table `users` add constraint `users_vendor_id_foreign` foreign key (`vendor_id`) references `vendors` (`id`) on delete set null;

alter table `vendor_components` add constraint `vendor_components_vendor_id_foreign` foreign key (`vendor_id`) references `vendors` (`id`) on delete cascade;

alter table `vendor_components` add constraint `vendor_components_component_id_foreign` foreign key (`component_id`) references `components` (`id`) on delete cascade;

alter table `vendor_components` add unique `vendor_components_vendor_id_component_id_unique`(`vendor_id`, `component_id`);

alter table `import_batches` add constraint `import_batches_user_id_foreign` foreign key (`user_id`) references `users` (`id`) on delete set null;

alter table `orders` add constraint `orders_vendor_id_foreign` foreign key (`vendor_id`) references `vendors` (`id`);

alter table `orders` add constraint `orders_component_id_foreign` foreign key (`component_id`) references `components` (`id`);

alter table `orders` add constraint `orders_import_batch_id_foreign` foreign key (`import_batch_id`) references `import_batches` (`id`);

alter table `orders` add unique `orders_business_source_unique`(`component_id`, `psheet`, `source_sheet`);

alter table `orders` add index `orders_psheet_index`(`psheet`);

alter table `order_sizes` add constraint `order_sizes_order_id_foreign` foreign key (`order_id`) references `orders` (`id`) on delete cascade;

alter table `order_sizes` add unique `order_sizes_order_id_size_code_unique`(`order_id`, `size_code`);

alter table `compound_requirements` add constraint `compound_requirements_import_batch_id_foreign` foreign key (`import_batch_id`) references `import_batches` (`id`);

alter table `compound_requirements` add constraint `compound_requirements_vendor_id_foreign` foreign key (`vendor_id`) references `vendors` (`id`);

alter table `compound_requirements` add constraint `compound_requirements_component_id_foreign` foreign key (`component_id`) references `components` (`id`);

alter table `compound_movements` add constraint `compound_movements_vendor_id_foreign` foreign key (`vendor_id`) references `vendors` (`id`);

alter table `compound_movements` add constraint `compound_movements_component_id_foreign` foreign key (`component_id`) references `components` (`id`);

alter table `compound_movements` add constraint `compound_movements_compound_requirement_id_foreign` foreign key (`compound_requirement_id`) references `compound_requirements` (`id`) on delete set null;

alter table `compound_movements` add constraint `compound_movements_user_id_foreign` foreign key (`user_id`) references `users` (`id`) on delete set null;

alter table `audit_logs` add constraint `audit_logs_user_id_foreign` foreign key (`user_id`) references `users` (`id`) on delete set null;

alter table `audit_logs` add index `audit_logs_entity_type_entity_id_index`(`entity_type`, `entity_id`);

alter table `order_versions` add constraint `order_versions_order_id_foreign` foreign key (`order_id`) references `orders` (`id`) on delete cascade;

alter table `order_versions` add constraint `order_versions_import_batch_id_foreign` foreign key (`import_batch_id`) references `import_batches` (`id`);

alter table `order_versions` add unique `order_versions_order_id_import_batch_id_unique`(`order_id`, `import_batch_id`);

alter table `order_version_sizes` add constraint `order_version_sizes_order_version_id_foreign` foreign key (`order_version_id`) references `order_versions` (`id`) on delete cascade;

alter table `order_version_sizes` add unique `order_version_sizes_order_version_id_size_code_unique`(`order_version_id`, `size_code`);

alter table `product_models` add unique `product_models_normalized_name_unique`(`normalized_name`);

alter table `catalog_colors` add unique `catalog_colors_normalized_name_unique`(`normalized_name`);

alter table `subcontract_contracts` add constraint `subcontract_contracts_vendor_id_foreign` foreign key (`vendor_id`) references `vendors` (`id`);

alter table `subcontract_contracts` add constraint `subcontract_contracts_component_id_foreign` foreign key (`component_id`) references `components` (`id`);

alter table `subcontract_contracts` add unique `subcontract_contracts_vendor_id_contract_code_unique`(`vendor_id`, `contract_code`);

alter table `subcontract_contracts` add index `subcontract_contracts_vendor_id_component_id_status_index`(`vendor_id`, `component_id`, `status`);

alter table `orders` add `contract_id` bigint unsigned null after `vendor_id`;

alter table `orders` add constraint `orders_contract_id_foreign` foreign key (`contract_id`) references `subcontract_contracts` (`id`) on delete set null;

alter table `compound_requirements` add `contract_id` bigint unsigned null after `vendor_id`;

alter table `compound_requirements` add constraint `compound_requirements_contract_id_foreign` foreign key (`contract_id`) references `subcontract_contracts` (`id`) on delete set null;

alter table `compound_movements` add `contract_id` bigint unsigned null after `vendor_id`;

alter table `compound_movements` add constraint `compound_movements_contract_id_foreign` foreign key (`contract_id`) references `subcontract_contracts` (`id`) on delete set null;

alter table `vendor_production_records` add constraint `vendor_production_records_vendor_id_foreign` foreign key (`vendor_id`) references `vendors` (`id`);

alter table `vendor_production_records` add constraint `vendor_production_records_contract_id_foreign` foreign key (`contract_id`) references `subcontract_contracts` (`id`) on delete set null;

alter table `vendor_production_records` add constraint `vendor_production_records_component_id_foreign` foreign key (`component_id`) references `components` (`id`);

alter table `vendor_production_records` add constraint `vendor_production_records_updated_by_foreign` foreign key (`updated_by`) references `users` (`id`) on delete set null;

alter table `vendor_production_records` add index `vendor_production_records_vendor_id_status_index`(`vendor_id`, `status`);

alter table `vendor_production_history` add constraint `vendor_production_history_production_record_id_foreign` foreign key (`production_record_id`) references `vendor_production_records` (`id`) on delete cascade;

alter table `vendor_production_history` add constraint `vendor_production_history_user_id_foreign` foreign key (`user_id`) references `users` (`id`) on delete set null;

alter table `vendor_daily_plans` add constraint `vendor_daily_plans_vendor_id_foreign` foreign key (`vendor_id`) references `vendors` (`id`);

alter table `vendor_daily_plans` add constraint `vendor_daily_plans_contract_id_foreign` foreign key (`contract_id`) references `subcontract_contracts` (`id`) on delete set null;

alter table `vendor_daily_plans` add constraint `vendor_daily_plans_component_id_foreign` foreign key (`component_id`) references `components` (`id`);

alter table `vendor_daily_plans` add constraint `vendor_daily_plans_created_by_foreign` foreign key (`created_by`) references `users` (`id`) on delete set null;

alter table `vendor_daily_plans` add index `vendor_daily_plans_vendor_id_plan_date_plan_type_index`(`vendor_id`, `plan_date`, `plan_type`);

alter table `production_priorities` add constraint `production_priorities_plan_id_foreign` foreign key (`plan_id`) references `vendor_daily_plans` (`id`) on delete cascade;

alter table `production_priorities` add constraint `production_priorities_assigned_by_foreign` foreign key (`assigned_by`) references `users` (`id`) on delete set null;

alter table `compound_formulas` add unique `compound_formulas_formula_code_unique`(`formula_code`);

alter table `compound_formulas` add unique `compound_formulas_normalized_code_unique`(`normalized_code`);

alter table `compound_colors` add unique `compound_colors_normalized_name_unique`(`normalized_name`);

alter table `compound_movements` add `lot_number` varchar(255) null;

alter table `compound_movements` add `bag_count` int unsigned null;

alter table `compound_movements` add `additional_kg` decimal(12, 3) not null default '0';

alter table `compound_movements` add `evidence_path` varchar(255) null;

alter table `compound_movements` add `ocr_text` text null;

alter table `login_attempts` add unique `login_attempts_email_unique`(`email`);

alter table `users` add `is_active` tinyint(1) not null default '1';

alter table `users` modify `role` varchar(255) not null default 'read';

INSERT INTO `migrations` (`migration`, `batch`) VALUES ('0001_01_01_000000_create_users_table', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('0001_01_01_000001_create_cache_table', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('0001_01_01_000002_create_jobs_table', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_05_144251_create_personal_access_tokens_table', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_05_150000_create_subcontract_tables', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_05_160000_create_audit_logs_table', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_05_170000_create_order_versions_table', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_05_180000_create_model_color_catalogs', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_06_090000_add_contract_production_planning', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_06_100000_backfill_source_contract_references', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_06_120000_create_compound_master_catalogs', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_11_29_190000_add_compound_delivery_evidence', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_06_220000_create_login_attempts_table', 1);
INSERT INTO `migrations` (`migration`, `batch`) VALUES ('2026_12_06_230000_repair_actor_foreign_keys', 1);

-- Data referensi awal, sama dengan ProductionBootstrapSeeder.
INSERT INTO `vendors` (`code`, `name`, `created_at`, `updated_at`) VALUES
  ('ZHENTAI', 'Zhentai', NOW(), NOW()),
  ('WASA', 'Wasa', NOW(), NOW()),
  ('KUMKANG', 'Kumkang', NOW(), NOW());

INSERT INTO `components` (`code`, `name`, `created_at`, `updated_at`) VALUES
  ('OS', 'Outsole', NOW(), NOW()),
  ('FB', 'Footbed', NOW(), NOW()),
  ('ST', 'Strap', NOW(), NOW());

INSERT INTO `vendor_components` (`vendor_id`, `component_id`)
SELECT v.id, c.id FROM `vendors` v JOIN `components` c
  ON (v.code = 'ZHENTAI' AND c.code = 'OS')
  OR (v.code = 'WASA' AND c.code IN ('FB', 'ST'))
  OR (v.code = 'KUMKANG' AND c.code = 'ST');

-- Kontrak referensi awal yang sebelumnya disiapkan oleh migrasi.
INSERT INTO `subcontract_contracts`
  (`vendor_id`, `component_id`, `contract_code`, `contract_number`, `contract_year`, `source_reference`, `status`, `created_at`, `updated_at`)
SELECT v.id, c.id, 'KK013', 13, 2026, 'KK013', 'active', NOW(), NOW()
FROM `vendors` v JOIN `components` c
  ON v.code = 'KUMKANG' AND c.code = 'ST';
