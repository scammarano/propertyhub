# Módulo Cowork · 0.14.69

Disponible en el Property Node con edición **Cowork** (ver `NODE_EDITIONS_0.14.68.md`). Menú **Cowork**: Panel, Reservas, Clientes, Contratos, Facturación y Tarifas.

## Espacios

Se reutilizan las **Áreas** del Node:

- **Oficina**: área de tipo *Oficina*.
- **Sala**: área marcada como *reservable* que no es oficina. Su tarifa por hora es la *tarifa base* del área; si es 0, se usa la tarifa por hora de *Facturación → Configuración*. El horario de apertura y cierre limita las reservas.

## Clientes

- **Empresa** o **Persona**. No son residentes: es otro tipo de usuario del Node.
- Una persona queda como su propio miembro titular.
- Los **miembros** son personas del Node con un rol (titular, administrador, miembro, facturación) y el permiso *puede reservar salas*.

## Tarifas y contratos

| Modo | Cómo se cobra | Horas de sala |
|---|---|---|
| Mensual | Precio fijo al mes, prorrateado el primer y el último mes | *Incluidas*: se acreditan cada mes y vencen a fin de mes |
| Por día | Días calendario reservados × precio | *Ganadas*: horas de oficina × proporción (p. ej. 0,25) |
| Por hora | Horas reservadas × precio | *Ganadas*, igual que por día; vencen a los N días |

- Una tarifa es la plantilla; el contrato copia sus valores y cada uno se puede ajustar.
- Una oficina no puede tener dos contratos mensuales activos solapados.
- Una oficina alquilada por mes no acepta reservas por hora ni por día.
- Estados: borrador, activo, suspendido, finalizado, cancelado.

## Horas de sala

- Se guardan como **bolsas** (`bh_cowork_credit_grants`), cada una con su saldo y vencimiento, más un **registro de movimientos** (`bh_cowork_credit_movements`).
- Una reserva de sala usa primero las bolsas que vencen antes, siempre que sigan vigentes en la fecha de la reserva. El resto se cobra.
- Al **cancelar**:
  - las horas usadas vuelven a sus bolsas;
  - si era una reserva de oficina, se retiran las horas que ganó y que aún no se han usado.
- Ajustes manuales desde la ficha del cliente: positivos (con vencimiento opcional) o negativos.

## Reservas

1. **Calcular** muestra la duración, las horas de sala que se usan, lo que se cobra y, en oficinas, las horas de sala que se ganan.
2. **Confirmar reserva** la guarda.

Se valida:
- choques con otras reservas del mismo espacio;
- el horario de la sala;
- que la persona sea miembro del cliente;
- la vigencia del contrato.

## Facturación (manual)

1. **Preparar borradores** del mes: un borrador por cliente con las mensualidades pendientes y las reservas con monto aún no facturadas. También acredita las horas incluidas del mes. No duplica lo ya facturado.
2. Revisar el borrador y agregar cargos o descuentos.
3. **Emitir** (impuesto y vencimiento según la configuración).
4. **Registrar pagos** a mano, parciales o totales, con método y referencia. La factura pasa a *Pago parcial* o *Pagada*.
5. **Anular** solo se permite sin pagos. Lo facturado (mensualidad y reservas) vuelve a quedar pendiente.

Para obtener un PDF se usa *Imprimir* del navegador. Los permisos son `cowork.view`, `cowork.manage` y `cowork.billing`: ADMIN tiene los tres y SECURITY solo `cowork.view`.

## Próximo

- Portal **Mi espacio** para miembros: reservas propias, QR de acceso y saldo de horas.
- Usuarios permanentes en UniFi Access para los miembros con contrato, con el horario del contrato.
- QR por reserva de sala.
- WhatsApp y chatbot, botón de pago y estadísticas.
