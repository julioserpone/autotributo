<?php

declare(strict_types=1);

return [
    /*
     * Disco donde se guardan los PDF/Excel de declaraciones. En local es un
     * disco privado; en producción puede apuntar al disco S3 (`s3`).
     */
    'disk' => env('REPORTS_DISK', 'exports'),

    /*
     * Vigencia de la URL firmada de descarga (US-27). La URL caduca y obliga
     * a pedir una nueva al endpoint de estado de la exportación.
     */
    'signed_url_ttl_minutes' => (int) env('REPORTS_SIGNED_URL_TTL_MINUTES', 30),

    /*
     * Tiempo máximo que se conserva cada artefacto antes de regenerarlo.
     */
    'artifact_ttl_hours' => (int) env('REPORTS_ARTIFACT_TTL_HOURS', 168),
];
