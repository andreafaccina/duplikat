function responseError(response, data, fallback = 'Richiesta non riuscita.') {
    data = data && typeof data === 'object' ? data : {};
    if (data?.csrf_token) document.querySelector('meta[name="csrf-token"]').content = data.csrf_token;
    const error = new Error(response.status === 419 ? 'Sessione scaduta. Ricarica la pagina per accedere.' : Object.values(data.errors || {}).flat().join(' ') || data.message || fallback);
    error.status = response.status;
    error.code = data.code;
    return error;
}

export async function api(path, method = 'GET', body) {
    const response = await fetch(`/api/v1${path}`, {
        method, credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
        ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    });
    if (response.status === 204) return null;
    const data = await response.json();
    if (data.csrf_token) document.querySelector('meta[name="csrf-token"]').content = data.csrf_token;
    if (!response.ok) throw responseError(response, data);
    return data;
}

export async function download(path, fallbackFilename) {
    const response = await fetch(`/api/v1${path}`, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
    });
    const csv = /^text\/csv(?:;|$)/i.test(response.headers.get('Content-Type') || '');
    if (!response.ok || !csv) {
        const data = await response.json().catch(() => ({}));
        throw responseError(response, data, 'Il server non ha restituito un file CSV. Riprova a esportare il report.');
    }
    const candidate = /(?:^|;)\s*filename="?([^";]+)"?/i.exec(response.headers.get('Content-Disposition') || '')?.[1];
    const validName = value => /^duplikat-(paper|terminals|netting|ctrader)-\d{4}-\d{2}-\d{2}-\d{4}-\d{2}-\d{2}\.csv$/.test(value || '');
    return { blob: await response.blob(), filename: validName(candidate) ? candidate : validName(fallbackFilename) ? fallbackFilename : 'duplikat-report.csv' };
}
