# 02 — Plan de implementación

> **Cómo usar este documento:** cada fase tiene objetivo, tareas con ID (`F1-03`), criterios de aceptación verificables y pruebas obligatorias. Una fase no se cierra si sus pruebas no están en verde y el criterio de salida no está demostrado en *staging*. Los agentes de IA deben ejecutar una tarea por PR y no avanzar de fase sin aprobación humana.

## 0. Supuestos

| Supuesto | Valor |
|---|---|
| Equipo | 1 backend senior + 1 frontend (a tiempo parcial) + contador asesor (2–4 h/semana) |
| Duración MVP | **16–18 semanas** con 2 personas; **20–23 semanas** con 1 persona |
| Modalidad | Sprints de 2 semanas, trunk-based, PRs pequeños |
| Entorno | Docker local; staging temporal en AWS (ADR-0008) y production en Laravel Cloud |
| Volumen objetivo | MVP: 1 estudio con N contribuyentes; diseño preparado para 100 tenants, 1.000 usuarios y 1 M comprobantes/año |
| Dependencia externa crítica | Acceso al repo/despliegue de `julioserpone/sri-txt-robot` y a una cuenta AWS |
| Zona horaria | Persistencia UTC, presentación `America/Guayaquil` |
| Moneda | USD (Ecuador dollarizado); se guarda `currency` por si cambia el alcance |

## 1. Mapa de fases e hitos

| Fase | Semanas | Hito | Demostrable |
|---|---|---|---|
| F0 Descubrimiento | 1 | **M0** Decisiones y contrato | ADRs + spike Lambda + baseline IA + catálogo fiscal v0 |
| F1 Núcleo tenant-ready | 2 | **M1** Login y empresas | Login → invitación → registrar empresa → 2FA (tenant por defecto) |
| F2 Ingesta SRI | 3 | **M2** Descarga real | Sincronizar un mes y ver comprobantes con detalle |
| F3 Motor fiscal + IA | 3 | **M3** Clasificación y riesgos | Ítems clasificados, alertas y revisión humana |
| F4 Frontend | 3 | **M4** Producto usable | Flujo completo desde la UI, en tiempo real |
| F5 Declaraciones | 3 | **M5** 104/103/102 | Borrador con drill-down + PDF/Excel validado por contador |
| F6 Hardening y beta | 2 | **M6** Lanzamiento | Beta con 3–5 estudios + runbooks + auditoría |

Dependencias: F3 puede solaparse con F2 (una vez existen comprobantes de fixture); F4 arranca en paralelo desde la mitad de F2 usando mocks/OpenAPI.

## 2. Fase 0 — Descubrimiento y decisiones (1 semana)

**Objetivo:** eliminar las incógnitas que pueden invalidar la arquitectura antes de escribir producto.

| ID | Tarea | Est. | Detalle |
|---|---|---|---|
| F0-01 | Bootstrap del repositorio | 0,5 d | `git init`, `.gitignore`, `.editorconfig`, Docker Compose, Makefile, CI base, PR template |
| F0-02 | ADRs 0001–0006 | 0,5 d | Tenancy single-tenant/tenant-ready, dinero/redondeo, colas, empaquetado SPA, catálogos fiscales. Revisión y firma |
| F0-03 | Spike de plataforma en staging Cloud | 1 d | Crear app + Postgres serverless + Valkey + queue + S3; medir arranque en frío y pooling; validar el flujo de storage con un bucket de staging. **No** se prueba `CREATE DATABASE`/`CREATE SCHEMA`: se descartó en ADR-0006 |
| F0-04 | Spike del robot SRI | 1,5 d | Invocar la Lambda con un run real (o sandbox) usando destino S3; medir duración, tamaño de paquete, formato de TXT/XML y errores; documentar contrato definitivo |
| F0-05 | Baseline de clasificación IA | 1 d | 300 descripciones reales anonimizadas; medir accuracy por categoría, coste y latencia con 2 modelos; congelar prompt v1 y umbral de confianza |
| F0-06 | Catálogo fiscal v0 | 1 d | Tarifas IVA con vigencia (0 %, 5 %, 12 % histórico, 15 %), casilleros 104/103, tasas de retención, topes de gastos personales. **Validado por contador** |
| F0-07 | Revisión legal y de privacidad | 0,5 d | Base legal para tratar credenciales del contribuyente, aviso de privacidad, retención, derechos ARCO (LOPDP) |
| F0-08 | Contrato de API v0 + wireframes | 1 d | OpenAPI de auth/empresas/sync/facturas + 4 pantallas clave (login, bandeja, monitor, 104) |
| F0-09 | Amenazas y modelo de datos | 0,5 d | STRIDE rápido, revisión del modelo de datos, política de backups |

**Pruebas obligatorias de la fase**
- `make up` funciona en una máquina limpia y `make ps` muestra todos los servicios *healthy*.
- Script de spike (no productivo) que invoca la Lambda y descarga el paquete desde S3, con resultado reproducible.
- Informe de evaluación IA versionado en `docs/reports/` con matriz de confusión y coste por ítem.

**Criterio de salida (M0)**
- ADRs firmados y aprobados por el responsable técnico.
- Contrato Lambda ↔ Laravel congelado (request/response/manifest/callback) y probado end-to-end una vez.
- Decisión de tenancy cerrada: **single-tenant con esquema tenant-ready** (ADR-0006) y una sola base de datos por entorno; no se aprovisionan bases por cliente.
- Catálogo fiscal v0 aprobado por el contador asesor.

## 3. Fase 1 — Núcleo tenant-ready, identidad y empresas (2 semanas)

**Objetivo:** un estudio provisionado por comando puede iniciar sesión, invitar colegas, registrar contribuyentes y operar con el tenant por defecto, con el aislamiento ya cableado para el futuro modo multi.

| ID | Tarea | Est. | Detalle |
|---|---|---|---|
| F1-01 | Esqueleto Laravel 13 + SPA | 1 d | `laravel new`, API + Vue/TS strict, Pint, PHPStan nivel 8, Pest, `.env.example`, `README` de arranque |
| F1-02 | Tenancy-ready | 1,5 d | `stancl/tenancy` sin `DatabaseTenancyBootstrapper`; `Tenant`, `TenantContext`, `TenantScope`, `BelongsToTenant`, `TenantAware` para jobs, prefijos de caché/storage, `TENANCY_MODE=single` con tenant por defecto. `Domain`/`ResolveTenant` se dejan reservados para multi (ADR-0006) |
| F1-03 | Identidad | 2 d | `users` global + `memberships` por tenant, invitaciones, reset, verificación de email, 2FA TOTP, Argon2id, sesiones revocables. **Completado 2026-11-20 (slices a–f, PRs #36–#39 y F1-03e/f):** login/logout/me por sesión, recuperación y verificación de correo, roles por tenant, invitaciones con token, sesiones revocables y 2FA obligatorio para owner. **Pendiente:** F1-03g (validaciones de invitación) |
| F1-03e | Sesiones revocables y seguridad de cuenta | 1,5 d | Cambio de contraseña con cierre del resto de sesiones, listado/revocación de sesiones activas e historial de inicios (`US-05`). **Nueva tarea derivada del backlog** |
| F1-03f | 2FA obligatorio para owner | 1 d | Token de alcance limitado si el owner no tiene 2FA confirmado, bloqueo tras 5 intentos por 15 min y registro del evento (`US-03`). **Nueva tarea derivada del backlog** |
| F1-03g | Validaciones de invitación | 0,5 d | No invitar un email ya activo (409); revocar acceso invalida las sesiones del usuario en el tenant (`US-02`). **Nueva tarea derivada del backlog** |
| F1-04 | Autorización | 1 d | Roles `owner/accountant/assistant/viewer` (spatie teams), policies por recurso, scoping por empresa. **Se ejecuta antes de F1-05/F1-06.** Completado 2026-11-09 (PR #46) |
| F1-05 | Empresas | 1,5 d | CRUD, validador de RUC, perfil tributario (régimen, obligado a contabilidad, agente de retención), actividad económica, dirección. Completado 2026-11-09 (PR #48) |
| F1-05b | Parámetros tributarios del contribuyente | — | `companies.is_exporter` (default `false`) e `iva_periodicity` (`monthly`/`semestral`, default `monthly`), expuestos y validados en la API de empresas y en la UI del perfil. El asistente y los endpoints del 104 usan la periodicidad del contribuyente cuando la petición no indica `period_kind`; un período histórico explícito sigue aceptándose y cambiar el parámetro no reescribe períodos ni declaraciones existentes. Completado 2026-12-16 |
| F1-06 | Credenciales SRI | 1 d | `sri_credentials` + `sri_credential_accesses`; cifrado AES-256-GCM (sodium secretbox) con `SRI_CREDENTIALS_KEY` y `key_version`; endpoints `GET/PUT/DELETE /companies/{company}/credential` y rotación; entrega de `SriRobotCredentials` a `StartSriSync` vía `ReadSriCredential` (auditado) y `POST /sync-runs` con `Idempotency-Key`; borrado al archivar empresa; nunca en logs. **Bloqueante de M2.** Completado 2026-11-09 |
| F1-07 | Auditoría base | 0,5 d | `audit_logs` + `owen-it/laravel-auditing` en `Company`, `SriCredential`, `Membership`, `Invitation`; eventos explícitos de login y acceso a credencial; `GET /audit-logs` (`AuditView`); secretos redactados. **Se entrega junto con F1-06.** Completado 2026-11-09 |
| F1-08 | Reverb | 0,5 d | Config, `routes/channels.php` con `private-tenant.{tenantId}.company.{companyId}`, autorización por membresía y empresa, estado de conexión. **Habilita F2-09b.** Completado 2026-11-09 |
| F1-09 | Convenciones de API | 1 d | `problem+json` (RFC 9457) global, paginación cursor/offset uniforme, filtros declarativos, resources, OpenAPI con Scramble versionado en el repo y validado en CI. **Base de F2-09 y F4** |
| F1-10 | Provisión inicial | 0,5 d | Comando idempotente `app:provision` (tenant por defecto, catálogos, owner e invitación). La primera empresa se crea desde la UI (US-06). Sin registro público en el MVP. **Se ejecuta antes de F1-11.** Completado 2026-11-09 (PR #47); catálogos en F3-01 |
| F1-11 | Deploy a staging | 1 d | Staging temporal en una EC2 `t3.micro` con Docker Compose, Neon y DuckDNS/TLS (ADR-0008); `docker-compose.staging.yml`, Caddy, entrypoint, deploy por script y workflow manual. Producción sigue en Cloud. Runbook: `docs/13-aws-staging-deployment.md` |

**Pruebas obligatorias**
- **Aislamiento:** suite `Isolation` con dos tenants (aunque la UI solo cree uno); todo endpoint `show/update/delete` devuelve 404 para recursos ajenos.
- **Tenant-ready:** `TenantContext` liga el tenant por defecto en modo single, falla sin contexto y no permite mezclar datos al cambiar de tenant en tests.
- **Unitarias:** `Ruc` (válidos/inválidos por tipo), `ClaveAcceso` (módulo 11), normalización de identificaciones, reglas de régimen.
- **Feature:** provisión inicial, invitación (token de un solo uso), login, 2FA (habilitar/validar/recovery codes), reset, expiración de sesión, cambio de contraseña.
- **Policies:** matriz rol × acción en test de tabla.
- **Cifrado:** la credencial no aparece en `json_encode`, logs ni auditoría; rotación de clave no rompe lecturas.
- **Arquitectura (Pest arch):** `Domain` no depende de `Http`; ningún controlador supera 15 líneas de lógica.

**Criterio de salida (M1)**
- Demo en staging: provisionar el estudio por comando, invitar usuario, activar 2FA, registrar empresa con RUC válido, ver auditoría.
- 0 warnings de PHPStan, cobertura ≥ 80 %, suite de aislamiento en verde.

## 4. Fase 2 — Ingesta SRI (3 semanas)

**Objetivo:** descargar comprobantes reales de forma confiable, idempotente y observable.

| ID | Tarea | Est. | Detalle |
|---|---|---|---|
| F2-01 | Puerto `SriGateway` | 1 d | Contrato + `LambdaSriGateway` + `FakeSriGateway` (fixtures); DTOs de request/response |
| F2-02 | Layout S3 del robot | 1 d | `{ambiente}/{ruc}/{periodo}/` con TXT, `-claves.json` y `manifest.json`; checksums calculados por la app; bucket separado para el robot |
| F2-03 | `SriSyncRun` y orquestación | 2 d | Máquina de estados, `StartSriSync`, división de rangos > 93 días, `Idempotency-Key`, cancelación |
| F2-04 | Callback firmado | 1 d | Endpoint `POST /webhooks/sri-robot`, HMAC + timestamp + dedupe `event_id`, límite de tamaño, 202 |
| F2-05 | Reconciliación | 1 d | `sri:reconcile-runs` cada 10 min: valida manifiesto/TXT/claves, llena `sri_sync_run_files` y deja el run en `parsing` |
| F2-06 | Parser XML | 3 d | Factura, NC, ND, liquidación, retención; DTOs; validación de totales; XXE-safe; errores por documento |
| F2-07 | Parser de manifiesto/TXT | 1 d | Índice del robot, rutas, codificación, archivos corruptos |
| F2-08 | Persistencia idempotente | 2 d | `upsert` por `access_key`; ítems, impuestos, retenciones; deduplicación; `source`. **Ampliado 2026-12-03:** si el `xml_sha256` no cambia, la reimportación igual completa datos derivados que antes no se leían (`receiver_ruc`/`receiver_name`), sin reescribir hijos; así `sri:retry-issued-import --refresh` corrige filas históricas |
| F2-09 | Progreso en vivo | 1 d | **F2-09a (P0):** endpoint de estado con contadores + polling cada 5 s; entrega valor sin depender de Reverb. **F2-09b (P1):** eventos Reverb + canales privados. La tarea se cierra cuando ambas partes están verdes |
| F2-10 | Resiliencia | 1,5 d | Reintentos con backoff, fallos parciales, archivos inválidos, timeouts, run `partial`; en Docker local la cola recarga la aplicación por job para no conservar dependencias obsoletas |
| F2-10d | Identidad de ejecución y sondeo sin callback | 1 d | Manifiesto v2 con `ejecucion`/`ejecuciones[]`, validación de `event_id` y frescura por `generadoEn`, comando `sri:import-manual`, `AwaitSriRobotResultJob` y reconciliación cada 5 min. **Completado (PRs #76, #77 y #89)** |
| F2-11 | Límites y cuotas | 0,5 d | Concurrencia 1 por RUC, rate limit configurable, bloqueo de runs solapados |
| F2-12 | Observabilidad | 0,5 d | Logs con `run_id`, métricas de duración/volumen, alerta de fallos |
| F2-13 | Carga manual de XML (`US-14`) | 2 d | Upload de XML autorizado, validación de estructura/clave/totales, `source=manual_upload`, cuarentena si hay inconsistencias, límites XXE/zip bomb. **Nueva tarea derivada del backlog** |
| F2-14 | Cancelación de run | 1 d | Endpoint idempotente → `cancelled`, detención de batches en curso y acción en el monitor. **Nueva tarea derivada de F2-03** |
| F2-15 | Runbook de runs huérfanos | 0,5 d | Procedimiento de `sri:recover-run`, alerta por umbral y prueba de restauración. **Nueva tarea derivada de F2-10c** |
| F2-16 | Ingesta de comprobantes emitidos | — | Runs separados por dirección; reconciliación del manifiesto `emitidas`, lectura de TXT/RIDE y estados AUT/NAT/PPR; persistencia idempotente de resúmenes; consulta SOAP del XML para AUT dentro de la ventana configurada, usando el endpoint que corresponde al dígito de ambiente de la clave; filtro de dirección y descarga tenant-scoped del RIDE. El parser convierte importes TXT como `.01` a centavos enteros sin `float`; para NC deriva el total de subtotal + IVA. El TXT de retenciones se acepta sin importes: se consulta primero el XML del SRI y, si no está disponible, se extraen las líneas del RIDE. El parser admite las retenciones anidadas del esquema 2.0.0 bajo cada documento de sustento. Las líneas derivadas del RIDE quedan sin código hasta revisión manual y se excluyen de agregados/Formulario 103. La lectura PDF requiere texto extraíble (sin OCR) y los fallos quedan explícitos. El cierre no reconcilia S3 otra vez para emitidos, registra como fallidas las claves del índice que no validan contra el TXT y conserva los totales si agota reintentos. La reconciliación verifica los RIDEs sin descargar sus bytes para calcular checksums y reutiliza los que ya validó; el sondeo tiene margen para revisar lotes mensuales extensos. El detalle agrupa por artefacto y tipo de comprobante, presenta el número sin exponer la clave completa ni la ruta S3 y compara procesados con el total esperado, separando nuevos y actualizados. `forzar` se transmite también para emitidos; el robot conserva RIDEs que ya existan en S3. `sri:retry-issued-import` reimporta fallos desde S3 sin ejecutar el robot y acepta `--refresh` para actualizar un run completado. El parser lee `identificacionSujetoRetenido` del esquema 2.0.0 y lo guarda como receptor de la retención, y el refresco completa ese dato en las filas ya importadas. **Implementada 2026-12-03** |

**Pruebas obligatorias**
- **Fixtures** por tipo de comprobante (anonimizados) + casos borde: NC que ajusta factura, ICE, propina, descuento global, tarifa 0 %, divisas extranjeras no soportadas, XML truncado, clave inválida, totales inconsistentes.
- **Idempotencia:** ejecutar el mismo run dos veces produce los mismos registros (`assertDatabaseCount`).
- **Contrato:** `Http::fake` verifica payload de invocación (credencial sellada, bucket, callback) y manejo de errores de AWS.
- **Integración:** callback con firma válida/invalida/expirada/repetida.
- **Fallos:** un XML corrupto no tumba el run; queda en `sri_sync_run_files` con motivo.
- **Rendimiento:** importar 5.000 comprobantes desde fixtures en < 10 min con 3 workers (benchmark en staging).
- **Seguridad:** el payload del job y los logs no contienen credenciales.

**Criterio de salida (M2)**
- Sincronización real de un mes completo en staging, con > 99 % de documentos importados y run `completed`.
- Repetición del mismo run sin duplicados.
- Kill del worker a mitad de proceso → el run se reanuda o queda `partial` con detalle, sin corrupción.

## 5. Fase 3 — Motor fiscal, reglas e IA (3 semanas)

**Objetivo:** convertir comprobantes en datos fiscales clasificados, con riesgos detectados y revisión humana.

| ID | Tarea | Est. | Detalle |
|---|---|---|---|
| F3-01 | Catálogos versionados | 2 d | `tax_rates`, `form_lines`, `retention_rates`, `personal_expense_caps` con `valid_from/valid_to`; seeds por año. **Completado 2026-11-13 (PR #60):** carga idempotente, `catalogs:validate`, integración con `app:provision` y firma del contador pendiente |
| F3-02 | Motor de reglas | 2 d | Reglas por tenant/globales, prioridad, match por descripción/proveedor/código, dry-run, detección de conflictos, cache con invalidación. **Completado 2026-11-14:** `expense_categories`, `classification_rules` y `classifications`; motor con `contains`/`starts_with`/`exact`/`regex`/`provider_ruc`/`item_code`, precedencia y desempate tenant > global, caché versionada, CRUD con dry-run y 409 por conflicto, clasificación automática al persistir comprobantes; pendiente firma de deducibilidad |
| F3-03 | Clasificador IA | 2 d | Contrato `Classifier`, fake, adaptador OpenAI/Anthropic, JSON schema, validación, 1 reintento, timeout, circuit breaker. **Completado 2026-11-14:** `Classifier` con DTOs de solicitud/resultado, prompt versionado `v1`, validación estricta (categoría del catálogo, confianza 0..1, claves exactas), adaptadores OpenAI (JSON Schema) y Anthropic, `FakeClassifier` determinista, reintento solo ante salida inválida, timeout/429/5xx como indisponibilidad y circuit breaker por tenant; integrado como respaldo del motor de reglas con umbral `auto`/`review` y degradación sin bloquear la importación. Persistencia de `llm_calls`, presupuesto y caché por hash quedan para F3-04 |
| F3-04 | Gobierno de IA | 1,5 d | Caché por hash (el prompt versionado se adelantó a F3-03), `llm_calls` con tokens/coste/latencia, presupuesto por tenant, degradación a revisión manual. **Completado 2026-11-14:** `llm_calls` (hash de entrada, modelo, prompt, tokens, `cost_micros`, latencia, estado y `error_code`) enlazado desde `classifications.llm_call_id`; `GovernedClassifier` resuelve caché → presupuesto → proveedor, reutiliza clasificaciones exitosas con `method=cache` sin coste y corta la IA al agotar `LLM_MONTHLY_BUDGET_USD` registrando `budget_exceeded`; aviso al 80 % en el log; coste calculado con enteros desde una tabla de precios por modelo. La capa gratuita (Groq/Gemini) se usa cambiando `LLM_DRIVER=openai` y `OPENAI_BASE_URL`, sin adaptador nuevo |
| F3-05 | Revisión humana | 1,5 d | Cola de revisión, aceptar/rechazar/cambiar categoría, acciones masivas, auditoría de cambios. **Completado 2026-11-16:** `GET /api/v1/classifications` (prioriza `needs_review`, filtra por estado, método, empresa, texto y revisado), `PATCH /api/v1/classifications/{classification}` y `POST /api/v1/classifications/bulk-review` (lote máximo 100, resultado por ítem); aceptar deja el ítem `manual` y rechazar lo devuelve a `pending` sin categoría; `Classification` es auditable y conserva el origen de la sugerencia; permiso `fiscal_documents.review` |
| F3-06 | Riesgos fiscales | 2,5 d | Empresas fantasma (lista SRI), duplicados, totales inconsistentes, comprobantes fuera de período, retenciones faltantes, topes de gastos, proveedor recurrente sin RUC válido. **Completado 2026-11-20 (PR #97):** `fiscal_findings` y `ghost_companies`; `DetectFiscalRisks` con `TOTALS_MISMATCH`, `INVALID_RUC`, `GHOST_COMPANY` y `DUPLICATE_SEQUENTIAL`; auto-resolución de riesgos técnicos objetivos; `GET/PATCH /api/v1/fiscal-findings` y detección manual; integración best-effort en `FinalizeSriRun`; comando `fiscal:detect-risks`. `OUT_OF_PERIOD`, `MISSING_RETENTION` y `EXPENSE_CAP_EXCEEDED` quedan reservados (dependen de la convención del contador y de F5). **Severidades pendientes de firma** |
| F3-07 | Proporcionalidad IVA | 1 d | Factor 6 decimales, reglas de redondeo, casos 0 %/15 %, test de tabla. **Completado 2026-11-15:** value object `Money` (centavos + `brick/money`, HALF_UP en un solo lugar, enmienda del ADR-0002) y `Proportionality` (`factor()` 6 decimales HALF_UP, `complement()` que garantiza `1.000000` exacto y `apply()` a un importe); tabla de 11 casos con 0 %, 15 %, mixtos, período sin ventas y límites de redondeo. Uso en el casillero del 104 pendiente de la convención que firme el contador |
| F3-08 | Evaluación offline | 1 d | Dataset dorado, script `php artisan ai:evaluate`, reporte de accuracy/precisión/coste, ejecución semanal programada. **Bloqueada por datos (2026-11-21):** no existe dataset dorado en el repositorio, `docs/reports/` solo contiene el README y falta el informe de F0-05. Sin esta tarea el criterio de salida M3 no es demostrable |
| F3-09 | Administración de catálogos | 0,5 d | **Completado 2026-11-24:** `GET /api/v1/catalogs/{tax-rates,retention-rates,form-lines,personal-expense-caps}` con `valid_on` (versión vigente en una fecha), `historical=1`, `code`, `q` y filtros propios (`tax_type`, `form_code`, `fiscal_year`); `FiscalCatalogEntryResource` normaliza la forma de los cuatro catálogos e incluye `is_current`. Autorización por `FiscalCatalogPolicy` (solo lectura, `Ability::FiscalDocumentsView`). `php artisan catalogs:import {catálogo} {csv}` con `--dry-run`/`--validate`, lectura tolerante de separador `,`/`;`, BOM y cabeceras con acentos, y validación previa (columnas obligatorias, `valid_to >= valid_from`, tarifas y topes no negativos) dentro de `SyncFiscalCatalogs::import()`, que mantiene el upsert idempotente |

**Pruebas obligatorias**
- **Calculadoras:** tablas de casos (entrada → salida esperada) para proporcionalidad, retenciones y topes; cubrir 0, 5, 12 y 15 % y cambios de vigencia a mitad de período.
- **Reglas:** precedencia, empate de prioridad, regex inválida, regla desactivada, aislamiento entre tenants.
- **IA:** adaptador con respuestas grabadas (válida, inválida, timeout, 429, JSON truncado); el sistema nunca lanza excepción al usuario, degrada a revisión.
- **Presupuesto:** al superar el límite no se hacen llamadas y se registra el motivo.
- **Riesgos:** cada regla con caso positivo y negativo; sin falsos positivos en el dataset dorado.
- **Evaluación:** accuracy ≥ 92 % global y ≥ 95 % de precisión en categorías "deducible"; el test falla si baja del umbral (marcado `@group=ai-eval`, se ejecuta nightly).

**Criterio de salida (M3)**
- ≥ 70 % de ítems clasificados automáticamente en una muestra real, con accuracy ≥ 92 %.
- Todas las alertas de riesgo con acción sugerida y enlace al comprobante.
- Coste medio de clasificación < USD 0,002 por ítem.

## 6. Fase 4 — Frontend SPA (3 semanas)

**Objetivo:** una interfaz rápida, oscura y accesible que haga visible todo lo anterior.

| ID | Tarea | Est. | Detalle |
|---|---|---|---|
| F4-01 | Fundaciones | 1 d | Vue 3 + TS strict, Vite, Tailwind 4, router, Pinia, TanStack Query, cliente HTTP con CSRF/errores, i18n. **Parcial:** Vite, Vue, Tailwind, router, Pinia y Vitest están hechos; el cliente HTTP aún descarta los `errors` de `problem+json` y no soporta `204` (se corrige en F4-03a). **Pendiente:** TanStack Query e i18n |
| F4-02 | Design system | 2 d | **Completado 2026-11-16:** tokens semánticos dark-first, tipografía, `prefers-reduced-motion` y foco visible en `resources/css/app.css`; `AppField`, `AppButton`, `AppInput`, `AppSelect`, `AppCombobox`, `AppDateRange`, `AppTable`, `AppBadge`, `AppModal`, `AppToastHost` y `AppDrawer` con Vitest; `AppLayout`/`AppStatusBadge` migrados a tokens · 50 tests · ver `docs/14-design-system.md`. **Superado por F4-04:** los wrappers propios se sustituyeron por Nuxt UI (ADR-0009) |
| F4-03 | Auth y primer acceso | 1,5 d | Login, 2FA, invitación, recuperación, primer contribuyente (el estudio ya está provisionado). **Completado 2026-11-23:** login, 2FA, recuperación y restablecimiento; **F4-03a** empresas en la UI (cliente HTTP, store, página, formulario, combobox CIIU, guard de onboarding y estado vacío; #100, #101, #103); **F4-03b = F4-13** credencial SRI (#104); **F4-03c** invitaciones y aceptación (#105) |
| F4-04 | Layout | 1 d | **Completado 2026-11-19 (PR #90):** layout del template Dashboard de Nuxt UI 4.13 (`UDashboardGroup`, `UDashboardSidebar` colapsable/redimensionable, `UDashboardPanel`, `UDashboardNavbar`, `UDashboardToolbar`, `UDashboardSearch`) y tema **Mint** (`primary: teal`, `neutral: olive`, radio `0.75rem`, controles píldora, Nunito Variable con pesos 500/600/700/800). Nuevos `AppShell`, `AppPage`, `AppSidebar`, `AppWorkspaceMenu`, `AppUserMenu`, `AuthLayout` y `lib/navigation.ts` (nav + paleta ⌘K compartidas); el selector de tema pasa al menú de usuario y se eliminan `AppThemeToggle`, `AppSidebar` y `AppWorkspaceSwitcher` antiguos. Páginas de panel, bandeja, sincronización, 2FA y auth migradas a utilidades semánticas de Nuxt UI. `useTheme` sigue gestionando claro/oscuro con `colorMode: false`. ADR-0009 enmendado y `docs/14-design-system.md` reescrito. 43 tests frontend, `vue-tsc` y ESLint en verde |
| F4-05 | Bandeja de comprobantes | 3 d | **Completado 2026-11-16 (PR #72), ampliado 2026-12-03:** `GET /api/v1/fiscal_documents` (cursor + filtros por empresa, dirección, estado, tipo, emisor, fechas), detalle con líneas/impuestos/retenciones y descarga tenant-scoped del RIDE PDF; `FiscalDocumentInboxPage` distingue recibidos/emitidos y ofrece el RIDE cuando existe. Para retenciones tipo 07, el total retenido aparece junto a los datos generales y cada línea presenta tipo de impuesto, código, base, porcentaje y valor. El modal del documento de sustento consulta la factura asociada dentro de la misma empresa y muestra emisor, receptor, fecha, líneas, impuestos y totales; **corregido 2026-12-03:** en retenciones emitidas ya no depende de `receiver_ruc` (el reporte del portal lo deja en `null`) y resuelve la factura por número, dirección `received` y receptor igual al RUC de la empresa, manteniendo el aislamiento cross-tenant. Migrado a `FiscalDocument` en PR #91 |
| F4-06 | Monitor de sincronización | 2 d | **Completado (PRs #73–#75), ampliado 2026-12-03:** `SyncMonitorPage` permite seleccionar flujo recibido o emitido y los tipos correspondientes; el flujo recibido conserva su contrato previo, y emitidos incluye AUT/NAT/PPR. El resto del monitor mantiene progreso en vivo con polling, archivos con errores, totales, historial y detalle |
| F4-07 | Revisión de clasificación | 2 d | **Completado 2026-11-20 (PR #98):** `ClassificationReviewPage` con cola que prioriza `needs_review`, filtros por empresa/método/texto, confianza y método visuales, atajos `j`/`k`/`Enter`/`a`/`r`/`espacio`, aceptación y rechazo en bloque con resultado parcial (`failed`) y creación de regla desde un ítem. Store `classifications` y componentes en `components/classifications/`; ruta `/classifications` y entrada en la navegación |
| F4-08 | Dashboards | 1,5 d | **Completado 2026-11-24:** `DashboardPage` consume `GET /api/v1/companies/{company}/dashboard` (F5-01b) a través del store `dashboard`, con componentes `DashboardKpiCards` (IVA ventas/compras/neto y retenciones recibidas), `DashboardIvaComparison` (barras y navegación de período), `DashboardTopProviders`, `DashboardAlertsPanel` (hallazgos abiertos por severidad + topes de gastos personales) y `DashboardSyncModal`. Cabecera con empresa activa, estado del período y fecha de cálculo; estados de carga, error con reintento, sin empresa y sin comprobantes. `?preview=1` solo muestra un aviso: se retiró la vista previa con datos de ejemplo (`dashboardPreview.ts`). 4 tests de store y 5 de página (Vitest) |
| F4-08b | Bandeja de hallazgos | 1 d | **Completado 2026-11-23:** `FiscalFindingsPage` (`/fiscal-findings`) con tarjetas de resumen, filtros por empresa/estado/severidad/código/texto, tabla, drawer con enlace al comprobante y modal para reconocer, resolver o descartar (motivo obligatorio) y lanzar la detección manual. El recurso expone `company` y `source` con `public_id` y `meta.counts` por estado y severidad. 11 tests de feature y 9 frontend |
| F4-09 | Vista 104 (estructura) | 1,5 d | **Completado 2026-11-25; guardas de cálculo revisadas 2026-11-30:** `GET /api/v1/companies/{company}/form-104` (y `GET /api/v1/form-104?company_id=`) devuelve los casilleros de `Form104OfficialForm` en orden. Los datos no discriminados de ventas (401/421/409) se muestran como provisionales y requieren firma; no se repiten en los campos de activos, y los casilleros netos/0 % con derecho a crédito/exportación/no objeto/exentos quedan pendientes sin dato suficiente. El IVA total de compras (529) sigue siendo calculable desde agregados; 500–526 y 563–564 esperan detalle por ítem y naturaleza IVA. Las retenciones recibidas (609) se separan de las practicadas (721–731/799), mientras 801 espera el dato de compensación 800. Los demás campos sin fuente se marcan `unavailable` o `manual`, nunca como cero confirmado. Cada casillero conserva nota y fuente para drill-down; todas las cifras provisionales quedan sujetas a revisión contable. La estructura y etiquetas del catálogo todavía requieren conciliación contra la versión oficial vigente |
| F4-10 | Calidad de UI | 1 d | Estados vacíos/carga/error, responsive, foco visible, contraste AA, `prefers-reduced-motion` |
| F4-11 | Pruebas frontend | 1,5 d | Vitest + MSW para componentes/composables, Playwright para 5 flujos críticos y `axe` en las pantallas principales |
| F4-12 | Indicador de Reverb | 0,5 d | **Nueva tarea derivada de F1-08/F2-09b:** estado de conexión y reconexión del WebSocket en el monitor. Hoy el polling cubre el caso, por eso es P2 |
| F4-13 | Credenciales SRI en la UI | 1 d | **Nueva tarea derivada de F1-06 (= F4-03b):** formulario de alta, rotación, borrado y estado de la credencial. **Completado (#104):** store `sriCredential` y modales de alta/rotación/gestión desde `CompaniesPage`; permite iniciar una sincronización real desde la app |

**Pruebas obligatorias**
- Componentes con estados (loading/empty/error/success) y accesibilidad (roles, labels, foco).
- Contratos API mockeados con MSW; un test falla si el tipo generado desde OpenAPI cambia sin actualizar el cliente.
- E2E: login+2FA, crear empresa, iniciar sync, revisar clasificación, abrir 104 y exportar.
- `axe` sin violaciones críticas en las 4 pantallas principales.
- Lighthouse ≥ 90 en performance/accesibilidad/best practices.

**Criterio de salida (M4)**
- Un contador externo completa el flujo principal sin ayuda, en staging, en < 15 min.
- Sin errores de consola; reconexión de Reverb manejada con indicador visual.

## 7. Fase 5 — Declaraciones e informes (3 semanas)

**Objetivo:** generar borradores fiscalmente correctos, auditables y exportables.

| ID | Tarea | Est. | Detalle |
|---|---|---|---|
| F5-01 | Agregados por período | 2 d | **Completado 2026-11-23 (#106):** `fiscal_periods` y `period_aggregates`, `ComputePeriodAggregates` idempotente, comando `fiscal:compute-aggregates` y `GET /companies/{company}/period-aggregates`. **Límite conocido:** solo agrega compras (`direction = purchases`) y el recálculo es manual; **F5-01b** añade dirección derivada por RUC, ventas, retenciones, recálculo al cerrar el run y comando programado antes de F4-08 |
| F5-01b | Datos de panel y dirección por RUC | 2 d | **Completado 2026-11-24:** `fiscal_documents.direction` se deriva por RUC (`issued` si el emisor es la empresa, `received` si no) con backfill; `SriDocumentType::tradeDirection()` mapea a `sales`/`purchases` (liquidación 03 siempre compra, retención 07 invertida); `ComputePeriodAggregates` agrega IVA de ventas y compras y retenciones practicadas/recibidas; recálculo best-effort al cerrar un run y al cargar XML manual; barrido nocturno del comando; `GET /api/v1/dashboard` (y `GET /companies/{company}/dashboard`) con IVA, retenciones, top proveedores, hallazgos abiertos y topes de gastos personales. Habilita F4-08 |
| F5-02 | Formulario 104 | 3 d | Casilleros, arrastre de crédito tributario, proporcionalidad, retenciones, ajustes por NC/ND, validaciones. **Base completada 2026-11-30:** `tax_declarations` versionada, `PersistForm104Declaration`, `POST /companies/{company}/form-104` y `GET .../declaration`; reutiliza `BuildForm104Draft` y exige agregados `completed` (422 si no). Regenerar un borrador actualiza la misma versión; una versión no borrador genera una nueva enlazada. Arrastre, NC/ND completos y casilleros de naturaleza IVA quedan en F5-05/F5-09. **Revisión 2026-12-01:** se separan retenciones recibidas (`609`) y practicadas (`721–731`/`799`); `801` no se calcula sin conocer compensación `800`. Casilleros dependientes de naturaleza IVA o activos no se presentan como ceros confirmados y las asignaciones provisionales requieren firma |
| F5-02a | Validación contable en la aplicación | 0,5 d | **Base implementada:** página `/fiscal-signoffs` para que `owner` y `accountant` aprueben o soliciten cambios por etapa y versión. Incluye guía general, listas de comprobación en lenguaje no técnico y un visor controlado de archivos fuente por etapa (`GET /api/v1/fiscal-signoffs/{stage}/source-files`), con allowlist backend, validación de ruta y límite de tamaño. Advierde qué evidencia falta. El registro interno conserva identidad, fecha, huella del contenido y comentarios; no es una firma electrónica legal ni habilita por sí solo cálculos no aprobados |
| F5-03 | Formulario 103 | 2 d | Retenciones de IR/IVA por código, consolidado mensual, cruce con comprobantes. **Base completada 2026-11-30, ampliada 2026-12-03:** `BuildForm103Draft` consolida retenciones practicadas (tipo 07 emitido) por tipo de impuesto y código; las líneas extraídas del RIDE sin código se excluyen y se informa su cantidad pendiente de revisión; `PersistForm103Declaration` versiona la declaración; endpoints `GET/POST .../form-103` y `.../form-103/declaration` con ciclo de vida reutilizado; UI `/declarations/103`. Arrastre y cruce completo quedan para F5-09 |
| F5-04 | Formulario 102/101 | 2,5 d | Gastos personales por categoría, topes anuales, proyección, advertencias de exceso. **Base completada 2026-11-30:** `BuildForm102Draft` consolida gastos personales deducibles por categoría desde ítems clasificados, comparando contra `personal_expense_caps` (global por cargas y enfermedad catastrófica); `PersistForm102Declaration` versiona la declaración (mes 12, anual); endpoints `GET/POST .../form-102` y `.../form-102/declaration` con ciclo de vida reutilizado; UI `/declarations/102`. Proyección y advertencias de exceso quedan para F5-09 |
| F5-05 | Ciclo de vida | 1,5 d | `draft → in_review → approved → filed`, versionado, inmutabilidad, motivo de cambio. **Completado 2026-11-30:** estado con enum `DeclarationStatus` y transiciones validadas; `declaration_status_events` append-only; `checksum` SHA-256 del payload; aprobar congela el contenido (invariante de modelo) y presentar exige `filed_reference`; corregir una declaración cerrada exige motivo, crea la versión n+1 con `supersedes_id` y deja la anterior en `superseded`; endpoints `submit|request-changes|approve|file`; UI con estado, acciones, motivo e historial |
| F5-06 | Drill-down y reconciliación | 1,5 d | `declaration_line_entries`, reporte de diferencias, bloqueo de cierre con diferencias no justificadas. **Completado 2026-11-30:** tabla `declaration_line_entries` con trazabilidad a `period_aggregates`; acción `ReconcileDeclaration` que compara la declaración persistida con el cálculo actual casillero por casillero; endpoint `GET .../form-104/{declaration}/reconciliation`; la aprobación se bloquea (422) si hay diferencias sin justificación (la justificación se registra en el historial). 5 tests de feature |
| F5-07 | **Confiabilidad de los agregados** | 1,5 d | **Fase 0 del 104 (nueva, P0/P1).** El recálculo de `period_aggregates` deja de perder datos en silencio: (a) el resultado de la agregación se persiste y se muestra; (b) el índice único se alinea con la clave de agrupación; (c) la tarifa de cada `codigoPorcentaje` se resuelve contra el catálogo versionado; (d) el recálculo se dispara tras cada sincronización del SRI, desde la UI y por el barrido nocturno. **Completado 2026-11-30:** validación integral en `PeriodAggregateIntegrationTest` (multi-mes, tarifas mixtas 12/15/0 %, ventas y compras, NC/ND, retenciones, idempotencia, código desconocido, comando con todos los meses y código de salida, job con reintentos). Ver §7.1 |
| F5-08 | Exportaciones y validación contable | 2,5 d | PDF con branding, Excel con hojas por formulario, CSV de ATS (opcional MVP+); 12 escenarios dorados revisados por el contador; firma en `docs/fiscal-signoff.md`. **Implementado 2026-12-29 (firma pendiente):** `exports` + `pdf_path`/`xlsx_path`, PDF/Excel en la cola `reports` (`GenerateDeclarationExportJob`, `DeclarationPdfRenderer`/`DeclarationExcelBuilder`), descarga por URL firmada con expiración, endpoints y UI de exportación; 12 fixtures sintéticos dorados en `tests/Fixtures/golden/` con snapshot de texto del PDF; CSV ATS diferido (opcional MVP+). El escenario 12 y los 12 escenarios quedan `pending-accountant-review` hasta la revisión registrada del contador |
| F5-09 | Formulario 104 completo (detalle) | 4 d | **En curso.** Hechos: `09e` (480/481), `09i` (confirmación manual), **`09d` (ajustes NC/ND, 2026-12-10)**, **`09a` (estructura oficial, 2026-12-12)**, **`09b` (cuestionario y asistente, 2026-12-13)**, **`09g` (periodicidad y guardado definitivo, 2026-12-13)**, **`09f` (arrastre y validaciones del SRI, 2026-12-15)** y **`09c` (naturaleza IVA por ítem, 2026-12-17)** y **`09h` (diagnóstico de cobertura, 2026-12-29)**. Ver §7.2 |

**Pruebas obligatorias**
- **Golden files:** un test por escenario (ventas 0 %/15 %, compras con crédito, NC, retenciones, período sin ventas, crédito anterior, proporcionalidad, RIMPE, exceso de topes) comparando el formulario completo.
- **Invariantes:** suma de líneas = total; suma de bases = casillero; activos/pasivos cuadran; sin floats.
- **Versionado:** declaración cerrada no editable; nueva versión conserva la anterior y enlaza `supersedes_id`.
- **Reconciliación:** inyectar una factura descuadrada bloquea el cierre con mensaje claro.
- **Export:** PDF/XLSX generado, legible y con las cifras correctas (snapshot de texto, no de bytes).
- **Permisos:** `assistant` no puede aprobar; `viewer` no exporta datos sensibles.

**Criterio de salida (M5)**
- El contador firma que los 12 escenarios coinciden con su cálculo manual.
- Tiempo de preparación de un 104 reducido ≥ 60 % vs. línea base manual (medido en UAT).

### 7.1 F5-07 · Confiabilidad de los agregados (fase 0 del 104)

**Origen (diagnóstico 2026-11-25).** Tras una sincronización del SRI que importó 98 comprobantes, el 104 seguía sin cifras de compras. La causa se confirmó en los logs del entorno local: `ComputePeriodAggregates` viola `period_aggregates_unique_bucket` porque agrupa por `rate` pero el índice único no lo incluye. Cuando un mismo `codigoPorcentaje` llega con `tarifa = 0` (el XML del SRI no publica `<tarifa>` en `totalImpuesto` de cabecera) y con la tarifa real del catálogo, se generan dos filas con la misma clave única → `SQLSTATE[23505]` → la transacción se revierte **completa** y el `catch` de `FinalizeSriRun` solo llama a `report()`. El run queda `completed` y el período sin agregados.

| ID | Tarea | Est. | Detalle |
|---|---|---|---|
| F5-07a | Resultado de la agregación visible | 0,5 d | `fiscal_periods` guarda `aggregation_status` (`pending`/`completed`/`failed`), `aggregation_error`, `aggregation_attempts` y `aggregated_at`. El borrador del 104 y `GET /companies/{company}/period-aggregates` exponen el estado; la UI deja de mostrar «período sin comprobantes» cuando lo que hubo fue un fallo |
| F5-07b | Índice único alineado | 0,25 d | Migración: `period_aggregates` única por `(fiscal_period_id, direction, document_type, tax_code, sri_percentage_code, rate)`, o se agrupa por código de porcentaje (sin `rate` en la clave). Test de regresión con un período que mezcla `tarifa = 0` y `tarifa = 15` para el mismo `codigoPorcentaje` |
| F5-07c | Resolución de tarifa por `codigoPorcentaje` | 0,5 d | Un solo resolvedor (catálogo `tax_rates` vigente a fin del período, filtrando `applies_to` cuando aplique) para el fallback de tarifa; sin `(float)` en la ruta de dinero; se registra un aviso cuando aparece un `codigoPorcentaje` que el catálogo no conoce (p. ej. `6`, `7`, `3681` vistos en datos reales). `catalogs:validate` informa los códigos sin tarifa |
| F5-07d | Recálculo automático y desde la UI | 0,5 d | Tras `FinalizeSriRun` se intenta recalcular cada mes cubierto; si falla, se registra el error en `fiscal_periods` y se encola un reintento tenant-aware. Nuevo `POST /api/v1/companies/{company}/period-aggregates/recompute?year=&month=` y el botón «Recalcular» del 104 lo invoca. El comando `fiscal:compute-aggregates` acepta `public_id`, `--period` y `--company`, y devuelve código de salida distinto de cero si algún período falla (para que el scheduler avise) |

**Criterio de salida:** sincronizar 3 meses con comprobantes mixtos (tarifa 0 y 15, retenciones, NC) produce agregados para todos los meses, el 104 muestra IVA de compras y retenciones, y `fiscal:compute-aggregates` es idempotente y verde en `make check`.

### 7.2 F5-09 · Alcance completo del Formulario 104

Alcance derivado de la [guía de elaboración del IVA](https://www.sri.gob.ec/impuesto-al-valor-agregado-iva) y del formulario oficial asociado a la Resolución NAC-DGERCGC16-00000210. Las copias PDF/XLS usadas como referencia local no se versionan.

**Motivación y límites de la primera entrega (2026-12-01).** Los comprobantes
de compras y sus líneas ya existen, pero `classification_status = pending`
significa que falta confirmar la categoría de gasto; no informa la tarifa
aplicada por línea ni determina si el IVA da derecho a crédito. Los agregados
por período permiten disponer del IVA total de compras (`529`), pero no
distribuir con evidencia sus bases y créditos entre los casilleros
`500–526`/`563–564`. Por ello se preserva el impuesto que el XML asocia a cada
línea, se muestra para revisión y se mantiene separada la clasificación de
naturaleza IVA. No se asigna automáticamente derecho a crédito ni se reparte
el total de cabecera entre líneas. Los XML históricos necesitan reimportación
para poblar el nuevo detalle. Esta secuencia permite aprovechar la evidencia
disponible sin convertir una clasificación pendiente en un supuesto fiscal.

| ID | Tarea | Est. | Detalle |
|---|---|---|---|
| F5-09a | Estructura oficial completa | 1 d | **Completado técnico 2026-12-12, réplica UI 2026-12-14:** `Form104OfficialForm` incorpora los 23 casilleros que faltaban de la v4 (`203, 410, 424, 430, 434, 442, 443, 453, 486, 487, 527, 530, 533, 534, 565, 622-625, 700-702, 802`) y `BuildForm104Draft` los marca `unavailable` con nota; el endpoint pasa a 141 líneas. `layout()` describe el formulario del SRI fila por fila (grupos, bloques, columnas, estilos, filas grises `muted`, valores sugeridos y filas condicionales) y `Form104OfficialGrid.vue` lo replica en la vista plana y en el paso 3 del asistente, con scroll horizontal en móvil. Etiquetas y reglas en `fiscal-signoff.md` y `matriz-reglas-104.md`. **No se declara completa sin la firma del contador** sobre casilleros y mapeo campo → cálculo, ni sin reconciliar las 141 líneas con las 88 documentadas en `form_lines`. |
| F5-09b | Cuestionario del paso 2 | 0,5 d | **Completado técnico 2026-12-13:** tabla `iva_declaration_profiles` (empresa + período + `period_kind`) con `answers`, `source` y `confirmed_by/at`; `ResolveIvaDeclarationProfile` deriva ventas, compras y ventas gravadas/0 % desde los agregados y deja editables comercio exterior, NC/ND, turismo, retenciones y materiales de construcción (obligatoria); comercio exterior, turismo y retenciones se preseleccionan desde los comprobantes y aceptan corrección. Endpoints `GET/PUT .../form-104/profile`; el borrador expone `profile`, `visible` por casillero y la visibilidad por grupo. Endpoints `GET .../form-104/declarations` (lista filtrable y paginada) y `GET .../declarations/{id}` (foto guardada). UI: `/declarations/104` abre la tabla de declaraciones previas con filtros; `/declarations/104/nueva` es el asistente con `UStepper` responsivo (Período → Preguntas → Formulario → Resumen) y avance bloqueado por etapa; `/declarations/104/declaracion/{id}?mode=view|edit` consulta una declaración o edita un borrador; la vista plana queda en `/declarations/104/datos`. **Pendiente:** firma del contador sobre el mapeo perfil → bloques. |
| F5-09c | Naturaleza IVA del ítem | 1 d | **Completado 2026-12-17:** además de `expense_category`, cada línea tiene naturaleza IVA explícita y revisada: catálogos separados por dirección comercial `SalesIvaNature` (12) y `PurchaseIvaNature` (13) con `IvaNatureCatalog`; `fiscal_document_items.iva_nature/iva_nature_status/iva_nature_note/iva_nature_reviewed_by/iva_nature_reviewed_at` y `period_aggregates.iva_nature` en la clave única. `PATCH /fiscal_documents/{public_id}/items/{line_number}/iva-nature` y `POST .../items/iva-nature/bulk` (máx. 100, parcial) exigen `fiscal_documents.review`, registran auditoría `fiscal_document_item.iva_nature_confirmed` y bloquean períodos cerrados (`409 period-locked`). `ComputePeriodAggregates` agrega buckets por naturaleza desde los impuestos de línea (`tax_code = 2`, base de `subtotal` con tarifa 0 si no hay impuesto) sin mezclarlos con la cabecera; `BuildForm104Draft` alimenta `402/403/404/405/406/407/408/431/500/501/502/503/504/505/506/507/508/520/521/522/531/532` y expone `iva_nature` (`pending`, `complete`, `pending_base_cents`, conciliación) marcando `incomplete` cuando falta clasificar, sin inferir del código de porcentaje o tarifa. `PersistSriFiscalDocument` preserva la naturaleza confirmada al reimportar por identidad de línea. UI en el detalle del comprobante (selector por dirección, nota, confirmación individual y en lote) y aviso en `/declarations/104`. Tests: `FiscalDocumentItemIvaNatureApiTest`, `Form104IvaNatureTest`, `PersistSriFiscalDocumentTest` y `FiscalDocumentItemsClassification.spec.ts`. Mapeo documentado en `matriz-reglas-104.md`; netos por naturaleza (`413-418/443/453/510-516/527/543/554`) siguen pendientes de notas relacionadas por naturaleza. **Ampliado 2026-12-18:** reglas explícitas del contador (`iva_nature_rules`) por dirección, `match_type` (`main_code`/`description`) y patrón normalizado, con endpoints `GET/POST /iva-nature-rules`, `POST .../{id}/apply` y `DELETE .../{id}` bajo `rules.manage`; precedencia código > descripción, solo líneas pendientes y períodos abiertos, `iva_nature_source`/`iva_nature_rule_id` en la línea y auditoría de reglas y aplicaciones. La confirmación manual admite `create_rule`; la reimportación conserva origen/regla; la bandeja expone resumen `iva_nature` (`pending/partial/complete/not_applicable`), filtro `iva_nature` e indicador de pendientes; la línea se puede revertir a pendiente. UI de gestión en `/iva-nature-rules` con ayuda en modal para el campo «Patrón». Tests: `IvaNatureRulesApiTest`, resumen/filtro en `FiscalDocumentItemIvaNatureApiTest`, `FiscalDocumentTable.spec.ts`, `IvaNatureRulesPage.spec.ts` |
| F5-09d | Ajustes por notas de crédito/débito | 0,5 d | **Completado 2026-12-10; ampliado 2026-12-15:** tabla `fiscal_document_relations` (`source_fiscal_document_id`, `related_access_key`, `relation_type`, `reason`) con unique `(source, related_access_key)`; `PersistSriFiscalDocument` guarda `clavesRelacionadas` y las reescribe al reimportar un XML distinto. `BuildForm104Draft` separa las NC/ND del período entre relacionadas (ajustan el valor neto del documento modificado) y sin relación (no se imputan), y calcula `411/412/423/435/441/526/532/542/550` como `bruto − notas relacionadas` y `419/429` como totales netos por tarifa (`relatedAdjustmentBase`). Sin notas relacionadas, los casilleros netos coinciden con el bruto del período y se informa en la nota; el bruto (`409/431/531/532`) nunca resta la nota. `424/443/453/527/543/554` esperan la clasificación de naturaleza IVA y la regla de compensación del contador. Reimportación con `sri:retry-issued-import --refresh`. Tests: `FiscalDocumentRelationTest` (6) y `Form104AdjustmentsTest` (5) |
| F5-09e | Forma de pago y activo fijo | 0,5 d | **480/481 implementados 2026-12-09:** el parser lee `<pagos>` (forma, total, plazo en días, vencimiento), se persiste en `fiscal_document_payments` y `period_aggregates.payment_type` separa ventas `cash`/`credit`/`mixed`/`unspecified`; `480` y `481` suman la base gravada de cada grupo y quedan pendientes —no en cero— cuando no hay dato. `484/486` siguen pendientes de la decisión de diferimiento, y `402/406/412/416/501/511/521` requieren marcar activo fijo: captura explícita por comprobante con valor por defecto de la empresa |
| F5-09i | Confirmación manual de casilleros | 0,5 d | **Completado 2026-12-09:** tabla `form104_line_overrides` con motivo, autor y borrado lógico; `PUT/DELETE /companies/{company}/form-104/overrides/{lineCode}`; el borrador aplica el valor confirmado (`overridden`, `override_reason`, sin `requires_signoff`) y `PersistForm104Declaration` lo registra como `manual_override`, incluidos los ceros confirmados. Solo con el período abierto; `assistant` no confirma cifras |
| F5-09f | Arrastre y validaciones del SRI | 1 d | **Completado 2026-12-15:** `Form104CarryForward` copia `483 ← 485`, `605 ← 615`, `606 ← 617`, `607 ← 618` y `608 ← 619` de la última declaración 104 **cerrada** (`approved`/`filed`) del período anterior del mismo contribuyente y periodicidad. Son de solo lectura (`readonly` en el borrador; no se editan ni piden firma) y, si no hay declaración previa local o el casillero de origen no se confirmó, quedan `pending`/`unavailable` en vez de presentar un cero; el contador puede confirmarlos por override. El borrador expone `carry_forward` (`status`, `declaration_id`, `period_label`, `fields`) y `validation_findings` con las reglas `605 ≤ 615`, `606 ≤ 617`, `608 ≤ 619`, `802 ≤ 731` y `≤ 522`, `700 > 0 ⇒ 702 > 0`, `601`/`602` mutuamente excluyentes y `890 > 0 ⇒ 104` (contra la pregunta 11 del perfil). `TransitionDeclaration` bloquea la aprobación (422 `declaration-lifecycle-violation`) mientras haya hallazgos `error` en la declaración persistida. Tests: `Form104CarryForwardApiTest` (11) y `Form104OfficialGrid.spec.ts` (`readonly`). |
| F5-09g | Plazos, estados y pago | 0,5 d | **Base completada 2026-12-13:** periodicidad en `fiscal_periods`/`tax_declarations`/`form104_line_overrides` (`period_kind`: mensual, semestral o anual) y rango de agregación derivado del tipo; `POST .../form-104/finalize` guarda la declaración definitiva encadenando `draft → in_review → approved` en una operación atómica; un perfil confirmado queda bloqueado tras la aprobación. **Pendiente:** fecha máxima por noveno dígito del RUC, intereses y multa, estados del portal (`PENDIENTE` 48 h, `CUMPLIDA`, `NO CUMPLIDA`, `SIN TRANSACCIONES`), formas de pago (TBC, notas de crédito desmaterializadas, convenio de débito) y CEP |
| F5-09h | Diagnóstico de cobertura por casillero | 0,5 d | **Completado 2026-12-29:** `DiagnoseForm104Coverage` + `Form104Coverage` reutilizan `BuildForm104Draft` y clasifican cada casillero visible como `calculated`, `provisional`, `manual`, `no_source` o `not_applicable`, con motivos (`missing`) y carencias agregadas. Reporte sin PII (solo `company.public_id`, período, contadores y códigos) con documentos e ítems pendientes, códigos de tarifa de `period_aggregates`, conciliación de naturaleza IVA y `closure` (`ready` + `blockers`). Endpoints `GET /companies/{company}/form-104/coverage` (borrador) y `GET .../form-104/declarations/{declaration}/coverage` (declaración persistida + comparación contra el borrador actual), comando `fiscal:form104-coverage` (JSON/tabla, salida no cero si faltan pendientes) y panel `Form104CoveragePanel.vue` en `/declarations/104/datos` y el resumen del asistente. Tests: `Form104CoverageApiTest`, `Form104CoveragePanel.spec.ts` y store `form104` |

**Dependencia crítica:** F5-09 no cierra sin la firma del contador (`docs/fiscal-signoff.md`), igual que F5-02.

## 8. Fase 6 — Hardening, beta y lanzamiento (2 semanas)

| ID | Tarea | Est. | Detalle |
|---|---|---|---|
| F6-01 | Seguridad | 2 d | Checklist ASVS L2, CSP/HSTS/rate limiting, escaneo de dependencias, revisión de permisos, prueba de acceso cruzado ampliada |
| F6-02 | Rendimiento | 2 d | EXPLAIN de consultas top, índices, N+1, k6 con 100 usuarios concurrentes, ajuste de workers y pooling |
| F6-03 | Observabilidad | 1 d | Sentry, Pulse, alertas, dashboards, log drain, presupuesto de alertas |
| F6-04 | Backups y DR | 1 d | Verificar PITR, dump lógico a object storage, **restauración real** cronometrada, RPO/RTO medidos |
| F6-05 | Runbooks | 1 d | Incidentes, rollback, caída del SRI, Lambda caída, fuga de credencial, baja/exportación del estudio, rotación de claves |
| F6-06 | Legal y soporte | 1 d | Términos, privacidad, DPA, retención, proceso de soporte y SLA |
| F6-07 | Beta | 3 d | 3–5 estudios reales, UAT guiada, triage de feedback, corrección de bloqueantes |
| F6-08 | Go/No-Go | 0,5 d | Checklist de lanzamiento firmado |

**Checklist de lanzamiento**
- [ ] CI verde en `main`, cobertura ≥ 80 %, PHPStan sin errores, `composer audit` limpio.
- [ ] Migraciones ensayadas en staging con datos representativos; rollback probado.
- [ ] Backups automáticos activos y restauración verificada.
- [ ] Alertas funcionando (probar una alerta real de cola y una de error 500).
- [ ] Runbooks revisados por alguien que no los escribió.
- [ ] Aviso de privacidad y consentimiento de credenciales publicados.
- [ ] Límite de gasto configurado en Laravel Cloud y en el proveedor de IA.
- [ ] Buckets S3 por entorno con IAM mínimo, SSE, versionado y lifecycle verificados (ver `docs/aws-s3-setup.md`).
- [ ] Plan de soporte y canal para clientes beta.

## 9. Calendario de sprints

> **Revisión 2026-11-23.** El calendario original (S0–S10) y las etapas A–F quedan como referencia histórica: F0, F1 y F2 están cerradas, F3 está funcionalmente completa (7/9) y F4 va por 7/11. **G1 está cerrada** (F4-03a/b/c, F4-13 y F5-01 en `main`) y **F4-08b, F5-01b y F4-08** también. Rige el calendario siguiente. El criterio es entregar un producto operable de punta a punta (M4) y abrir F5 con agregados, sin esperar la firma del contador para lo que no la necesita.

| Etapa | Prioridad | Foco | Demo / criterio |
|---|---|---|---|
| **G1** (2026-11-21 →) | **P0** | Docs sync · **F4-03a** empresas en UI · **F4-03b (F4-13)** credencial SRI en UI · **F4-03c** invitaciones en UI | Un usuario provisionado registra una empresa, carga su credencial e invita a un contador **sin salir de la app** |
| **G2** (2026-11-24 →) | **P1** | Firma del contador + UI de clasificación | Panel con IVA ventas/compras y alertas reales; F3 cerrada salvo evaluación. **F5-01, F5-01b, F4-08b, F4-08 y F4-09 ya completadas** |
| **H** | **P1/P2** | **F5-02** 104 · **F5-03** 103 · **F5-04** 102/101 | **M5:** borradores validados por el contador (requiere firma previa de la convención). **F4-09 ya entrega la estructura del 104** con los 88 casilleros oficiales; F5-02 añade el cierre, el arrastre y la persistencia |
| **I** | **P2/P3** | **F5-05…F5-08** · **F4-10/F4-11** · **F3-08** (con dataset) | **M4/M5:** flujo completo con calidad y evaluación IA |
| **J** | **P3** | **F6-01…F6-08** · F1-03g · F2-14 · F2-15 | **M6:** beta con 3–5 estudios y Go/No-Go |

**Reglas de secuencia:**
- **F4-03a antes de F4-03b/c:** sin empresas no hay dónde colgar credenciales ni invitaciones.
- **F4-13 (credencial) antes de cualquier demo real de sync:** el monitor ya existe, pero no hay forma de cargar la credencial desde la UI.
- **F5-01 antes de F4-08:** los dashboards deben nacer de `period_aggregates`; no se vuelve a usar `dashboardPreview` como estado por defecto.
- **F5-02 espera la firma del contador** (proporcionalidad y casilleros del 104). La firma se solicita en paralelo desde el inicio de G1; es el camino crítico de F5.
- **F3-08 no bloquea G:** requiere un dataset dorado que aún no existe. Se prepara en paralelo y se ejecuta en la etapa I.
- **F4-01 (TanStack/i18n)** no bloquea: F4-03a corrige lo imprescindible del cliente HTTP (`problem+json` y `204`).
- **F2-14/F2-15/F1-03g** son deuda P2 acotada; no bloquean M4 ni M5.

Con 2 personas, el carril frontend (F4-03/F4-08) corre en paralelo al fiscal (F5-01/F5-02) y el total se estima en **≈8–10 semanas** desde esta revisión, condicionado a la firma del contador.

## 10. Estrategia de pruebas por fase (resumen)

| Fase | Unitarias | Feature | Contrato | E2E | No funcionales |
|---|---|---|---|---|---|
| F0 | — | — | spike script | — | latencia Lambda, coste IA |
| F1 | RUC, clave, regímenes | auth, 2FA, policies, **aislamiento** | OpenAPI | login y empresa | — |
| F2 | parsers, DTOs, totales | sync, callback, idempotencia | AWS/Lambda fake | sync desde UI | 5k docs < 10 min |
| F3 | calculadoras, reglas, proporcionalidad | clasificación, revisión, riesgos | LLM fake/grabado | revisión de ítems | accuracy, coste |
| F4 | composables, formatos | — | tipos OpenAPI | 5 flujos | Lighthouse, axe |
| F5 | 104/103/102 | ciclo de vida, permisos, reconciliación | — | exportar | golden files |
| F6 | — | regresión completa | — | smoke | k6, restore, ASVS |

## 11. Definition of Ready / Done

**Ready (antes de tomar una historia):**
- Criterios de aceptación en Gherkin y casos borde identificados.
- Contrato de API acordado (request/response/errores).
- Dependencias externas disponibles (fixtures, acceso, credenciales de prueba).
- Impacto fiscal revisado si aplica.

**Done (para cerrar una tarea):**
- Código + tests (unitarios y de feature) que fallan sin el cambio.
- `make check` verde y CI verde.
- Sin nuevos warnings de PHPStan; sin `dd()`/`dump()`; sin secretos.
- Migración compatible hacia atrás (expand/contract) y reversible.
- Documentación/ADR actualizados; OpenAPI regenerado si cambió el contrato.
- Desplegado en staging y verificado manualmente.
- **Fiscal:** validado por el contador con cifras de ejemplo.

## 12. Registro de riesgos

| # | Riesgo | Prob. | Impacto | Mitigación | Señal temprana |
|---|---|---|---|---|---|
| R1 | El portal del SRI cambia y rompe el robot | Alta | Alto | Robot aislado en Lambda, contrato versionado, monitoreo de fallos, plan de contingencia con carga manual de XML | Tasa de fallos > 10 % |
| R2 | Bloqueo de la cuenta del contribuyente por exceso de intentos | Media | Alto | Concurrencia 1 por RUC, rate limit, backoff, no reintentar credenciales inválidas | Errores 401/429 del robot |
| R3 | Credenciales SRI filtradas | Baja | Crítico | Cifrado dedicado, sealed box, accesos auditados, rotación, secretos fuera del repo | Alertas de acceso anómalo |
| R4 | Fuga de datos al activar multitenancy | Media | Crítico | Esquema tenant-ready desde el MVP, scope global, suite de aislamiento con dos tenants, revisión de PR, RLS en F6, pentest | Test de aislamiento rojo |
| R11 | Deuda al activar el modo multi (UI/onboarding) | Media | Medio | Checklist de ADR-0006 revisado en cada fase; `TENANCY_MODE` y `TenantContext` ya presentes | Activación multi con más de 5 días de trabajo |
| R5 | Error en cálculos fiscales | Media | Crítico | Catálogos versionados, golden files, firma del contador, reconciliación bloqueante | Diferencias en reconciliación |
| R6 | Coste de IA descontrolado | Media | Medio | Presupuesto por tenant, caché, modelo pequeño, evaluación de coste | Alerta 80 % presupuesto |
| R7 | Límites de Laravel Cloud (90 s Flex, 1 MiB) | Media | Medio | Jobs pequeños, IDs en payload, colas Pro para reportes | Jobs que expiran |
| R8 | Latencia alta hacia Ecuador | Media | Medio | Región más cercana, índices, caché, paginación por cursor | p95 > 500 ms |
| R9 | Dependencia de una sola persona en el robot | Media | Alto | Documentar el robot, acceso a AWS, runbook, pruebas de humo | Bus factor |
| R10 | Cambios normativos (tarifas, formularios) | Alta | Alto | Catálogos con vigencia, proceso anual de actualización, feature flag por año fiscal | Publicación oficial del SRI |

## 13. KPIs del MVP

| KPI | Objetivo | Fuente |
|---|---|---|
| Comprobantes importados / run | ≥ 99 % de los disponibles | `sri_sync_runs` |
| Tiempo de sync (5.000 docs) | < 10 min p95 | métricas |
| Clasificación automática | ≥ 70 % de ítems | `classifications` |
| Accuracy de clasificación | ≥ 92 % | evaluación semanal |
| Tiempo de preparación del 104 | −60 % vs. manual | UAT |
| Diferencias de reconciliación | 0 sin justificar | reporte |
| Disponibilidad | ≥ 99,5 % | Cloud/Sentry |
| Coste IA por ítem | < USD 0,002 | `llm_calls` |
| Satisfacción beta | ≥ 4/5 | encuesta |

## 14. Gestión de cambios fiscales (proceso permanente)

1. Suscripción a publicaciones del SRI y revisión mensual de fichas técnicas.
2. Todo cambio entra como PR que modifica **catálogos versionados** + tests golden, nunca lógica dispersa.
3. Se publica con `valid_from` futuro y `feature flag` por año fiscal.
4. Se ejecuta la suite completa de escenarios y se compara contra el cálculo del contador.
5. Se documenta en `docs/fiscal-signoff.md` con fecha, fuente oficial y responsable.

## 15. Fuera de alcance del MVP (backlog posterior)

Conciliación bancaria · emisión de comprobantes · integración con Contífico/SIIGO · OCR · app móvil · multi-país · portal del cliente final · facturación/planes por suscripción (Stripe) · ATS completo · activos fijos · nómina.

## 16. Desviaciones conscientes respecto al plan original

| Plan original | Decisión en este plan | Motivo |
|---|---|---|
| `stancl/tenancy:dev-master` | `stancl/tenancy:^3.10` | `dev-master` produce builds no reproducibles; 3.10.1 soporta Laravel 13.24 |
| Multitenancy multi-base de datos | Base única + `tenant_id` (ADR-0001) | Laravel Cloud adjunta una BD por entorno; crear/migrar BD en runtime añade riesgo y coste |
| Multitenancy desde el MVP | **Single-tenant** con esquema tenant-ready (ADR-0006) | El MVP atiende un estudio por despliegue; `tenant_id`/scope se implementan desde el día 1 para activar multi sin migrar datos |
| Laravel 11 / PHP 8.3 | Laravel 13.24+ / PHP 8.5 | Versión soportada actualmente; las colas administradas de Cloud requieren ≥ 13.19 |
| JWT o Sanctum sin definir | Sanctum (cookie + tokens) | Revocación inmediata, cookies `HttpOnly`, sin refresh tokens |
| Frontend "API only" separado | SPA Vue en `resources/js` (ADR-0004) | Un solo deploy, sin CORS ni doble pipeline; la API sigue versionada para móvil/integraciones |
| Formularios 104 y 102 | 104 + **103** + 102/101 | Sin el 103 las retenciones practicadas no se declaran; es parte del mismo flujo mensual |
| Particionar `fiscal_documents` desde el día 1 | Sin particionado en el MVP | Complejidad prematura: índices + agregados materializados cubren 1 M docs/año |
| Horizon para colas | Colas administradas + monitoreo Cloud | Horizon no es compatible con las colas gestionadas de Laravel Cloud |
| Descarga SRI dentro de Laravel | Lambda + S3 + callback firmado | Aislamiento del scraping, límites de 15 min y credenciales fuera de la app |
| Sin plan de pruebas | Pirámide completa + golden files + aislamiento | La exactitud fiscal y la confidencialidad son requisitos de producto, no "calidad extra" |
| F2-09 como una sola tarea | **F2-09a** endpoint + polling (P0) y **F2-09b** Reverb (P1) | No bloquear la UI del monitor por una dependencia de infraestructura |
| F1-03 como una sola tarea | Slice a–g (identidad base, reset, roles/2FA, invitaciones, sesiones, 2FA owner, validaciones) | La identidad resultó más grande de lo estimado; permite PRs pequeños y revisables |
| F4 después de F3 | Mínimo de F4 (design system, layout, bandeja, monitor) en P0; resto en P2 | Sin UI no se puede demostrar M1/M2 ni validar con usuarios |
| Carga manual de XML fuera de F2 | Nueva **F2-13** (`US-14`, Must) | El backlog la exige como contingencia operativa del MVP |
| Un solo calendario S0–S10 | Calendario revisado A–F (2026-11-09) y después G–J (2026-11-21) | Refleja el avance real y las dependencias descubiertas |
| F4-03 como una sola tarea | Slices a (empresas), b (credencial SRI = F4-13) y c (invitaciones) | La UI de auth ya estaba hecha; lo que falta son tres flujos independientes y revisables por separado |
| F4-08 después de F5-02 | F4-08 depende solo de **F5-01** (agregados) | Los dashboards no necesitan el 104, pero sí datos reales por período |
| F3-08 "1 día" | F3-08 bloqueada hasta tener dataset dorado | El alcance real incluye 300 descripciones reales anonimizadas y criterio de categoría correcta; sin eso no se puede medir accuracy |
| Documentos de etapa (`docs/11`, `docs/15`) | Archivados como referencia histórica | Contradicen la regla de mantener el plan en `docs/02` y el avance en `docs/09` |
| F5-07 era «Exportaciones» | **F5-07 = Confiabilidad de los agregados**; exportaciones pasan a **F5-08** junto con la validación contable; el 104 completo se detalla en **F5-09** | El diagnóstico del 2026-11-25 mostró que la base de datos del 104 (los agregados) fallaba en silencio: sin arreglarlo, exportar o ampliar casilleros no sirve de nada. Es un bug de producto, no una feature |

## 17. Prioridades actuales (revisión 2026-11-23)

### Hecho (histórico)
F0 · F1 (11/11, F1-03g pendiente) · F2 (12/12 + F2-13 + F2-16) · F3-01…F3-07 · F4-02…F4-07 · F4-03a/b/c · F4-08b · F4-13 · F5-01 · F1-11 staging · F2-09a/b · F1-03e/f.

### P0 — Crítico: producto operable (Etapa G1) — **cerrada**
Empresas, credencial SRI e invitaciones ya se gestionan desde la app (#100–#105).

### P1 — Alto: cerrar F3 y abrir F5 (Etapa G2)
Firma del contador (camino crítico de F5). **F3-09, F4-08, F4-08b y F5-01b completadas.**

### P1.5 — Bloqueante del 104 (nuevo, 2026-11-25)
**F5-07** confiabilidad de los agregados: sin agregados fiables no hay 104. Va antes de F5-02/F5-09 y no espera la firma del contador porque no cambia cálculos fiscales, solo los hace visibles y completos. Ver §7.1.

### P2 — Medio: declaraciones y calidad (Etapas H–I)
F5-02 · F5-09 (104 completo) · F5-03 · F5-04 · F5-05 · F5-06 · F5-08 · F4-09 vista 104 · F4-10/F4-11 calidad y pruebas · F3-08 evaluación (con dataset) · F4-12 indicador Reverb · F1-03g invitaciones · F2-14 cancelación · F2-15 runbook.

### P3 — Cierre del MVP
F6-01…F6-08 (hardening, beta, Go/No-Go).

**Siguiente acción inmediata (2026-11-24).** Orden de la etapa (igual en `docs/09`):

| # | Rama | Tarea |
|---|---|---|
| 1 | `feat/F4-08b-fiscal-findings-ui` | F4-08b · bandeja de hallazgos fiscales · **completada** |
| 2 | `feat/F5-01b-dashboard-data` | F5-01b · dirección por RUC, recálculo al cerrar el run, comando programado y `GET /api/v1/dashboard` · **completada** |
| 3 | `feat/F4-08-dashboard` | F4-08 · panel con IVA ventas/compras, top proveedores, topes y alertas |
| 4 | `feat/F3-09-catalogs-api` | F3-09 · catálogos de solo lectura |

El estado vivo de cada fila vive en `docs/09-progress.md`; no se mantienen documentos de etapa separados (`docs/11` y `docs/15` quedan archivados como referencia histórica).

## Nota de rendimiento y memoria (2026-11-23, PR #114)

Se aplicaron mejoras de rendimiento en el entorno de desarrollo y en la SPA para reducir el consumo de memoria en Mac de 8 GB (Safari lento al cargar la app):

- **Frontend:** carga diferida de todas las rutas y de modales/drawers pesados (`defineAsyncComponent`) para reducir el bundle inicial.
- **Vite:** pre-bundling de dependencias pesadas (`optimizeDeps`), exclusión de `vendor/storage/node_modules` en el watcher, polling con intervalo de 2 s y límite de 1.5 GB para el servicio Vite.
- **PHP:** OPcache habilitado en desarrollo con validación de timestamps (`php.ini` montado en los contenedores).
- **Docker:** limpieza de ~125 GB (stack viejo `docker`, imágenes grandes, volúmenes huérfanos y build cache).

No cambia el alcance funcional de las fases; es una mejora de DX y rendimiento local.

## Revisión 2026-12-15 — Formulario 104: edición, modo oscuro, sesión y período
- Edición de casilleros del 104: todos editables salvo los totales en naranja; validación numérica en la grilla y en el modal de motivo; overrides habilitados para filas grises y rechazados para totales (`404`).
- Filas condicionales según el perfil del período (`rowVisible`); pregunta 11 `substitute_declaration` y visibilidad de los casilleros de declaración sustitutiva (`890/897/898/899/903/904/907/999`).
- Tema oscuro completo para la grilla del 104 (azul, naranja, gris y celeste con contraste).
- Sesión por inactividad: `401` → login con `redirect` y retorno al módulo; revalidación en cada navegación.
- Navegación del Formulario calculado: normalización del mes por periodicidad y tope de avance en el selector de período.
