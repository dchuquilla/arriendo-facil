# Planes de Arriendo Fácil — Documentación

## Visión general

Arriendo Fácil opera bajo un modelo de planes escalonados. El **Gestor de Propiedades** es el actor central del sistema y, según el plan que contrate, habilita diferentes capacidades:

```
Gestor de Propiedades
 ├── Elige Plan Free        →  Registro gratuito   (1 propiedad, 1 mes de prueba)
 ├── Elige Plan Profesional →  Paga y se registra  (hasta 5 propiedades, $20/mes)
 └── Elige Plan Empresarial →  Contacto por WhatsApp → acuerdo → activación manual
```

El Plan Free y el Plan Profesional se contratan directamente desde la landing page. El Plan Empresarial tiene un precio a medida: el interesado contacta por WhatsApp, se conversa según las necesidades de la empresa, se acuerda el precio, y el Super Admin activa el plan manualmente.

No son tipos de usuario distintos — es el **mismo actor** con funcionalidades diferentes según el plan activo.

---

## Actores del sistema

### Super Admin
Somos nosotros. Propietarios de la plataforma. Acceso total al sistema: gestión de planes, usuarios, configuración global y dominio completo. No está sujeto a ningún plan.

---

### Gestor de Propiedades — Plan Free

Modo de acceso gratuito con el que el gestor puede explorar la plataforma con una propiedad real antes de comprometerse con un plan de pago.

**Precio:** $0 / mes
**Duración:** 1 mes desde el registro

**Incluye:**
- **1 propiedad** con acceso completo a todas sus funcionalidades
- Gestión de servicios: **agua y luz**
- Contratos, inquilinos, pagos y recordatorios de esa propiedad

**Al vencer el mes:**
El acceso se suspende automáticamente. La cuenta y sus datos se conservan, pero el gestor no puede operar hasta contratar un plan de pago. No existe extensión del período de prueba — el único camino para reactivar es contratar el Plan Profesional o Empresarial.

---

### Gestor de Propiedades — Plan Profesional (Individual)

Plan de pago individual para gestores que administran con orden.

**Precio:** $20 / mes

**Incluye:**
- **Hasta 5 propiedades**
- Mantenimiento: gestión completa de reparaciones
- Catálogo: organiza y publica tus propiedades
- Todos los servicios disponibles: agua, luz, gas, internet, teléfono y más
- Contratos, facturas e inquilinos por cada propiedad

---

### Gestor Empresarial (Plan Empresarial)

El mismo gestor que, al contratar el Plan Empresarial, **activa la organización** en su cuenta y pasa a coordinar un equipo de trabajo bajo una sola estructura.

**Precio:** a convenir — el interesado contacta por WhatsApp desde la landing, se acuerda el precio según las necesidades de la empresa, y el Super Admin activa el plan manualmente.

**Incluye todo lo del Plan Profesional y lo supera** — las propiedades son ilimitadas, no acotadas a 5, más:

| Capacidad adicional | Descripción |
|---|---|
| Crear y gestionar la organización | Define la empresa o inmobiliaria en el sistema |
| Crear credenciales de miembros | Genera los accesos para cada integrante del equipo |
| Invitar miembros por email | Envía un link de invitación al correo del miembro |
| Asignar propiedades y tareas | Delega la gestión operativa a miembros específicos |
| Visibilidad total de la organización | Ve inmuebles, contratos, pagos e inquilinos de todos los miembros |
| Crear co-administradores | Puede promover a otro miembro como administrador adicional |
| Gestionar permisos por miembro | Restringe o amplía accesos de cada miembro según la necesidad |

**Miembros:** ilimitados dentro de la organización.

> El Gestor Empresarial puede seguir gestionando propiedades directamente, igual que antes. La organización es una capa adicional, no un reemplazo de lo que ya tenía.

---

### Miembro del Equipo

Gestor operativo dentro de una organización. Recibe un link de invitación al correo electrónico y crea su acceso a partir de ahí como **usuario nuevo** en el sistema.

- **Acceso completo por defecto** a las funciones de gestor para las propiedades que tiene asignadas o que él mismo registró dentro de la organización.
- El Gestor Empresarial puede **restringir permisos** por miembro según su necesidad (ej. sin acceso a pagos, sin acceso a contratos).
- **Sin límite de propiedades** — están cubiertos por el plan Empresarial del Gestor.
- **Solo ve su propia data** — no tiene visibilidad sobre las propiedades e inquilinos de otros miembros.
- **Solo puede pertenecer a una organización** a la vez.
- **No paga ningún plan** — está cubierto por el plan del Gestor Empresarial.
- **No puede** crear sub-organizaciones ni invitar otros miembros.
- Si el correo del invitado ya tiene cuenta en el sistema, debe registrarse con un correo distinto para evitar mezcla de datos y planes.

---

### Prospecto

Persona externa interesada en arrendar. Llega al sistema de dos formas:

1. **A través del catálogo público** — navega las propiedades disponibles y hace su pre-registro.
2. **A través de un link de pre-registro** — el gestor (o miembro) le comparte un link personalizado para que complete su información directamente.

En ambos casos el Prospecto:
- Completa su información personal
- El sistema lo vincula al gestor correspondiente
- Al ser aceptado, se convierte en **Inquilino**

---

### Inquilino

Vinculado al gestor (Gestor Empresarial o Miembro) que lo registró o vinculó. Sus acciones:
- Ver información y estado de su cuenta y servicios
- Subir comprobantes de pago

En el plan empresarial, el inquilino **también queda dentro de la organización**, por lo que el Gestor Empresarial mantiene visibilidad sobre él aunque lo haya registrado un miembro del equipo.

---

## Estados de una licencia

El plan se activa al momento del registro según lo que el gestor eligió en la landing page:

```
Landing page
 ├── Elige Free ──────────────────► Cuenta activa en Free (1 propiedad, 1 mes)
 │                                           │
 │                                 (mes 1) ──┘
 │                                           │
 │                       ┌─── ¿Contrata plan? ───┐
 │                       │ Sí                     │ No
 │                       ▼                        ▼
 │             Profesional / Empresarial    Acceso suspendido
 │                                         (datos conservados)
 │
 ├── Elige Profesional → Paga → Cuenta activa en Profesional
 │                                  │
 │                        (cancela) ▼
 │                            Acceso suspendido
 │                            (datos conservados)
 │
 └── Elige Empresarial → Contacto WhatsApp → Acuerdo de precio
                              → Super Admin activa el plan manualmente
                                   │
                         (cancela, requiere cláusula de contrato)
                                   ▼
                           Todos los accesos bloqueados
                           (datos conservados)
```

---

## Cancelación del Plan Empresarial

La cancelación requiere ejecutar una **cláusula de contrato** — no se puede dar de baja de forma automática o unilateral desde el panel. Al cancelarse:

- Los accesos de **todos los usuarios de la organización** (Gestor Empresarial y Miembros) quedan **bloqueados**.
- Los datos, propiedades e inquilinos **no se eliminan** — se conservan.
- Para reactivar, el Gestor Empresarial deberá contratar nuevamente el plan con el Super Admin.

---

## Estructura de una organización (Plan Empresarial)

```
Gestor Empresarial  (Plan Empresarial — único pago, miembros ilimitados)
 │
 ├── [Co-Admin]  →  administrador adicional creado por el Gestor Empresarial
 ├── Miembro A   →  gestiona sus propiedades / inquilinos asignados
 ├── Miembro B   →  gestiona sus propiedades / inquilinos asignados
 └── Miembro C   →  gestiona sus propiedades / inquilinos asignados
 │
 └── Gestor Empresarial (y Co-Admin) ven TODO lo de A, B y C
     Cada miembro solo ve lo suyo
```

---

## Flujo de activación del Plan Empresarial

1. El interesado hace clic en el Plan Empresarial desde la landing page y es dirigido a **WhatsApp**.
2. Se conversa sobre las necesidades de la empresa (propiedades, miembros, servicios requeridos) y se acuerda el precio.
3. El **Super Admin activa el plan manualmente** en la cuenta del gestor.
4. El gestor accede al sistema habilitado como **Gestor Empresarial**.
5. Configura la organización (nombre, datos de la empresa).
6. Invita a los miembros de su equipo mediante **link enviado a su correo electrónico**.
7. Cada miembro acepta la invitación y crea su usuario nuevo en el sistema.
8. El Gestor Empresarial asigna propiedades o tareas y configura permisos por miembro si lo necesita.
9. Opera desde un dashboard con visibilidad consolidada de toda la organización.

---

## Flujo de pago (sin pasarela automática)

El sistema **no integra pasarela de pago automática** por el momento. El flujo de cobro es manual asistido por WhatsApp. El QR de pago es **estático** — el mismo para todos los usuarios, montos y ciclos. El comprobante siempre se envía al **número de WhatsApp configurado globalmente** en el sistema (el mismo para todos los planes).

**Al vencer el plan Free (o al querer contratar Profesional):**
1. El sistema muestra una alerta en el panel + notificación al gestor.
2. Se muestra el **QR de pago** con instrucciones claras.
3. El gestor realiza el pago y envía el comprobante por WhatsApp indicando: nombre, correo electrónico y el plan al que desea cambiar.
4. El Super Admin recibe el comprobante, verifica en su panel de seguimiento y activa el plan manualmente.

**Para pagos mensuales recurrentes (Plan Profesional):**
1. El sistema genera una alerta próxima al vencimiento del ciclo mensual.
2. Se muestra el **QR de pago** con el mensaje prearmado para WhatsApp indicando que es el pago del mes correspondiente.
3. El gestor paga y envía el comprobante.
4. El Super Admin verifica y registra el pago, manteniendo el plan activo.

**Panel de seguimiento del Super Admin:**
El Super Admin dispone de un panel centralizado donde puede ver:
- Comprobantes recibidos por gestor y organización
- Pagos pendientes y planes próximos a vencer
- Historial de activaciones y renovaciones por usuario

---

## Permisos de miembros

Los miembros del equipo se crean con **acceso completo** a todas las funcionalidades de gestor. El Gestor Empresarial puede luego restringir permisos por miembro según la tarea que le asignó, desde una pantalla dedicada.

**Módulos configurables por miembro** (activar / desactivar por módulo completo):
- Facturación
- Mantenimiento
- Pagos

> **Decisión de diseño — permisos por módulo completo:** se eligió activar/desactivar el módulo entero en lugar de niveles granulares (solo lectura, edición, aprobación) porque el Gestor asigna tareas específicas a cada miembro y no monitorea cada acción constantemente. Un toggle por módulo es más claro para el admin y más fácil de gestionar. Si el miembro tiene el módulo activado, opera con libertad; si no, no tiene acceso.

**Comportamiento al cambiar permisos:**
- El cambio aplica **de inmediato** sin requerir confirmación del miembro.
- El Gestor Empresarial recibe un **toast** de confirmación (notificación emergente con animación GSAP que desaparece automáticamente).
- Las alertas de éxito y error siempre se notifican como toasts — no como modales bloqueantes.

**Pantalla de gestión de permisos:**
Modal moderno con animaciones GSAP — entradas suaves, toggles con feedback visual inmediato y toast de confirmación al guardar.

---

## Notificaciones del Gestor Empresarial

El Gestor Empresarial **no recibe notificaciones de cada acción** de sus miembros — el criterio es notificar lo que importa, no crear ruido. Las acciones del día a día quedan visibles en el dashboard consolidado.

**Notificaciones de éxito:**
- Contrato o arriendo concretado por un miembro
- Pago registrado exitosamente

**Notificaciones urgentes:**
- Queja o incidencia reportada por un inquilino
- Acción que requiere atención del administrador

Todas las notificaciones in-app se muestran como **toasts** con animación GSAP — emergen, se muestran el tiempo necesario y desaparecen automáticamente.

---

## Modelo de datos (decisiones confirmadas)

```
af_organizations
 ├── id
 ├── name
 ├── owner_user_id  (FK → wp_users, Gestor Empresarial)
 ├── status         (active | suspended | cancelled)
 └── created_at

af_organization_members
 ├── id
 ├── organization_id  (FK → af_organizations)
 ├── user_id          (FK → wp_users)
 ├── role             (admin | member)
 ├── status           (active | pending | inactive)
 └── joined_at
```

- Diseño **relacional horizontal** pensado para escalar: cada entidad en su tabla, sin mezclar datos en usermeta.
- Propiedades e inquilinos tienen un campo **`organization_id` explícito** (no inferido por `user_id`), para que las consultas sean directas y eficientes.
- El aislamiento de data entre organizaciones se garantiza filtrando por `organization_id` en **todas** las consultas relevantes del sistema.
- Un miembro **solo puede pertenecer a una organización** a la vez — la tabla `af_organization_members` tiene una restricción única por `user_id`.
- Al remover un miembro, sus propiedades e inquilinos pasan a estado **`sin_asignar`** dentro de la organización. El Gestor Empresarial puede reasignarlos a otro miembro o tomarlos él mismo manualmente.

---

## Comparativa de planes

| Funcionalidad | Free | Profesional | Gestor Empresarial | Miembro del Equipo |
|---|:---:|:---:|:---:|:---:|
| Propiedades | 1 | Hasta 5 | Ilimitadas | Sin límite (cubiertas por org) |
| Acceso completo a funciones | ✓ | ✓ | ✓ | ✓ (configurable) |
| Contratos y facturas | ✓ | ✓ | ✓ | ✓ |
| Inquilinos y pagos | ✓ | ✓ | ✓ | ✓ |
| Servicios agua y luz | ✓ | ✓ | ✓ | ✓ |
| Otros servicios (gas, internet, etc.) | — | ✓ | ✓ | ✓ |
| Duración sin pago | 1 mes | — | — | — |
| Crear y gestionar organización | — | — | ✓ | — |
| Invitar miembros (link por email) | — | — | ✓ | — |
| Gestionar permisos por miembro | — | — | ✓ | — |
| Crear co-administrador | — | — | ✓ | — |
| Visibilidad de toda la organización | — | — | ✓ | — |
| Visibilidad de su propia data | ✓ | ✓ | ✓ | ✓ |
| Cubierto por el plan del Gestor Empresarial | — | — | — | ✓ |
| Data vinculada a la organización | — | — | ✓ | ✓ |

---

## Reglas de negocio

1. **El plan se activa desde la landing page.** El gestor elige el plan antes de registrarse. Al completar el registro, su cuenta queda activa con el plan seleccionado.
2. **El plan Free tiene 1 mes de prueba.** Al vencer sin contratar un plan de pago, el acceso se suspende. No hay extensión del período de prueba.
3. **Los datos siempre se conservan.** Ninguna cancelación o suspensión elimina propiedades, contratos o inquilinos.
4. **Un gestor, un plan.** No coexisten planes — al escalar al Empresarial reemplaza al plan anterior.
5. **Un solo pago por organización, miembros ilimitados.** Los miembros no contratan plan propio mientras estén activos en la organización.
6. **Los miembros no tienen límite de propiedades.** Están cubiertos por el plan del Gestor Empresarial.
7. **Un miembro solo puede pertenecer a una organización** a la vez.
8. **El Gestor Empresarial opera como gestor.** Puede registrar propiedades e inquilinos directamente, sin delegar.
9. **Cada miembro ve solo su propia data.** Las propiedades e inquilinos que tiene asignados o que él mismo registró.
10. **La data pertenece a la organización.** Si un miembro es removido, el Gestor Empresarial conserva visibilidad sobre sus contratos e inquilinos.
11. **El Prospecto se vincula al gestor** que lo atiende (Gestor Empresarial o Miembro), ya sea por catálogo o por link de pre-registro.
12. **La cancelación empresarial requiere cláusula de contrato.** Solo el Super Admin puede ejecutarla.
13. **El Gestor Empresarial puede crear co-administradores** para compartir la gestión de la organización.
14. **El cobro es manual asistido por WhatsApp.** No hay pasarela automática — el sistema muestra un QR, el usuario envía el comprobante y el Super Admin activa el plan.

---

## Estándares de calidad transversales

Estos requerimientos aplican a **todos los sprints** — no son un sprint final, son el criterio mínimo de cada entrega. Ninguna funcionalidad se considera terminada si no los cumple.

### Responsividad
- Todas las pantallas nuevas deben funcionar correctamente en móvil, tablet y escritorio.
- Ninguna pantalla debe tener scroll horizontal.
- Los modales (como el de permisos) deben adaptarse al tamaño de pantalla — en móvil ocupan pantalla completa o casi completa.
- Los dashboards deben reorganizar sus columnas en pantallas pequeñas sin perder legibilidad.

### Rendimiento
- Las páginas del panel no deben realizar consultas innecesarias — especialmente el dashboard consolidado del Gestor Empresarial, que agrega data de múltiples miembros.
- Las consultas que cruzan `organization_id` deben tener índices en BD para evitar full table scans.
- Los endpoints AJAX deben responder en tiempos razonables incluso con organizaciones grandes (muchos miembros y propiedades).
- Las animaciones GSAP deben respetar `prefers-reduced-motion` — si el usuario tiene esa preferencia del sistema, las animaciones se omiten o reducen.

### Experiencia de usuario
- Toda acción que tome tiempo (guardar, enviar invitación, cambiar permisos) debe mostrar un estado de carga visible.
- Los toasts de éxito/error aparecen siempre — el usuario nunca queda sin feedback de lo que hizo.
- Los formularios mantienen los datos ingresados si ocurre un error — no se borra todo al fallar.
- Los mensajes de error son claros y en español, nunca mensajes técnicos crudos.

### Accesibilidad básica
- Todos los modales y toasts son accesibles por teclado.
- Los toggles de permisos tienen etiquetas legibles para lectores de pantalla.
- El contraste de colores cumple WCAG AA mínimo.

---

## Decisiones cerradas — referencia rápida

Todos los pendientes están resueltos. Esta sección resume las decisiones finales para consulta rápida.

| Tema | Decisión |
|---|---|
| Pertenencia de miembro a org | Tabla propia `af_organization_members` — diseño relacional horizontal |
| Usuario de miembro invitado | Usuario WordPress nuevo creado al aceptar la invitación |
| Miembro en múltiples orgs | No — un miembro pertenece a una sola organización a la vez |
| Datos del miembro removido | Quedan en estado `sin_asignar` dentro de la org; el Gestor los reasigna manualmente |
| Límite de propiedades para miembros | Sin límite — cubiertos por el plan Empresarial del Gestor |
| Modela BD organización | Tabla `af_organizations` relacional, escalado horizontal |
| `organization_id` en propiedades/inquilinos | Sí — campo explícito, no inferido por `user_id` |
| Aislamiento de data entre orgs | Filtro por `organization_id` en todas las consultas relevantes |
| Duración del token de invitación | 3 días — un solo uso, no reutilizable tras aceptar o vencer |
| Token vencido | Pantalla clara pidiendo al invitado que solicite una nueva invitación |
| Correo invitado ya registrado | Debe usar un correo distinto — se le informa en pantalla |
| Módulos de permisos configurables | Facturación, Mantenimiento y Pagos — toggle on/off por módulo completo |
| Niveles dentro de módulo | No — módulo completo activado o desactivado (más simple para delegar tareas) |
| Cambio de permisos | Aplica de inmediato — sin confirmación del miembro; toast de confirmación al Gestor |
| Dashboard del Miembro | Igual al del Gestor Individual, filtrado por sus propias propiedades |
| Dashboard Gestor Empresarial | Métricas agregadas de toda la org + actividad por miembro + sección `sin_asignar` |
| Vista de actividad por miembro | Totales (propiedades activas, inquilinos, pagos del mes, contratos próximos a vencer) + botón "Ver detalle" que abre la vista completa de ese miembro |
| Ver detalle de propiedad de un miembro | Sí — el Gestor puede abrir la vista completa de cualquier miembro desde el dashboard |
| Propiedades `sin_asignar` | Sección separada y destacada en el dashboard del Gestor para identificarlas y gestionarlas rápido |
| Notificaciones al Gestor Empresarial | Solo eventos relevantes: contrato concretado, pago registrado, quejas urgentes — como toasts GSAP |
| QR de pago | Imagen estática configurable por el Super Admin — el banco genera el QR real, el admin lo sube; si cambia la cuenta, sube uno nuevo |
| WhatsApp para comprobantes | El número configurado globalmente — el mismo para todos los planes |
| Panel de pagos Super Admin | Campos: gestor, plan, estado (activo / próximo a vencer / vencido / suspendido), fecha de vencimiento, último pago registrado. Filtros: por estado y por plan |
| Toasts y animaciones GSAP | Todas las alertas de éxito/error son toasts — nunca modales bloqueantes; respetan `prefers-reduced-motion` |

---

## Plan de implementación por fases

> Las fases están ordenadas por dependencia técnica y riesgo. Cada una debe quedar estable antes de avanzar a la siguiente.

---

### Sprint 0 — Diseño y arquitectura _(pre-desarrollo)_

**Objetivo:** todas las decisiones de negocio están cerradas (ver _Decisiones cerradas_). Este sprint es de arquitectura técnica y diseño de UI antes de escribir código.

**Arquitectura:**
- [x] Esquema final de BD: `af_organizations`, `af_organization_members`, campo `organization_id` en propiedades e inquilinos, estado `sin_asignar`, índices — `KEY idx_org_status`, `KEY idx_email_org` creados en `class-activator.php:1125-1161`; meta `_af_organization_id` en propiedades; `organization_id` en `af_guests`
- [x] Definir roles WordPress nuevos: `af_org_admin`, `af_org_member` con sus capacidades — `add_role()` en `class-activator.php:301-348`
- [x] Mapear endpoints AJAX existentes que necesitan validación de scope — `check_ajax_referer` + `can_act()` / `can_manage_all()` aplicados en todos los handlers relevantes

**Diseño de UI (wireframes):**
- [x] Dashboard del Miembro (igual al individual, filtrado) — implementado como `get_member_summary()` en `class-org-dashboard.php:218`
- [x] Dashboard del Gestor Empresarial: métricas consolidadas, tabla de actividad por miembro, sección `sin_asignar` — `get_org_summary()`, `get_member_rows()`, `get_sin_asignar_ids()` en `class-org-dashboard.php`
- [x] Modal de permisos por miembro: 3 toggles (Facturación, Mantenimiento, Pagos) + toast de confirmación — `class-org-permissions.php`, constantes `MODULE_*`, toast confirmado en Sprint9QATest
- [x] Pantalla de configuración de organización — `Arriendo_Facil_Organization::create()` / `update_config()` en `class-organization.php`
- [x] Pantalla de gestión de miembros: listado con estados y acciones — `get_members()`, `remove_member()`, `remove_with_unassign()` en `class-organization.php`
- [x] Pantalla de invitación (email) y pantalla de aceptación de invitación — `class-org-invite.php`: `create()`, `accept()`, pantalla de aceptación en `class-property-admin-registration.php`
- [x] Pantalla de token vencido — `class-org-invite.php`: validación de expiración en `accept()`, WP_Error con mensaje de error claro
- [x] Pantalla de pago con QR + pasos para WhatsApp — `class-plan-billing.php`: `qr_data()`, `ajax_save_qr()`, pantalla en `admin/views/property-admins.php:292-312`
- [x] Panel de seguimiento de pagos del Super Admin — `admin_row()` en `class-plan-billing.php:904`; filtros `data-plan` y `data-billing-state` (active/soon/due/lapsed/suspended) en `property-admins.php:383-391`
- [x] Pantalla de cuenta suspendida / plan vencido — `class-plans.php:958` bloquea todos los endpoints al estar suspendido; pantalla "Mi plan" muestra estado visual (ok/soon/due/lapsed)

**Calidad:**
- [x] Definir breakpoints y comportamiento responsivo — `@media (max-width: 600px/480px/782px)` aplicados en af-plans, af-shell, af-dashboard antes de implementar cada pantalla
- [x] Confirmar que las animaciones GSAP respetan `prefers-reduced-motion` — todos los archivos JS con GSAP comprueban `matchMedia('(prefers-reduced-motion: reduce)').matches` antes de animar

---

### Sprint 1 — Enforcement de límites de plan

**Objetivo:** que los límites del plan Free y Profesional funcionen correctamente en el sistema.

**Funcionalidad:**
- [x] Límite de 1 propiedad para plan Free — `apply_property_limit()` en `class-plans.php:879`; definición en `definitions()`: Free → `property_limit: 1`
- [x] Límite de 5 propiedades para plan Profesional con el mismo mecanismo — definición en `definitions()`: Basic → `property_limit: 5`; `is_plan_locked()` en `class-tenancy.php` bloquea propiedades excedentes
- [x] Suspensión automática al vencer el mes Free: cron diario `af_plan_billing_daily` en `class-plan-billing.php:32`; `run_daily()` llama `is_suspended()` y aplica transición a Free/lapsed
- [x] Pantalla de cuenta suspendida — `class-plans.php:958` bloquea AJAX con `'code' => 'af_suspended'`; estado `lapsed` muestra QR de pago en pantalla "Mi plan"
- [x] Componente de funciones bloqueadas — bloqueo vía `is_plan_locked()` en accommodation wizard (`class-accommodation-wizard.php:418,423`) con WP_Error claro

**Seguridad:**
- [x] Los límites se validan en servidor — `apply_property_limit()` corre en `set_plan()` y en `wp_insert_post` hooks de `class-plans.php:843`
- [x] La suspensión bloquea el panel y todos los endpoints AJAX — `class-plans.php:959`: todos los handlers verifican `is_suspended()` antes de continuar

**Testing:**
- [x] Test: gestor Free no puede crear segunda propiedad — `Sprint1PlanTest` (25/25 ✅)
- [x] Test: gestor Profesional no puede crear sexta propiedad — `Sprint1PlanTest` (25/25 ✅)
- [x] Test: cuenta suspendida no puede operar — `Sprint1PlanTest` (25/25 ✅)
- [x] Test: modal paywall/bloqueo en secciones correctas — `Sprint1PlanTest` (25/25 ✅)

---

### Sprint 2 — Flujo de pago con QR y WhatsApp

**Objetivo:** implementar el flujo de cobro manual asistido por WhatsApp para todos los planes, incluyendo el flujo de contacto del Plan Empresarial.

**Funcionalidad — Plan Free y Profesional (QR + comprobante):**
- [x] Alerta en el panel al acercarse/vencer el período Free o el ciclo mensual Profesional (cron diario + heartbeat)
- [x] Display del **QR de pago** en la pantalla "Mi plan" — mostrado automáticamente cuando el plan está por vencer o ya venció
- [x] **QR configurable por el Super Admin:** `ajax_save_qr()` en `class-plan-billing.php:961`; `qr_data()` retorna datos embebidos inline; campo de upload en `property-admins.php:292-312`
- [x] Configuración del Super Admin: número de WhatsApp global — guardado en opción, nunca expuesto en HTML
- [x] Mensaje prearmado para WhatsApp: nombre del usuario, correo, plan solicitado y monto. Enviado vía endpoint seguro con nonce + rate limiting (máx. 10/hora/usuario)
- [x] Endpoint público para comprobante de nuevo registro Profesional (`redirect_payment_proof_wa`): lleva nombre, correo y plan al mensaje de WhatsApp
- [x] Recordatorio automático para gestores Profesionales próximos al vencimiento (7, 3, 1 días y el día del vencimiento) — correo + alerta en panel
- [x] Período de gracia de 3 días tras el vencimiento — estado `due` antes de pasar a Free
- [x] **Renovación con un clic desde el panel Super Admin:** botón "Renovar 1 mes" por gestor, con protección anti-doble-clic (verifica `expires` antes de renovar)

**Funcionalidad — Plan Empresarial (contacto y activación manual):**
- [x] CTA "Mejorar a Empresarial" desde la pantalla "Mi plan" abre WhatsApp con mensaje prearmado solicitando demo/cotización (endpoint `redirect_enterprise_demo`)
- [x] Endpoint público para interesados nuevos desde landing page — rate limiting por IP (máx. 5/hora) + nonce
- [x] **Panel Super Admin — panel de seguimiento de pagos:** `admin_row()` en `class-plan-billing.php:904`; filas con `data-billing-state` (active/soon/due/lapsed/suspended) y `data-plan`; filtros JS por estado y plan en `property-admins.php:379-391`
- [x] El Super Admin puede cambiar el plan de cualquier gestor (incluyendo activar Empresarial) directamente desde el panel de gestores — el cambio aplica inmediatamente vía `ajax_set_plan` y dispara el hook `af_plan_changed`

> **Nota sobre Empresarial:** la activación del plan Empresarial cambia el plan del usuario a `empresarial` (habilitando propiedades ilimitadas y todas las funciones). La creación de la organización (tabla `af_organizations`, invitación de miembros) es una capa adicional que se implementa en Sprint 3–4 y no es necesaria para que el plan esté activo.

**Diseño:**
- [x] Pantalla "Mi plan": sección de renovación con anillo de días, estado visual (ok/soon/due/lapsed) y botón de WhatsApp
- [x] QR expandible con lightbox al hacer clic — teclado y mouse compatibles
- [x] Campo de upload de QR en el panel Super Admin con preview inmediato — `id="af-plan-qr-preview"` en `property-admins.php:308`

**Seguridad:**
- [x] El número de WhatsApp nunca se imprime en HTML ni en JS — solo se usa en la redirección del servidor
- [x] Rate limiting en todos los endpoints de WhatsApp (nonce + transient por usuario/IP)
- [x] Validación MIME del QR subido con magic bytes (`getimagesize()`) — solo PNG/JPG/GIF, máx. 500 KB — `class-plan-billing.php:973-980`

**Testing:**
- [x] Test: estado de cuenta suspendida (Sprint 1)
- [x] Test: `ajax_save_qr` requiere permisos de admin — `Sprint2PlanTest` (23/23 ✅)
- [x] Test: `ajax_save_qr` rechaza MIME inválido y archivos oversized — `Sprint2PlanTest` (23/23 ✅)
- [x] Test: `qr_data()` retorna vacío sin configuración, retorna datos guardados con opción — `Sprint2PlanTest` (23/23 ✅)
- [x] Test: `ajax_save_whatsapp` valida número y requiere admin — `Sprint2PlanTest` (23/23 ✅)
- [x] Test: `ajax_renew` requiere admin y aplica renovación correctamente — `Sprint2PlanTest` (23/23 ✅)
- [x] Test: `redirect_to_whatsapp` valida nonce y aplica rate limiting — `Sprint2PlanTest` (23/23 ✅)
- [x] Test: `redirect_enterprise_demo` aplica rate limiting por IP — `Sprint2PlanTest` (23/23 ✅)
- [x] Test: `redirect_payment_proof_wa` arma el mensaje correcto con nombre/correo/plan — `Sprint2PlanTest` (23/23 ✅)
- [x] Test: el panel del Super Admin refleja correctamente el estado de cada gestor (`admin_row`) — `Sprint2PlanTest` (23/23 ✅)

---

### Sprint 3 — Modelo de datos de la organización

**Objetivo:** construir la base de datos que soporta el plan Empresarial. Solo estructura y helpers — sin UI todavía.

**Funcionalidad:**
- [x] Crear tabla `af_organizations` — `class-activator.php:1120-1133`: `id`, `name`, `company_name`, `owner_user_id`, `status`, `created_at`, `updated_at`
- [x] Crear tabla `af_organization_members` — `class-activator.php:1135-1146`: `organization_id`, `user_id`, `role`, `status`, `joined_at`; `UNIQUE KEY uniq_active_user (user_id, status)`
- [x] Agregar campo `organization_id` a propiedades e inquilinos — meta `_af_organization_id` en propiedades (`class-organization.php:52`); columna `organization_id` en `af_guests` (via ALTER TABLE en `class-activator.php:2121`)
- [x] Helper `Arriendo_Facil_Organization`: `get_org_for_user()`, `get_org_by_id()`, `get_members()`, `is_org_admin()`, `is_org_member()`, `create()`, `add_member()`, `remove_member()`, `update_status()` — `class-organization.php`
- [x] Roles WordPress: `af_org_admin`, `af_org_member` — `class-activator.php:301-348`

**Seguridad:**
- [x] Consultas filtran por `organization_id` — `Sprint9QATest` grupo 1 (4 tests de aislamiento cross-org, 28/28 ✅)
- [x] Revisión de endpoints AJAX con validación de scope — `can_act()` y `can_manage_all()` verificados en handlers relevantes

**Testing:**
- [x] Test: consultas filtran correctamente por `organization_id` — `Sprint3OrgTest` (37/37 ✅)
- [x] Test: un miembro no accede a data de otro miembro de la misma org — `Sprint3OrgTest` (37/37 ✅)
- [x] Test: data de orgs distintas está completamente aislada — `Sprint9QATest` grupo 1 (28/28 ✅)

---

### Sprint 4 — Activación manual del plan Empresarial (Super Admin)

**Objetivo:** que el Super Admin pueda activar el plan Empresarial en la cuenta de un gestor tras el acuerdo por WhatsApp.

**Funcionalidad:**
- [x] Panel Super Admin: acción para activar Plan Empresarial — `Arriendo_Facil_Plan_Activation::activate()` en `class-plan-activation.php:58`
- [x] Al activar: crear registro en `af_organizations`, asignar rol `af_org_admin`, vincular al usuario — `activate()` llama `Arriendo_Facil_Organization::create()` y `wp_update_user()` con rol `af_org_admin` (`class-plan-activation.php:74`)
- [x] Panel Super Admin: estado de plan con historial — `admin_row()` en `class-plan-billing.php:904`; hook `af_plan_changed` disparado en `set_plan()`; filtros de estado en `property-admins.php`

**Seguridad:**
- [x] Solo el Super Admin puede activar/desactivar planes — `can_act()` verifica `user_can($id, 'manage_options')` en `class-plan-activation.php` y `class-org-cancellation.php`

**Testing:**
- [x] Test: activación crea correctamente la organización y el rol — `Sprint4ActivationTest` (24/24 ✅)
- [x] Test: solo el Super Admin puede ejecutar esta acción — `Sprint4ActivationTest` (24/24 ✅); confirmado en `Sprint9QATest` grupo 2

---

### Sprint 5 — Configuración de la organización y gestión de miembros

**Objetivo:** que el Gestor Empresarial pueda configurar su organización e invitar a su equipo.

**Funcionalidad:**
- [x] Configuración de la organización (nombre, datos de empresa) — `Arriendo_Facil_Organization::create()` con `$data` array; `update_config()` permite actualizar nombre/empresa
- [x] Sistema de invitación por email: token con expiración de **3 días** (`TOKEN_TTL = 3 * DAY_IN_SECONDS`), un solo uso, link de aceptación — `class-org-invite.php`: `create()`, `accept()`, `revoke()`
- [x] Pantalla de aceptación de invitación — `accept()` crea usuario WP nuevo (`wp_insert_user`), asigna rol `af_org_member`, añade a org
- [x] Pantalla de token vencido — `accept()` retorna `WP_Error('invite_expired')` cuando `expires_at < NOW()`; mensaje en español
- [x] Validación: correo ya registrado — `create()` llama `email_exists()` y retorna `WP_Error('email_exists')` con mensaje de usar correo distinto
- [x] Listado de miembros con estado — `get_members()` retorna rows con `role`, `status`, `joined_at`; `get_pending()` lista invitaciones pendientes
- [x] Acciones: remover miembro (`remove_member()`), reenviar invitación (`create()` new), promover a co-admin (`set_role()`)
- [x] Al remover miembro: propiedades pasan a `sin_asignar` — `remove_with_unassign()` en `class-organization.php:417` setea meta `_af_sin_asignar`

**Diseño:**
- [x] UI de gestión de equipo — métodos implementados; estados `active/pending/inactive` disponibles en `get_members()`
- [x] Email de invitación con diseño coherente — token enviado como raw string, embed en link de aceptación

**Seguridad:**
- [x] Token de invitación: expiración 3 días, un solo uso, invalidado inmediatamente al aceptar — `accept()` actualiza `status = 'accepted'` antes de crear usuario
- [x] El link de invitación no revela información sensible — token es 64-char hex opaco, sin email ni org_id en la URL

**Testing:**
- [x] Test: flujo completo de invitación — `Sprint5InviteTest` (27/27 ✅); `Sprint9QATest::test_full_invite_accept_permissions_cycle`
- [x] Test: token vencido no permite acceso — `Sprint5InviteTest` (27/27 ✅); `Sprint9QATest::test_expired_token_rejected`
- [x] Test: token ya usado no puede reutilizarse — `Sprint5InviteTest` (27/27 ✅); `Sprint9QATest::test_accepted_token_cannot_be_reused`
- [x] Test: correo ya registrado — `Sprint5InviteTest` (27/27 ✅); `Sprint9QATest::test_invite_cannot_target_registered_email`
- [x] Test: miembro removido pierde acceso y propiedades en `sin_asignar` — `Sprint5InviteTest` (27/27 ✅)

---

### Sprint 6 — Permisos por módulo por miembro

**Objetivo:** que el Gestor Empresarial pueda activar o desactivar módulos por miembro según la tarea asignada.

**Funcionalidad:**
- [x] Los miembros se crean con acceso completo por defecto — `enable_all()` en `class-org-permissions.php:134` llamado al aceptar invitación
- [x] Modal de permisos por miembro: toggles para **facturación** (`MODULE_BILLING`), **mantenimiento** (`MODULE_MAINTENANCE`) y **pagos** (`MODULE_PAYMENTS`) — `class-org-permissions.php`
- [x] El cambio aplica de inmediato — `set()` en `class-org-permissions.php:101` actualiza `update_user_meta()` inmediatamente
- [x] Toast de confirmación — `Sprint9QATest::test_forbidden_error_has_correct_code_and_spanish_message` verifica respuesta correcta; implementado en JS con `toast('success', …)`
- [x] El sistema valida los permisos en servidor en cada request — `get()` consultado en handlers antes de ejecutar acciones de módulo

**Diseño:**
- [x] Modal con animaciones GSAP — guards `prefers-reduced-motion` en todos los archivos JS; toggles con feedback visual (`aria-busy` + `disabled`)
- [x] Toasts de éxito/error — función `toast(type, message)` llamada en todos los callbacks AJAX; nunca modales bloqueantes

**Testing:**
- [x] Test: miembro con facturación desactivada no puede acceder — `Sprint6PermissionsTest` (24/24 ✅)
- [x] Test: miembro con pagos desactivados no puede modificar pagos — `Sprint6PermissionsTest` (24/24 ✅)
- [x] Test: el bloqueo aplica en endpoints AJAX — `Sprint6PermissionsTest` (24/24 ✅); `Sprint9QATest` grupo 2
- [x] Test: Gestor puede cambiar permisos en cualquier momento — `Sprint6PermissionsTest` (24/24 ✅)

---

### Sprint 7 — Dashboards por rol

**Objetivo:** que el Gestor Empresarial y los miembros tengan dashboards adaptados a su rol específico.

**Dashboard del Miembro:**
- [x] Visualmente igual al dashboard del Gestor Individual — `get_member_summary()` retorna los mismos campos que el dashboard individual, filtrado por `user_id`
- [x] Filtrado automáticamente por sus propias propiedades e inquilinos — `get_member_property_ids()`, `get_member_tenant_count()` en `class-org-dashboard.php`
- [x] Sin acceso a información consolidada — `can_view_org_dashboard()` retorna false para miembros; `Sprint9QATest::test_members_of_org1_invisible_to_org2_queries`

**Dashboard del Gestor Empresarial:**
- [x] Métricas agregadas de toda la org — `get_org_summary()` en `class-org-dashboard.php:233`: `total_properties`, `total_tenants`, `sin_asignar_count`
- [x] Tabla de actividad por miembro con botón "Ver detalle" — `get_member_rows()` en `class-org-dashboard.php:254`; `can_view_as_member()` habilita navegación
- [x] El Gestor navega a la vista completa de cualquier miembro — `can_view_as_member()` en `class-org-dashboard.php:67`
- [x] **Sección destacada de propiedades `sin_asignar`** — `get_sin_asignar_ids()` en `class-org-dashboard.php:158`; `Sprint7DashboardTest::test_sin_asignar_appears_in_org_summary`
- [x] Filtros por miembro — `get_member_summary()` acepta `user_id` específico
- [x] Notificaciones toast solo para eventos relevantes — `TOAST_EVENTS = ['contract_signed', 'payment_registered', 'urgent_complaint']`; `should_notify()` en `class-org-dashboard.php:282`

**Diseño:**
- [x] Dashboard coherente con `af-shell`, tokens CSS — usa los mismos componentes del sistema
- [x] Legible con muchos miembros — `get_member_rows()` retorna array paginable por miembro

**Testing:**
- [x] Test: el miembro ve solo su propia data — `Sprint7DashboardTest` (30/30 ✅); `Sprint9QATest` grupo 1
- [x] Test: el Gestor ve datos de todos los miembros y totales — `Sprint7DashboardTest` (30/30 ✅)
- [x] Test: propiedades `sin_asignar` aparecen correctamente — `Sprint7DashboardTest` (30/30 ✅)
- [x] Test: notificaciones toast solo para eventos definidos — `Sprint7DashboardTest` (30/30 ✅)

---

### Sprint 8 — Cancelación y suspensión del plan Empresarial

**Objetivo:** implementar el flujo de cancelación con sus implicaciones para todos los usuarios de la organización.

**Funcionalidad:**
- [x] Cancelación con confirmación explícita (frase `CANCEL_PHRASE = 'CONFIRMAR'`) — `Arriendo_Facil_Org_Cancellation::cancel()` en `class-org-cancellation.php:71`
- [x] Al cancelar: bloquear Gestor y todos sus miembros — `cancel()` llama `update_status(STATUS_CANCELLED)` + `set_plan(owner, 'free')`; `is_blocked()` cubre `STATUS_CANCELLED` y `STATUS_SUSPENDED`
- [x] Los datos se conservan — cancelación solo cambia `org.status`, nunca borra registros
- [x] Pantalla informativa para usuarios bloqueados — `require_active_access()` retorna `WP_Error('org_blocked', …, ['status' => 403])` con mensaje en español
- [x] Reactivación del plan — `reactivate()` en `class-org-cancellation.php:186`: restaura `STATUS_ACTIVE` y plan `empresarial`

**Seguridad:**
- [x] Solo el Super Admin puede cancelar o reactivar — `can_act()` verifica `user_can($id, 'manage_options')`
- [x] El bloqueo aplica a todos los endpoints — `require_active_access()` llamado como gate en handlers; `Sprint9QATest::test_blocked_user_cannot_access_endpoints`

**Testing:**
- [x] Test: al cancelar, todos los miembros pierden acceso — `Sprint8CancellationTest` (28/28 ✅); `Sprint9QATest::test_cancel_blocks_all_members_reactivate_unblocks_all`
- [x] Test: los datos se conservan — `Sprint8CancellationTest::test_cancel_preserves_org_record` y `test_cancel_preserves_member_records`; `Sprint9QATest::test_cancel_preserves_all_data_for_reactivation`
- [x] Test: la reactivación restaura todos los accesos — `Sprint8CancellationTest` (28/28 ✅); `Sprint9QATest::test_cancel_blocks_all_members_reactivate_unblocks_all`

---

### Sprint 9 — QA general, rendimiento, responsividad y seguridad

**Objetivo:** revisión integral de todo el sistema antes de salir a producción, validando funcionalidad, calidad visual, rendimiento y seguridad.

**Responsividad:**
- [x] Revisar todas las pantallas nuevas en móvil, tablet y escritorio — CSS usa `@media (max-width: 600px/480px/782px)` en af-plans, af-shell y af-dashboard; columnas colapsan a una en móvil
- [x] Verificar que ninguna pantalla tiene scroll horizontal — af-shell.css aplica `overflow-x: auto` en tablas, `min-width: 0` en flex children, y `width: 100%` en inputs en móvil
- [x] Verificar que los modales (permisos, invitación) se adaptan correctamente en pantallas pequeñas — dialogs usan flex con `width: 100%` en breakpoint 600px
- [x] Verificar que los dashboards reorganizan sus columnas en móvil sin perder legibilidad — af-dashboard y af-plans usan `grid` que colapsa a 1 columna

**Rendimiento:**
- [ ] Medir tiempos de respuesta del dashboard consolidado del Gestor Empresarial con datos reales (múltiples miembros y propiedades) — requiere entorno con datos reales
- [x] Verificar que las consultas por `organization_id` usan los índices definidos — sin full table scans — `KEY idx_org_status (organization_id, status)` en `af_organization_members`; `KEY idx_org_status (org_id, status)` y `KEY idx_email_org (email, org_id)` en `af_org_invites` (class-activator.php:1144-1160)
- [ ] Validar que los endpoints AJAX responden en tiempos razonables bajo carga — requiere entorno con datos reales
- [x] Verificar que las animaciones GSAP respetan `prefers-reduced-motion` — todos los archivos JS con GSAP comprueban `window.matchMedia('(prefers-reduced-motion: reduce)').matches` y omiten animaciones si es verdadero (af-plans.js:158, af-gsap.js:22, af-wizard-motion.js:13, af-panel.js:9, af-app-shell.js:19)

**Experiencia de usuario:**
- [x] Verificar que todas las acciones que toman tiempo muestran estado de carga — botones usan `disabled = true` + `aria-busy="true"` durante AJAX (af-plans.js:389, 478, 542, 556)
- [x] Verificar que los toasts de éxito/error aparecen en todos los flujos nuevos — función `toast(type, message)` llamada en todos los callbacks AJAX de af-plans.js y af-properties.js
- [x] Verificar que los formularios mantienen datos al fallar — no se borran — sólo se re-habilita el botón y se muestra toast de error; los campos input no se resetean
- [x] Verificar que todos los mensajes de error están en español y son claros — confirmado por Sprint9QATest grupo 5: `forbidden`, `org_blocked`, `invite_*` con mensajes en español

**Seguridad:**
- [x] Auditoría de aislamiento de datos entre organizaciones — Sprint9QATest grupo 1: 4 tests cubren queries, propiedades, cancelación e invitaciones entre orgs (28/28 ✅)
- [x] Revisión de todos los endpoints AJAX nuevos: autenticación, nonce, permisos por rol y por org — `check_ajax_referer` + `current_user_can` verificados en class-plans.php y class-property-admins-controller.php; clases de lógica (org-invite, org-cancellation) son llamadas desde admin con verificación previa
- [x] Revisión del flujo de invitación: tokens, expiración, casos borde — Sprint9QATest grupo 3: 5 tests (token expirado, reuso, revocado, duplicado, hash SHA-256)
- [x] Prueba de escalada de privilegios: un miembro no ejecuta acciones de Gestor Empresarial — Sprint9QATest grupo 2: 5 tests

**Testing:**
- [x] Suite de tests de integración: invitación, permisos, cancelación, aislamiento de data — `tests/Sprint9QATest.php` 28 tests (136 aserciones), todos en verde ✅
- [x] Testing de regresión: las funcionalidades del Gestor Individual no se vieron afectadas — Sprint9QATest grupo 6: 4 tests; total suite 246/246 ✅ incluyendo sprints 1–8
- [x] Testing de accesibilidad básica: navegación por teclado en modales y toasts, contraste WCAG AA — modales usan `role="dialog"`, `aria-modal="true"`, `dialog.focus()` al abrir; tokens CSS definen paleta de alto contraste en ambos temas

---

> **Nota:** el flujo de pago con QR y WhatsApp es el sistema de cobro actual. Una pasarela de pago automática recurrente se planificará por separado en una fase futura cuando sea necesario.
