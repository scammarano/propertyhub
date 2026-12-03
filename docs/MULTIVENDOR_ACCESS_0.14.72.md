# Diseño primero, conexión después · 0.14.72

## Modelo

1. **Se diseña el espacio**: oficinas, salas y áreas comunes; cuáles son reservables y cuáles tienen **control de acceso** (`bh_areas.access_control`).
2. **Se conectan las puertas**: cada acceso Property se adopta desde su sistema (UniFi, ZKTeco, relé, etc.) y se asigna a su área.
3. **Se definen los roles de cada puerta**, sin importar la marca:

| Rol | Significado |
|---|---|
| Entrada principal | La reciben los miembros con contrato mensual |
| Acceso de visitantes | Se incluye en invitaciones y reservas |
| Emite credencial | El sistema de la puerta crea QR, PIN o usuario |
| Abrir desde la app | Aparece en *Abrir puerta* de Mi Espacio |

4. **Property calcula y entrega las credenciales**:

| Sistema | Miembro con contrato | Reserva / pase del día |
|---|---|---|
| UniFi Access | Usuario + horario + política + PIN | Visitante con QR de UniFi |
| ZKTeco (ZKBio) | Persona con **número de credencial de Property** (QR permanente) y nivel de acceso | Visitante con número de credencial (QR de Property) y nivel de acceso |
| Relé | — | — (se abre desde la app cuando haya ejecutor de relé) |

## El QR único

- Si todas las puertas de una credencial son del mismo sistema, el usuario recibe **un solo QR**.
- Si se combinan sistemas (entrada ZKTeco + sala UniFi), Mi Espacio muestra **un pase con un QR por sistema**, cada uno rotulado con sus puertas.
- **ZKTeco**: los lectores QR de ZKTeco se conectan al controlador por Wiegand y leen el contenido del QR como un número de tarjeta. Property genera ese número (8 dígitos por defecto, cabe en Wiegand 26/34) y lo registra como `cardNo` en ZKBio.
- **UniFi**: la API asigna QR a visitantes, pero el QR lo genera UniFi. No está documentado que acepte un valor externo; queda pendiente probarlo en la consola real. Si lo acepta, Property usaría el mismo número para las dos marcas y el QR sería uno solo.
- **Alternativa universal**: un lector QR conectado al Edge que valide en Property y abra por la API de cualquier marca.

## Configuración (Cowork → Acceso y Mi Espacio)

- **Áreas**: control de acceso de cada una.
- **Puertas**: sistema detectado, área, roles y, en ZKTeco, los IDs de nivel de acceso ZKBio.
- **ZKTeco**: departamento del Cowork (para dar de alta miembros), persona anfitriona (para visitantes) y dígitos de la credencial.
- **Avisos de diseño**:
  - áreas controladas sin puerta, o áreas con puerta pero marcadas sin control;
  - ninguna entrada principal marcada;
  - puertas sin conexión o de relé;
  - sistemas no habilitados;
  - puertas ZKTeco sin nivel de acceso;
  - departamento o anfitrión ZKBio sin configurar.

## Limitaciones conocidas

- **ZKBio** no expone por API la baja de personas ni de visitantes:
  - la baja de un miembro se hace actualizándolo sin niveles de acceso y con vigencia vencida;
  - un visitante cancelado sigue vigente hasta su hora de fin.
- **Puertas de relé**: el modelo y el botón *Abrir puerta* están listos, pero falta un ejecutor de relé (Sonoff, Vimar, GPIO del Edge) para abrirlas desde la app.
- **UniFi**: falta confirmar en la consola real si acepta un QR externo.
