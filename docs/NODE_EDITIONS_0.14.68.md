# Ediciones del Property Node · 0.14.68

## Idea

Property Hub sigue siendo un solo código y un solo núcleo: estructura, personas, accesos, Edge, conectores (ZKTeco, Vimar, UniFi…) y actualizaciones. Lo que cambia por edición es la **apariencia**, los **textos del menú** y los **módulos adicionales**. Al final, todas las ediciones abren puertas igual.

| Edición | Código | Para qué |
|---|---|---|
| Property Node · Residencial | `residential` | Edificios, conjuntos y urbanizaciones (comportamiento histórico, por defecto) |
| Property Node · Cowork | `cowork` | Oficinas y espacios de trabajo en alquiler |

## Flujo

1. **Central → Nueva instalación**: se elige la edición (tarjetas Residencial / Cowork). Se guarda en `bh_repo_installation_plans.node_edition`.
2. **Registro del Node**: `register.php` copia la edición a `bh_repo_installations.metadata_json.node_edition`.
3. **Manifiesto firmado**: incluye `node_edition` (solo para un Node; no para Edge ni solicitudes downstream).
4. **Node**: `RepositoryClient` aplica la edición con `NodeEdition::apply()` en `bh_installations.node_edition` (con origen y fecha).
5. **Cambio posterior**: Central → ficha de la propiedad → pestaña Integraciones → *Edición del Property Node*. El Node lo aplica en su próximo chequeo de actualizaciones.

## Qué cambia en el Node Cowork

- Marca **Property Cowork** (`CW`), colores verde azulado y "Consola Cowork" en la cabecera.
- Menú: se ocultan *Ascensores y circulación*, *Property App · Residentes*, *Intercom y perifonía* y *LoRaWAN e IoT*; se renombran grupos (Gestión del cowork, Servicios del cowork, Miembros y personal…).
- Nuevo grupo **Cowork → Panel Cowork** (`?route=cowork-home`), que también es la página de inicio tras el login: oficinas (áreas de tipo *Oficina*), salas reservables, accesos, aperturas y denegados del día, invitaciones y actividad reciente.

## Para desarrolladores

- Clase `NodeEdition` (`app/Deployment/NodeEdition.php`): `current()`, `isCowork()`, `info()`, `apply()`, `theme()`, `filterNavigation()`.
- Un grupo, sección o ítem de `config/navigation.php` puede declarar `'editions' => ['cowork']` para mostrarse solo en esa edición.
- Central y Edge siempre devuelven la edición por defecto. Si la migración 0049 no se ha aplicado, el Node se comporta como Residencial.

## Próximo

Módulo Cowork: clientes (empresa o persona), contratos y tarifas con varios modos de alquiler, horas de sala que se ganan con el alquiler de oficinas, reservas y facturación manual.
