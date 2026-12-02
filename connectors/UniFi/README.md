# Conector Ubiquiti UniFi

## Estado

- Versión del conector: **0.2.0**
- Ciclo de vida: **beta** (desde Property Hub 0.14.66)
- Dominios: access, video (network planificado)
- Destino de conexión: **la consola UniFi** (UniFi OS: UCG, UDM, UNVR, Cloud Key…), nunca los hubs o lectores directamente.

## Arquitectura

```text
Property Node (modelo de negocio)
      ↕ cola de comandos + eventos (HTTPS saliente desde el Edge)
Property Edge Agent (LAN del edificio, guarda los secretos cifrados)
      ↓ UniFi Access API  (https://<consola>:12445/api/v1/developer, API Token)
      ↓ UniFi Protect Integration API (https://<consola>/proxy/protect/integration, API Key)
Consola UniFi → hubs, lectores G3/G3 Pro, cámaras G5…
```

## Capacidades operativas (0.2.0)

| Capacidad | Cómo funciona |
| --- | --- |
| Inventario | `unifi.access.inventory`: puertas, hubs y lectores → `bh_external_objects`. |
| Adopción de puertas | Cada puerta UniFi se vuelve un `bh_access_points` con ruta `vendor_api` primaria. |
| Apertura remota | `unifi.access.unlock` → `PUT /doors/{id}/unlock`, correlacionada en `bh_access_commands`. La Property App y el visor de cámaras usan `AccessOpenRouter`, que elige ZKBio o UniFi según la puerta. |
| Visitantes con QR | Una invitación Property crea un visitante UniFi con horario y puertas (las marcadas "de visitantes" + las de la unidad anfitriona), le asigna QR (Access ≥ 3.3.10) y el Node guarda la imagen para el anfitrión. Revocación con `unifi.access.visitor.revoke`. |
| Bitácora | El worker Edge lee `door_openings` cada ~20 s y la envía a `api/edge/v1/access-events.php` → `bh_access_events` (deduplicado). |
| Cámaras Protect | `unifi.protect.import` crea fuentes de video Edge con su URL RTSPS y snapshots por la Integration API. Los lectores con cámara (G3 Pro) aparecen como cámaras y se enlazan por nombre con su puerta (`bh_camera_access_links`). |

## Configuración

1. En Central/Node, habilitar el conector `unifi` en **Sistemas conectados**.
2. En el Edge, **UniFi · Access / Protect**: URL de la consola, API Token de Access y API Key de Protect.
3. En el Node, **UniFi · Access / Protect**: actualizar inventario, adoptar y ubicar puertas, marcar la recepción como puerta de visitantes, importar cámaras y aceptar los enlaces cámara ↔ puerta.

## Requisitos verificados antes de stable

1. Validar contra la consola real (versión de Access, permisos del token, formato de `/system/logs`).
2. Confirmar que el RTSPS de Protect es consumible por el gateway de medios del Edge.
3. Pruebas de desconexión del Edge, token inválido y reintentos.

## Privacidad

Token y API Key permanecen cifrados en el Edge. El Node recibe solo inventario, resultados, eventos y la imagen QR de cada invitación. Central solo ve versión, capacidades y salud.

## Documentación relacionada

- [UniFi Access / Protect en 0.14.66](../../docs/UNIFI_ACCESS_PROTECT_CONNECTOR_0.14.66.md)
- [Conectores e integraciones](../../docs/readme/README_15_CONECTORES_E_INTEGRACIONES.md)
- [Seguridad y auditoría](../../docs/readme/README_17_SEGURIDAD_AUDITORIA_Y_RESPALDOS.md)
