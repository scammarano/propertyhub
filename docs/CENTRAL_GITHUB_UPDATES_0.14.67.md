# Property Hub 0.14.67 — Actualizar el Central desde GitHub

## Resumen

Property Hub Central ya no necesita subirse por FTP. En **Actualizaciones** del Central se configura el repositorio GitHub y un token de solo lectura; el Central consulta la versión publicada, descarga ese commit exacto y lo aplica con el mismo motor de actualización de los nodos (punto de reversión interno y respaldo PRE_UPDATE).

```text
GitHub (rama main o última Release)
   │  token de solo lectura, HTTPS
   ▼
Property Hub Central ── Reparación y migraciones ── publica el Core firmado
   │
   ▼
Property Nodes ──► Edge Agents        (sin cambios: siguen actualizándose desde el Central)
```

## Configuración (una sola vez)

1. En GitHub: **Settings → Developer settings → Fine-grained tokens → Generate new token**.
   - Repository access: *Only select repositories* → `scammarano/propertyhub`.
   - Permissions → Repository → **Contents: Read-only** (Metadata queda en solo lectura automáticamente).
   - Vencimiento: el que prefiera; al vencer, pegue el nuevo token en el Central.
2. En el Central: **Actualizaciones → Actualizar el Central desde GitHub**: repositorio `scammarano/propertyhub`, origen **Rama `main`** (o **Última Release** para usar solo versiones publicadas), pegue el token y guarde. El token se cifra con la APP_KEY y no se vuelve a mostrar.

## Uso

1. **Buscar versión en GitHub**: lee `VERSION.json` y `update-package.json` del commit actual de la rama/Release y lo compara con la versión instalada. No modifica nada.
2. **Instalar X en el Central**: descarga ese mismo commit (si la rama cambió entre la consulta y la instalación, se cancela), lo extrae filtrado (sin `.github/`, `.env*`, `storage/`, `resources/releases/` ni enlaces simbólicos), crea el punto de reversión y el respaldo PRE_UPDATE y aplica los archivos. Si algo falla, restaura archivos y base de datos.
3. El Central lo lleva a **Reparación y migraciones**: al ejecutarlas (con el código nuevo ya cargado) el Central publica el Core de la versión nueva y los Node lo ven en su próxima búsqueda de actualizaciones.

## Reglas de seguridad

- Solo se instala una versión **superior** a la instalada (las versiones publicadas son inmutables).
- El paquete debe declarar `central` en `target_roles`.
- El token solo se envía a la API de GitHub; la descarga del ZIP usa la URL temporal firmada que entrega GitHub.
- Los Node y Edge nunca reciben el token ni hablan con GitHub.

## Cambios técnicos

- `GitHubSourceClient` (API REST de GitHub), `CentralGitHubUpdater` (configuración, consulta, descarga y extracción filtrada).
- `UpdateManager::applyCentralSourcePayload()` reutiliza snapshot, PRE_UPDATE, copia atómica y rollback del motor existente.
- Migración `0048_central_github_update_source.sql` (solo Central).
- Rutas `central-github-save`, `central-github-check`, `central-github-install`.
