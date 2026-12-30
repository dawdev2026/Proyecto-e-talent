// Una respuesta 410 ocurre antes de ejecutar la operación. Reintentar solo esa respuesta,
// una vez, con enlaces recién emitidos para esta misma rendición.
(function () {
    'use strict';
    const form = document.querySelector('form[data-link-handle]');
    if (!form || !form.dataset.linkHandle || !window.fetch) return;
    const nativeFetch = window.fetch.bind(window);
    const allowed = new Set();
    const route = /\/(?:tests\/(session)|evaluaciones-encuestas\/(intentos|formularios))\/([^/]+)(?=\/|$)/;
    let pending = null;
    let links = null;
    function path(value) {
        if (!value) return null;
        const url = new URL(value,location.href);
        if (url.origin !== location.origin) return null;
        const match = url.pathname.match(route);
        return match ? {url, kind:match[1]||match[2], token:match[3]} : null;
    }
    for (const node of [form, ...form.querySelectorAll('button[formaction]')]) {
        for (const attr of node.attributes) {
            if (attr.name === 'action' || attr.name === 'formaction' || attr.name.endsWith('-url')) {
                const ref = path(attr.value);
                if (ref) allowed.add(ref.token);
            }
        }
    }
    const current = path(location.href);
    if (current) allowed.add(current.token);
    function replace(ref) {
        if (!links || !links[ref.kind]) return ref.url.href;
        const url = new URL(ref.url.href);
        url.pathname = url.pathname.replace('/'+ref.token,'/'+links[ref.kind]);
        return url.href;
    }
    async function renew() {
        if (!pending) {
            const body = new URLSearchParams({assessment:form.dataset.linkHandle,
                csrf_token:form.querySelector('[name=csrf_token]').value});
            pending = nativeFetch(form.dataset.linkRefresh,{method:'POST',credentials:'same-origin',
                headers:{Accept:'application/json'},body}).then(async response=>{
                if (!response.ok) throw new Error('assessment_expired');
                const result = await response.json();
                if (!result.ok || !result.links) throw new Error('assessment_expired');
                links = result.links;
                Object.values(links).forEach(token=>allowed.add(token));
                const target = path(form.action);
                if (target && allowed.has(target.token)) form.action = replace(target);
            }).finally(()=>{ pending=null; });
        }
        return pending;
    }
    window.fetch = async function (input, options) {
        if (typeof input !== 'string' || !options || String(options.method).toUpperCase() !== 'POST') {
            return nativeFetch(input,options);
        }
        const ref = path(input);
        if (!ref || !allowed.has(ref.token)) return nativeFetch(input,options);
        const response = await nativeFetch(replace(ref),options);
        if (response.status !== 410) return response;
        try { await renew(); } catch (_) { return response; }
        return nativeFetch(replace(ref),options);
    };
})();
