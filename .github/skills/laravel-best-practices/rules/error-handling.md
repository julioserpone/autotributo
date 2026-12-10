# Manejo de errores

Reglas para excepciones y respuestas de error. Fuente de verdad: `docs/07-governance-and-best-practices.md` (§2.4).

## Reglas

- Implementar `report()`/`render()` en clases de excepción o en `bootstrap/app.php`, siguiendo el patrón existente del proyecto.
- Usar `ShouldntReport` para excepciones que nunca deben registrarse.
- Limitar excepciones de alto volumen para proteger los sumideros de logs.
- Usar `dontReportDuplicates()` en escenarios de múltiples capturas.
- Forzar renderizado JSON para rutas de API.
- Añadir contexto estructurado vía `context()` en las clases de excepción.
- Excepciones de dominio explícitas (p. ej. `FiscalDocumentTotalsMismatch`, `TenantMismatch`, `SyncAlreadyRunning`).
- Respuesta HTTP en `problem+json` (RFC 9457) con `type`, `title`, `status`, `detail`, `errors`.
- Nunca exponer stack traces ni mensajes internos en producción.
- Los jobs registran contexto (`run_id`, `fiscal_document_id`) y fallan con mensaje accionable.
