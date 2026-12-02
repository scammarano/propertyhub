# Mi Espacio y acceso UniFi del Cowork · 0.14.70

## Mi Espacio (portal de miembros)

- Es una cuenta local de tipo `cowork_member` (rol `MEMBER`), distinta de los residentes. Solo puede usar las rutas `mi-espacio*`; cualquier otra ruta lo devuelve a su inicio.
- **Alta**: ficha del cliente → miembros → sobre ✉️ (*Invitar a Mi Espacio*).
  - Se genera un enlace de activación que vence en 48 horas y sirve una sola vez.
  - Si el correo saliente está configurado, se envía por correo.
  - Si no, el enlace se muestra para copiarlo o enviarlo por WhatsApp.
- **Lo que ve el miembro**:
  - **Inicio**: horas de sala disponibles, próximas reservas, **QR de hoy** (pase del día) y su **PIN** (oculto, se muestra al tocar).
  - **Reservar**: busca salas libres por fecha, hora, duración y número de personas. Muestra el cálculo (horas incluidas que usa y lo que se cobra) y luego confirma.
  - **Mis reservas**: el QR de cada reserva y la opción de cancelar (hasta N minutos antes). Los titulares y administradores ven también las reservas de su empresa.
  - **Calendario**: la semana de cada sala. Ve sus propias reservas y la ocupación de las demás sin nombres de otros clientes.
  - **Facturas**: solo para los roles titular, administrador y facturación.
- **Límites** (en *Acceso y Mi Espacio*): duración máxima por reserva, días de anticipación y minutos mínimos para cancelar.

## UniFi Access

| Credencial | Para quién | Qué crea en UniFi | Puertas | Vigencia |
|---|---|---|---|---|
| Usuario permanente + PIN | Miembros de clientes con contrato **mensual** vigente (no oficina virtual) | Usuario, horario y política | Principales + puerta de su oficina | Horario y días del contrato |
| QR por reserva | Quien reserva una sala u oficina | Visitante con QR | Principales + puerta del espacio | Reserva ± margen (15 min por defecto) |
| Pase del día | Miembro con contrato mensual | Visitante con QR | Principales + puerta de su oficina | Hoy, en el horario del contrato |

- **Puertas principales**: accesos UniFi marcados como *puerta de visitantes*.
- **Puerta de un espacio**: acceso UniFi cuya *área* es esa oficina o sala.
- El alta y la baja son **automáticas**:
  - se recalculan al crear, activar, suspender o finalizar un contrato mensual, al activar o desactivar un miembro y al cambiar el estado del cliente;
  - `tools/cowork-scheduler.php` hace una revisión diaria (contratos que empiezan o vencen).
- **Baja**: se quitan las políticas, el usuario queda `DEACTIVATED` y se eliminan su política y su horario. Al reactivarlo se reutiliza el mismo usuario.
- El **PIN** se guarda cifrado en el Node, nunca en texto plano. Se puede regenerar desde *Acceso y Mi Espacio*.
- Los QR se guardan en `storage/uploads/cowork-qr/`. Solo los puede ver su dueño o el personal; la imagen en base64 no queda en la cola de comandos del Edge.
- Si una reserva se cancela mientras su QR todavía está en cola, el visitante que se cree se elimina en cuanto el Edge responde.
- **UniFi Access no permite asignar QR a usuarios permanentes** (solo a visitantes). Por eso el QR del miembro es el *pase del día*; el usuario permanente usa PIN, NFC o Touch Pass.

## Calendario

- Menú **Cowork → Calendario**: vista semanal o mensual, con filtro por espacio y un color por espacio.
- `CoworkService::availability()` y `findFreeSlots()` devuelven la ocupación y los huecos libres de un día. Los usan Mi Espacio y los usará el chatbot.

## Requisitos en la instalación

1. Conector UniFi habilitado, Edge Agent configurado y puertas adoptadas.
2. La entrada marcada como *puerta de visitantes* y las puertas de oficinas y salas asignadas a su área.
3. Cron `*/5 * * * * php tools/cowork-scheduler.php` en el Node.
4. Correo saliente opcional, solo para enviar las invitaciones por correo.
