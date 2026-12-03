-- 2CAM Property Hub 0.14.72 · Diseño primero, conexión después: roles de puerta independientes de la marca.
-- Aditiva e idempotente. Aplica a Property Node y Edge Agent (no a Central).
-- Un área declara si tiene control de acceso; cada puerta (acceso Property) declara su papel
-- (entrada principal, acceso de visitantes, emite credenciales, apertura desde la app) sin importar
-- si detrás hay UniFi, ZKTeco, un relé u otro sistema.
SET NAMES utf8mb4;

ALTER TABLE bh_areas
  ADD COLUMN IF NOT EXISTS access_control ENUM('none','controlled') NOT NULL DEFAULT 'none' AFTER is_reservable;

ALTER TABLE bh_access_points
  ADD COLUMN IF NOT EXISTS is_main_entrance TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS visitor_access TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS issues_credentials TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN IF NOT EXISTS app_open TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN IF NOT EXISTS credential_config_json TEXT NULL;

-- Las áreas que ya tienen una puerta asignada quedan como controladas.
UPDATE bh_areas a SET a.access_control='controlled'
 WHERE a.access_control='none' AND EXISTS (SELECT 1 FROM bh_access_points ap WHERE ap.area_id=a.id AND ap.status<>'disabled');

-- La marca "puerta de visitantes" de UniFi pasa a ser un rol de la puerta.
UPDATE bh_access_points SET is_main_entrance=1, visitor_access=1
 WHERE capabilities_json IS NOT NULL AND JSON_VALID(capabilities_json) AND JSON_EXTRACT(capabilities_json,'$.unifi_visitor_default')=true;

ALTER TABLE bh_cowork_settings
  ADD COLUMN IF NOT EXISTS zk_host_pin VARCHAR(30) NULL AFTER whatsapp_config_encrypted,
  ADD COLUMN IF NOT EXISTS zk_dept_code VARCHAR(30) NULL AFTER zk_host_pin,
  ADD COLUMN IF NOT EXISTS card_number_digits TINYINT UNSIGNED NOT NULL DEFAULT 8 AFTER zk_dept_code;

ALTER TABLE bh_cowork_access_identities
  ADD COLUMN IF NOT EXISTS card_number VARCHAR(40) NULL AFTER pin_encrypted;

-- Credenciales por sistema de una reserva o de un pase del día (una por marca).
CREATE TABLE IF NOT EXISTS bh_cowork_credentials (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installation_id BIGINT UNSIGNED NOT NULL,
  public_uuid CHAR(36) NOT NULL,
  owner_type ENUM('booking','day_pass') NOT NULL,
  owner_id BIGINT UNSIGNED NOT NULL,
  person_id BIGINT UNSIGNED NULL,
  vendor VARCHAR(30) NOT NULL,
  kind ENUM('qr','app') NOT NULL DEFAULT 'qr',
  card_number VARCHAR(40) NULL,
  external_id VARCHAR(120) NULL,
  command_uuid CHAR(36) NULL,
  status ENUM('pending','synced','warning','error','revoked') NOT NULL DEFAULT 'pending',
  qr_path VARCHAR(255) NULL,
  qr_mime VARCHAR(40) NULL,
  doors_json TEXT NULL,
  valid_from DATETIME NULL,
  valid_until DATETIME NULL,
  error VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bh_cowork_credential (installation_id,owner_type,owner_id,vendor),
  UNIQUE KEY uq_bh_cowork_credential_card (installation_id,vendor,card_number),
  KEY ix_bh_cowork_credential_person (installation_id,person_id,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
