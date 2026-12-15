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

El sistema **no integra pasarela de pago automática** por el momento. El flujo de cobro es manual asistido por WhatsApp:

**Al vencer el plan Free (o al querer contratar Profesional):**
1. El sistema muestra una alerta en el panel + notificación al gestor.
2. Se muestra un **QR de pago** correspondiente al plan.
3. El gestor realiza el pago y envía el comprobante por **WhatsApp** indicando: nombre, correo electrónico y el plan al que desea cambiar.
4. El Super Admin recibe el comprobante, verifica y activa el plan manualmente.

**Para pagos mensuales recurrentes (Plan Profesional):**
1. El sistema genera una alerta próxima al vencimiento del ciclo mensual.
2. Se muestra el **QR de pago del mes** correspondiente.
3. El gestor paga y envía el comprobante por **WhatsApp** indicando que es el pago mensual.
4. El Super Admin verifica y registra el pago, manteniendo el plan activo.

---

## Permisos de miembros

Los miembros del equipo se crean con **acceso completo** a todas las funcionalidades de gestor. El Gestor Empresarial puede luego restringir permisos por miembro según su necesidad desde una pantalla dedicada.

**Permisos configurables por miembro** _(diseño pendiente de definir en detalle)_:
- Acceso a módulo de pagos
- Acceso a módulo de contratos
- Acceso a módulo de facturación
- Solo lectura vs edición

La pantalla de gestión de permisos debe ser un **modal moderno** con animaciones fluidas (GSAP) que permita activar/desactivar permisos de forma clara y visual.

---

## Notificaciones del Gestor Empresarial

El Gestor Empresarial **no recibe notificaciones de cada acción** de sus miembros. Solo se notifican eventos relevantes:

**Notificaciones de éxito:**
- Contrato o arriendo concretado por un miembro
- Pago registrado exitosamente

**Notificaciones urgentes/importantes:**
- Queja o incidencia reportada por un inquilino
- Acción que requiere aprobación o revisión del administrador

El criterio es: **notificar lo que importa, no crear ruido**. Las acciones del día a día de cada miembro quedan visibles en el dashboard consolidado pero no generan alertas activas.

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

## Pendiente por definir

### Miembros — datos al ser removido
- [ ] ¿Qué ocurre con los datos del miembro al ser removido? ¿Se reasignan automáticamente al Gestor Empresarial o quedan en un estado "sin asignar" hasta que el admin los tome?
Se quede en estado sin asignar hasta que el Gestor Empresarial lo reasigne manualmente o el decida tomarlo el mismo. 

### Invitación de miembros — casos borde
- [ ] ¿Cuánto tiempo dura el token de invitación antes de expirar? (referencia: el token de verificación de email dura 24h)
Siento que puede ser unos 3 dias antes de expirar. pero su ya se ocupo ya no debe ser reutilizado.
- [ ] ¿Qué mensaje o pantalla ve el invitado si intenta usar un token ya vencido?
El invitado verá un mensaje indicando que el token ha expirado y deberá solicitar una nueva invitación.

### Permisos granulares — detalle de módulos
- [ ] ¿Qué módulos exactos son configurables por el Gestor Empresarial? (pagos, contratos, facturación, catálogo, mantenimiento, inquilinos, reportes)
Seria el tema de facturacion, mantenimiento y pagos.
- [ ] ¿Los permisos son por módulo completo o hay niveles dentro de cada módulo (solo lectura vs. edición vs. aprobación)?
MMmm no se aqui si ayudame a cual es mejor porque el administrador va a designar las tareas que que se trabaje y no va a estar al pendiente de eso constantemente.

### Dashboard — métricas por rol
- [ ] ¿Qué métricas específicas ve el **Miembro** en su dashboard? (propiedades propias, pagos pendientes de sus inquilinos, contratos por vencer de sus propiedades)
debe ver lo mismo como si fuera un gestor de propiedades individual esto visualmente ocupa un dashboard similar pero filtrado por sus propias propiedades y no tendrá acceso a la información consolidada de toda la organización.
- [ ] ¿Qué métricas específicas ve el **Gestor Empresarial** en su dashboard consolidado? (totales de toda la org, actividad por miembro, vacancia global, alertas de cobro)

### Pago con QR
- [ ] ¿El QR de pago es estático (siempre el mismo) o dinámico por usuario/monto/ciclo?
- [ ] ¿A qué número de WhatsApp se envía el comprobante? ¿El mismo configurado para el plan Empresarial o uno distinto?
- [ ] ¿El Super Admin tiene un panel o vista para hacer seguimiento de los comprobantes recibidos y pagos pendientes de cada gestor?

### Diseño — pantalla de permisos de miembro
- [ ] Definir qué elementos del modal de permisos se animan con GSAP (entradas, toggles, confirmaciones)
- [ ] ¿El cambio de permisos aplica de inmediato o requiere confirmación del miembro?

---

## Plan de implementación por fases

> Las fases están ordenadas por dependencia técnica y riesgo. Cada una debe quedar estable antes de avanzar a la siguiente.

---

### Sprint 0 — Definición y diseño _(pre-desarrollo)_

**Objetivo:** cerrar los pendientes de diseño y arquitectura antes de escribir código.

**Tareas:**
- [ ] Resolver los ítems de _Pendiente por definir_ (métricas de dashboard, módulos de permisos, QR de pago)
- [ ] Esquema final de BD: `af_organizations`, `af_organization_members`, campos `organization_id`
- [ ] Definir roles WordPress nuevos: `af_org_admin`, `af_org_member` y sus capacidades
- [ ] Wireframes: configuración de organización, gestión de miembros, modal de permisos, dashboard por rol, pantalla de invitación, pantalla de pago con QR

---

### Sprint 1 — Enforcement de límites de plan

**Objetivo:** que los límites del plan Free y Profesional funcionen correctamente en el sistema.

**Funcionalidad:**
- [ ] Límite de 1 propiedad para plan Free (en `ajax_create_building` / `ajax_create_unit`)
- [ ] Límite de 5 propiedades para plan Profesional con el mismo mecanismo
- [ ] Suspensión automática al vencer el mes Free: cron que bloquea el acceso al expirar
- [ ] Componente modal paywall reutilizable (`af-paywall-modal`) para funciones bloqueadas
- [ ] Pantalla de cuenta suspendida con instrucciones claras para contratar un plan

**Seguridad:**
- [ ] Los límites se validan en servidor — no solo en la UI
- [ ] La suspensión bloquea el panel y todos los endpoints AJAX

**Testing:**
- [ ] Test: gestor Free no puede crear segunda propiedad
- [ ] Test: gestor Profesional no puede crear sexta propiedad
- [ ] Test: cuenta suspendida no puede operar tras vencer el mes Free
- [ ] Test: modal paywall aparece en las secciones correctas

---

### Sprint 2 — Flujo de pago con QR y WhatsApp

**Objetivo:** implementar el flujo de cobro manual asistido por WhatsApp para el plan Profesional.

**Funcionalidad:**
- [ ] Pantalla de pago: alerta en el panel al acercarse/vencer el período Free
- [ ] Generación y display del QR de pago correspondiente al plan
- [ ] Mensaje predefinido para WhatsApp con nombre del usuario, correo y plan solicitado
- [ ] Recordatorio mensual para gestores Profesionales próximos al vencimiento del ciclo
- [ ] Vista en Super Admin para hacer seguimiento de pagos pendientes y comprobantes recibidos

**Diseño:**
- [ ] Pantalla de pago clara, con el QR prominente y las instrucciones de WhatsApp en pasos simples

**Testing:**
- [ ] Test: alerta aparece correctamente antes del vencimiento
- [ ] Test: el link de WhatsApp incluye el mensaje correcto con los datos del usuario

---

### Sprint 3 — Modelo de datos de la organización

**Objetivo:** construir la base de datos que soporta el plan Empresarial. Solo estructura y helpers — sin UI todavía.

**Funcionalidad:**
- [ ] Crear tabla `af_organizations` (nombre, datos de empresa, `owner_user_id`, estado, fecha de activación)
- [ ] Crear tabla `af_organization_members` (`organization_id`, `user_id`, rol, estado, fecha de ingreso) con restricción única por `user_id`
- [ ] Agregar campo `organization_id` a propiedades e inquilinos (nullable)
- [ ] Helper `Arriendo_Facil_Organization`: `get_org_for_user()`, `get_members()`, `is_org_admin()`, `is_org_member()`
- [ ] Roles WordPress: `af_org_admin`, `af_org_member` con sus capacidades

**Seguridad:**
- [ ] Todas las consultas de propiedades e inquilinos filtran por `organization_id` — ninguna query devuelve data de otra organización
- [ ] Revisión de cada endpoint AJAX existente para agregar validación de scope de organización

**Testing:**
- [ ] Test: consultas filtran correctamente por `organization_id`
- [ ] Test: un miembro no accede a data de otro miembro de la misma org
- [ ] Test: data de orgs distintas está completamente aislada

---

### Sprint 4 — Activación manual del plan Empresarial (Super Admin)

**Objetivo:** que el Super Admin pueda activar el plan Empresarial en la cuenta de un gestor tras el acuerdo por WhatsApp.

**Funcionalidad:**
- [ ] Panel Super Admin: acción para activar Plan Empresarial en un usuario
- [ ] Al activar: crear registro en `af_organizations`, asignar rol `af_org_admin`, vincular al usuario
- [ ] Panel Super Admin: estado de plan de cada gestor (Free, Profesional, Empresarial, Suspendido) con historial de cambios

**Seguridad:**
- [ ] Solo el Super Admin puede activar/desactivar planes — ningún gestor cambia su propio plan

**Testing:**
- [ ] Test: activación crea correctamente la organización y el rol
- [ ] Test: solo el Super Admin puede ejecutar esta acción

---

### Sprint 5 — Configuración de la organización y gestión de miembros

**Objetivo:** que el Gestor Empresarial pueda configurar su organización e invitar a su equipo.

**Funcionalidad:**
- [ ] Pantalla de configuración de la organización (nombre, datos de la empresa, logo)
- [ ] Sistema de invitación por email: token con expiración, link de aceptación, posibilidad de reenvío
- [ ] Pantalla de aceptación de invitación — crea usuario nuevo en el sistema
- [ ] Validación: si el correo ya tiene cuenta, mostrar mensaje indicando que debe usar un correo distinto
- [ ] Listado de miembros con estado (activo, pendiente de aceptar, inactivo)
- [ ] Acciones: remover miembro, reenviar invitación, promover a co-administrador
- [ ] Al remover un miembro: sus propiedades e inquilinos quedan en la organización

**Diseño:**
- [ ] UI de gestión de equipo clara: listado, estado de invitación, acciones por miembro
- [ ] Email de invitación con diseño coherente al sistema actual

**Seguridad:**
- [ ] Token de invitación: expiración, un solo uso, invalidación tras aceptar
- [ ] El link de invitación no revela información sensible

**Testing:**
- [ ] Test: flujo completo de invitación (envío → aceptación → acceso del miembro)
- [ ] Test: token vencido no permite acceso
- [ ] Test: correo ya registrado muestra el mensaje correcto
- [ ] Test: miembro removido pierde acceso pero su data queda en la org

---

### Sprint 6 — Permisos granulares por miembro

**Objetivo:** que el Gestor Empresarial pueda configurar qué puede hacer cada miembro dentro de la organización.

**Funcionalidad:**
- [ ] Los miembros se crean con acceso completo por defecto
- [ ] Modal de permisos por miembro: activar/desactivar módulos (pagos, contratos, facturación, catálogo, mantenimiento, inquilinos, reportes)
- [ ] Los permisos aplican de inmediato al guardar
- [ ] El sistema valida los permisos en servidor en cada request — no solo en la UI

**Diseño:**
- [ ] Modal moderno con animaciones GSAP: entradas suaves, toggles con feedback visual, confirmación de guardado
- [ ] Diseño claro para distinguir permisos activos vs desactivados por módulo

**Testing:**
- [ ] Test: miembro con acceso a pagos desactivado no puede ver ni modificar pagos
- [ ] Test: el bloqueo de permisos aplica también en endpoints AJAX
- [ ] Test: el Gestor Empresarial puede cambiar permisos en cualquier momento

---

### Sprint 7 — Dashboard consolidado del Gestor Empresarial

**Objetivo:** que el Gestor Empresarial y los miembros tengan dashboards adaptados a su rol.

**Funcionalidad:**
- [ ] **Dashboard del Miembro:** propiedades propias, pagos pendientes de sus inquilinos, contratos por vencer de sus propiedades
- [ ] **Dashboard del Gestor Empresarial:** métricas consolidadas de toda la org, actividad por miembro, vacancia global, contratos por vencer (30/60/90 días), alertas de cobro
- [ ] Filtros en el dashboard del Gestor Empresarial: ver toda la org o filtrar por miembro específico
- [ ] Notificaciones al Gestor Empresarial solo para eventos relevantes: contrato concretado, pago registrado, quejas o incidencias urgentes — sin spam de notificaciones del día a día

**Diseño:**
- [ ] Dashboard coherente con el diseño actual del sistema (`af-shell`, tokens, semáforo de cobros)
- [ ] Legible con muchos miembros y propiedades

**Testing:**
- [ ] Test: las métricas del Gestor reflejan correctamente la data de todos los miembros
- [ ] Test: un miembro no puede acceder al dashboard consolidado del Gestor
- [ ] Test: las notificaciones se disparan solo para los eventos definidos

---

### Sprint 8 — Cancelación y suspensión del plan Empresarial

**Objetivo:** implementar el flujo de cancelación con sus implicaciones para todos los usuarios de la organización.

**Funcionalidad:**
- [ ] Cancelación desde el Super Admin con confirmación explícita (cláusula de contrato)
- [ ] Al cancelar: bloquear acceso a Gestor Empresarial y todos sus miembros simultáneamente
- [ ] Los datos se conservan — no se eliminan
- [ ] Pantalla informativa para usuarios bloqueados
- [ ] Reactivación del plan desde el Super Admin si el cliente retoma

**Seguridad:**
- [ ] Solo el Super Admin puede cancelar o reactivar
- [ ] El bloqueo aplica a todos los endpoints, no solo a la UI

**Testing:**
- [ ] Test: al cancelar, todos los miembros de la org pierden acceso
- [ ] Test: los datos se conservan tras la cancelación
- [ ] Test: la reactivación restaura todos los accesos correctamente

---

### Sprint 9 — QA general, seguridad y corrección de errores

**Objetivo:** revisión integral de todo el sistema antes de salir a producción.

**Seguridad:**
- [ ] Auditoría de aislamiento de datos entre organizaciones
- [ ] Revisión de todos los endpoints AJAX nuevos: autenticación, nonce, permisos por rol y por org
- [ ] Revisión del flujo de invitación: tokens, expiración, casos borde
- [ ] Prueba de escalada de privilegios: un miembro no ejecuta acciones de Gestor Empresarial

**Testing:**
- [ ] Suite de tests de integración: invitación, permisos, cancelación, aislamiento de data, flujo QR
- [ ] Testing de regresión: las funcionalidades del Gestor Individual no se vieron afectadas
- [ ] Testing de UI en los navegadores y dispositivos objetivo

---

> **Nota:** el flujo de pago con QR y WhatsApp es el sistema de cobro actual. Una pasarela de pago automática recurrente se planificará por separado en una fase futura cuando sea necesario.
