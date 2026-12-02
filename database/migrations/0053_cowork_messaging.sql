-- 2CAM Property Hub 0.14.71 · Mensajería del Cowork (estructura para WhatsApp/chatbot) y estadísticas.
-- Aditiva e idempotente. Aplica a Property Node y Edge Agent (no a Central).
-- Eventos -> plantillas por audiencia (miembro, cliente, staff, comunidad) y canal (in_app, whatsapp, email)
-- -> mensajes en bandeja/salida. Los mensajes entrantes (miembros y staff) quedan listos para el chatbot.
SET NAMES utf8mb4;

ALTER TABLE bh_cowork_settings
  ADD COLUMN IF NOT EXISTS reminder_minutes INT UNSIGNED NOT NULL DEFAULT 30 AFTER portal_booking_days_ahead,
  ADD COLUMN IF NOT EXISTS ending_minutes INT UNSIGNED NOT NULL DEFAULT 10 AFTER reminder_minutes,
  ADD COLUMN IF NOT EXISTS low_hours_threshold DECIMAL(6,2) NOT NULL DEFAULT 2 AFTER ending_minutes,
  ADD COLUMN IF NOT EXISTS staff_summary_hour TINYINT UNSIGNED NOT NULL DEFAULT 7 AFTER low_hours_threshold,
  ADD COLUMN IF NOT EXISTS auto_complete_bookings TINYINT(1) NOT NULL DEFAULT 1 AFTER staff_summary_hour,
  ADD COLUMN IF NOT EXISTS whatsapp_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER auto_complete_bookings,
  ADD COLUMN IF NOT EXISTS whatsapp_provider VARCHAR(40) NULL AFTER whatsapp_enabled,
  ADD COLUMN IF NOT EXISTS whatsapp_config_encrypted TEXT NULL AFTER whatsapp_provider;

-- Personal del cowork que recibe avisos (recepción, administración, mantenimiento…).
CREATE TABLE IF NOT EXISTS bh_cowork_staff_contacts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installation_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(160) NOT NULL,
  role_label VARCHAR(80) NULL,
  phone VARCHAR(50) NULL,
  email VARCHAR(190) NULL,
  local_user_id BIGINT UNSIGNED NULL,
  events_json TEXT NULL,
  can_use_chatbot TINYINT(1) NOT NULL DEFAULT 1,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY ix_bh_cowork_staff_phone (installation_id,phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bh_cowork_message_templates (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installation_id BIGINT UNSIGNED NOT NULL,
  event_code VARCHAR(60) NOT NULL,
  audience ENUM('member','client','staff','community') NOT NULL,
  channel ENUM('in_app','whatsapp','email') NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  subject VARCHAR(190) NULL,
  body TEXT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bh_cowork_template (installation_id,event_code,audience,channel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bh_cowork_announcements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installation_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(190) NOT NULL,
  body TEXT NOT NULL,
  channels VARCHAR(60) NOT NULL DEFAULT 'in_app',
  recipients INT UNSIGNED NOT NULL DEFAULT 0,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mensajes salientes y bandeja in-app.
CREATE TABLE IF NOT EXISTS bh_cowork_messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installation_id BIGINT UNSIGNED NOT NULL,
  event_code VARCHAR(60) NOT NULL,
  audience ENUM('member','client','staff','community') NOT NULL,
  channel ENUM('in_app','whatsapp','email') NOT NULL,
  recipient_person_id BIGINT UNSIGNED NULL,
  recipient_staff_id BIGINT UNSIGNED NULL,
  recipient_name VARCHAR(190) NULL,
  recipient_phone VARCHAR(50) NULL,
  recipient_email VARCHAR(190) NULL,
  client_id BIGINT UNSIGNED NULL,
  booking_id BIGINT UNSIGNED NULL,
  invoice_id BIGINT UNSIGNED NULL,
  announcement_id BIGINT UNSIGNED NULL,
  subject VARCHAR(190) NULL,
  body TEXT NOT NULL,
  status ENUM('queued','sent','failed','skipped','expired') NOT NULL DEFAULT 'queued',
  scheduled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NULL,
  sent_at DATETIME NULL,
  read_at DATETIME NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  error VARCHAR(255) NULL,
  provider_message_id VARCHAR(120) NULL,
  dedupe_key VARCHAR(190) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bh_cowork_message_dedupe (installation_id,dedupe_key),
  KEY ix_bh_cowork_message_queue (installation_id,status,channel,scheduled_at),
  KEY ix_bh_cowork_message_person (installation_id,recipient_person_id,channel,read_at),
  KEY ix_bh_cowork_message_staff (installation_id,recipient_staff_id,channel,read_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mensajes entrantes (WhatsApp/chatbot) de miembros y staff.
CREATE TABLE IF NOT EXISTS bh_cowork_inbound_messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  installation_id BIGINT UNSIGNED NOT NULL,
  channel ENUM('whatsapp','in_app','web') NOT NULL DEFAULT 'whatsapp',
  sender_phone VARCHAR(50) NULL,
  sender_name VARCHAR(190) NULL,
  sender_kind ENUM('member','staff','unknown') NOT NULL DEFAULT 'unknown',
  person_id BIGINT UNSIGNED NULL,
  staff_contact_id BIGINT UNSIGNED NULL,
  body TEXT NULL,
  provider_message_id VARCHAR(120) NULL,
  payload_json MEDIUMTEXT NULL,
  status ENUM('new','handled','ignored') NOT NULL DEFAULT 'new',
  intent VARCHAR(60) NULL,
  reply_message_id BIGINT UNSIGNED NULL,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bh_cowork_inbound_provider (installation_id,provider_message_id),
  KEY ix_bh_cowork_inbound_status (installation_id,status,received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
