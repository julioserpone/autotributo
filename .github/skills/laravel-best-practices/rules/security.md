# Seguridad

Reglas de seguridad para Laravel. Fuente de verdad: `docs/07-governance-and-best-practices.md` (§7) y `SECURITY.md`.

## Reglas

- Definir `$fillable` o `$guarded` en cada modelo.
- Autorizar cada acción vía policies o gates.
- No usar SQL crudo con entrada de usuario; usar Eloquent o el query builder.
- Escapar salida con `{{ }}`; usar `@csrf` en todos los formularios POST/PUT/DELETE.
- Aplicar `throttle` en rutas de autenticación y API.
- Validar tipo MIME, extensión y tamaño de subidas de archivo.
- Nunca commitear `.env`; usar `config()` para secretos; usar cast `encrypted` para campos sensibles en BD.
- No exponer stack traces ni mensajes internos en producción.
- Los secretos se rotan trimestralmente y tras cualquier salida de personal.
- `gitleaks` en CI y hooks locales.
