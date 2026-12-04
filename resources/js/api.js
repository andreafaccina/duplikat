export async function api(path, method = 'GET', body) {
    const response = await fetch(`/api/v1${path}`, {
        method, credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
        ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    });
    if (response.status === 204) return null;
    const data = await response.json();
    if (data.csrf_token) document.querySelector('meta[name="csrf-token"]').content = data.csrf_token;
    if (!response.ok) {
        const error = new Error(response.status === 419 ? 'Sessione scaduta. Ricarica la pagina per accedere.' : Object.values(data.errors || {}).flat().join(' ') || data.message || 'Richiesta non riuscita.');
        error.status = response.status;
        error.code = data.code;
        throw error;
    }
    return data;
}
