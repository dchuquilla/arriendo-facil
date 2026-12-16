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
- [ ] Esquema final de BD: `af_organizations`, `af_organization_members`, campo `organization_id` en propiedades e inquilinos, estado `sin_asignar`, índices para consultas por `organization_id`
- [ ] Definir roles WordPress nuevos: `af_org_admin`, `af_org_member` con sus capacidades específicas
- [ ] Mapear todos los endpoints AJAX existentes que necesitan validación de scope de organización

**Diseño de UI (wireframes):**
- [ ] Dashboard del Miembro (igual al individual, filtrado)
- [ ] Dashboard del Gestor Empresarial: sección de métricas consolidadas, tabla de actividad por miembro, sección destacada de propiedades `sin_asignar`
- [ ] Modal de permisos por miembro: 3 toggles (Facturación, Mantenimiento, Pagos) + toast de confirmación
- [ ] Pantalla de configuración de organización
- [ ] Pantalla de gestión de miembros: listado con estados y acciones
- [ ] Pantalla de invitación (email) y pantalla de aceptación de invitación
- [ ] Pantalla de token vencido
- [ ] Pantalla de pago con QR + pasos para WhatsApp
- [ ] Panel de seguimiento de pagos del Super Admin
- [ ] Pantalla de cuenta suspendida / plan vencido

**Calidad:**
- [ ] Definir breakpoints y comportamiento responsivo de cada pantalla antes de implementar
- [ ] Confirmar que las animaciones GSAP planificadas respetan `prefers-reduced-motion`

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

**Objetivo:** implementar el flujo de cobro manual asistido por WhatsApp para todos los planes, incluyendo el flujo de contacto del Plan Empresarial.

**Funcionalidad — Plan Free y Profesional (QR + comprobante):**
- [x] Alerta en el panel al acercarse/vencer el período Free o el ciclo mensual Profesional (cron diario + heartbeat)
- [x] Display del **QR de pago** en la pantalla "Mi plan" — mostrado automáticamente cuando el plan está por vencer o ya venció
- [ ] **QR configurable por el Super Admin:** campo para subir/reemplazar la imagen del QR desde el panel (banco o Deuna genera el QR real; si cambia la cuenta, el admin sube uno nuevo). Almacenado como opción, embebido inline (no URL pública) para evitar hotlinking
- [x] Configuración del Super Admin: número de WhatsApp global — guardado en opción, nunca expuesto en HTML
- [x] Mensaje prearmado para WhatsApp: nombre del usuario, correo, plan solicitado y monto. Enviado vía endpoint seguro con nonce + rate limiting (máx. 10/hora/usuario)
- [x] Endpoint público para comprobante de nuevo registro Profesional (`redirect_payment_proof_wa`): lleva nombre, correo y plan al mensaje de WhatsApp
- [x] Recordatorio automático para gestores Profesionales próximos al vencimiento (7, 3, 1 días y el día del vencimiento) — correo + alerta en panel
- [x] Período de gracia de 3 días tras el vencimiento — estado `due` antes de pasar a Free
- [x] **Renovación con un clic desde el panel Super Admin:** botón "Renovar 1 mes" por gestor, con protección anti-doble-clic (verifica `expires` antes de renovar)

**Funcionalidad — Plan Empresarial (contacto y activación manual):**
- [x] CTA "Mejorar a Empresarial" desde la pantalla "Mi plan" abre WhatsApp con mensaje prearmado solicitando demo/cotización (endpoint `redirect_enterprise_demo`)
- [x] Endpoint público para interesados nuevos desde landing page — rate limiting por IP (máx. 5/hora) + nonce
- [ ] **Panel Super Admin — panel de seguimiento de pagos:** filtros por estado (activo / próximo a vencer / vencido / suspendido) y por plan. Permite identificar rápidamente gestores con pagos pendientes o suspendidos
- [x] El Super Admin puede cambiar el plan de cualquier gestor (incluyendo activar Empresarial) directamente desde el panel de gestores — el cambio aplica inmediatamente vía `ajax_set_plan` y dispara el hook `af_plan_changed`

> **Nota sobre Empresarial:** la activación del plan Empresarial cambia el plan del usuario a `empresarial` (habilitando propiedades ilimitadas y todas las funciones). La creación de la organización (tabla `af_organizations`, invitación de miembros) es una capa adicional que se implementa en Sprint 3–4 y no es necesaria para que el plan esté activo.

**Diseño:**
- [x] Pantalla "Mi plan": sección de renovación con anillo de días, estado visual (ok/soon/due/lapsed) y botón de WhatsApp
- [x] QR expandible con lightbox al hacer clic — teclado y mouse compatibles
- [ ] Campo de upload de QR en el panel Super Admin con preview inmediato

**Seguridad:**
- [x] El número de WhatsApp nunca se imprime en HTML ni en JS — solo se usa en la redirección del servidor
- [x] Rate limiting en todos los endpoints de WhatsApp (nonce + transient por usuario/IP)
- [ ] Validación MIME del QR subido (magic bytes, no solo extensión) — solo PNG/JPG/GIF, máx. 500 KB

**Testing:**
- [x] Test: estado de cuenta suspendida (Sprint 1)
- [ ] Test: `ajax_save_qr` requiere permisos de admin
- [ ] Test: `ajax_save_qr` rechaza MIME inválido y archivos oversized
- [ ] Test: `qr_data()` retorna vacío sin configuración, retorna datos guardados con opción
- [ ] Test: `ajax_save_whatsapp` valida número y requiere admin
- [ ] Test: `ajax_renew` requiere admin y aplica renovación correctamente
- [ ] Test: `redirect_to_whatsapp` valida nonce y aplica rate limiting
- [ ] Test: `redirect_enterprise_demo` aplica rate limiting por IP
- [ ] Test: `redirect_payment_proof_wa` arma el mensaje correcto con nombre/correo/plan
- [ ] Test: el panel del Super Admin refleja correctamente el estado de cada gestor (`admin_row`)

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
- [ ] Sistema de invitación por email: token con expiración de **3 días**, un solo uso, link de aceptación, posibilidad de reenvío
- [ ] Pantalla de aceptación de invitación — crea usuario nuevo en el sistema
- [ ] Pantalla de token vencido: mensaje claro indicando que debe solicitar una nueva invitación al Gestor Empresarial
- [ ] Validación: si el correo ya tiene cuenta en el sistema, mostrar mensaje indicando que debe usar un correo distinto
- [ ] Listado de miembros con estado (activo, pendiente de aceptar, inactivo)
- [ ] Acciones: remover miembro, reenviar invitación, promover a co-administrador
- [ ] Al remover un miembro: sus propiedades e inquilinos pasan a estado `sin_asignar` dentro de la organización — el Gestor los ve y puede reasignarlos o tomarlos él mismo

**Diseño:**
- [ ] UI de gestión de equipo clara: listado, estado de invitación, acciones por miembro
- [ ] Email de invitación con diseño coherente al sistema actual

**Seguridad:**
- [ ] Token de invitación: expiración a 3 días, un solo uso, invalidación inmediata tras aceptar
- [ ] El link de invitación no revela información sensible

**Testing:**
- [ ] Test: flujo completo de invitación (envío → aceptación → acceso del miembro)
- [ ] Test: token vencido no permite acceso y muestra el mensaje correcto
- [ ] Test: token ya usado no puede reutilizarse
- [ ] Test: correo ya registrado muestra el mensaje de usar otro correo
- [ ] Test: miembro removido pierde acceso y sus propiedades quedan en estado `sin_asignar`

---

### Sprint 6 — Permisos por módulo por miembro

**Objetivo:** que el Gestor Empresarial pueda activar o desactivar módulos por miembro según la tarea asignada.

**Funcionalidad:**
- [ ] Los miembros se crean con acceso completo por defecto
- [ ] Modal de permisos por miembro: toggles para **facturación**, **mantenimiento** y **pagos**
- [ ] El cambio aplica de inmediato — sin confirmación del miembro
- [ ] El Gestor Empresarial recibe un toast de confirmación (animación GSAP, desaparece automáticamente)
- [ ] El sistema valida los permisos en servidor en cada request — no solo en la UI

**Diseño:**
- [ ] Modal moderno con animaciones GSAP: entrada suave, toggles con feedback visual inmediato
- [ ] Toasts de éxito/error para todas las acciones del modal — nunca modales bloqueantes

**Testing:**
- [ ] Test: miembro con facturación desactivada no puede acceder al módulo
- [ ] Test: miembro con pagos desactivados no puede ver ni modificar pagos
- [ ] Test: el bloqueo aplica en endpoints AJAX, no solo en la UI
- [ ] Test: el Gestor Empresarial puede cambiar permisos en cualquier momento y aplica de inmediato

---

### Sprint 7 — Dashboards por rol

**Objetivo:** que el Gestor Empresarial y los miembros tengan dashboards adaptados a su rol específico.

**Dashboard del Miembro:**
- [ ] Visualmente igual al dashboard del Gestor Individual — mismos componentes, mismo diseño
- [ ] Filtrado automáticamente por sus propias propiedades e inquilinos
- [ ] Sin acceso a información consolidada de la organización

**Dashboard del Gestor Empresarial:**
- [ ] Métricas agregadas de toda la organización: totales financieros, vacancia global, contratos por vencer (30/60/90 días), alertas de cobro pendientes
- [ ] Tabla de actividad por miembro: propiedades activas, inquilinos activos, pagos registrados este mes, contratos próximos a vencer — con botón "Ver detalle" que abre la vista completa de ese miembro
- [ ] El Gestor puede navegar a la vista completa de cualquier miembro y ver sus propiedades e inquilinos como si fuera él
- [ ] **Sección destacada de propiedades `sin_asignar`**: separada visualmente del resto, con alerta clara para que el Gestor las identifique y reasigne rápido
- [ ] Filtros: ver toda la org o filtrar por miembro específico
- [ ] Notificaciones como toasts (GSAP) solo para eventos relevantes: contrato concretado, pago registrado, quejas urgentes — sin spam del día a día

**Diseño:**
- [ ] Dashboard coherente con el diseño actual del sistema (`af-shell`, tokens, semáforo de cobros)
- [ ] Legible con muchos miembros y propiedades

**Testing:**
- [ ] Test: el miembro ve solo su propia data — nunca la de otros miembros
- [ ] Test: el Gestor ve datos de todos los miembros y los totales consolidados
- [ ] Test: las propiedades `sin_asignar` aparecen correctamente en el dashboard del Gestor
- [ ] Test: las notificaciones toast se disparan solo para los eventos definidos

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

### Sprint 9 — QA general, rendimiento, responsividad y seguridad

**Objetivo:** revisión integral de todo el sistema antes de salir a producción, validando funcionalidad, calidad visual, rendimiento y seguridad.

**Responsividad:**
- [ ] Revisar todas las pantallas nuevas en móvil, tablet y escritorio
- [ ] Verificar que ninguna pantalla tiene scroll horizontal
- [ ] Verificar que los modales (permisos, invitación) se adaptan correctamente en pantallas pequeñas
- [ ] Verificar que los dashboards reorganizan sus columnas en móvil sin perder legibilidad

**Rendimiento:**
- [ ] Medir tiempos de respuesta del dashboard consolidado del Gestor Empresarial con datos reales (múltiples miembros y propiedades)
- [ ] Verificar que las consultas por `organization_id` usan los índices definidos — sin full table scans
- [ ] Validar que los endpoints AJAX responden en tiempos razonables bajo carga
- [ ] Verificar que las animaciones GSAP respetan `prefers-reduced-motion`

**Experiencia de usuario:**
- [ ] Verificar que todas las acciones que toman tiempo muestran estado de carga
- [ ] Verificar que los toasts de éxito/error aparecen en todos los flujos nuevos
- [ ] Verificar que los formularios mantienen datos al fallar — no se borran
- [ ] Verificar que todos los mensajes de error están en español y son claros

**Seguridad:**
- [ ] Auditoría de aislamiento de datos entre organizaciones
- [ ] Revisión de todos los endpoints AJAX nuevos: autenticación, nonce, permisos por rol y por org
- [ ] Revisión del flujo de invitación: tokens, expiración, casos borde
- [ ] Prueba de escalada de privilegios: un miembro no ejecuta acciones de Gestor Empresarial

**Testing:**
- [ ] Suite de tests de integración: invitación, permisos, cancelación, aislamiento de data, flujo QR
- [ ] Testing de regresión: las funcionalidades del Gestor Individual no se vieron afectadas
- [ ] Testing de accesibilidad básica: navegación por teclado en modales y toasts, contraste WCAG AA

---

> **Nota:** el flujo de pago con QR y WhatsApp es el sistema de cobro actual. Una pasarela de pago automática recurrente se planificará por separado en una fase futura cuando sea necesario.
