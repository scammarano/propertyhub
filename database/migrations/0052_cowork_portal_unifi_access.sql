-- 2CAM Property Hub 0.14.70 · Mi Espacio (portal de miembros Cowork) y acceso UniFi del módulo Cowork.
-- Aditiva e idempotente. Aplica a Property Node y Edge Agent (no a Central).
SET NAMES utf8mb4;

-- Nuevo tipo de cuenta local: miembro de un cliente Cowork (no es residente).
ALTER TABLE bh_local_users
  MODIFY COLUMN user_type ENUM('superadmin','admin','security','operator','resident','service','cowork_member') NOT NULL;

ALTER TABLE bh_cowork_settings
  ADD COLUMN IF NOT EXISTS access_margin_minutes INT UNSIGNED NOT NULL DEFAULT 15 AFTER room_hourly_rate,
  ADD COLUMN IF NOT EXISTS booking_qr_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER access_margin_minutes,
  ADD COLUMN IF NOT EXISTS member_sync_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER booking_qr_enabled,
  ADD COLUMN IF NOT EXISTS member_pin_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER member_sync_enabled,
  ADD COLUMN IF NOT EXISTS portal_cancel_minutes INT UNSIGNED NOT NULL DEFAULT 60 AFTER member_pin_enabled,
  ADD COLUMN IF NOT EXISTS portal_max_booking_hours DECIMAL(5,2) NOT NULL DEFAULT 4 AFTER portal_cancel_minutes,
  ADD COLUMN IF NOT EXISTS portal_booking_days_ahead INT UNSIGNED NOT NULL DEFAULT 30 AFTER portal_max_booking_hours;

-- Origen de la reserva y credencial QR (visitante UniFi) de cada reserva.
ALTER TABLE bh_cowork_bookings
  ADD COLUMN IF NOT EXISTS source ENUM('staff','portal','chatbot','api') NOT NULL DEFAULT 'staff' AFTER status,
  ADD COLUMN IF NOT EXISTS access_status ENUM('none','pending','synced','warning','error','revoked') NOT NULL DEFAULT 'none' AFTER source,
  ADD COLUMN IF NOT EXISTS access_external_id VARCHAR(120) NULL AFTER access_status,
  ADD COLUMN IF NOT EXISTS access_command_uuid CHAR(36) NULL AFTER access_external_id,
  ADD COLUMN IF NOT EXISTS access_error VARCHAR(255) NULL AFTER access_command_uuid,
  ADD COLUMN IF NOT EXISTS access_qr_path VARCHAR(255) NULL AFTER access_error,
  ADD COLUMN IF NOT EXISTS access_qr_mime VARCHAR(40) NULL AFTER access_qr_path,
  ADD COLUMN IF NOT EXISTS access_revoked_at DATETIME NULL AFTER access_qr_mime,
  ADD COLUMN IF NOT EXISTS public_uuid CHAR(36) NULL AFTER booking_code;

CREATE INDEX IF NOT EXISTS ix_bh_cowork_booking_person ON bh_cowork_bookings (installation_id,person_id,starts_at);
CREATE INDEX IF NOT EXISTS ix_bh_cowork_booking_access ON bh_cowork_bookings (installation_id,access_status);

-- Identidad permanente de un miembro en UniFi Access (usuario + política + horario + PIN).
CREATE TABLE IF NOT EXISTS bh_cowork_access_identities (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installation_id BIGINT UNSIGNED NOT NULL,
  person_id BIGINT UNSIGNED NOT NULL,
  provider VARCHAR(30) NOT NULL DEFAULT 'unifi',
  desired_state ENUM('active','disabled') NOT NULL DEFAULT 'active',
  sync_status ENUM('pending','synced','error','disabled') NOT NULL DEFAULT 'pending',
  external_user_id VARCHAR(120) NULL,
  external_policy_id VARCHAR(120) NULL,
  external_schedule_id VARCHAR(120) NULL,
  pin_encrypted TEXT NULL,
  doors_json TEXT NULL,
  schedule_json TEXT NULL,
  contracts_json TEXT NULL,
  command_uuid CHAR(36) NULL,
  last_error VARCHAR(255) NULL,
  synced_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bh_cowork_identity (installation_id,person_id,provider),
  CONSTRAINT fk_bh_cowork_identity_person FOREIGN KEY (person_id) REFERENCES bh_people(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pase QR del día para miembros con contrato (visitante UniFi válido en el horario del contrato).
CREATE TABLE IF NOT EXISTS bh_cowork_day_passes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installation_id BIGINT UNSIGNED NOT NULL,
  public_uuid CHAR(36) NOT NULL,
  person_id BIGINT UNSIGNED NOT NULL,
  client_id BIGINT UNSIGNED NOT NULL,
  contract_id BIGINT UNSIGNED NULL,
  pass_date DATE NOT NULL,
  starts_at DATETIME NOT NULL,
  ends_at DATETIME NOT NULL,
  access_status ENUM('none','pending','synced','warning','error','revoked') NOT NULL DEFAULT 'pending',
  access_external_id VARCHAR(120) NULL,
  access_command_uuid CHAR(36) NULL,
  access_error VARCHAR(255) NULL,
  access_qr_path VARCHAR(255) NULL,
  access_qr_mime VARCHAR(40) NULL,
  access_revoked_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bh_cowork_day_pass (installation_id,person_id,pass_date),
  CONSTRAINT fk_bh_cowork_day_pass_person FOREIGN KEY (person_id) REFERENCES bh_people(id) ON DELETE CASCADE,
  CONSTRAINT fk_bh_cowork_day_pass_client FOREIGN KEY (client_id) REFERENCES bh_cowork_clients(id) ON DELETE CASCADE,
  CONSTRAINT fk_bh_cowork_day_pass_contract FOREIGN KEY (contract_id) REFERENCES bh_cowork_contracts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
