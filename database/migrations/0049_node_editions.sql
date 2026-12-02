-- 2CAM Property Hub 0.14.68 · Ediciones del Property Node (Residencial / Cowork).
-- Aditiva e idempotente. Aplica a Property Node y Edge Agent (no a Central).
-- La edición llega desde Property Hub Central en el manifiesto; por defecto es residencial.
SET NAMES utf8mb4;

ALTER TABLE bh_installations
  ADD COLUMN IF NOT EXISTS node_edition VARCHAR(30) NOT NULL DEFAULT 'residential' AFTER installation_type,
  ADD COLUMN IF NOT EXISTS node_edition_source VARCHAR(40) NULL AFTER node_edition,
  ADD COLUMN IF NOT EXISTS node_edition_updated_at DATETIME NULL AFTER node_edition_source;
