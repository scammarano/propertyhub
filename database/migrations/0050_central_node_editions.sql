-- 2CAM Property Hub 0.14.68 · Ediciones del Property Node en Property Hub Central.
-- Aditiva e idempotente. Aplica solo a Central.
-- El expediente guarda la edición elegida; al registrarse, pasa a metadata_json.node_edition
-- de bh_repo_installations y viaja al Node en el manifiesto firmado.
SET NAMES utf8mb4;

ALTER TABLE bh_repo_installation_plans
  ADD COLUMN IF NOT EXISTS node_edition VARCHAR(30) NOT NULL DEFAULT 'residential' AFTER installation_type;
