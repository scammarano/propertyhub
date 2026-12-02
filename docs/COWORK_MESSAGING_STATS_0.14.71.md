# Mensajería y estadísticas del Cowork · 0.14.71

## Modelo

```
evento ──► plantillas (audiencia × canal) ──► mensajes ──► bandeja in-app / correo / WhatsApp
                                                   ▲
mensajes entrantes (WhatsApp, web) ──► identificar remitente (miembro / staff) ──► chatbot (próxima entrega)
```

| Audiencia | Quién recibe |
|---|---|
| member | La persona de la reserva (si no hay, el titular del cliente) |
| client | Titular y administradores del cliente. En facturas y pagos: titular, facturación y el correo de facturación |
| staff | Contactos de staff activos (todos los avisos o solo los elegidos) |
| community | Todos los miembros activos de clientes activos |

| Canal | Entrega |
|---|---|
| in_app | Inmediata: bandeja de Mi Espacio o bandeja del panel (staff con usuario vinculado) |
| email | En cola. Se envía si el correo saliente está configurado; si no, queda *omitido* |
| whatsapp | Plantillas creadas pero **inactivas** hasta conectar el proveedor (`CoworkWhatsAppGateway`) |

### Eventos

| Evento | Cuándo | Audiencias por defecto |
|---|---|---|
| `booking.confirmed` | Al reservar (staff o Mi Espacio) | miembro, staff |
| `booking.access_ready` | Cuando el Edge entrega el QR | miembro |
| `booking.reminder` | N min antes del inicio (30 por defecto) | miembro |
| `booking.ending_soon` | N min antes del fin (10 por defecto) | miembro |
| `booking.ended` | Al terminar (con su saldo de horas) | miembro |
| `booking.cancelled` | Al cancelar | miembro, staff |
| `room_hours.low` | Saldo de horas ≤ umbral tras una reserva | cliente |
| `invoice.issued` / `invoice.overdue` / `payment.registered` | Facturación (vencida: un aviso por semana) | cliente (+ staff si está vencida) |
| `contract.ending` | 7 días antes del fin del contrato | cliente, staff |
| `staff.daily_summary` | Una vez al día a partir de la hora configurada | staff |
| `community.announcement` | Anuncio desde el panel | comunidad |

- Variables en las plantillas: `{nombre} {cliente} {espacio} {fecha} {inicio} {fin} {codigo} {horas} {horas_incluidas} {monto} {saldo_horas} {factura} {saldo} {vence} {monto_pago} {contrato} {fin_contrato} {minutos} {resumen} {titulo} {mensaje} {enlace} {cowork}`.
- Cada mensaje programado lleva una clave anti-duplicado, así que el programador puede correr cada 5 min sin repetir avisos.
- Los recordatorios llevan vencimiento: un WhatsApp que llegue tarde se marca como *vencido* y no se envía.

## Chatbot (preparado)

- **Entrantes**: `CoworkMessagingService::receiveInbound()` registra el mensaje, es idempotente por el ID del proveedor e identifica al remitente por teléfono (+58 por defecto). El remitente puede ser:
  - **staff**: si el contacto tiene permiso de chatbot;
  - **miembro**: miembro activo;
  - **desconocido**.
- **Consultas** disponibles para el chatbot:
  - `CoworkService::availability($fecha)`: ocupación del día;
  - `CoworkService::findFreeSlots($fecha, $minutos, $personas)`: espacios libres;
  - `CoworkPortalService::bookings()` / `book()` / `cancel()`: reservas del miembro;
  - `CoworkService::createBooking(..., 'chatbot')`: queda registrado como origen *Chatbot* en las estadísticas.
- En **Mensajería → Entrantes** se puede simular un mensaje para probar la identificación.

## Estadísticas (Cowork → Estadísticas)

Período configurable (7, 30 o 90 días, o un rango a medida, hasta 1 año):

- **Indicadores**: ocupación de salas, oficinas alquiladas, reservas y tasa de cancelación, ingreso mensual recurrente, por cobrar y vencido, horas de sala usadas frente a acreditadas.
- **Ocupación por sala**: horas reservadas sobre horas de apertura.
- **Horas pico**: día de la semana × hora, de 07 a 21 h.
- **Facturado y cobrado**: 12 meses, con tabla.
- **Clientes con más uso** y **origen de las reservas**.

## Configuración

- **Mensajería → Configuración**: minutos del recordatorio y del aviso de fin, umbral de horas de sala, hora del resumen del staff y cierre automático de reservas.
- **Mensajería → Staff**: contactos, usuario del panel, avisos que recibe y permiso de chatbot.
- **Mensajería → Plantillas**: activar o desactivar cada plantilla y editar asunto y texto.
