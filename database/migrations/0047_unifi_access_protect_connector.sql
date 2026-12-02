-- 2CAM Property Hub 0.14.66 · Conector UniFi Access / Protect.
-- Aditiva e idempotente. Aplica a Property Node y Edge Agent (no a Central).
-- La credencial QR del visitante UniFi se guarda como archivo local del Node; la tabla
-- solo conserva la ruta relativa, su tipo MIME y la fecha de revocación.
SET NAMES utf8mb4;

ALTER TABLE bh_invitations
  ADD COLUMN IF NOT EXISTS external_credential_path VARCHAR(255) NULL AFTER external_response_json,
  ADD COLUMN IF NOT EXISTS external_credential_mime VARCHAR(40) NULL AFTER external_credential_path,
  ADD COLUMN IF NOT EXISTS external_revoked_at DATETIME NULL AFTER external_credential_mime;

CREATE INDEX IF NOT EXISTS ix_bh_invitation_external_id ON bh_invitations (installation_id,external_provider,external_id);
CREATE INDEX IF NOT EXISTS ix_bh_access_event_source_date ON bh_access_events (installation_id,source_system,event_time);
