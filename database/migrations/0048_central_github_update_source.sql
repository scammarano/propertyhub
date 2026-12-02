-- 2CAM Property Hub 0.14.67 · Actualización de Property Hub Central desde GitHub.
-- Solo Central. Aditiva e idempotente. El token se guarda cifrado con la APP_KEY (AES-256-GCM).
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS bh_central_github_sources (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installation_id BIGINT UNSIGNED NOT NULL,
  repository VARCHAR(201) NOT NULL,
  mode ENUM('release','branch') NOT NULL DEFAULT 'branch',
  branch VARCHAR(120) NOT NULL DEFAULT 'main',
  include_prerelease TINYINT(1) NOT NULL DEFAULT 0,
  token_encrypted TEXT NOT NULL,
  last_checked_at DATETIME NULL,
  last_remote_ref VARCHAR(190) NULL,
  last_remote_sha CHAR(40) NULL,
  last_remote_version VARCHAR(40) NULL,
  last_installed_at DATETIME NULL,
  last_installed_sha CHAR(40) NULL,
  last_installed_version VARCHAR(40) NULL,
  last_error VARCHAR(500) NULL,
  updated_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bh_central_github_installation (installation_id),
  CONSTRAINT fk_bh_central_github_installation FOREIGN KEY (installation_id) REFERENCES bh_installations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
