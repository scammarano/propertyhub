# Property Hub 0.14.66 — Conector UniFi Access / Protect

## Resumen

UniFi pasa de conector `planned` a **beta operativo**. Sigue el mismo contrato que ZKBio: Property Hub es el modelo de negocio y el Property Edge Agent habla localmente con la consola UniFi. El token de Access y la API Key de Protect se guardan cifrados en el Edge y nunca viajan al Node ni a Central.

```text
Property App / Portal ── Property Node ──(cola bh_edge_commands, HTTPS saliente)── Property Edge ── Consola UniFi
                              ▲                                                         │
                              └──────────── api/edge/v1/access-events.php ◄─────────────┘ (bitácora door_openings)
```

## Funciones

| Función | Detalle |
| --- | --- |
| Configuración Edge | Pantalla **UniFi · Access / Protect**: URL de Access (puerto 12445 por defecto), API Token, URL/API Key de Protect, verificación TLS opcional. Prueba de conexión y lectura de inventario sin escribir en UniFi. |
| Inventario | `unifi.access.inventory` → puertas, hubs y lectores en `bh_external_objects`. Clasifica hubs (UAH, EAH, Hub Door…) y lectores (G3, G3 Pro, Intercom…). |
| Adopción de puertas | Cada puerta UniFi se vuelve acceso Property con ruta `vendor_api` primaria, binding `unifi_access` y autenticador Property App. Se ubica en oficina, piso o área. "Adoptar todas" para arrancar rápido. |
| Apertura remota | `unifi.access.unlock` (`PUT /doors/{id}/unlock`) con `actor_name` = persona que abre. `AccessOpenRouter` elige ZKBio o UniFi según la ruta primaria de la puerta; la Property App, el visor de cámaras y el portal no cambian. |
| Visitantes con QR | Al crear una invitación, el Node encola `unifi.access.visitor.provision`. Puertas: las marcadas **puerta de visitantes** (recepción/principal) + las ubicadas en la unidad anfitriona. El Edge crea/actualiza el visitante con su horario, asigna el QR (Access ≥ 3.3.10), lo descarga y lo devuelve; el Node guarda la imagen en `storage/uploads/unifi-visitor-qr/` y la muestra al anfitrión en *Visitantes*. La imagen no se conserva en la cola de comandos. Revocación con `unifi.access.visitor.revoke`. |
| Bitácora | El worker Edge lee `door_openings` cada ~20 s (cursor con 5 s de solape) y la envía al Node; `bh_access_events` deduplica por `external_event_id`. Aperturas de Property Hub se correlacionan con su `bh_access_commands` (`matched_command`); los QR de visitantes se asocian a la unidad de la invitación. |
| Cámaras Protect | `unifi.protect.import` crea fuentes de video Edge (`unifi-protect://…`) con su URL RTSPS; snapshot y prueba usan la Integration API en lugar de ONVIF. Los lectores con cámara (G3 Pro) aparecen como cámaras. En el Node, **Cámaras ↔ puertas** sugiere y crea `bh_camera_access_links` por nombre ("Oficina 2 - Entry" ↔ "Oficina 2"). |

## Cambios técnicos

- Nuevos: `UniFiAccessClient`, `UniFiProtectClient`, `UniFiEdgeService` (Edge), `UniFiAccessOperationalService` y `AccessOpenRouter` (Node), endpoint `public/api/edge/v1/access-events.php`, vistas `edge/unifi-lab` y `admin/unifi-lab`.
- `EdgeNodeService`: cola genérica para `zkbio.*` y `unifi.*`; `RETRYABLE_COMMANDS` centraliza qué comandos se reencolan si el Edge cae (los físicos nunca se reintentan solos).
- `EdgeNodeClient`: despacho de `unifi.*`, telemetría `unifi` en el heartbeat y `pushAccessEvents()`.
- Worker Edge: lectura periódica de la bitácora UniFi.
- `DesiredConnectorPolicy::canonical`: `ubiquiti`, `unifi_access`, `unifi_protect` → `unifi`.
- Migración `0047_unifi_access_protect_connector.sql` (Node y Edge, aditiva): `bh_invitations.external_credential_path/mime/revoked_at` e índices de búsqueda.
- Corrección: `ResidentRepository::installationId()` faltaba y rompía los controles Cámara ↔ Acceso de 0.14.65.

## Pruebas realizadas

Prueba de extremo a extremo con dos instalaciones reales (Node + Edge, MariaDB, HTTP Edge → Node) contra un simulador de la consola UniFi: provisión Node → Edge, prueba de conexión, inventario, adopción, QR de visitante, apertura remota confirmada y correlacionada, bitácora con deduplicación, importación Protect con snapshot, sincronización de cámaras al Node, enlace cámara ↔ puerta, visor con apertura UniFi y revocación.

## Pendiente de validar en la consola real

1. Forma exacta de `/system/logs` y de `/devices` en la versión instalada de Access (el cliente es tolerante, pero hay que confirmarlo).
2. Permisos mínimos del API Token.
3. Que el gateway de medios del Edge consuma el RTSPS de Protect (certificado autofirmado).
4. Firmware pendiente en los hubs de las Oficinas 2, 3 y 4 antes de la puesta en marcha.

## Fuera de alcance

Usuarios/credenciales permanentes de residentes en UniFi, políticas de acceso sincronizadas, UniFi Network/hotspot, y la integración con Reservas (se define en la siguiente etapa).
