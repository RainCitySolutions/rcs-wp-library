CREATE TABLE `wp_zrmqa5_rcs_wp_cookie` (
  `hash_key` varchar(64) NOT NULL,
  `expires` bigint NOT NULL,
  `value` longtext NOT NULL,
  PRIMARY KEY  (`hash_key`),
  KEY `expires` (`expires`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
