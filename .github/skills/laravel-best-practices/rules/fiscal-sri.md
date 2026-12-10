# Integración fiscal / SRI

Reglas para la integración con el SRI (Ecuador) y el robot de validación. Fuente de verdad: `docs/10-sri-integration.md`, `docs/fiscal-signoff.md`, `docs/07-governance-and-best-practices.md` (§Seguridad operativa).

## Credenciales y secretos

- Las credenciales SRI se cifran con AES-256-GCM usando `SRI_CREDENTIALS_KEY`.
- **Nunca** commitear `.env`, secretos, tokens, claves, XML real ni PII en código, fixtures, logs o capturas.
- Si se filtra un secreto, rotarlo (no solo borrar del historial); `gitleaks` en CI y hooks locales.

## Reglas fiscales

- No inventar reglas fiscales: tarifas, casilleros, códigos de retención y topes salen de catálogos y `docs/fiscal-signoff.md`.
- Si falta un dato fiscal, detenerse y preguntar al contador (los cambios fiscales requieren visto bueno del contador).
- Nunca llamar a APIs externas dentro de una transacción de base de datos.

## Jobs SRI / AWS Lambda

- Los jobs de sincronización SRI deben ser idempotentes.
- El robot SRI corre en AWS Lambda; registrar contexto (`run_id`, `fiscal_document_id`) y fallar con mensaje accionable.
- Siempre implementar `failed()` en jobs.
