# Sprint 10 — UI e Integración del Plan Empresarial

**Estado:** ✅ Sprint completo — Fases 1–6 implementadas y en verde  
**Dependencias:** Sprints 3-9 completos (backend / lógica de negocio)

---

## Contexto

Los Sprints 3-9 construyeron la capa de lógica de negocio completa:
- `class-organization.php` — crear orgs, gestionar miembros, `sin_asignar`
- `class-plan-activation.php` — activar/desactivar plan Empresarial (Super Admin)
- `class-org-invite.php` — invitaciones con tokens SHA-256, expiración 3 días
- `class-org-permissions.php` — permisos por módulo por miembro
- `class-org-dashboard.php` — métricas consolidadas, actividad por miembro
- `class-org-cancellation.php` — cancelar/reactivar con cláusula de confirmación

**Lo que falta es conectar esa lógica al panel WordPress:** páginas admin, vistas PHP, endpoints AJAX y JavaScript de interacción.

---

## Flujo de negocio corregido

```
Super Admin activa plan Empresarial para un gestor (solo flip de plan + rol WP)
  │   NO crea organización — el gestor lo hace desde su propio panel
  └─→ Gestor queda con plan='empresarial', sin org aún

Gestor entra a su panel (admin/views/dashboard.php)
  │
  ├── plan='empresarial' + SIN org creada
  │       └─→ Modal de onboarding: "Crea tu organización" (nombre + empresa)
  │               └─→ AJAX af_create_org → Organization::create()
  │
  ├── plan='empresarial' + org activa + is_org_admin()
  │       └─→ Dashboard Gestor Empresarial (panel consolidado encima del dashboard)
  │
  ├── is_org_member() (no es admin de la org)
  │       └─→ Dashboard Miembro (filtrado por sus propiedades)
  │
  └── gestor free/basic (sin plan empresarial)
          └─→ Dashboard actual (sin cambios)

Endpoints AJAX nuevos (todos requieren nonce + is_user_logged_in())
  ├── wp_ajax_af_activate_empresarial_plan  (Solo Super Admin — solo flip de plan)
  ├── wp_ajax_af_deactivate_empresarial_plan (Solo Super Admin — reversa el plan)
  ├── wp_ajax_af_create_org                 (Gestor Empresarial — crea su org)
  ├── wp_ajax_af_send_invite
  ├── wp_ajax_af_revoke_invite
  ├── wp_ajax_af_remove_member
  ├── wp_ajax_af_set_member_role
  └── wp_ajax_af_set_member_perms

Página pública de aceptación
  └── /?af_invite=TOKEN  → formulario de registro de miembro nuevo
```

---

## Fase 1 — Activación desde el Super Admin

**Objetivo:** que el Super Admin pueda activar (habilitar) el plan Empresarial en un gestor existente desde el panel de Gestores. El Super Admin NO crea la organización ni elige el nombre — eso lo hace el gestor desde su propio panel.

### Funcionalidad
- [x] En `admin/views/property-admins.php`: botón "Activar Empresarial" por fila de gestor (visible solo cuando el plan no es `empresarial`)
- [x] Endpoint AJAX `wp_ajax_af_activate_empresarial_plan`: valida `manage_options`, solo llama `Plans::set_plan($target, 'empresarial')` y asigna rol `af_org_admin` al gestor. **No crea organización.**
- [x] Respuesta con toast de éxito — fila del gestor actualiza el badge de plan inline
- [x] Botón "Desactivar": llama `af_deactivate_empresarial_plan` con confirmación previa (escribe "DESACTIVAR") — revierte plan a `free`, quita rol, suspende org si existe
- [x] Ambos botones visibles/ocultados según el plan actual del gestor en la fila

### Seguridad
- [x] `check_ajax_referer` + `current_user_can('manage_options')` en ambos handlers
- [x] Solo visible en filas con rol `af_property_admin` activo

### Testing
- [x] Test: `ajax_activate_empresarial_plan` asigna plan='empresarial' y rol `af_org_admin`
- [x] Test: `ajax_activate_empresarial_plan` rechaza actores sin `manage_options`
- [x] Test: `ajax_deactivate_empresarial_plan` revierte plan y quita rol
- [x] Test: `ajax_deactivate_empresarial_plan` rechaza confirmación incorrecta

---

## Fase 2 — Dashboard diferenciado por rol + Onboarding del Gestor

**Objetivo:** que al entrar al panel, cada usuario vea el dashboard que corresponde a su rol. El gestor con plan Empresarial recién activado ve un flujo de onboarding para crear su organización.

### Funcionalidad
- [x] `admin/views/dashboard.php`: detectar estado al inicio del archivo
  ```php
  $uid           = get_current_user_id();
  $plan          = Arriendo_Facil_Plans::get_plan( $uid );
  $is_empresarial = 'empresarial' === $plan;
  $org           = $is_empresarial ? Arriendo_Facil_Organization::get_org_for_user( $uid ) : null;
  $is_org_admin  = $org && Arriendo_Facil_Organization::is_org_admin( $uid );
  $is_org_member = ! $is_org_admin && Arriendo_Facil_Organization::is_org_member( $uid );
  ```

**Caso A — plan='empresarial' + SIN org creada (`$is_empresarial && !$org`)**
- [x] Banner/modal de bienvenida: "¡Bienvenido al plan Empresarial! Crea tu organización para empezar."
- [x] Formulario inline con dos campos: **Nombre de la organización** (requerido) y **Razón social / Empresa** (opcional)
- [x] Endpoint AJAX `wp_ajax_af_create_org`: valida que el actor tiene plan='empresarial' (no necesita manage_options), llama `Arriendo_Facil_Organization::create($uid, $name, $opts)`
- [x] Al crear: recarga el dashboard (o recarga inline la sección empresarial)

**Caso B — plan='empresarial' + org activa + is_org_admin()**
- [x] Renderizar **sección empresarial** encima del dashboard normal
  - Tarjetas de métricas consolidadas (`get_org_summary()`)
  - Tabla de actividad por miembro (`get_member_rows()`)
  - Alerta destacada si hay propiedades `sin_asignar`

**Caso C — is_org_member() (miembro, no admin)**
- [x] Renderizar **dashboard filtrado** (datos solo del miembro actual vía `get_member_property_ids()`)

**Caso D — gestor free/basic**
- [x] Dashboard actual sin cambios

### Diseño
- [x] Sección empresarial coherente con el sistema actual (`af-shell`, tokens CSS, semáforo de cobros)
- [x] Onboarding: banner prominente con formulario centrado, fondo suave diferenciado
- [x] Tarjetas de totales: propiedades totales, inquilinos, propiedades `sin_asignar`, miembros activos
- [x] Tabla de miembros: nombre, propiedades activas, inquilinos, pagos del mes
- [x] Alerta visual destacada cuando `sin_asignar_count > 0`
- [x] Responsive: en móvil las tarjetas apilan en 1 columna, la tabla hace scroll horizontal contenido

### Seguridad
- [x] `af_create_org`: el actor debe tener plan='empresarial' — no puede invocar si es free/basic
- [x] `af_create_org`: un gestor solo puede tener una org activa (ya controlado por `Organization::create()`)
- [x] Un miembro nunca recibe data de otros miembros (filtro por `user_id` en todas las queries)

### Testing
- [x] Test: `ajax_create_org` crea org y retorna éxito
- [x] Test: `ajax_create_org` rechaza si el actor no tiene plan empresarial
- [x] Test: `ajax_create_org` rechaza si ya existe org activa para el usuario
- [x] Test: gestor empresarial ve panel consolidado con totales correctos
- [x] Test: miembro ve solo sus propias propiedades e inquilinos
- [x] Test: gestor individual (free) no ve nada del panel empresarial

---

## Fase 3 — Sección "Mi Equipo" (gestión de miembros e invitaciones)

**Objetivo:** que el Gestor Empresarial pueda invitar, gestionar y remover miembros desde el panel.

### Funcionalidad

**Listado de miembros:**
- [x] Tab o sección dentro del dashboard: "Mi Equipo"
- [x] Tabla con columnas: nombre, correo, rol (admin/miembro), estado (activo/pendiente), fecha de ingreso, acciones
- [x] Fila de invitaciones pendientes: correo, fecha de envío, expiración, botones Reenviar y Revocar

**Invitar miembro:**
- [x] Formulario inline: campo email, selector de rol (Miembro / Co-administrador), botón "Enviar invitación"
- [x] Endpoint `wp_ajax_af_send_invite`: valida `is_org_admin()`, llama `Arriendo_Facil_Org_Invite::create($org_id, $email, $role)`
- [x] Envío del email con link `/?af_invite=TOKEN` (usa `wp_mail()`)
- [x] Toast de éxito/error; la fila de pendientes se actualiza sin recargar

**Revocar invitación:**
- [x] Botón "Revocar" en cada fila pendiente
- [x] Endpoint `wp_ajax_af_revoke_invite`: llama `Arriendo_Facil_Org_Invite::revoke($token_hash)`
- [x] Confirmación antes de revocar (dialog inline, no `confirm()` del browser)
- [x] Toast de confirmación; la fila desaparece del listado

**Remover miembro:**
- [x] Botón "Remover" en cada fila activa
- [x] Endpoint `wp_ajax_af_remove_member`: llama `Arriendo_Facil_Organization::remove_with_unassign($org_id, $user_id, $post_ids)`
- [x] Confirmación previa con mensaje claro: "Las propiedades de este miembro quedarán sin asignar"
- [x] Toast de confirmación; la fila del miembro desaparece

**Promover / degradar:**
- [x] Toggle rol (Miembro ↔ Co-administrador)
- [x] Endpoint `wp_ajax_af_set_member_role`: llama `Arriendo_Facil_Organization::set_role($org_id, $user_id, $role)`
- [x] Toast de confirmación inmediato

### Diseño
- [x] Tabla coherente con las tablas existentes del sistema (`af-data-table`)
- [x] Estado visual de invitaciones pendientes: badge "Pendiente" con días restantes
- [x] Loading states en cada acción: fila se deshabilita durante el AJAX, se re-habilita al terminar
- [x] Toasts de éxito/error en todas las acciones — nunca modales bloqueantes

### Seguridad
- [x] `check_ajax_referer` + `Arriendo_Facil_Organization::is_org_admin(get_current_user_id())` en cada handler
- [x] Validar que el `$user_id` target pertenece a la misma org del actor (no cross-org manipulation)
- [x] Rate limiting en `af_send_invite`: máx. 20 invitaciones/hora/org

### Testing
- [x] Test: `ajax_send_invite` crea token y retorna link correcto
- [x] Test: `ajax_send_invite` rechaza si el actor no es org_admin
- [x] Test: `ajax_send_invite` rechaza email ya registrado
- [x] Test: `ajax_revoke_invite` invalida el token
- [x] Test: `ajax_remove_member` setea propiedades en `sin_asignar`
- [x] Test: `ajax_set_member_role` actualiza el rol en la tabla

---

## Fase 4 — Modal de permisos por módulo

**Objetivo:** que el Gestor Empresarial pueda activar/desactivar módulos para cada miembro desde el panel.

### Funcionalidad
- [x] Botón "Permisos" en cada fila de miembro activo — abre modal
- [x] Modal con 3 toggles: **Facturación**, **Mantenimiento**, **Pagos** (activados por defecto)
- [x] Estado inicial cargado desde `Arriendo_Facil_Org_Permissions::get($user_id)`
- [x] Endpoint `wp_ajax_af_set_member_perms`: llama `Arriendo_Facil_Org_Permissions::set($actor_id, $target_user_id, $perms)`
- [x] Toast de confirmación al guardar; modal se cierra automáticamente
- [x] Cambio aplica de inmediato — sin confirmación del miembro

### Diseño
- [x] Modal con animación CSS de entrada/salida (`prefers-reduced-motion` respetado)
- [x] Toggles con feedback visual inmediato: color verde (activo) / gris (inactivo) + etiqueta
- [x] Loading state: toggles deshabilitados durante el AJAX, re-habilitados al terminar
- [x] Accesibilidad: `role="dialog"`, `aria-modal="true"`, `aria-labelledby`, foco al abrir, Escape para cerrar, trap de foco dentro del modal
- [x] Etiquetas legibles para lectores de pantalla: `<label>` asociado a cada toggle

### Seguridad
- [x] `check_ajax_referer` + `is_org_admin()` en el handler
- [x] Validar que el target pertenece a la org del actor

### Testing
- [x] Test: `ajax_set_member_perms` actualiza los 3 módulos correctamente
- [x] Test: `ajax_set_member_perms` rechaza actores que no son org_admin
- [x] Test: `ajax_set_member_perms` rechaza targets de otra org
- [x] Test: permisos denegados bloquean el endpoint correspondiente inmediatamente

---

## Fase 5 — Página pública de aceptación de invitación

**Objetivo:** que el miembro invitado pueda aceptar la invitación desde el link de email y crear su cuenta.

### Funcionalidad
- [x] Hook `init`: detectar `?af_invite=TOKEN` en la URL — interceptar antes de cargar el template de WordPress
- [x] Si el token es válido y pendiente: mostrar formulario de registro (nombre, contraseña, confirmar contraseña)
- [x] Si el token está vencido: mostrar pantalla de error con mensaje claro — "Esta invitación venció. Pide al Gestor que te envíe una nueva."
- [x] Si el token ya fue usado o revocado: mostrar pantalla de error — "Este link de invitación ya no es válido."
- [x] Al enviar el formulario: validar datos, llamar `Arriendo_Facil_Org_Invite::accept($token)`, redirigir al panel
- [x] El nuevo usuario queda logueado automáticamente tras aceptar

### Diseño
- [x] Página de diseño limpio — fuera del panel WordPress admin, estilo coherente con el sistema
- [x] Formulario con validación inline (contraseña mínimo 8 caracteres, confirmación coincidente)
- [x] Loading state en el botón de envío — `disabled` + `aria-busy` durante el POST
- [x] Pantallas de error claras en español, con CTA para contactar al Gestor

### Seguridad
- [x] El token se pasa siempre como raw string — se hashea antes de consultar la BD (`hash('sha256', $token)`)
- [x] Expiración validada en servidor — nunca confiar en el cliente
- [x] El token se invalida inmediatamente al aceptar (single-use)
- [x] Rate limiting: máx. 5 intentos de aceptación por IP/hora para prevenir fuerza bruta

### Testing
- [x] Test: token válido crea usuario y lo agrega a la org
- [x] Test: token vencido retorna pantalla de error correcta
- [x] Test: token ya aceptado no puede reutilizarse
- [x] Test: token revocado retorna pantalla de error correcta
- [x] Test: nuevo usuario queda con rol `af_org_member` y permisos completos por defecto

---

## Fase 6 — Bloqueo de acceso para usuarios suspendidos/cancelados

**Objetivo:** que los usuarios de una org cancelada o suspendida sean bloqueados al acceder al panel.

### Funcionalidad
- [x] Hook `admin_init`: verificar `Arriendo_Facil_Org_Cancellation::require_active_access(get_current_user_id())`
- [x] Si retorna `WP_Error`: redirigir a pantalla de "Acceso suspendido" con mensaje claro
- [x] La pantalla de suspensión muestra: motivo, nombre del Gestor Empresarial de contacto, instrucciones para reactivar
- [x] El Super Admin nunca es bloqueado (bypass para `manage_options`)

### Diseño
- [x] Pantalla coherente con el sistema — usa los tokens CSS del plugin
- [x] Mensaje en español, claro y sin jerga técnica
- [x] No muestra información sensible sobre el motivo de cancelación al miembro

### Seguridad
- [x] El hook corre en `admin_init` — antes de renderizar cualquier página
- [x] Solo se bloquea acceso al panel de Arriendo Fácil (no al admin de WordPress completo)

### Testing
- [x] Test: usuario de org cancelada es bloqueado en `admin_init`
- [x] Test: Super Admin no es bloqueado aunque la org esté cancelada
- [x] Test: tras reactivación, el usuario recupera acceso

---

## Estándares transversales

Aplican a todas las fases de este sprint.

### Responsividad
- Todos los nuevos componentes funcionan en móvil (≥ 320px), tablet y escritorio
- No se introduce scroll horizontal en ninguna pantalla
- Modales: en móvil ocupan 100% del ancho con padding mínimo de 16px

### Seguridad (todos los endpoints AJAX)
```php
// Patrón obligatorio para cada nuevo handler:
check_ajax_referer( 'af_org_nonce', 'nonce' );
if ( ! is_user_logged_in() ) { wp_send_json_error( ..., 401 ); }
if ( ! Arriendo_Facil_Organization::is_org_admin( get_current_user_id() ) ) {
    wp_send_json_error( array( 'message' => 'Sin permisos.' ), 403 );
}
// Validar que el target pertenece a la misma org
```

### UX
- Loading states en todas las acciones que esperan respuesta del servidor
- Toasts de éxito/error en todas las operaciones — nunca alert() ni modales bloqueantes
- Formularios mantienen los datos ingresados si ocurre un error

### Accesibilidad
- Modales: `role="dialog"`, `aria-modal="true"`, `aria-labelledby`, trap de foco, Escape para cerrar
- Toggles: `<label>` asociado, estado comunicado con `aria-checked`
- Toasts: `aria-live="polite"` para anuncios de éxito, `aria-live="assertive"` para errores

---

## Orden recomendado de implementación

| Fase | Bloquea | Prioridad |
|---|---|---|
| Fase 1 — Activación Super Admin (solo flip plan) | Fase 2 onboarding | Alta — sin esto el gestor no puede crear su org |
| Fase 2 — Dashboard + Onboarding gestor | Todo lo visual | Alta — lo primero que ve el usuario |
| Fase 5 — Aceptación de invitación | Fase 3 (invitar sin poder aceptar no sirve) | Alta — flujo de incorporación de miembros |
| Fase 3 — Gestión de equipo | Invitaciones funcionales | Media |
| Fase 4 — Modal de permisos | Fase 3 (necesita el listado de miembros) | Media |
| Fase 6 — Bloqueo acceso | Independiente | Media — necesario antes de salir a producción |

---

## Archivos a crear / modificar

| Archivo | Acción | Fase |
|---|---|---|
| `admin/views/dashboard.php` | Modificar — agregar ramificación por rol + onboarding | Fase 2 |
| `admin/views/property-admins.php` | Modificar — agregar botón "Activar/Desactivar Empresarial" simple (sin form de org) | Fase 1 |
| `admin/views/partials/org-onboarding.php` | Crear — banner/formulario para que el gestor cree su org | Fase 2 |
| `admin/views/partials/org-dashboard.php` | Crear — panel consolidado del Gestor Empresarial | Fase 2 |
| `admin/views/partials/org-team.php` | Crear — listado de miembros e invitaciones | Fase 3 |
| `admin/views/partials/org-permissions-modal.php` | Crear — modal de permisos por miembro | Fase 4 |
| `includes/class-org-ajax.php` | Crear — todos los endpoints AJAX del plan Empresarial | Fases 1, 2, 3, 4 |
| `includes/class-org-invite-page.php` | Crear — página pública de aceptación de invitación | Fase 5 |
| `assets/js/af-org.js` | Crear — JS para onboarding, dashboard empresarial, equipo y permisos | Fases 2, 3, 4 |
| `assets/css/af-org.css` | Crear — estilos para todos los componentes empresariales | Fases 2, 3, 4, 5, 6 |
| `arriendo-facil.php` | Modificar — cargar clases nuevas | Todas |

---

## Checklist de salida (Definition of Done)

- [x] Un gestor con plan Empresarial ve el dashboard consolidado de su organización al entrar al panel
- [x] El gestor puede invitar a un miembro por email y el miembro puede aceptar desde el link
- [x] El gestor puede cambiar los permisos de un miembro y el cambio aplica de inmediato
- [x] Un usuario bloqueado (org cancelada) no puede usar el panel
- [x] El Super Admin puede activar el plan Empresarial en un gestor desde la pantalla de Gestores
- [x] Todos los nuevos endpoints AJAX tienen nonce + autenticación + validación de scope de org
- [x] Suite de tests de integración pasa al 100% — 314 tests en 13 archivos (`./vendor/bin/phpunit`)
- [x] Responsive verificado — CSS con breakpoints ≥320px, media queries en todos los componentes
- [x] Sin scroll horizontal — layouts con `max-width` + padding lateral mínimo 16px
- [x] Todos los mensajes de error en español
