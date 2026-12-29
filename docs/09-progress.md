# 09 — Estado de avance

> Tabla viva del proyecto. Se actualiza al cerrar cada tarea (una tarea = un commit/PR). La fuente de verdad del alcance sigue siendo `docs/02-implementation-plan.md`.

**Última actualización:** 2026-12-29

## Resumen por fase

| Fase | Estado | Avance | Último hito |
|---|---|---|---|
| F0 · Descubrimiento | Completado (con pendiente) | 9/9 | Decisiones, ADRs y entorno local · **falta el informe de `F0-05` en `docs/reports/`** |
| F1 · Núcleo tenant-ready | Completado | 11/11 | F1-11 · Staging efímero en AWS (EC2, Neon, DuckDNS, TLS, deploy, smoke tests) |
| F2 · Ingesta SRI | Completado | 12/12 + F2-13 + F2-16 | F2-16 · Ingesta de comprobantes emitidos (reimportación completa el receptor de retenciones) |
| F3 · Motor fiscal + IA | En curso | 7/9 | F3-06 · Riesgos fiscales y hallazgos (#97) |
| F4 · Frontend | En curso | 8/11 + F4-08b/F4-13 | F4-09 · Vista del Formulario 104 (estructura) |
| F5 · Declaraciones | En curso | 8/9 + F5-01b | F5-08 · Exportaciones PDF/Excel y 12 escenarios dorados (pendiente firma del contador) |
| F6 · Hardening y beta | Pendiente | 0/8 | — |

> El recuento usa las tareas de `docs/02-implementation-plan.md`. Las slices de F1-03 y F4-03 y las tareas nuevas (F1-03e/f/g, F2-13/14/15/16, F4-03a/b/c, F4-08b, F4-12, F4-13) se detallan abajo y no alteran el denominador de la fase.
>
> **Siguiente etapa (Etapa G2, revisión 2026-11-25).** Ambos documentos maestros deben coincidir: `docs/02` §6 (tareas) y §9/§17 (orden y prioridad) y esta tabla. **G1 está cerrada:** F4-03a/b/c, F4-13 y F5-01 están en `main` (#100–#106). **F4-08b, F5-01b, F4-08 y F4-09 también están completadas**, con **F3-09 completada**; F5-07 implementada y validada en integración. Siguen el resto de F4 (F4-10/F4-11/F4-12) y el cierre fiscal de F5-02/F5-09 tras la firma. F3-08 queda bloqueada por el dataset dorado. Justificación, diseño y pruebas obligatorias viven en `docs/02` §6, §9 y §17, no en un documento aparte.
>
> **Estado de cierre de fase:** F1 y F2 están cerradas. F3 está funcionalmente completa pero **no puede declararse cerrada** sin `F3-08` ni la firma del contador (`docs/fiscal-signoff.md` sigue sin firmas). F4 ya tiene UI para empresas, credenciales SRI, invitaciones, hallazgos, panel tributario con datos reales y la vista estructural del 104; le faltan calidad/pruebas (F4-10/F4-11) y el indicador de Reverb (F4-12) para M4.
>
> **Revisión 2026-11-25 — diagnóstico del 104 (`docs/02` §7.1 y §7.2).** Una sincronización del SRI importó 98 comprobantes y el 104 seguía sin IVA de compras. Los logs confirmaron `SQLSTATE[23505]` en `period_aggregates_unique_bucket`: una tarifa cero de cabecera y la tarifa del catálogo generaban filas incompatibles con la clave única; la transacción completa se revertía y el error no quedaba visible en el período. La implementación actual normaliza la tarifa por `codigoPorcentaje`, persiste el estado/error, ofrece recálculo manual y encola un reintento si falla. Las pruebas focalizadas pasan; queda pendiente la validación integral de varios meses y notas de crédito. El arreglo no clasifica fiscalmente las adquisiciones ni sustituye la firma del contador.

## Fase 1 · Núcleo tenant-ready, identidad y empresas

| ID | Tarea | Estado | Prioridad | Evidencia |
|---|---|---|---|---|
| F1-01 | Esqueleto Laravel 13 + SPA | Completado | — | `042d1bf` · Pest, PHPStan 8, Pint, Vitest, E2E y 100% cobertura |
| F1-02 | Tenancy-ready | Completado | — | `bcf5896` · `stancl/tenancy` 3.10.1 sin DB por tenant · TenantContext, TenantScope, BelongsToTenant, TenantAware, caché/storage prefijados · 30 tests, 98.2% cobertura |
| F1-03 | Identidad | Completado (slices a–f) | P1 | Slice F1-03a (#36): `memberships`, Argon2id, login/logout/me por sesión, `LoginPage` y store de auth · Slice F1-03b (#37): recuperación y verificación de correo · Slice F1-03c (#38): Spatie Permission con teams por tenant, 2FA TOTP opcional · Slice F1-03d (#39): invitaciones con token, roles y aceptación · Slice F1-03e: sesiones revocables · Slice F1-03f: 2FA obligatorio para owner. **Único pendiente del alcance:** F1-03g (validaciones de invitación) |
| F1-03e | Sesiones revocables y seguridad de cuenta (`US-05`) | Completado | P1 | `POST /api/v1/auth/password` (revoca otras sesiones), `GET /api/v1/auth/sessions`, `DELETE /api/v1/auth/sessions/{session}`, `GET /api/v1/auth/login-history`; 5 tests de feature |
| F1-03f | 2FA obligatorio para owner (`US-03`) | Completado | P1 | Login de owner sin 2FA devuelve `two_factor_setup_required` y bloquea endpoints de negocio; bloqueo tras 5 intentos por 15 min; registro de eventos en auditoría; UI de configuración (`/two-factor/setup`) con QR TOTP, clave manual y códigos de recuperación; tests de backend + store |
| F1-03g | Validaciones de invitación (`US-02`) | Pendiente | P2 | Email ya activo → 409; revocación de acceso invalida sesiones del tenant |
| F1-04 | Autorización | Completado | — | `Ability` + `RolePermissions` (matriz rol × acción) y policies `Company`, `SriSyncRun`, `FiscalDocument`, `Membership`; defensa cross-tenant con `TenantContext` · 17 tests / 64 assertions (#46) |
| F1-05 | Empresas | Completado | — | CRUD `v1/companies`, `Ruc` (natural/jurídica/pública, módulo 10/11 y secuencial extendido), `TaxRegime`, perfil tributario y archivo con soft delete; policies de F1-04 y aislamiento cross-tenant · 33 tests / 124 assertions (#48) |
| F1-05b | Parámetros tributarios del contribuyente | Completado | P1 | `is_exporter` e `iva_periodicity` (`monthly`/`semestral`) en `companies`, requests, resource y formulario de empresa. El asistente y los endpoints del 104 toman la periodicidad del contribuyente si no se envía `period_kind`; los períodos históricos explícitos se conservan. Tests de API, feature del 104 y Vitest del asistente |
| F1-06 | Credenciales SRI | Completado | — | `sri_credentials` + `sri_credential_accesses` · `SriCredentialCipher` (sodium secretbox, `SRI_CREDENTIALS_KEY` + `key_version`) · `Store/Rotate/Delete/Read/MarkCredentialStatus` · endpoints `GET/PUT/DELETE /companies/{company}/credential` y `rotate` · `BuildSriRobotRequest` + `POST /sync-runs` (`Idempotency-Key`) y `GET /sync-runs/{run}` · archivar empresa borra la credencial · 24 tests nuevos |
| F1-07 | Auditoría base | Completado | — | `audit_logs` + `owen-it/laravel-auditing` ^14 con `AuditLog` propio (`tenant_id`, redacción de secretos) · trait `Auditable` en `Company`, `SriCredential`, `Membership`, `Invitation` · eventos `login`/`logout`/`login_failed` · `GET /audit-logs` (`audit.view`) filtrado por tenant · 6 tests nuevos |
| F1-08 | Reverb | Completado | — | `routes/channels.php` con `tenant.{tenantId}.company.{companyId}` y `tenant.{tenantId}.user.{userId}` (membresía + empresa del tenant) · `POST /api/v1/broadcasting/auth` · `GET /api/v1/realtime/status` sin secretos · `BroadcastServiceProvider` carga canales en `boot()` · 7 tests nuevos |
| F1-09 | Convenciones de API | Completado | **P0** | `ProblemDetails` + handlers (incl. 403), filtros declarativos `filter[...]` con compatibilidad hacia atrás, OpenAPI Scramble versionado y test de sincronización, Pint/PHPStan en verde · base del contrato para F2-09 y F4 |
| F1-10 | Provisión inicial | Completado | — | `app:provision` idempotente: tenant, cuatro roles por tenant, owner, membresía y enlace de contraseña; `--no-invite`/`--resend-invite`; valida slug en modo single · 6 tests / 27 assertions (#47) |
| F1-11 | Deploy a staging | Completado | P1 | ADR-0008 (EC2 única y efímera, Neon, DuckDNS/TLS; enmienda 2: la imagen de GHCR es el toolchain y el código sale de `origin/main`) · `docker-compose.staging.yml` (app, queue, scheduler, reverb, Caddy) · Dockerfile con `toolchain`/`base`/`app`/`staging` (la instancia no compila PHP ni instala Node/Composer) · `scripts/staging/{deploy,build-app,image-refresh,provision-host,duckdns-update,ec2-control}.sh` + timer systemd · workflows `build-staging-image.yml` (solo con CI verde) y `deploy-staging.yml` · `.env.staging.example` · runbook `docs/13-aws-staging-deployment.md`. Provisionado en AWS (us-east-2): EC2 `t3.micro`, base Neon free tier, DuckDNS, Let's Encrypt. Smoke tests OK: /up, login (2FA required), containers healthy, scheduler, queue, TLS válido. Ciclo `create`/`destroy` validado: coste USD 0 en reposo, sin AMI ni snapshots |

## Fase 2 · Ingesta SRI

| ID | Tarea | Estado | Prioridad | Evidencia |
|---|---|---|---|---|
| F2-01 | Puerto `SriGateway` | Completado | — | `ce98289` · `sri-comprobantes-php` v0.1.2 · `SriAuthorizationGateway`, `SriRobotGateway`, adaptadores package/Lambda y fakes · 51 tests, 98.0% cobertura |
| F2-02 | Layout S3 del robot | Completado | — | `6abd600` · `SriRobotObjectPath`, disco `sri`, `SriRobotObjectStore` con SHA-256, layout `{ambiente}/{ruc}/{periodo}` · 61 tests, 97.7% cobertura |
| F2-03 | `SriSyncRun` y orquestación | Completado | — | `23c9ac6` · `SriSyncRun`, `SriSyncRunFile`, `StartSriSync`, estados/transiciones idempotentes y dispatch al robot · tests de feature y unit |
| F2-04 | Callback firmado | Completado | — | `POST /api/v1/webhooks/sri-robot` con HMAC-SHA256, ventana temporal, límite de tamaño y dedupe por `event_id`; `sri_robot_callbacks`, correlación por `callback_event_id` y `event_id`/`callback_url` en la invocación · tests de firma, expiración, duplicado, tamaño y transición · validado end-to-end desde `sri-txt-robot` en AWS: invocación real, callback `completed` con `202` y run en `downloading` |
| F2-05 | Reconciliación | Completado | — | `f5f82e9` · `periods`, `sri_sync_run_files`, `ReconcileSriRun(s)`, `sri:reconcile-runs`, scheduler `*/10`, validación de manifiesto/TXT/claves y transición a `parsing` · 12 tests F2-05 · suite 107 tests / 310 assertions |
| F2-06 | Parser XML | Completado | — | Paquete `sri-comprobantes-php` **v0.2.0** (`ComprobanteReader`: 01, 03, 04, 05, 06, 07, PR #5) consumido vía `SriFiscalDocumentParser` + `PackageSriFiscalDocumentParser` · XXE-safe, centavos, `totalsMismatch` sin corregir, `SriRetentionData` · parser local eliminado · `3053abd` añade la lectura del XML desde S3 y el sobre SOAP |
| F2-07 | Parser de manifiesto/TXT | Completado | — | `SriAccessKey`, `AccessKeyListParser`, `PeriodBatchBuilder`, `ParseSriRun` y `SriIssuedReportParser` para TSV emitidos con AUT/NAT/PPR; valida índice y claves · `sri:parse-run` · fallos parciales sin tumbar el run |
| F2-08 | Persistencia idempotente | Completado | — | `PersistSriFiscalDocument` para XML y `PersistSriIssuedReportRow` para resúmenes de emitidos; RIDE asociado por `ride_path`, XML nullable en filas de resumen · XML prioritario para retenciones AUT y fallback al RIDE con líneas pendientes de clasificación; el total tipo 07 se deriva de las retenciones cuando solo hay RIDE · `ImportSriRun` importa XML emitido solo para AUT dentro de 45 días |
| F2-09 | Progreso en vivo | Completado | **P0 / P1** | **F2-09a (P0):** polling con `GET /sync-runs`, `/{run}` y `/{run}/files`. **F2-09b (P1):** evento `SriSyncProgressUpdated` en canal privado de la empresa. Validado en vivo con Reverb + queue (evento recibido por WebSocket con `progress` y `poll_after_ms`); corregido el host interno de Reverb en Docker y la resolución de empresa sin contexto de tenant en el webhook. 12 tests nuevos de monitor y evento (`SyncRunMonitorTest`, `SriSyncProgressUpdatedTest`). |
| F2-10 | Resiliencia | Completado | — | `ProcessSriRunJob` en cola `sri`, tenant-aware y único por run; callback y scheduler encolan la importación; parseo + batch de `ImportSriChunkJob` (25 claves), fallo por documento en `sri_sync_run_files` y cierre idempotente con `FinalizeSriRunJob` (`partial_import`/`import_failed`); reintentos 30/120/300 s; runs huérfanos resueltos por `ResolveStaleSriRun` (`robot_timeout`/`import_timeout`) con alerta por umbral · los workers Docker locales usan `queue:listen` para recargar la aplicación entre jobs |
| F2-11 | Límites y cuotas | Completado | — | `StartSriSync` serializa por empresa (bloqueo de caché), rechaza runs solapados con `SriSyncAlreadyRunning`, reserva cuota por RUC con `RateLimiter` (`sri.sync.max_calls_per_minute`) y divide por `sri.sync.max_days_per_run` · los reintentos idempotentes no consumen cuota · 7 tests nuevos |
| F2-12 | Observabilidad | Completado | — | `SriRunMetrics` registra `sri.run.finished`/`partial`/`failed` con duración y volumen al cerrarse cada run; `sri:metrics` resume duración media/p95 y tasa de fallo por ventana · 7 tests nuevos (#35) |
| F2-13 | Carga manual de XML (`US-14`) | Completado | P1 | `POST /api/v1/companies/{company}/fiscal_documents/manual` (multipart): valida XML, clave de acceso y totales; importa con `source=manual_upload`, marca `totals_mismatch` sin corregir, rechaza XXE y archivos > 2 MB; idempotente por `(tenant, company, access_key)` · 9 tests / 37 assertions (#59) |
| F2-14 | Cancelación de run | Pendiente | P2 | Endpoint idempotente → `cancelled`, detención de batches, UI en monitor |
| F2-15 | Runbook de runs huérfanos | Pendiente | P2 | Procedimiento de `sri:recover-run`, alerta por umbral y prueba de restauración |
| F2-16 | Ingesta de comprobantes emitidos | Completado | P1 | Runs `issued` independientes; reconciliación de manifiesto/TXT/RIDE, estados AUT/NAT/PPR e importación idempotente; consulta de XML dentro de la ventana configurada, con endpoint de autorización seleccionado por el dígito de ambiente de cada clave. El parser acepta retenciones anidadas del esquema XML 2.0.0 y sus datos de sustento. Los importes TXT sin cero inicial, como `.01`, se convierten a centavos enteros; para NC se deriva el total como subtotal + IVA. El TXT de retenciones no aporta importes: se prioriza el XML y se usa el RIDE como fallback. Sus líneas se guardan sin código, con documento de sustento, y quedan fuera de agregados y del Formulario 103 hasta clasificarse; el borrador reporta cuántas siguen pendientes. El PDF debe contener texto extraíble, sin OCR. El cierre omite la reconciliación S3 redundante, registra las claves no parseadas como fallidas y mantiene resultados en caso de timeout. La verificación de RIDEs no descarga los PDF para calcular checksums y omite los ya verificados; el sondeo permite revisar lotes extensos sin reiniciar siempre desde el primer RIDE. `forzar` llega al robot; se respeta la omisión de RIDEs existentes. El detalle agrupa por artefacto y tipo, muestra números legibles sin claves completas y compara procesados/esperados con desglose de nuevos y actualizados · `sri:retry-issued-import` reimporta fallos desde S3 sin ejecutar el robot y `--refresh` actualiza runs completados |

## Fase 3 · Motor fiscal + IA

| ID | Tarea | Estado | Prioridad | Evidencia |
|---|---|---|---|---|
| F3-01 | Catálogos versionados | Completado | P1 | `tax_rates`, `retention_rates`, `form_lines` y `personal_expense_caps` con `valid_from/valid_to`, `source`, `published_at` y `checksum`; `SyncFiscalCatalogs` idempotente, seeder, integración con `app:provision` y comando `catalogs:validate`; IVA 0/5/12/14/15 %, retenciones IR/IVA 2026 y topes 2026 (CBF enero = USD 821,80) · 7 tests / 35 assertions. **Pendiente de firma del contador** (`docs/fiscal-signoff.md`) (#60) |
| F3-02 | Motor de reglas | Completado | P1 | Revisado en **F3-02b**: `expense_categories` crece a 36 filas (raíces fiscales + subcategorías por rubro + categorías operativas), reimportables con `categories:import`; `ClassificationRuleData` + `SyncClassificationRules` + `classification:seed-rules` cargan 14 reglas globales por RUC de emisores recurrentes que nacen inactivas; la caché del repositorio ahora guarda solo IDs (antes devolvía `__PHP_Incomplete_Class` y ninguna regla aplicaba). `classification_rules` (tenant/global, soft delete) y `classifications`; `ClassificationRuleMatcher` (`contains`, `starts_with`, `exact`, `regex`, `provider_ruc`, `item_code`), precedencia por `priority` con desempate tenant > global, `ClassificationRuleRepository` con caché versionada e invalidación al guardar/borrar; dry-run y detección de conflictos con `409 classification-rule-conflict`; `ClassifyFiscalDocumentItems` integrado en `PersistSriFiscalDocument` sin bloquear la importación; endpoints `classification-rules` (CRUD + dry-run) y `expense-categories`; provisión y seeder idempotentes · 37 tests / 154 assertions. `match_type=item_code` documentado en `docs/03-data-model.md`. **Pendiente firma de deducibilidad** (`docs/fiscal-signoff.md`) (#62) |
| F3-03 | Clasificador IA | Completado | P1 | `Classifier` + DTOs (`ClassificationRequest`, `ClassificationSuggestion`, `ClassifierResult`), prompt versionado `v1` en `resources/prompts/classify-item.v1.md`, `ClassifierOutputValidator` estricto (claves exactas, categoría del catálogo, confianza 0..1, `reason` ≤ 300, rechazo de markdown/JSON truncado), `OpenAiClassifier` (JSON Schema estricto) y `AnthropicClassifier`, `FakeClassifier` determinista, `ResilientClassifier` con un reintento solo ante salida inválida y `ClassifierCircuitBreaker` por tenant; `ClassifyFiscalDocumentItems` usa la IA solo si ninguna regla coincide y aplica `LLM_CONFIDENCE_THRESHOLD`: `auto`/`suggested` o `review`/`needs_review`, con degradación a `review` sin clasificación persistida ante timeout/429/5xx/salida inválida/circuito abierto/error inesperado · 39 tests / 131 assertions. Validado contra PostgreSQL local (smoke transaccional revertido: `auto`, `llm`, confianza 0,95, prompt `v1`) y con un mock HTTP local real para ambos adaptadores. Persistencia de `llm_calls`, caché por hash y presupuesto quedan para F3-04 (#63) |
| F3-04 | Gobierno de IA | Completado | P1 | `llm_calls` (tenant/company, `purpose`, `provider`, `model`, `prompt_version`, `input_hash` SHA-256, tokens, `cost_micros`, `latency_ms`, `status`, `error_code`, `created_at`) enlazado desde `classifications.llm_call_id`; `GovernedClassifier` decide caché → presupuesto → proveedor; `LlmCache` reutiliza la última clasificación exitosa con la misma huella normalizada (descripción sin acentos, rubro, catálogo, modelo y prompt) y persiste `method=cache` sin coste; `LlmBudget` suma el mes en curso y corta antes de llamar con `budget_exceeded`, dejando el ítem en `review`; aviso al 80 % una vez al mes; `LlmCostCalculator` calcula en micros con enteros desde `config/ai.php`; `ClassifierUnavailable` e `InvalidClassifierOutput` exponen `errorCode()` para la bitácora. Groq/Gemini se prueban por configuración (`LLM_DRIVER=openai` + `OPENAI_BASE_URL`) · 15 tests / 70 assertions. Smoke real contra PostgreSQL (transacción revertida): `llm` con 1.200/300 tokens, 960 micros y 37 ms; segunda descripción idéntica `cache` con el mismo `llm_call_id` y una sola petición; presupuesto agotado `review` + `budget_exceeded` sin llamada (#64) |
| F3-05 | Revisión humana | Completado | P1 | `GET /api/v1/classifications` (cola paginada que prioriza `needs_review` y filtra por `status`, `method`, `company_id`, `reviewed` y texto), `PATCH /api/v1/classifications/{classification}` (`decision=accept|reject`, categoría opcional para corregir) y `POST /api/v1/classifications/bulk-review` (máximo 100 ids, resultado parcial con `{updated, failed:[{id, reason}]}`); `ReviewClassification` acepta y deja el ítem `manual` con la categoría confirmada o lo rechaza devolviéndolo a `pending` sin categoría, siempre en transacción con bloqueo y conservando el origen (`method`, `rule_id`, `llm_call_id`); `Classification` pasa a ser auditable (`audit_logs` con `old_values`/`new_values`); `ClassificationPolicy` con `fiscal_documents.view` para leer y `fiscal_documents.review` para decidir (owner, accountant y assistant); revisar dos veces es válido y queda auditado · 12 tests / 71 assertions. OpenAPI regenerado (#69) |
| F3-06 | Riesgos fiscales | Completado | P2 | `fiscal_findings` y `ghost_companies`; `DetectFiscalRisks` con `TOTALS_MISMATCH`, `INVALID_RUC`, `GHOST_COMPANY` y `DUPLICATE_SEQUENTIAL`; auto-resolución para riesgos técnicos objetivos; endpoints `GET/PATCH /api/v1/fiscal-findings` y `POST /api/v1/companies/{company}/fiscal-findings/detect`; integración best-effort en `FinalizeSriRun`; comando `fiscal:detect-risks` · 14 tests / 30 assertions. Pendiente firma del contador para severidades y códigos (`docs/fiscal-signoff.md`). Revisado en **F3-06c** (PR #119): cuadre sin doble descuento, ICE desde `totalImpuesto`, RUC normalizado, descripciones con importes y desglose, alertas del panel acotadas al período y comandos `fiscal:reconcile-findings` / `fiscal:reparse-documents` |
| F3-07 | Proporcionalidad IVA | Completado | P1 | `App\Domain\Shared\Values\Money` (value object inmutable sobre `brick/money` ^0.15: `cents()`, `ofDecimal()` con HALF_UP, `toCents()`, `decimal()`, `plus`/`minus`/`multipliedBy`, sin `float`) y `App\Domain\Fiscal\Services\Proportionality` (`factor()` = ventas 0 % / total con 6 decimales y `RoundingMode::HalfUp`; `complement()` calculado como `1 − factor` para que ambas caras sumen `1.000000` exacto; `apply()` del factor a un importe con redondeo a centavos; período sin ventas → `0.000000`; ventas negativas y factor fuera de [0,1] → `InvalidArgumentException`) · 33 tests / 66 assertions. Cierra el hueco del ADR-0002 (enmienda 2026-11-15): `brick/money` no estaba instalado y no existía `Money`. **Convención del 104 pendiente de firma del contador** (`docs/fiscal-signoff.md`) (#65) |
| F3-08 | Evaluación offline | Pendiente | P1 | **Bloqueada por datos:** exige un dataset dorado de ~300 descripciones reales anonimizadas que no existe en el repositorio (`docs/reports/` solo tiene el README y no hay informe de `F0-05`). Entregables: `ai:evaluate` (grupo `ai-eval`), reporte de accuracy/precisión/coste en `docs/reports/ai-eval-YYYY-MM-DD.md` y ejecución semanal. Sin ella, el criterio de salida M3 (≥ 70 % automático, accuracy ≥ 92 %, coste < USD 0,002/ítem) **no es demostrable** |
| F3-09 | Administración de catálogos | Completado | P1 | Endpoints de solo lectura para los cuatro catálogos versionados (`tax_rates`, `retention_rates`, `form_lines`, `personal_expense_caps`) con consulta de vigencia (`valid_on`, `historical`), filtros y `is_current`; política de solo lectura y recurso unificado. `catalogs:import` carga CSV oficiales de forma idempotente, con `--dry-run`/`--validate` y validaciones de columnas y vigencias. 8 tests de API y 12 de importación. Sin UI todavía: la bandeja y el panel consumen estos endpoints en la siguiente tarea |
| ID | Tarea | Estado | Prioridad | Evidencia |
|---|---|---|---|---|
| F4-01 | Fundaciones | Parcial | P1 | Vite, Vue 3.5 + TypeScript estricto, Tailwind 4, router, Pinia y cliente HTTP con CSRF/errores. El entorno de Vitest con stubs de layout existe. **Pendiente:** TanStack Query, i18n y endurecer `lib/api.ts` (hoy descarta los `errors` de `problem+json` y no soporta respuestas `204`) |
| F4-02 | Design system | Completado | **P0** | Tokens semánticos dark-first en `resources/css/app.css`, tipografía, `prefers-reduced-motion` y foco visible; componentes base `AppField`, `AppButton`, `AppInput`, `AppSelect`, `AppCombobox`, `AppDateRange`, `AppTable`, `AppBadge`, `AppModal`, `AppToastHost` y `AppDrawer` · 50 tests · `docs/14-design-system.md`. **Superado por F4-04:** los wrappers propios se sustituyeron por Nuxt UI (ADR-0009). (#70) |
| F4-03 | Auth y primer acceso | Completado (slices a–c) | **P0** | Login, 2FA (setup y challenge), recuperación y restablecimiento de contraseña, cierre de sesión. **F4-03a:** cliente HTTP sobre `problem+json` y store `company` (#100), `CompaniesPage` con tabla, modales de alta/edición/archivo, combobox CIIU y `useCompanyForm` (#101), guard central del router, onboarding y estado vacío reutilizable (#103). **F4-03b = F4-13:** credencial SRI en la UI (#104). **F4-03c:** invitaciones y aceptación en la UI (#105). |
| F4-04 | Layout | Completado | **P0** | Template Dashboard de Nuxt UI 4.13 (`UDashboardGroup`, `UDashboardSidebar` colapsable/redimensionable, `UDashboardPanel/Navbar/Toolbar/Search`) y tema Mint: `primary: teal`, `neutral: olive`, radio `0.75rem`, botones/inputs píldora, Nunito Variable (500/600/700/800) y JetBrains Mono. `AppShell`, `AppPage`, `AppSidebar`, `AppWorkspaceMenu`, `AppUserMenu`, `AuthLayout` y `lib/navigation.ts` (nav + ⌘K); selector de tema en el menú de usuario. Páginas migradas a `bg-default`/`bg-elevated`/`border-default`/`text-highlighted`/`text-muted`/`text-dimmed`. `useTheme` conserva `colorMode: false`. ADR-0009 enmendado y `docs/14-design-system.md` reescrito · 43 tests, `vue-tsc` y ESLint en verde · verificado en navegador (login, panel, bandeja, monitor y paleta ⌘K; claro y oscuro). (#90) |
| F4-05 | Bandeja de comprobantes | Completado | **P0** | `GET /api/v1/fiscal_documents` con filtro de dirección recibidos/emitidos, cursor y filtros existentes; descarga tenant-scoped del RIDE PDF; bandeja reutilizada para ambas direcciones. En retenciones tipo 07, el total retenido queda junto a los datos generales; las líneas muestran código/tipo, base, porcentaje y valor. El modal consulta el comprobante de sustento en la misma empresa y muestra su detalle, impuestos y totales. Tests de API para la consulta tenant-scoped y test frontend del modal. Migrado a `FiscalDocument` en PR #91. (#72) |
| F4-06 | Monitor de sincronización | Completado | **P0** | `SyncMonitorPage` permite iniciar runs recibidos o emitidos, con tipos respectivos; mantiene `Idempotency-Key`, polling, archivos, totales, historial y detalle. La ruta recibida conserva el payload preexistente |
| F4-07 | Revisión de clasificación | Completado | **P1** | `ClassificationReviewPage` con cola que prioriza `needs_review`, filtros, confianza y método visuales, atajos `j`/`k`/`Enter`/`a`/`r`/`espacio`, aceptación y rechazo en bloque con resultado parcial y creación de regla desde un ítem; store `classifications` y componentes en `components/classifications/`. Ruta `/classifications` y entrada en la navegación. (#98) |
| F4-08 | Dashboards | Completado | **P1** | `DashboardPage` deja de ser una maqueta: consume `GET /api/v1/companies/{company}/dashboard?year=&month=` (F5-01b) mediante el store `dashboard` (`fetchDashboard`, `setPeriod`, `reset`, `hasActivity`, `netIvaCents`, `openFindings`) y las etiquetas de `lib/dashboard.ts`. Componentes nuevos: `DashboardKpiCards` (IVA ventas, IVA compras, IVA neto y retenciones recibidas), `DashboardIvaComparison` (barras ventas vs. compras con navegación de período), `DashboardTopProviders` (top 5 con barras), `DashboardAlertsPanel` (hallazgos abiertos por severidad con enlace a `/fiscal-findings` y topes de gastos personales) y `DashboardSyncModal`. La página muestra empresa activa, estado del período, fecha de cálculo, estados vacíos (sin empresa, sin comprobantes, error con reintento) y `?preview=1` como aviso de interfaz sin datos de ejemplo. Acciones «Actualizar», «Sincronizar SRI» y «Ver bandeja». 4 tests del store y 5 de la página (Vitest) |
| F4-08b | Bandeja de hallazgos | Completado | **P1** | `FiscalFindingsPage` (`/fiscal-findings`) con tarjetas de resumen, filtros (empresa, estado, severidad, código y texto), tabla, drawer de detalle con enlace al comprobante en la bandeja y modal para reconocer/resolver/descartar (motivo obligatorio al descartar) y lanzar la detección manual. Store `fiscalFindings` y etiquetas en `lib/fiscalFindings.ts`. Backend: `company`/`source` con `public_id`, `meta.counts` por estado y severidad, `filter[search]` y `filter[company_id]` por `public_id`. 11 tests de feature y 9 tests frontend. Sin PR asignado todavía (rama `feat/F4-08b-fiscal-findings-ui`) |
| F4-09 | Vista 104 (estructura) | Completado | P2 | `GET /api/v1/companies/{company}/form-104` devuelve los casilleros de `Form104OfficialForm` en orden, derivados de `period_aggregates`: valor por campo, estado (`Calculado`/`Requiere firma`/`Entrada manual`/`Pendiente`), nota y fuentes. Los agregados permiten mostrar IVA total de compras (529); los casilleros 500–526 y 563–564 siguen pendientes hasta persistir detalle por ítem y naturaleza IVA. Las retenciones recibidas (609) ahora se separan de las practicadas (721–731/799); el campo 801 queda pendiente si no se conoce la compensación 800. Se eliminaron asignaciones inferidas de ventas 0 % al campo con derecho a crédito y los duplicados de activos; las cifras agregadas de ventas que aún no distinguen activos/ajustes exigen firma. El lector ahora persiste y expone el desglose de impuesto por ítem para nuevos/reimportados XML; la naturaleza IVA aún requiere captura y revisión. El catálogo y la guía oficial aún deben reconciliarse antes de declarar cobertura completa. La UI `/declarations/104` conserva KPIs, proporcionalidad y drill-down; cálculos fiscales sujetos a firma contable |
| F4-10 | Calidad de UI | En curso | P2 | Mejoras parciales: estados de carga con `role="status"`/`aria-live` y de error con `role="alert"` en revisión de clasificación y hallazgos; foco visible y `prefers-reduced-motion` ya estaban en `app.css`. Pendiente: auditoría responsive/contraste completa |
| F4-11 | Pruebas frontend | En curso | P2 | Tests nuevos de estados de carga/error en `FiscalFindingsPage` y de `Form104Page`; Vitest completo en verde (146 tests). Pendiente: MSW, `axe` y flujos Playwright |
| F4-12 | Indicador de Reverb | Pendiente | P2 | Nueva tarea derivada de F1-08/F2-09b: estado de conexión y reconexión del WebSocket en el monitor (hoy el polling cubre el caso) |
| F4-13 | Credenciales SRI en la UI | Completado | **P0** | Store `sriCredential` (fetch/store/rotate/delete, 404 → sin credencial), componentes `SriCredentialFormModal`, `SriCredentialRotateModal` y `SriCredentialManageModal`, botón por fila en `CompanyTable` y gestión desde `CompaniesPage`. Tests: 6 (store) + 1 (api putJson). (#104) |

## Fases 3–6 · Estado resumido

| Fase | Tareas | Estado | Prioridad actual |
|---|---|---|---|
| F3 · Motor fiscal + IA | F3-01…F3-09 | En curso (8/9) | P2 (F3-08 evaluación, bloqueada por dataset) · pendiente firma del contador |
| F4 · Frontend | F4-01…F4-11 (+ F4-08b, F4-12, F4-13) | En curso (8/11 + F4-08b/F4-13) | P2 (F4-10/11/12) |
| F5 · Declaraciones | F5-01…F5-09 | En curso (8/9 + F5-01b, F5-09d, F5-09f, F5-08) | **P1:** F5-02 base y F5-05 ciclo de vida completados · **P1.5:** F5-07 validación integral completada · **P2:** F5-06 reconciliación, F5-03 Formulario 103, F5-04 Formulario 102/101, F5-09d ajustes NC/ND y F5-09f arrastre y validaciones del SRI completados · F5-08 exportaciones implementado y 12 escenarios dorados **pendientes de firma del contador** · resto F5-09 tras firma; flujo de aprobación interna operativo |
| F6 · Hardening y beta | F6-01…F6-08 | Pendiente | P3 (lanzamiento) |

## Registro de PRs recientes (2026-11-06 → 2026-11-23)

| PR | Contenido | Tarea |
|---|---|---|
| #33 | Importación por lotes con resultado por comprobante | F2-10b |
| #34 | Resolución de runs huérfanos y atascados | F2-10c |
| #35 | Métricas de run y `sri:metrics` | F2-12 |
| #36 | Argon2id, memberships y auth por sesión | F1-03a |
| #37 | Recuperación y verificación de correo | F1-03b |
| #38 | Roles por tenant y 2FA TOTP opcional | F1-03c |
| #39 | Invitaciones con roles | F1-03d |
| #40 | Enlace de recuperación y logout en UI | F4-03 (parcial) · mergeado 2026-11-09 |
| #45 | Actualización de prioridades y avance | Docs · mergeado 2026-11-09 |
| #46 | Policies de autorización por rol y tenant | F1-04 |
| #47 | Comando idempotente `app:provision` | F1-10 |
| #48 | CRUD de empresas y validador de RUC | F1-05 |
| #59 | Carga manual de XML autorizado y fix del script de staging | F2-13 |
| #60 | Catálogos fiscales versionados y comando `catalogs:validate` | F3-01 |
| #61 | Fix del progreso en vivo de Reverb en Docker | F2-09 |
| #62 | Motor de reglas de clasificación | F3-02 |
| #63 | Clasificador IA resiliente y degradación a revisión | F3-03 |
| #64 | Gobierno de IA: caché, `llm_calls` y presupuesto | F3-04 |
| #65 | Value object `Money` y proporcionalidad de IVA | F3-07 |
| #69 | Revisión humana de clasificaciones | F3-05 |
| #70 | Design system dark-first y componentes base | F4-02 |
| #71 | Layout Laravel Cloud sobre Nuxt UI, tema claro/oscuro y bandeja con vista previa | F4-04 |
| #72 | Bandeja de comprobantes: endpoint cursor + filtros, drawer de detalle y selección | F4-05 |
| #73 | Monitor de sincronización: progreso en vivo, polling y errores por archivo | F4-06 |
| #74 | Refinamiento del monitor SRI y textos de dominio | F4-06 |
| #75 | Alineación de rutas de componentes del monitor | F4-06 |
| #76 | Identidad de ejecución del robot, importación manual y sondeo sin callback | F2-10d |
| #77 | Sondeo automático de S3 sin callback y reconciliación cada 5 min | F2-10d |
| #78 | Actualización de progreso y changelog para identidad de ejecución del robot | Docs · F2-10d |
| #79 | Progreso, alertas transitorias e historial estable del monitor SRI | F2-09/F4-06 |
| #80 | Instancias efímeras con Neon e imagen base de PHP pre-construida | F1-11/Staging |
| #81 | Mover `ARG BASE_IMAGE` al alcance global | Staging |
| #82 | Documentar la imagen base de PHP en GHCR | Staging |
| #83 | Imagen completa de la app en GHCR (opción E) | Staging |
| #84 | No copiar archivos generados en el stage assets | Staging |
| #85 | Documentar la imagen completa de la app | Staging |
| #86 | Flujo por defecto sin `APP_IMAGE` | Staging |
| #87 | Corregir sintaxis de `deploy.sh` (comillas en `APP_IMAGE`) | Staging |
| #88 | Usar la imagen de GHCR como toolchain y tomar código de git | Staging |
| #89 | Tolerar filas XML no registradas y permitir sondeo completo del robot | F2-10d |
| #90 | Adoptar layout Dashboard de Nuxt UI y tema Mint (F4-04) | F4-04 |
| #91 | Renombrar `Invoice` a `FiscalDocument` (refactor, etapa 2) | FiscalDocument refactor |
| #92 | Compilar `phpredis` desde GitHub en lugar de pecl.php.net | Staging |
| #93 | UI estilo dashboard y flag `--recreate-db` en `ec2-control` | Staging |
| #94 | UI de dashboard en destroy y fallo rápido por timeout SSH | Staging |
| #96 | Mejorar UI de dashboard y fallo rápido SSH en destroy | Staging |
| #97 | Detectar riesgos fiscales y exponer hallazgos | F3-06 |
| #98 | Página de revisión de clasificación con navegación por teclado | F4-07 |
| #100 | Cliente HTTP `problem+json` y store de empresas | F4-03a |
| #101 | Página de contribuyentes con formulario y archivo | F4-03a |
| #102 | Catálogo CIIU de actividades económicas (tabla, seeder, endpoint) | Catálogo CIIU |
| #103 | Guard de onboarding y estado vacío reutilizable | F4-03a |
| #104 | Gestión de credenciales SRI desde la UI | F4-13 / F4-03b |
| #105 | Invitaciones y aceptación en la UI | F4-03c |
| #106 | Agregados por período (`fiscal_periods`, `period_aggregates`) | F5-01 |
| #114 | Carga diferida de rutas, Vite y OPcache en desarrollo | Rendimiento |
| #139 | Documento de sustento de retenciones emitidas | F4-05 |
| #140 | Manifiesto SRI atribuido a la ejecución del run; ventana XML emitidos a 45 días | F2-05 / F2-10c / F2-16 |
| #141 | Reimportación completa el receptor de una retención | F2-08 / F2-16 |

## Fase 5 · Declaraciones

| ID | Tarea | Estado | Prioridad | Evidencia |
|---|---|---|---|---|
| F5-01 | Agregados por período | Completado | **P0** | `fiscal_periods`, `period_aggregates`, `ComputePeriodAggregates`, comando y endpoint. (#106) |
| F5-01b | Dirección por RUC y datos de panel | Completado | **P1** | `fiscal_documents.direction`, retenciones, recálculo al cerrar el run, `GET /api/v1/dashboard` |
| F5-02 | Formulario 104 (base) | Completado (base) | **P1** | `tax_declarations` versionada + `PersistForm104Declaration`; `POST /api/v1/companies/{company}/form-104` genera/regenera el borrador y `GET .../form-104/declaration` devuelve la última versión. Exige `aggregation_status = completed` (422 si no), reutiliza `BuildForm104Draft`, regenera el mismo borrador y crea versión nueva si la anterior está cerrada. Se separan las retenciones recibidas/practicadas, se evitan ceros sin fuente (p. ej. `801` sin `800`) y se conserva el desglose de impuesto por ítem. Arrastre, notas relacionadas y naturaleza IVA quedan pendientes de F5-09 y revisión contable |
| F5-05 | Ciclo de vida de la declaración | Completado | **P1** | `DeclarationStatus` (`draft`, `in_review`, `approved`, `filed`, `superseded`) con transiciones validadas y `declaration_status_events` append-only. `checksum` SHA-256 del payload; aprobar congela el contenido (guard en el modelo) y presentar exige `filed_reference`. Una corrección sobre una declaración cerrada exige motivo, crea la versión n+1 (`supersedes_id`) y deja la anterior en `superseded`. Endpoints `POST .../form-104/{declaration}/{submit|request-changes|approve|file}`; solo `owner`/`accountant`, el asistente lee. UI con estado, acciones, motivo, referencia e historial. 8 tests de feature + 5 de frontend |
| F5-06 | Drill-down y reconciliación | Completado | **P2** | `declaration_line_entries` con trazabilidad a `period_aggregates`; `ReconcileDeclaration` compara la declaración persistida con el cálculo actual; endpoint `GET .../form-104/{declaration}/reconciliation` (`has_differences` + `differences`); la aprobación se bloquea (422) si hay diferencias sin justificación y se registra la justificación en el historial. 5 tests de feature + OpenAPI regenerado |
| F5-03 | Formulario 103 | Completado (base) | P2 | `BuildForm103Draft` consolida retenciones practicadas (tipo 07 emitido) por tipo de impuesto y código; las líneas de RIDE sin clasificar se excluyen y se informa su cantidad pendiente; `PersistForm103Declaration` versiona la declaración; endpoints `GET/POST .../form-103` y `.../form-103/declaration`; ciclo de vida reutilizado; UI `/declarations/103`. Tests de feature verifican exclusión y clasificación |
| F5-04 | Formulario 102/101 | Completado (base) | P2 | `BuildForm102Draft` consolida gastos personales deducibles por categoría desde ítems clasificados, comparando contra `personal_expense_caps` (global por cargas y enfermedad catastrófica); `PersistForm102Declaration` versiona la declaración (mes 12, anual); endpoints `GET/POST .../form-102` y `.../form-102/declaration`; ciclo de vida reutilizado; UI `/declarations/102`. `make check` verde |
| F5-02a | Validación contable en la aplicación | Completado (flujo, guía y visor de código) | P1 | `/fiscal-signoffs`, catálogo de etapas/versiones con huella SHA-256, decisiones append-only, comentarios e historial; guía general y guía por etapa para la contadora; visor controlado de archivos fuente permitidos por etapa (`FiscalSignoffSourceCatalog`, `FiscalSignoffController::sourceFiles/sourceFile`) con allowlist, validación de ruta y límite de tamaño. Las guías identifican evidencia faltante. No es firma electrónica legal ni habilita cálculos sin validar |
| F5-07 | Confiabilidad de los agregados (fase 0 del 104) | Completado | **P1.5** | Implementados estado/error/contador de intentos, alineación de índice y resolución por catálogo, reintento encolado ante fallos, endpoint y botón de recálculo, y código de salida no cero del comando. Validación integral cubierta por `PeriodAggregateIntegrationTest`: recálculo multi-mes con tarifas mixtas (12/15/0 %), ventas y compras, notas de crédito/débito, retenciones practicadas, idempotencia, código de porcentaje desconocido, comando para todos los meses y código de salida, y propagación de fallos del job para el reintento en cola. 10 tests nuevos |
| F5-08 | Exportaciones y validación contable | Pendiente | P2 | PDF/Excel/CSV ATS + 12 escenarios dorados firmados |
| F5-09 | Formulario 104 completo | En curso (entrega inicial) | P2 (cierre tras firma) | `docs/02` §7.2. Se preserva y expone el impuesto por línea de XML para revisión, y el borrador evita presentar como definitivos valores sin fuente. **2026-12-18 (F5-09c reglas y bandeja):** reglas explícitas del contador (`iva_nature_rules`) por dirección, código principal normalizado o descripción normalizada exacta, con endpoints `GET/POST /iva-nature-rules`, `POST .../{id}/apply` y `DELETE .../{id}` bajo `rules.manage`; precedencia código sobre descripción, solo líneas pendientes en períodos abiertos, origen/regla en la línea y auditoría; la confirmación manual permite crear/actualizar regla (`create_rule`) y revertir línea (`DELETE .../items/{line}/iva-nature`); la bandeja expone resumen, filtro e indicador de pendientes; página `/iva-nature-rules` con ayuda en modal para el campo «Patrón» (guía de análisis, ejemplos y reglas de aplicación). Pruebas: `IvaNatureRulesApiTest`, resumen/filtro en `FiscalDocumentItemIvaNatureApiTest`, `FiscalDocumentTable.spec.ts` e `IvaNatureRulesPage.spec.ts`. **2026-12-17 (F5-09c):** naturaleza IVA por ítem capturada y revisada con catálogos por dirección comercial (`SalesIvaNature`/`PurchaseIvaNature`), endpoints individual/en lote con permiso `fiscal_documents.review`, auditoría y bloqueo de período cerrado; agregados por naturaleza y casilleros `402/403/404/405/406/407/408/431/500/501/502/503/504/505/506/507/508/520/521/522/531/532` alimentados sin inferir del código de tarifa, con conciliación y aviso de pendientes en el 104; la reimportación preserva la clasificación confirmada. **2026-12-09:** `480/481` se calculan desde `<pagos>` (`fiscal_document_payments` + `payment_type` en los agregados) y los casilleros se pueden confirmar a mano con motivo (`form104_line_overrides`, `PUT/DELETE .../form-104/overrides/{lineCode}`). **2026-12-10 (F5-09d):** las NC/ND guardan su relación con el documento modificado (`fiscal_document_relations`) y el borrador calcula los casilleros netos de ventas y compras descontando solo las notas relacionadas (`411/412/423/435/441/526/532/542/550`), con desglose por tarifa y firma pendiente. Pendiente naturaleza IVA, arrastre, reconciliación de líneas contra las 88 documentadas, perfil fiscal y cierre/pago. **2026-12-12 (F5-09a):** estructura oficial completa con 23 casilleros nuevos (`203, 410, 424, 430, 434, 442, 443, 453, 486, 487, 527, 530, 533, 534, 565, 622-625, 700-702, 802`), 141 líneas en el borrador. **2026-12-14 (F5-09a):** `Form104OfficialForm::layout()` y `Form104OfficialGrid.vue` replican la distribución del portal (barras, subtítulos, filas grises `muted`, totales naranjas, subtotal 620, códigos celestes y valores sugeridos); la grilla sustituye la tabla por secciones en la vista plana y en el paso 3 del asistente, conserva el scroll horizontal en móvil y agrupa «Recalcular»/«Hallazgos» en el menú «Acciones». Se corrigió el slot derecho vacío de la barra (`AppPage`). Mapeo `531/541` no objeto y `532/542` exentas alineado al XLS. Firma del contador pendiente. **2026-12-29 (F5-09h):** diagnóstico de cobertura por casillero (`DiagnoseForm104Coverage`/`Form104Coverage`) con estados `calculated`/`provisional`/`manual`/`no_source`/`not_applicable`, motivos (`missing`), carencias (`gaps`) y bloqueos de cierre (`closure`); endpoints para borrador y declaración persistida (con comparación contra el borrador actual), comando `fiscal:form104-coverage` y panel `Form104CoveragePanel.vue`. Sin PII; pruebas en `Form104CoverageApiTest`, `Form104CoveragePanel.spec.ts` y store `form104`. |
| F5-02…F5-06 | 104, 103, 102/101, ciclo de vida y drill-down | Pendiente | P2 (tras firma) | Ver `docs/02` §7 |

## Pendientes transversales (2026-11-23)

| Pendiente | Impacto | Siguiente paso |
|---|---|---|
| Aprobaciones contables pendientes | Bloquean el cierre formal de F3 y el arranque de los cálculos de F5-02/F5-09 | La contadora puede ingresar con rol `accountant`, revisar `/fiscal-signoffs`, abrir la guía de cada etapa y aprobar o dejar observaciones. Antes de solicitar su OK deben mostrarse las tablas, comprobantes y comparaciones que cada guía marca como evidencia pendiente. El flujo registra decisiones internas auditables, no firmas electrónicas legales |
| Agregados perdidos en silencio (F5-07) | Resuelto: validación integral cubre recálculo multi-mes, tarifas mixtas, retenciones, NC/ND, idempotencia, comando y reintento en cola | Completado | `PeriodAggregateIntegrationTest` (10 tests) + suite existente |
| Dataset dorado de F3-08 | M3 no es demostrable (accuracy/coste) | Extraer ~300 descripciones reales anonimizadas y congelar la categoría correcta |
| Informe de F0-05 en `docs/reports/` | F0 figura 9/9 sin su entregable | Versionar el informe base de evaluación IA |
| F1-03g validaciones de invitación | 409 por email activo y revocación de sesiones al retirar acceso | PR pequeño, P2 |
| F2-14 cancelación de run | Archivar empresa no detiene un run en curso (`ArchiveCompany` lo delega) | PR pequeño, P2 |
| F2-15 runbook de runs huérfanos | Procedimiento operativo de `sri:recover-run` | Documento + prueba de restauración |
| F4-01 TanStack Query / i18n | `lib/api.ts` ya expone `errors` y soporta `204` (F4-03a); faltan TanStack Query e i18n | F4-08 y F4-09 resuelven la carga con stores Pinia; TanStack entra, si aplica, antes de F5 |
| | ~~F5-01 solo agrega compras~~ | Resuelto por **F5-01b**: `fiscal_documents.direction` se deriva por RUC, `ComputePeriodAggregates` agrega ventas/compras y retenciones, el recálculo corre al cerrar el run y el barrido nocturno; `GET /api/v1/dashboard` queda listo para F4-08 | F4-08 consume el endpoint; F5-02 puede usar los agregados tras la firma del contador |
| ~~Filtro por empresa en la revisión de clasificación~~ | Resuelto 2026-11-25: `GET /api/v1/classifications` resuelve `company_id` por `public_id` o id numérico, como `fiscal-findings` y `fiscal_documents`; test con los tres casos | — |

## Revisión 2026-12-29 — diagnóstico de cobertura del 104 (F5-09h)

- **Backend:** `DiagnoseForm104Coverage` reutiliza `BuildForm104Draft` y clasifica los casilleros visibles en `calculated`, `provisional`, `manual`, `no_source` y `not_applicable`, exponiendo `missing` por línea, `gaps` agregados y `closure` (`ready` + `blockers`). Reúne documentos e ítems pendientes (clasificación y naturaleza IVA), códigos de tarifa del período, conciliación de naturaleza IVA y validaciones. Sin PII: solo `public_id` de empresa, período, contadores y códigos.
- **API y CLI:** `GET /api/v1/companies/{company}/form-104/coverage` (borrador) y `GET .../declarations/{declaration}/coverage` (foto persistida + comparación contra el borrador actual). Comando `fiscal:form104-coverage --company= --period= [--kind=] [--declaration=] [--json]`, con salida distinta de cero si hay pendientes bloqueantes.
- **UI:** `Form104CoveragePanel.vue` muestra resumen, pendientes, carencias, conciliación y comparación; integrado en `/declarations/104/datos` y en el paso de resumen del asistente (borrador o declaración consultada).
- **Pruebas:** `Form104CoverageApiTest` (borrador, override manual, aislamiento cross-tenant, declaración persistida y comando), `Form104CoveragePanel.spec.ts` y tests del store `form104`; `docs/openapi.json` regenerado.

## Cómo actualizar

1. Cambiar el estado de la tarea a `Completado` y añadir commit + evidencia verificable.
2. Actualizar el avance de la fase en el resumen.
3. No marcar una tarea como completada si sus pruebas no están en verde o falta el criterio de salida de `docs/02-implementation-plan.md`.


### Mejora de rendimiento y memoria (PR #114)

- Lazy loading de rutas y de modales/drawers en la SPA para reducir el bundle inicial y la memoria del navegador.
- Vite: pre-bundling de dependencias pesadas, watcher con exclusiones, polling con intervalo de 2 s y límite de 1.5 GB.
- OPcache habilitado en desarrollo (php.ini montado) con validación de timestamps.
- Limpieza de Docker: ~125 GB recuperados (stack viejo, imágenes grandes, volúmenes huérfanos y build cache).

---

## Revisión 2026-11-28 — tablas de retención y proporcionalidad

- **Bloque A (catálogos):** se implementó el módulo de tablas de porcentajes de
  retención gestionadas por la contadora (ADR-0010). Esquema
  `retention_rate_tables` + `retention_rate_options`, resolución por fecha de
  documento, carga de Excel con preview y diff, copia, activación manual,
  actualización y eliminación. Precarga de cinco tablas IR (2024-2026) y una de
  IVA (721-731). La etapa `iva-and-retention-catalogs` sube a v2 y queda
  validada por la contadora.
- **Bloque B (proporcionalidad):** `Proportionality::creditRatio` usa la fórmula
  oficial del casillero 563; se eliminó `complement()`. Los casilleros 523/524/525
  y los faltantes del 104 se agregan a `Form104OfficialForm`. El borrador deja
  563/564 vacíos hasta la clasificación de naturaleza IVA (F5-09). La etapa
  `form104-proportionality` sube a v2 y queda validada por la contadora.
- **Plan:** `docs/16-retention-rate-tables.md`.

---

## Revisión 2026-11-30 — declaración 104 persistida (F5-02 base)

- **Nueva tabla `tax_declarations`** con `payload` (foto del formulario), `version`, `status`, `previous_declaration_id` y `created_by`; índice único por `(tenant, company, form_code, year, month, version)`.
- **`PersistForm104Declaration`** reutiliza `BuildForm104Draft`, exige `fiscal_periods.aggregation_status = completed` y rechaza con 422 (`fiscal-declaration-not-ready`) un período sin comprobantes o con agregación fallida.
- **API:** `POST /api/v1/companies/{company}/form-104` genera/regenera el borrador (mismo registro si sigue en `draft`; versión nueva enlazada si la anterior ya no es borrador) y `GET .../form-104/declaration` devuelve la última versión. Autorización: ver con `declarations.view`, generar con `declarations.approve` (assistant solo lectura).
- **UI:** botón «Guardar borrador» y aviso de versión guardada en `/declarations/104`.
- **Pendiente:** arrastre de crédito, ajustes NC/ND completos y casilleros de naturaleza IVA (F5-09). F5-07 validado en integración (multi-mes, tarifas mixtas, retenciones, NC/ND, comando y reintento en cola).

---

## Revisión 2026-11-30 — ciclo de vida de la declaración (F5-05)

- **Estados explícitos:** `DeclarationStatus` (`draft`, `in_review`, `approved`, `filed`, `superseded`) con transiciones permitidas y un enum en el cast del modelo; una transición fuera de orden devuelve `409 declaration-lifecycle-violation`.
- **Inmutabilidad:** aprobar congela el contenido (`payload`, `checksum`, versión y período) con un guard en el modelo; solo cambia el estado al presentar. Corregir una declaración cerrada exige **motivo**, crea la versión n+1 con `supersedes_id` y deja la anterior en `superseded`.
- **Historial:** nueva tabla `declaration_status_events` (append-only) con `from_status`, `to_status`, motivo, usuario y fecha; la API la devuelve en `history` junto con `checksum`, `approved_at` y `filed_reference`.
- **Endpoints:** `POST .../form-104/{declaration}/submit|request-changes|approve|file`. Solo `owner`/`accountant` mueven el ciclo de vida; el asistente conserva lectura. Presentar exige la referencia del SRI (422 si falta).
- **UI `/declarations/104`:** tarjeta de ciclo de vida con estado, acciones por estado, motivo del cambio, referencia de presentación e historial. «Guardar borrador» pasa a «Guardar nueva versión» cuando la última está cerrada.
- **Fuera de alcance:** exportaciones PDF/Excel (F5-08), drill-down (F5-06), arrastre y casilleros completos (F5-09).

---

## Revisión 2026-12-01 — detalle de compras y guardas del Formulario 104 (F5-09)

- **Motivación:** muchos ítems de compra tienen `classification_status = pending`,
  pero ese estado representa que falta la categoría de gasto. No determina la
  naturaleza IVA ni el derecho a crédito. Los agregados de período dan el IVA
  total (`529`), pero no conservan por sí solos evidencia para separar bases e
  impuestos por naturaleza en `500–526` y `563–564`. El razonamiento y las
  tareas que siguen están en `docs/02-implementation-plan.md` §7.2.
- **Detalle de XML por ítem:** se extraen código de impuesto, código de tarifa,
  tarifa, base e impuesto declarados en cada línea. Se guardan en la tabla
  tenant-scoped `fiscal_document_item_taxes`, enlazada a `fiscal_document_items`,
  y se exponen en el detalle API/UI. El total de cabecera no se distribuye
  artificialmente entre líneas. Los documentos históricos requieren
  reimportación para poblar el detalle nuevo.
- **Cálculo conservador:** se separan retenciones de IVA recibidas (`609`) y
  practicadas (`721–731`/`799`). El casillero `801` queda sin determinar mientras
  no se capture compensación `800`. Casilleros de activos, naturaleza IVA o
  condiciones no disponibles no se rellenan con ceros o duplicados presentados
  como ciertos; los valores provisionales requieren firma contable.
- **Límite explícito:** todavía no se clasifica la naturaleza IVA por ítem ni
  se calculan bases/créditos de compra por casillero. Siguen pendientes las
  relaciones de NC/ND, saldos anteriores, perfil fiscal, pago y conciliación
  de la cantidad/catálogo de casilleros (108 en el endpoint frente a 88 en
  `form_lines` y documentación).
- **Ajuste de CI:** el workflow encontró una CVE crítica en el `cross-spawn`
  transitivo. `package-lock.json` actualiza `cross-spawn` a `7.1.2` y `glob`
  a `13.0.7`; `npm audit --audit-level=critical` pasa. Permanecen cinco avisos
  moderados en la cadena `js-beautify`/`glob`/`minimatch`; la corrección forzada
  propuesta por npm degrada `@vue/test-utils` a `2.4.11`, por lo que no se
  aplicó una actualización potencialmente incompatible en este cambio.
- **Validación ejecutada:** `docker compose exec -T app ./vendor/bin/pest
  tests/Feature/Fiscal/Form104DraftApiTest.php
  tests/Feature/FiscalDocuments/FiscalDocumentApiTest.php
  tests/Feature/Sri/PersistSriFiscalDocumentTest.php
  tests/Unit/Sri/ComprobanteReaderIntegrationTest.php` — 45 pruebas y 270
  aserciones; prueba frontend dirigida — 7 pruebas. Tras sincronizar
  `docs/openapi.json`, `make check` pasó (733 pruebas, 2653 aserciones, Pint y
  PHPStan); `composer validate --strict --no-check-publish`, `npm run
  typecheck`, `npm run lint`, `npm run test:unit -- --run`, `make e2e` (1
  prueba) y `git diff --check` también pasaron. La exportación OpenAPI mostró
  una advertencia JR001 preexistente sobre inferencia de `FiscalCatalogEntryResource`.

---

## Revisión 2026-12-03 — diagnóstico de run recibido sin documentos (F2-05 / F2-10c)

- **Caso observado:** el run `01M8YJKFA9TZ1YJ9DW9MRJK2H2` (RUC
  `1793212211001`, período `2026-11`, flujo `received`) terminó en
  `failed`/`no_documents` seis segundos después de crearse. El robot sí había
  descargado el período: el manifiesto declara seis descargas (facturas,
  liquidaciones, NC, ND y retenciones) y en `*-xml/` hay respaldo XML para las
  claves.
- **Relanzar el flujo funcionó:** un run nuevo con el mismo payload, los mismos
  tipos usados por la plataforma (`01,03,04,05,07`) y el robot real terminó en
  `completed` (226 documentos). Por tanto, no es una regresión determinista del
  código actual.
- **Causa probable (no confirmada por logs):** cierre prematuro. El run se
  cerró antes de que el robot terminara de escribir el período, y el período
  anterior estaba siendo reescrito por el robot. El bloque `ejecucion` del
  manifest v2 no se almacena en `sri_sync_run_files`, así que la evidencia de
  qué publicación se leyó se perdió al cerrarse el run.
- **Huecos detectados en el código:**
  1. `ReconcileSriRun` y `S3SriXmlRecovery` no comprueban que el manifiesto sea
     de la publicación en curso (`ejecucion.estado`, `event_id` cuando el run ya
     lo conoce). `manifestIsFresh()` solo usa `generadoEn` con 5 minutos de
     tolerancia.
  2. `S3SriXmlRecovery::discover()` no valida la antigüedad del manifiesto que
     usa para verificar el período.
  3. Un manifiesto que declara un tipo sin `clavesAcceso` válidas no bloquea
     `completeEmpty`/`manifestReportsNothing`: el TXT y el JSON se registran
     `missing`/`invalid`, y si `descargas` viene vacía el run se cierra como
     `no_documents`.
  4. Los archivos `missing`/`invalid` de la reconciliación no se conservan al
     cerrar el run porque `ParseSriRun` los reescribe como `processed`, lo que
     borra el diagnóstico.
- **Recuperación sin gastar cuota:** para un run recibido al que le falta
  importar, usar `sri:recover-run {run|public_id}` o una clave de idempotencia
  nueva si hace falta volver a consultar el robot. El run original no se reabre.
- **Además:** el archivo `*-claves.json` no se reescribe en una segunda
  ejecución del mismo período (quedó con fecha del run anterior mientras el TXT
  y el manifiesto se regeneraron), lo que amplía la ventana de verificación
  inconsistente. Conviene documentarlo con el equipo del robot.

### Resolución 2026-12-03 — manifiesto de otra ejecución (F2-05 / F2-10c)

**Causa raíz confirmada en el código del robot (`sri-txt-robot`,
`pipeline._fusionar_descargas`).** El robot escribe el `manifest.json` del
período una sola vez, al terminar la corrida, y lo fusiona con el anterior:
`descargas` conserva las entradas de corridas previas y solo se reemplazan los
tipos que volvieron a descargarse. Una corrida de emitidos del mismo período
(la del run `01M8YJF…` terminó a las 18:07) reescribió `generadoEn` y
`ejecucion` a las 18:27 sin tocar `descargas`. La app comparaba solo
`generadoEn` (más reciente que el run, 18:27:55), así que declaró el período
publicado y cerró el run recibido en 7 s como `no_documents`, leyendo el JSON
de claves de la corrida de 17:24.

**Corrección implementada:**

1. `SriManifestScan` (Data) atribuye el manifiesto a la ejecución por
   `ejecucion.run_id` (nuevo) o `event_id`, exige `estado = ok` y descarta
   `origen = manual`. Sin bloque `ejecucion` cae a `generadoEn` con la
   tolerancia de 5 min.
2. `StartSriSync` envía `run_id` (el `public_id` del run); el robot ya lo
   soportaba y lo escribe en `ejecucion.run_id`.
3. `ReconcileSriRun` no completa el período con un manifiesto de otra
   ejecución ni con una corrida `partial`/`failed`.
4. `S3SriXmlRecovery` valida la atribución **solo en runs recibidos**: el
   flujo emitido no lee `*-recibidas-*-xml/` y sigue igual.
5. `RecoverSriRunFromS3` no cierra como `no_documents` con el manifiesto de
   otra ejecución; el run sigue esperando y el scheduler reintenta.

`SRI_ISSUED_AUTHORIZATION_WINDOW_DAYS` queda en **45** días por defecto.
Pruebas: `tests/Feature/Sri/SriManifestExecutionTest.php` (11) y suite completa
en verde (774).

### Corrección 2026-12-03 — documento de sustento en retenciones emitidas (F4-05)

**Síntoma:** en la bandeja, al abrir una retención emitida, el enlace al
documento de sustento respondía «El recurso solicitado no existe» (404).

**Causa raíz (dos capas):**

1. `FiscalDocumentController::supportingDocument` resolvía el emisor del
   sustento con `receiver_ruc` de la retención emitida. Ese campo se persiste
   `null` en `PersistSriIssuedReportRow` (el reporte del portal no trae el
   receptor), así que el controlador abortaba con 404 antes de consultar.
2. El receptor no llegaba ni del XML: el esquema 2.0.0 de retención no trae
   `identificacionComprador`, usa `identificacionSujetoRetenido`, y el lector
   del paquete buscaba el nombre de comprador. El DTO quedaba con
   `receiverRuc = ''`.

**Corrección:**

- `PackageSriFiscalDocumentParser` lee `identificacionSujetoRetenido` y
  `razonSocialSujetoRetenido` para los comprobantes tipo 07 y los expone como
  receptor. Los XML de retención ya importados necesitan reimportación
  (`sri:retry-issued-import --refresh`) para poblar `receiver_ruc`.
- `supportingDocument` ya no exige el RUC del receptor para retenciones
  emitidas: busca la factura de la misma empresa por tipo, establecimiento,
  punto de emisión y secuencial, con `direction = received` y
  `receiver_ruc = RUC de la empresa` (o `null`), y mantiene el filtro por
  emisor y el aislamiento cross-tenant en el flujo recibido.

Pruebas nuevas: `tests/Feature/FiscalDocuments/SupportingDocumentIssuedTest.php`
y el caso de `identificacionSujetoRetenido` en
`tests/Unit/Sri/ComprobanteReaderIntegrationTest.php`. Suite completa en verde
(765 tests), PHPStan y Pint limpios.

### Corrección 2026-12-03 — reimportación completa datos derivados (F2-08 / F2-16)

**Síntoma:** tras corregir el parser para leer `identificacionSujetoRetenido`,
ejecutar `sri:retry-issued-import --refresh` no poblaba `receiver_ruc` en las
retenciones ya importadas.

**Causa:** `PersistSriFiscalDocument` devolvía `skipped` cuando el
`xml_sha256` no cambiaba, así que el refresco nunca reescribía la fila aunque
el parser nuevo sí obtuviera el receptor.

**Corrección:** en esa rama se actualizan `receiver_ruc`/`receiver_name` cuando
el XML trae un receptor distinto del persistido, sin reescribir ítems,
impuestos ni retenciones. Si nada cambia, sigue siendo `skipped`. Prueba nueva
en `tests/Feature/Sri/ImportSriRunTest.php`.

**Verificación en local (run emitido del RUC `1793212211001`):**

```
Antes:   64 retenciones emitidas con receiver_ruc = null
Comando: php artisan sri:retry-issued-import 16 --refresh
Run 19:  found=64 updated=64 failed=0
Después: 0 retenciones sin receptor
```

Caso reportado: retención `001-001-000001186` → receptor
`1793213819001` (THE PROLOGISTICS SAS); sustento `001-001-000000558` →
receptor `1793212211001` (NEWHOMEDESIGN S.A.S.).

**Progreso del plan:** F2-08 y F2-16 quedan con la reimportación completa;
F4-05 queda cerrada con el sustento resuelto para retenciones emitidas. Suite
completa en verde (777 tests), PHPStan y Pint limpios.

## Revisión 2026-12-08 — documentación contable del Formulario 104

- **Especificación v3:** `docs/fiscal/form-104/especificacion-tecnica-104-v3.md` es la referencia vigente para fórmulas y criterio contable. Cierra el 615 (`MAX(0, 602+605−608)`), el signo de 608/610-614 y la inclusión del 560 en el 564.
- **Manual v2:** `manual-contable-104-referencia-v2.md` se conserva por el eje de versiones (`V2025_02`, `V2024_04`, `V2016`), el ruteo XML y los campos editables. La v1 queda como histórica.
- **Errata:** `errata-contador-104.md` (+ PDF) marca 615 y signos como resueltos; dejan parciales el 499, la regla 560 (proporcional vs. derecho pleno) y las vigencias 14/13/8. Añade dos regresiones de la v3: ruteo del 0 % en 1.2 y omisión de 406/416.
- **Matriz de reglas:** `matriz-reglas-104.md` incorpora las fórmulas v3 del 615, 620, 564, 902 y 999, corrige 607/608, añade la tabla de vigencias de tarifas y la nota de conflicto 406/416. Sigue pendiente el 499, el 617 y los totales 409/419/509/519/529.
- **Estado:** la numeración y la liquidación 600 están casi cerradas; el motor aún no se implementa. F5-09 sigue pendiente de la firma contable y de los puntos marcados. Sin cambios de código ni de cifras fiscales.

## Revisión 2026-12-08 — especificación v4 y reglas del motor

- **Documentación consolidada:** `docs/fiscal/form-104/especificacion-tecnica-104-v4.md` reemplaza a la v3 como referencia vigente. Corrige el bloque 480–499 (483/485 estaban intercambiados), cierra el 13 % al 2024-03-31, modela el 8 % como ventana por decreto, restaura 406/416 y agrega el contrato JSON con los rulesets `FORM_104_*`.
- **Errata y matriz:** los cinco puntos abiertos quedan resueltos o reducidos a firma (`full_credit_560`, diferimiento, total 409/419, calendario del 8 % y fórmula del 617). El PDF de la errata se regeneró.
- **Código:** el borrador del 104 deja de agrupar el 5 % con la tarifa general y resuelve el ruleset por período; 425/435/445 y 540/550/560 se calculan con sus propias reglas y 429/409/419 se derivan de ellas. Las operaciones no objeto (6) y exentas (7) se separan de la base gravada hacia 431/531/541, y el 8 % tributa como tarifa diferente de cero. La liquidación 480–499 se estima sin diferimiento (`483 = 0`, `484 = 429`, `485 = 0`, `499 = 429`) y queda marcada para firma; los casilleros sin fuente siguen marcados, no en cero.
- **Pendiente de firma:** `docs/fiscal-signoff.md` continúa sin firmas; el 560 se prorratea por defecto hasta que el contador confirme el derecho pleno.

## Revisión 2026-12-10 — ajustes por notas de crédito y débito (F5-09d)

- **Persistencia:** nueva tabla `fiscal_document_relations` (`tenant_id`,
  `source_fiscal_document_id`, `related_access_key`, `relation_type`, `reason`)
  con unique `(source_fiscal_document_id, related_access_key)`. El lector del
  paquete ya entregaba `clavesRelacionadas` (`numDocModificado`);
  `PersistSriFiscalDocument` la descartaba y ahora la guarda y la reescribe al
  reimportar un XML distinto. Una nota sin relación no genera fila.
- **Borrador del 104:** `BuildForm104Draft` separa las NC/ND del período entre
  relacionadas (descuentan del valor neto del documento modificado) y sin
  relación (no se imputan; quedan para 543/544). Casilleros con cifra:
  `411/412/423/435/441` (ventas) y `526/532/542/550` (compras), siempre como
  valor provisional `requires_signoff` con desglose por código de porcentaje.
  Sin notas relacionadas vuelven a `unavailable`; nunca se presentan como cero.
- **Alcance no cubierto:** `424/443/453/527/543/554` siguen pendientes: exigen
  la clasificación de naturaleza IVA (09c) y la regla de compensación del
  contador. `415/418` dependen de la naturaleza de la venta 0 %.
- **Reimportación:** las notas ya importadas necesitan
  `sri:retry-issued-import --refresh` para tener relación.
- **Validación:** `make check` verde sobre `main` actualizado (816 tests / 3067 assertions, Pint y PHPStan 8 limpios), `npm run lint` y `npm run typecheck` en verde. Tests nuevos: `FiscalDocumentRelationTest` (6) y `Form104AdjustmentsTest` (4).

## Revisión 2026-12-09 — pagos del comprobante y confirmación manual del 104

- **480/481 desde el XML:** el parser lee `<pagos>` (forma, total, plazo y unidad de tiempo) y lo persiste en `fiscal_document_payments`; los meses se convierten a 30 días. `period_aggregates.payment_type` (`cash`, `credit`, `mixed`, `unspecified`) separa la base gravada de ventas por forma de pago. Una factura sin `<pagos>` no se asume de contado y un pago mixto no se reparte: ambos quedan como dato por revisar.
- **Casilleros confirmados:** `form104_line_overrides` guarda el valor confirmado por el contador con motivo obligatorio, autor y borrado lógico. `PUT`/`DELETE /v1/companies/{company}/form-104/overrides/{lineCode}` aplican o retiran el override sobre el borrador; solo con el período abierto y solo para `owner`/`accountant`. El valor confirmado deja de pedir firma y `PersistForm104Declaration` lo registra como `manual_override`, incluido el cero confirmado.
- **UI:** botón de confirmación por casillero y diálogo de cifra + motivo; el estado «Confirmado» reemplaza al cálculo. El formulario no ofrece edición cuando el período está cerrado.
- **OpenAPI y modelo de datos:** `docs/openapi.json` regenerado; `docs/03-data-model.md` documenta las dos tablas nuevas y la dimensión de pago.
- **Validación:** `make check` verde (806 tests) y typecheck/ESLint/Vitest del 104 en verde. Persisten sin firma el diferimiento 480–499, el criterio de `full_credit_560`, el calendario del 8 %, la fórmula 409/419 y el 617.

## Revisión 2026-12-09 — Directiva del contador y Validación contable

- **Tarifa general de IVA:** el 15 % (código 4) queda en una sola franja abierta desde 2024-04-01, confirmada para 2026 por la Circular NAC-DGECCGC25-00006. El código 10 (13 %) cierra el 2024-03-31 y cualquier fila posterior se conserva como nota de control técnica que se marca para revisión. `ValidateFiscalCatalogs` ya no exige ventanas fijas 2025/2026.
- **Retención de IVA:** la tabla `iva-2020-09` se reingresa por naturaleza del pago (10 %, 20 %, 30 %, 50 %, 70 % y 100 % → 721-731) con la Resolución NAC-DGERCGC20-00000061 como fuente; el validador agrupa las retenciones por tabla para no reportar solapamientos entre publicaciones.
- **Agregados del 104:** la tarifa se resuelve con el catálogo vigente en la fecha de emisión de cada comprobante y el catálogo manda sobre la tarifa del XML; una tarifa discordante o un código fuera de ventana se marca como código desconocido.
- **Borrador del 104:** el campo 420 se expone como dato manual (118 líneas con 117 casilleros del catálogo); el 563 deja de ser `unavailable` y se muestra pendiente con su fórmula, sin estimarse hasta clasificar la naturaleza IVA. La fórmula queda `(411 + 412 + 415 + 416 + 417 + 418 + 420) / 419`.
- **Categorías:** los activos fijos dejan de marcarse como gasto deducible inmediato (propiedades, planta y equipo; deducción por depreciación).
- **Validación contable:** toda decisión exige observaciones con fuente y conciliación (422 sin comentario); una etapa inexistente responde 404 antes de validar el cuerpo. Las nueve etapas suben de versión y la guía de la UI explica lo resuelto y lo que queda por declaración.
- **Validación:** Pint, PHPStan, Pest, `npm run lint`, `npm run typecheck` y Vitest de la página de validación contable en verde.

### Corrección 2026-12-11 — un run emitido registraba XML de recibidos y cerraba en `0/226` (F2-16)
**Síntoma:** el run `01M9GS3N415CE32YK4ZRAJ2X5M` (emitidos, RUC `1793212211001`,
período `2026-11`) aparecía en el monitor como `0/226` y terminaba `completed`
sin importar ningún comprobante, aunque el robot sí había publicado los
reportes `facturas-emitidas-2026-11-{autorizados,no-autorizados,por-procesar}.txt`,
sus índices de claves y los RIDEs, y `ejecucion.run_id` del manifiesto coincidía
con el run.
**Causa:** el manifiesto del período mezcla ambos flujos (`descargas` para
recibidos y `emitidas.descargas` para emitidos). Tres piezas trataban el flujo
emitido como si fuera recibido:
1. `S3SriXmlRecovery::discover()` registraba en el run los XML de
   `*-recibidas-*-xml/` presentes en el mismo período.
2. `ParseSriRun::xmlBatches()` contaba esos XML de recibidos como respaldo y
   fijaba `totals.found = 226`.
3. `ReconcileSriRun` no registraba los archivos de `emitidas.descargas`, de modo
   que el parseo no encontraba TXT ni índices emitidos y el cierre daba
   `completed` con todo en cero.

**Corrección:** un run emitido solo reconcilia `emitidas.descargas`; la
recuperación de XML se limita a recibidos (o a `*-emitidas-*-xml/` si el robot
llegara a publicar esa carpeta) y el respaldo por XML ignora
`*-recibidas-*-xml/`. `FinalizeSriRun` y `SriRunMetrics` agregan por flujo para
que `found` no incluya documentos que el run no procesa. El flujo de recibidos
mantiene su comportamiento.
**Verificación en local (bucket real, período `2026-11`):**
```
Antes:  files de emitidos = 0,   totals.found = 226 (XML de recibidos)
Después: files de emitidos = 622, totals.found acorde a los índices emitidos
```
Pruebas nuevas: `ImportSriIssuedRunTest` («importa las claves emitidas aunque el
manifiesto también traiga recibidos») y tres casos en
`SriManifestExecutionTest` (no confundir bloques de flujo, cierre `no_documents`
solo con el bloque emitido vacío y no cerrar vacío con comprobantes emitidos).
**Progreso del plan:** F2-16 corrige la ingesta de emitidos; el flujo de
recibidos queda intacto.

---

## Revisión 2026-12-10 — salud de la suite de pruebas y CI de Dependabot

- **Errores reales corregidos:** `DiffRetentionTables` comparaba `rate` como cadena contra el cast `decimal:6` (`'10'` vs `'10.000000'`) y marcaba como cambio toda tarifa sin decimales; ahora compara numéricamente. Se regeneró `docs/openapi.json` para documentar `Form102` y `RetentionRateTable`. `FiscalCommandsTest` publicaba el período sin el XML, así que el run se quedaba en `downloading` y no en `parsing`; y el test de `sri:import-manual` mockeaba una clase `final` (Mockery no puede): se reemplazó por un `SriXmlRecovery` que falla.
- **Cobertura en paralelo:** `phpunit.xml` habilita `COVERAGE=true`, `cacheDirectory` y `executionOrder=random`, de modo que `pest --parallel --coverage` recolecta cobertura por subproceso. Resultado: **82,7 % → 91,9 %** con **995 pruebas** y **~40 s** en paralelo con cobertura (`--min=90` en verde; antes ~2:03 en serie).
- **Pruebas nuevas:** modelos hijos de FiscalDocuments, `LlmCall`/`Classification`/`ExpenseCategory`, credenciales y su ciclo de estado, `AwaitSriRobotResultJob`, `InvitationNotification`, y enums/Data de dominio (retention, import, revisión, match, RUC, ciclo de declaración).
- **CI/Dependabot:** en PRs de Dependabot se salta la cobertura y el build de producción, manteniendo Pint, PHPStan, Pest, Vitest, auditorías y gitleaks. Los nombres de los jobs no cambian (son required checks). Se corrigió `npm run test:unit -- run` (el flag `--run` no existe y `vitest` sin args cuelga en watch).
- **ESLint:** se excluye `.github/modernize/**` (herramientas del IDE, no del producto).
- **Aislamiento entre pruebas:** `MoreObjectsTest` no usaba `RefreshDatabase` y dejaba filas commiteadas (tenants, empresas, tablas de retenciones); en orden aleatorio contaminaba los tests siguientes y producía entre 19 y 31 fallos según la semilla. `tests/Pest.php` aplica `RefreshDatabase` a todo `tests/Feature` como red de seguridad y la suite queda en 995 pruebas verdes con 91,9 % de cobertura.

## Revisión 2026-12-12 — estructura oficial completa del 104 (F5-09a)

- **Estructura:** `Form104OfficialForm` incorpora los 23 casilleros que faltaban de la especificación v4: `203` (tarifa reducida), `410/430` (tarifa variable), `424` (ajuste a favor), `434/442/443/453` (reembolsos y NC por compensar), `486/487` (diferimiento), `527/530/533/534/565` (adquisiciones a tarifa variable/5 %), `622-625` (IVA no compensado), `700-702` (ISD exportadores) y `802` (compensación de retenciones).
- **Borrador:** `BuildForm104Draft` les asigna regla `unavailable` con nota y `value_cents = null`; no se presentan como cero. El endpoint pasa de 118 a 141 líneas.
- **Pruebas:** `Form104DraftApiTest` valida orden (`203` primero, `999` último), presencia de los nuevos casilleros, disponibilidad nula y ruleset por período. 17 pruebas en verde.
- **Pendiente:** firma del contador sobre casilleros y mapeo campo → cálculo (acta 2026-12-09, condición de F5-09a). F5-09c desbloqueará el cálculo de los casilleros de naturaleza IVA.

## Revisión 2026-12-13 — asistente del 104: período, cuestionario, formulario y guardado

- **Periodicidad (F5-09g):** `fiscal_periods`, `tax_declarations` y `form104_line_overrides` incorporan `period_kind` (`monthly`, `semestral`, `annual`) y las claves únicas lo incluyen. `month` sigue siendo el mes de inicio; el rango de fechas se deriva del tipo. Los registros existentes heredan `monthly`, sin cambiar de período ni de cifras. `ComputePeriodAggregates` agrega el rango completo del semestre o año de una sola pasada (no suma meses) y rechaza un mes fuera de 1-12.
- **Cuestionario (F5-09b):** nueva tabla `iva_declaration_profiles` (empresa + período + tipo) con `answers`, `source`, `confirmed_by/at`; `IvaQuestion` define las 10 preguntas del portal, cinco derivadas de los agregados y cinco de criterio, con materiales de construcción como obligatoria. Comercio exterior/activos fijos, turismo (tarifa 8 %) y retenciones (comprobantes de retención emitidos) se **preseleccionan** desde los comprobantes, pero el usuario puede cambiarlas y su respuesta prevalece. `ResolveIvaDeclarationProfile`/`SaveIvaDeclarationProfile` y los endpoints `GET/PUT .../form-104/profile` resuelven y confirman el perfil; una declaración aprobada bloquea el cambio de perfil (`409 profile-locked`). La UI usa `USwitch` para las preguntas editables y muestra la insignia «Sugerida» cuando aplica.
- **Formulario:** `Form104OfficialForm` se reorganiza en los siete acordeones del portal (`tarifa_variable`, `ventas` con liquidación y conteos, `compras` con factor y conteos, `resumen`, `devolucion_isd`, `retenciones`, `pago`) con bloques, columnas, fila, `span` y visibilidad por perfil. Se añaden `444`, `454` y los conteos `111/113/115/117/119`, marcados `unavailable` hasta tener fuente. El borrador pasa de 141 a 148 líneas; `sections()` se conserva para no romper el contrato anterior.
- **Guardado definitivo (F5-09g):** `POST .../form-104/finalize` encadena `draft → in_review → approved` en una operación atómica, conservando los tres eventos del historial y bloqueando el contenido.
- **UI:** `/declarations/104` abre la tabla de declaraciones previas del contribuyente, con filtros por texto, año, periodicidad y estado, paginación y acciones «Ver» (foto guardada) y «Editar» (solo si el estado es `draft`). `/declarations/104/nueva` es el asistente con `UStepper` de Nuxt UI responsivo (horizontal en escritorio, vertical en móvil) en cuatro pasos (Período → Preguntas → Formulario → Resumen y guardado); el avance y los saltos del stepper quedan bloqueados hasta completar cada etapa; si el período no existe o no tiene agregados, el paso 1 muestra «Recalcular agregados» y consolida los comprobantes del rango antes de habilitar «Continuar». `/declarations/104/declaracion/{id}` consulta una declaración cerrada o edita un borrador. La vista plana con todos los casilleros se conserva en `/declarations/104/datos`, enlazada como «Formulario calculado». Las acciones del 104 (lista, asistente y formulario calculado) viven en una barra fija bajo el encabezado, con ajuste en varias filas en móvil, para que el título no se corte. En el cuestionario, los badges «calculada/Sugerida» y los switches se alinean en una columna a la derecha en todos los anchos. El store envía `period_kind` en todas las peticiones y expone `saveProfile`, `finalizeDeclaration`, `fetchDeclarations`, `fetchDeclarationById`, `hydrateDeclaration` y las opciones de período por periodicidad.
- **Pruebas:** `Form104WizardApiTest` (9) cubre preguntas derivadas, sugerencias editables, guardado del perfil y visibilidad, respuesta obligatoria, rango semestral, finalize con bloqueo del perfil, convivencia de declaraciones mensual/semestral, lista filtrada con totales del 902 y foto guardada sin cruce de empresas; `form104.spec.ts`, `Form104DeclarationsPage.spec.ts` y `Form104WizardPage.spec.ts` cubren el store, la tabla con filtros, el mes de inicio del semestre y el recorrido/stepper del asistente con switches. `Form104DraftApiTest` sube a 148 líneas.
- **Pendiente:** firma del contador sobre el mapeo perfil → bloques y la discrepancia `531/541` vs `532/542`; fecha máxima de presentación, intereses/multa, estados del portal y formas de pago quedan en F5-09g.
## Revisión 2026-12-15 — edición de casilleros del 104, modo oscuro, sesión y período
- **Edición de casilleros:** todos los casilleros del 104 son editables con el período abierto salvo los totales en naranja (`409/419/429`, `499`, `509/519/529`, `699`, `801`, `902`), que el SRI calcula. `Form104OfficialForm::isEditableField()` protege la whitelist y el grid edita en línea con validación numérica (dos decimales para importes; enteros/factor para contadores y tarifas), devolviendo el valor en centavos al modal de motivo; el asistente también permite editar y confirmar. Los overrides aceptan casilleros grises; los totales naranja responden `404`.
- **Filas grises y sustitutivas:** las filas grises son casilleros no obligatorios que se muestran según el perfil (`MUTED_VISIBILITY` + `rowVisible`) y el layout del borrador filtra las condicionales que el perfil no habilita. Nueva pregunta 11 `substitute_declaration`; los casilleros `890/897/898/899/903/904/907/999` solo se muestran cuando la declaración es sustitutiva.
- **Modo oscuro:** la grilla conserva azul (barras/encabezados), naranja (totales), gris (filas no obligatorias) y celeste (códigos) en tema oscuro con texto legible.
- **Sesión por inactividad:** `lib/api` captura `401` y el router redirige a login con `redirect` a la ruta actual; Login y el desafío 2FA vuelven al módulo tras autenticar. Cada navegación revalida con `fetchMe`; los stores no muestran el error de sesión.
- **Formulario calculado:** `setPeriod` normaliza el mes a una opción válida de la periodicidad (evita el `12` crudo al volver atrás); `DashboardPeriodPicker` bloquea «Mes siguiente» al llegar al mes actual; la vista de datos sincroniza el período en la URL.
- **Pruebas:** `Form104DraftApiTest`, `Form104WizardApiTest`, `Form104OverrideApiTest`, `Form104OfficialGrid.spec.ts`, `DashboardPeriodPicker.spec.ts`, `Form104WizardPage.spec.ts`, `Form104Page.spec.ts`, `router/index.spec.ts`, `lib/api.spec.ts`. `make check` verde.

## Revisión 2026-12-15 — arrastre de saldos y validaciones del SRI (F5-09f)
- **Arrastre (`Form104CarryForward`):** `483 ← 485`, `605 ← 615`, `606 ← 617`, `607 ← 618` y `608 ← 619` se copian de la última declaración 104 **cerrada** (`approved`/`filed`) del período anterior del mismo contribuyente y periodicidad. Los borradores, declaraciones en revisión y versiones reemplazadas no son fuente. Los cinco casilleros salen con `readonly: true` en el borrador y `Form104OfficialGrid` no ofrece confirmarlos; el 483 entra en el total liquidable (`499 = 483 + 484`).
- **Sin fuente no hay cero:** si no existe declaración cerrada anterior o el casillero de origen está sin confirmar, el casillero queda `unavailable` y `carry_forward.status = pending`; el contador puede confirmarlo por override. El borrador expone `carry_forward` (`status`, `declaration_id`, `period_label`, `fields`).
- **Validaciones del SRI:** el borrador publica `validation_findings` (`code`, `field`, `message`, `severity`) y adjunta `validation_errors` al casillero afectado: `605 ≤ 615`, `606 ≤ 617`, `608 ≤ 619`, `802 ≤ 731` y `≤ 522`, `700 > 0 ⇒ 702 > 0`, `601`/`602` mutuamente excluyentes y `890 > 0 ⇒ 104` (contra la pregunta 11 del perfil). Solo se comparan casilleros con cifra conocida.
- **Bloqueo:** `TransitionDeclaration` rechaza aprobar una declaración con hallazgos `error` persistidos (422 `declaration-lifecycle-violation`, `DeclarationLifecycleViolation::validationFindings`).
- **Pruebas:** `Form104CarryForwardApiTest` (11 tests: arrastre completo, sin fuente, borradores/in_review/superseded, filed, casillero origin pendiente, semestral, aislamiento por empresa y por tenant, limites, mutuamente excluyentes, 890 sin sustitutiva y bloqueo de aprobación) y test de `readonly` en `Form104OfficialGrid.spec.ts`. `Form104DraftApiTest` ajustado: 483 sin fuente cuando no hay declaración previa. `make check` verde.
- **Pendiente:** firma del contador sobre las validaciones y el criterio de arrastre (`docs/fiscal-signoff.md`); 563/564 siguen sin estimarse.
## Revisión 2026-12-15 — cálculo automático del 104 desde comprobantes y menú «Declaraciones»
- **Totales netos automáticos (F5-09d):** `BuildForm104Draft` calcula `419 = total neto de ventas` y `429 = IVA neto` a partir de `relatedAdjustmentBase` (notas de crédito/débito relacionadas por tarifa), y los casilleros netos `411/423/435/441/526/532/542/550` usan `bruto − notas relacionadas` de su propia tarifa. Si el período no tiene notas relacionadas, el neto coincide con el bruto del período (con nota). El bruto (`409/431/531/532`) nunca resta la nota. `412/413/414/415/416/417/418/422/424/443/453/527/543/554/563/564` siguen dependiendo de clasificación de naturaleza IVA, activo fijo, exportaciones o cierre del período; `700/701/702` siguen sin fuente (no se asume exportador).
- **Menú «Declaraciones»:** `resources/js/lib/navigation.ts` agrupa los formularios 104, 103 y 102/101 en un solo ítem «Declaraciones» con subentradas; la paleta de comandos (⌘K) conserva las tres entradas. Test nuevo `navigation.spec.ts`.
- **Validación con NEWHOMEDESIGN (RUC 1793212211001):** se generó el borrador del período 2026-11 y del semestral 2026-07/12 desde sus comprobantes recibidos (facturas 01, notas de crédito 04 y retenciones 07) y se verificó que los casilleros con fuente (`401/409/411/419/421/429/431/441/500/529/531/532/541/542/609/721-731/799`) se pueblan con cifras calculadas y el resto queda `unavailable`, sin ceros tácitos.
- **Pruebas:** `Form104AdjustmentsTest` (5, incluido 419/429 netos), `Form104DraftApiTest` (18), `navigation.spec.ts`; suite completa de backend en verde.
- **Pendiente:** firma del contador sobre el criterio de neto por tarifa y los casilleros sin fuente; `563`/`564` siguen sin estimarse y la naturaleza IVA por ítem (F5-09c) sigue pendiente de captura.
- **Cuestionario del paso 2 (2026-12-15):** orden y numeración oficiales del portal (1, 1.1 … 1.8), subpreguntas 1.4.1/1.4.2 visibles solo si 1.4 = Sí; 1/1.4/1.4.1/1.4.2/1.5 derivadas bloqueadas; 1.1/1.2/1.3/1.6 autodeterminadas editables (con `credit_notes` y activos fijos detectados desde agregados y clasificaciones); 1.7/1.8 nacen en «No» y son editables. Paso 3 del asistente con botón «Recalcular agregados».
- **Correcciones de autocalculo y cuestionario (2026-12-15):** retención de IVA mapeada por tasa a 721-731 (códigos ATS 1/2/3 → 725/729/731), 609/799 con retenciones recibidas/practicadas; conteos 111/113/115/117/119 desde comprobantes; compras al 0 % en 507/517; árbol del cuestionario sin duplicados (1 → 1.1-1.8, 1.4 → 1.4.1/1.4.2) y `has_sales`/`has_purchases` sin contar retenciones.

## Corrección 2026-12-15 — sincronización SRI: progreso incremental y reutilización

- **Progreso incremental:** `RefreshSriRunProgress` recalcula `totals` desde `sri_sync_run_files` al terminar cada lote (con bloqueo de la fila del run) y `AggregateSriRunFiles` comparte la agregación con `FinalizeSriRun`. La UI recibe `SriSyncProgressUpdated` durante la importación.
- **Reutilización de XML recibido:** S3 del robot primero; el SRI queda como respaldo solo si el XML falta o está corrupto, dentro de la ventana y con el fallback activo.
- **Reutilización de XML emitido:** un `FiscalDocument` autorizado con `xml_sha256`/`xml_size` válidos (y retenciones si es tipo `07`) se reutiliza sin consultar el SRI; los corruptos se reparan.
- **RIDEs:** reconciliación con un solo listado del prefijo por estado en lugar de `exists()` por PDF.
- **Pruebas:** suite `tests/Feature/Sri` en verde (260 pruebas); Pint y PHPStan 8 en verde.

## Revisión 2026-12-17 — naturaleza IVA por ítem (F5-09c)

- **Esquema:** `fiscal_document_items` incorpora `iva_nature`, `iva_nature_status` (`pending`/`confirmed`), `iva_nature_note`, `iva_nature_reviewed_by` y `iva_nature_reviewed_at`; `period_aggregates.iva_nature` entra en la clave única `period_aggregates_unique_bucket`. Las cabeceras usan `iva_nature = ''` y no se mezclan con los buckets por naturaleza.
- **Catálogos:** `SalesIvaNature` (12 valores) y `PurchaseIvaNature` (13 valores) resueltos con `IvaNatureCatalog` según la dirección comercial del comprobante (`03` compras; `07` según emisión; `01/04/05/06` según emisión/recepción). La clasificación es siempre explícita de una persona; nunca se infiere del código de porcentaje ni de la tarifa.
- **Captura y revisión:** `PATCH /api/v1/fiscal_documents/{public_id}/items/{line_number}/iva-nature` y `POST /api/v1/fiscal_documents/{public_id}/items/iva-nature/bulk` (parcial, máximo 100 líneas) exigen `fiscal_documents.review`, validan la naturaleza contra la dirección, bloquean períodos cerrados (`409 period-locked`), registran auditoría `fiscal_document_item.iva_nature_confirmed` y recalculan los agregados de los períodos que cubren la fecha. `FiscalDocumentItemResource` expone `iva_nature` (`value`, `status`, `note`, `reviewed_by`, `reviewed_at`).
- **Agregados:** `ComputePeriodAggregates` genera buckets `nature` por dirección y naturaleza desde `fiscal_document_items.taxes` (`tax_code = 2`), usando la base de línea con tarifa 0 si no trae impuesto; las filas de cabecera no se alteran.
- **Borrador 104:** `BuildForm104Draft` alimenta `402/403/404/405/406/407/408/431/500/501/502/503/504/505/506/507/508/520/521/522/531/532` desde los buckets confirmados y expone `iva_nature` (`items_total`, `confirmed`, `pending`, `complete`, `pending_base_cents`, buckets por dirección y conciliación contra cabecera). Con clasificación parcial marca `incomplete = true` y los casilleros sin bucket quedan `unavailable`; sin datos de naturaleza el contrato previo se conserva.
- **Reimportación:** `PersistSriFiscalDocument` conserva la naturaleza confirmada al reimportar un XML distinto usando la identidad de línea (`line_number|main_code|normalized_description`) y la restaura tras recrear los ítems.
- **UI:** `FiscalDocumentItemsClassification.vue` muestra estado y resumen de naturaleza, selector por dirección, nota opcional y confirmación individual/en lote (solo con permiso de revisión); `Form104Page.vue` avisa de pendientes o descuadres de conciliación.
- **Pruebas:** `FiscalDocumentItemIvaNatureApiTest`, `Form104IvaNatureTest`, `PersistSriFiscalDocumentTest`, `FiscalDocumentItemsClassification.spec.ts`; `OpenApiContractTest` con `docs/openapi.json` regenerado.
- **Pendiente:** netos por naturaleza con notas de crédito/débito relacionadas (`413-418`, `443`, `453`, `510-516`, `527`, `543`, `554`) y casilleros de activos/exportación que dependen de otras capturas.

## Revisión 2026-12-18 — reglas explícitas de naturaleza IVA y bandeja (F5-09c)

- **Esquema:** `iva_nature_rules` (`tenant_id`, `direction`, `match_type`, `pattern`, `iva_nature`, `is_active`, `created_by`) con identidad única `(tenant_id, direction, match_type, pattern)`; `fiscal_document_items` gana `iva_nature_source` (`manual`/`rule`) e `iva_nature_rule_id` (FK `nullOnDelete`).
- **Reglas del contador:** `GET/POST /api/v1/iva-nature-rules`, `POST /api/v1/iva-nature-rules/{id}/apply` y `DELETE /api/v1/iva-nature-rules/{id}`. Consultar exige `fiscal_documents.view`; crear, actualizar, aplicar y eliminar exigen `rules.manage`. `main_code` normaliza a mayúsculas y `description` a texto ASCII en mayúsculas con espacios colapsados. Precedencia: código principal sobre descripción; solo líneas pendientes en períodos editables; nunca pisa capturas confirmadas. Se auditan `iva_nature_rule.created/updated/deleted` y `fiscal_document.iva_nature_rule_applied`.
- **Confirmación y reversión:** `PATCH .../items/{line_number}/iva-nature` acepta `create_rule` (con `rules.manage`) para guardar/actualizar la regla desde la línea y aplicarla a pendientes abiertas; la línea queda `source = manual`. `DELETE .../items/{line_number}/iva-nature` revierte una línea confirmada a pendiente con auditoría `fiscal_document_item.iva_nature_reverted` y bloqueo de período cerrado. `PersistSriFiscalDocument` conserva origen y regla al reimportar.
- **Bandeja:** `FiscalDocumentResource` expone `iva_nature` (`status`: `pending/partial/complete/not_applicable`, `items_total`, `confirmed`, `pending`) y el listado filtra `iva_nature=pending|complete`. `FiscalDocumentTable.vue` muestra badge por fila y contador de comprobantes por clasificar; `FiscalDocumentInboxPage.vue` agrega el filtro y refresca el listado tras confirmar en el drawer. `FiscalDocumentItemsClassification.vue` muestra origen/regla, checkbox para crear regla y acción de reversión.
- **Gestión:** página `/iva-nature-rules` (`IvaNatureRulesPage.vue`) con formulario de creación/actualización, listado filtrable por dirección y acciones de aplicar/eliminar habilitadas solo con `rules.manage`.
- **Pruebas:** `IvaNatureRulesApiTest` (12), resumen/filtro/reversión en `FiscalDocumentItemIvaNatureApiTest`, `FiscalDocumentItemsClassification.spec.ts`, `FiscalDocumentTable.spec.ts` e `IvaNatureRulesPage.spec.ts`. Suite Vitest completa (40 archivos, 238 pruebas), typecheck, ESLint y OpenAPI regenerado.

## Revisión 2026-12-29 — exportaciones y validación contable (F5-08)

- **Esquema y modelo:** migración `exports` (estado `queued`/`processing`/`completed`/`failed`, artefacto, huella SHA-256, expiración y error legible) y columnas `tax_declarations.pdf_path`/`xlsx_path`; `Export` con `BelongsToTenant` y `TaxDeclaration::booted()` permite actualizar esas dos rutas sin romper la inmutabilidad del contenido aprobado.
- **Generación asíncrona:** `RequestDeclarationExport` reutiliza una exportación activa del mismo tipo (sin duplicar jobs), audita `export` y despacha `GenerateDeclarationExportJob` en la cola `reports` con `TenantAware`. El job guarda el PDF/XLSX en el disco privado `exports`, calcula tamaño y checksum, y marca `failed` con mensaje legible si falla.
- **Formatos:** `DeclarationExportName` produce nombres predecibles `104-{RUC}-{YYYY-MM}-v{n}.{ext}`; `DeclarationPdfRenderer` (Dompdf) renderiza 104/103/102 con branding del estudio (nombre, logo, color, responsable y firma) y advertencias de validación; `DeclarationExcelBuilder` (PhpSpreadsheet) genera `Resumen`, `Detalle` y `Comprobantes` con importes en centavos enteros. CSV ATS queda diferido por ser opcional MVP+.
- **API y permisos:** `POST /api/v1/companies/{company}/declarations/{declaration}/exports` (202), `GET .../exports/{export}` y `GET /api/v1/exports/{export}/download` (URL firmada con expiración, `REPORTS_SIGNED_URL_TTL_MINUTES`). `TaxDeclarationPolicy::export()` exige `owner`/`accountant`; `viewer`/`assistant` reciben 403; una URL expirada responde 403 y un artefacto expirado 410; exportaciones de otro tenant 404. `pdf_path`/`xlsx_path` se exponen en las respuestas de declaración 104/103/102.
- **UI:** `Form104DeclarationsPage.vue` y `Form104DeclarationTable.vue` añaden botones PDF/Excel por fila (visibles solo para `owner`/`accountant`), estado de generación, encuesta de estado en `useForm104Store().requestDeclarationExport` y descarga por la URL firmada; banner de error con cierre.
- **Pruebas:** `DeclarationExportNameTest` (6), `DeclarationExportApiTest` (incluye 103/102, PDF/Excel, cola `reports`, URL firmada y expiración 403/410, permisos, tipo no soportado, snapshot de texto del PDF y aislamiento cross-tenant con descarga ajena), `GoldenDeclarationExportTest` (12 escenarios contra PDF y Excel con invariantes y cifras), Vitest del store y de la página. Fixtures sintéticos en `tests/Fixtures/golden/{104,103,102}/` con `README.md` de procedencia.
- **Firma contable:** los 12 escenarios y `docs/fiscal-signoff.md` escenario 12 quedan **pendientes de revisión y firma del contador** (`review_status = pending-accountant-review`); no se declaran aprobados sin evidencia registrada.

### Ajuste 2026-12-29 — asistente 104: avance persistente tras refrescar

- **Formulario 104:** `Form104WizardPage.vue` guarda en `sessionStorage` (clave por empresa y declaración) el paso activo, el período seleccionado, las respuestas del cuestionario aún no confirmadas y el motivo de cambio. Al refrescar la página restaura el estado si el paso sigue siendo accesible y lo limpia al guardar borrador/definitiva o al cambiar de período. Los overrides del formulario ya se persisten por API. Pruebas en `Form104WizardPage.spec.ts`.
- **Migración local:** la migración `2026_12_29_000001_create_exports_and_add_export_paths_to_tax_declarations` debe aplicarse (`php artisan migrate`) para exponer `pdf_path`/`xlsx_path`; sin ella el listado de declaraciones devolvía 500 por `MissingAttributeException` con `Model::shouldBeStrict()`.
### Ajuste 2026-12-29 — declaración cerrada del 104 en modo lectura
- **Vista de lectura:** nueva página `Form104DeclarationViewPage.vue` en `/declarations/104/declaracion/{id}` que muestra la foto guardada de una declaración cerrada (`approved`, `filed`, `in_review`, `superseded`) con la misma réplica del formulario oficial del paso 3 (`Form104OfficialGrid`, `editable: false`), cabecera con contribuyente, RUC, período, formulario y estado, e historial. Ya no se muestra el asistente (`UStepper`) para estas declaraciones.
- **Navegación:** `Form104DeclarationsPage.vue` envía «Ver» sobre una declaración cerrada a `form-104-declaration-view`; «Ver» sobre un borrador abre el asistente en consulta (query `mode=view`) y «Editar» en edición (`form-104-declaration-edit`, ruta `/declarations/104/borrador/:declarationId`). Si el asistente recibe una declaración cerrada, redirige a la vista de lectura.
- **Exportación desde la vista de lectura:** botones «PDF» y «Excel» en la barra de la declaración cerrada (solo `owner`/`accountant`), con `requestDeclarationExport`, descarga por la URL firmada y banner de error cerrable.
- **Pruebas:** nueva `Form104DeclarationViewPage.spec.ts` (estado vacío, lectura sin stepper ni edición, exportación PDF/Excel, roles sin permiso, error de exportación y redirección de borrador); `Form104WizardPage.spec.ts` y `Form104DeclarationsPage.spec.ts` actualizados.
