/**
 * Descarga un archivo desde una URL del mismo origen.
 *
 * La URL de exportación es una URL firmada con expiración que exige la sesión
 * activa; un enlace temporal dentro del documento conserva las cookies de la
 * SPA y deja que el navegador use el `Content-Disposition` del backend.
 */
export function downloadFromUrl(url: string, filename?: string | null): void {
    if (url.trim() === '') {
        return;
    }

    const link = document.createElement('a');
    link.href = url;
    link.rel = 'noopener';
    link.style.display = 'none';

    if (typeof filename === 'string' && filename.trim() !== '') {
        link.download = filename;
    }

    document.body.appendChild(link);
    link.click();
    link.remove();
}
