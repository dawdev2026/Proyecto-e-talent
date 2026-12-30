// Solo se activa si el receptor anuncia carga progresiva y entrega una clave de sesión.
(function () {
    'use strict';
    const config = document.getElementById('av-continuity');
    const owner = config?.dataset.partition || '';
    const isolated = /^[a-f0-9]{64}$/.test(owner);
    const maintenance = !!document.currentScript?.hasAttribute('data-av-maintain');
    const DB = isolated || maintenance ? 'etalent-av-v2' : 'etalent-av-v1';
    const space = isolated ? owner+'/' : '';
    const bound = prefix => IDBKeyRange.bound(prefix,prefix+'\uffff');
    const quota = '!bytes';
    const reviewKey = 'av-review/' + owner;
    let expired = false;
    try { expired = isolated && sessionStorage.getItem(reviewKey)==='1'; } catch (_) {}
    function markExpired() {
        expired=true;
        try { sessionStorage.setItem(reviewKey,'1'); } catch (_) {}
    }
    const MAX_BYTES = 48 * 1024 * 1024;
    const TTL = 5 * 60 * 1000; // Solo el modo antiguo, sin continuidad.
    const maximum = 86400 * 1000;
    const clock = () => Date.now();
    const limits = new Map();
    const expiryKey = '!expiry/';
    let needsReview = false;
    let refreshing = false;
    const slots = new Map();
    let connection;
    let loggedOut = false;

    function open() {
        if (!connection) connection = new Promise((resolve, reject) => {
            const request = indexedDB.open(DB, 1);
            request.onupgradeneeded = () => request.result.createObjectStore('pending', {keyPath: 'id'});
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                request.result.onversionchange = () => request.result.close();
                resolve(request.result);
            };
        });
        return connection;
    }

    // Una transacción para los registros propios y la reserva de bytes del perfil.
    async function transaction(action, group='') {
        if ((config || maintenance) && !isolated) throw new Error('missing_partition');
        const db = await open();
        const prefix = space + group;
        return new Promise((resolve,reject)=>{
            const tx = db.transaction('pending','readwrite');
            const store = tx.objectStore('pending');
            let value;
            tx.oncomplete = () => resolve(value);
            tx.onabort = () => reject(tx.error || new Error('queue_full'));
            tx.onerror = () => reject(tx.error);
            const ledger = isolated ? store.get(quota) : null;
            const request = store.getAll(isolated ? bound(prefix) : undefined);
            request.onsuccess = () => {
                try {
                    const rows = request.result;
                    let used = ledger?.result?.bytes ?? 0;
                    const own = new Map(rows.map(row=>[row.id,row]));
                    const before = used;
                    const scoped = {
                        delete(id) {
                            const row = own.get(id);
                            if (!row || !id.startsWith(prefix)) return;
                            if (isolated) used -= row.data.byteLength;
                            own.delete(id);
                            store.delete(id);
                            if (isolated) store.delete(expiryKey+id);
                        },
                        add(row) {
                            if (!row.id.startsWith(prefix)) throw new Error('invalid_scope');
                            if (isolated) used += row.data.byteLength;
                            store.add(row);
                            if (isolated) {
                                const limit = limits.get(row.id.split('/')[1]);
                                if (!limit || limit.until<=clock()) throw new Error('expired');
                                store.put({id:expiryKey+row.id,bytes:row.data.byteLength,until:limit.until});
                            }
                        }
                    };
                    value = action(rows,scoped,tx);
                    if (!Number.isSafeInteger(used) || used<0 || used>MAX_BYTES) throw new Error('queue_full');
                    if (before!==used) {
                        if (used===0) store.delete(quota);
                        else store.put({id:quota,bytes:used});
                    }
                } catch(e) { tx.abort(); }
            };
        });
    }

    // Mantenimiento interno. Solo accede al índice de caducidad opaco y al contador.
    // El navegador cerrado no permite garantizar borrado físico en el instante de vencimiento.
    async function sweep() {
        if (!maintenance || !window.indexedDB) return;
        const db=await open();
        return new Promise((resolve,reject)=>{
            const tx=db.transaction('pending','readwrite');
            const store=tx.objectStore('pending');
            const total=store.get(quota);
            const idx=store.getAll(bound(expiryKey));
            const marker=isolated ? store.get('!review/'+owner) : null;
            let affected=false;
            tx.oncomplete=()=>{ if(affected) {markExpired();render();} resolve(); };
            tx.onabort=()=>reject(new Error('maintenance_unavailable'));
            if(marker) marker.onsuccess=()=>{
                if(marker.result) {affected=true;store.delete('!review/'+owner);}
            };
            idx.onsuccess=()=>{
                let bytes=total.result?.bytes ?? 0;
                for(const meta of idx.result) {
                    if(!Number.isSafeInteger(meta.until) || meta.until>clock()) continue;
                    const id=meta.id.slice(expiryKey.length);
                    if(!/^[a-f0-9]{64}\/[a-f0-9]{64}\/(video|capture|finish)\/\d+$/.test(id)
                        || !Number.isSafeInteger(meta.bytes) || meta.bytes<=0) {tx.abort();return;}
                    const uid=id.slice(0,64);
                    if(uid===owner) affected=true;
                    else store.put({id:'!review/'+uid});
                    store.delete(id);store.delete(meta.id);bytes-=meta.bytes;
                }
                if(!Number.isSafeInteger(bytes) || bytes<0 || bytes>MAX_BYTES) {tx.abort();return;}
                if(bytes!==(total.result?.bytes ?? 0)) {
                    if(bytes) store.put({id:quota,bytes});else store.delete(quota);
                }
            };
        });
    }
    async function acceptProof(scope,proof,since) {
        if(!isolated || !/^[a-f0-9]{64}$/.test(scope) || !Number.isInteger(proof.keep)
            || proof.keep<0 || proof.keep>86400) return;
        const previous=limits.get(scope);
        const limit={until:since+proof.keep*1000, send:proof.send==null?Infinity:since+proof.send*1000,
            proof:proof.recovery || previous?.proof};
        limits.set(scope,limit);
        const db=await open();
        await new Promise((resolve,reject)=>{
            const tx=db.transaction('pending','readwrite'),store=tx.objectStore('pending');
            tx.oncomplete=resolve;tx.onabort=()=>reject(new Error('proof_unavailable'));
            const request=store.getAll(bound(expiryKey+space+scope+'/'));
            request.onsuccess=()=>{
                for (const meta of request.result) {
                    meta.until=limit.until;
                    store.put(meta);
                    if (proof.recovery && meta.id.includes('/finish/')) {
                        const row=store.get(meta.id.slice(expiryKey.length));
                        row.onsuccess=()=>{if(row.result)store.put({...row.result,recovery:proof.recovery});};
                    }
                }
            };
        });
    }
    async function refresh() {
        if (!isolated || !transfers.size || loggedOut || refreshing || priority || leaving) return;
        refreshing=true;
        try {
            const since=clock();
            const body=new URLSearchParams({csrf_token:config.dataset.csrf,operation:'media-proof'});
            const response=await fetch(config.dataset.url,{method:'POST',body,credentials:'same-origin',
                redirect:'error',cache:'no-store',signal:AbortSignal.timeout(8000)});
            const data=await response.json();
            if(!response.ok || !data.ok || data.partition!==owner || loggedOut) return;
            for(const [scope,proof] of Object.entries(data.proofs)) {
                if(transfers.has(scope)) await acceptProof(scope,proof,since);
            }
        } catch (_) { /* Sin respuesta válida se conserva el último plazo verificado. */ }
        finally {refreshing=false;}
    }
    async function pendingEnvelopes() {
        if (!isolated || !window.indexedDB) return [];
        await maintained;
        return transaction(rows=>rows.filter(row=>row.kind==='finish' && row.recovery)
            .map(row=>[row.id.split('/')[1],row.recovery]));
    }

    function announce(message, urgent) {
        let notice = document.getElementById('av-transfer-status');
        if (!notice) {
            notice = document.createElement('div');
            notice.id = 'av-transfer-status';
            notice.className = 'alert fixed-bottom m-2';
            notice.setAttribute('aria-atomic', 'true');
            document.body.appendChild(notice);
        }
        notice.setAttribute('role', urgent ? 'alert' : 'status');
        notice.setAttribute('aria-live', urgent ? 'assertive' : 'polite');
        notice.classList.toggle('alert-warning', !urgent);
        notice.classList.toggle('alert-danger', !!urgent);
        notice.textContent = message;
        notice.hidden = !message;
    }

    // Solo el perfil local autorizado proporciona este elemento.
    const warning = 'No salgas de la plataforma hasta que finalice el envío de todas las evidencias. Abandonarla voluntariamente antes de completar el envío se considerará una falta grave y se notificará a Administración.';
    const transfers = new Map();
    let priority = 0, going = false, recovering = false, unknown = false, wasBusy = false;
    let panel, summary, message, live, leaving = false;
    let announcedState = '', announceTimer;

    // La cifra queda disponible para consulta. Solo los cambios de fase se anuncian.
    function reportState(state, text) {
        if (state === announcedState) return;
        announcedState = state;
        clearTimeout(announceTimer);
        if (!state) { live.textContent = ''; return; }
        announceTimer = setTimeout(() => {
            if (!panel.hidden && live.textContent !== text) live.textContent = text;
        }, 250);
    }
    const activePage = () => !!document.querySelector('form[data-link-handle],form[data-evaluation-control-form]');
    const mode = () => priority || activePage() ? 'active' :
        document.querySelector('[data-assigned-activities-completed="1"]') ? 'last' : 'between';
    const busy = () => expired || recovering || unknown || transfers.size > 0;
    function updatePriority() {
        if (!busy()) return;
        render();
    }
    const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
    const priorityRequest = (url, options) => {
        if (!config) return fetch(url, options);
        priority++;
        return Promise.resolve().then(() => fetch(url, options)).finally(() => { priority--; });
    };

    const onPanel = document.querySelector('[data-my-tests-panel]');
    // La regla de recuperación está en la vista incluso durante la primera consulta.
    const windowList = document.querySelector('[data-av-windows]');
    const windows = new Map();
    let tick;
    function timeLeft(seconds) {
        const hh = Math.floor(seconds / 3600);
        const mm = Math.floor(seconds / 60) % 60;
        const ss = seconds % 60;
        return [hh,mm,ss].map(n=>String(n).padStart(2,'0')).join(':');
    }
    function renderWindows() {
        if (!windowList) return;
        clearTimeout(tick);
        const lines = [];
        let running = false;
        for (const [scope,slot] of windows) {
            const job = transfers.get(scope);
            if (!job && !slot.waiting) continue;
            const info = [slot.name];
            if (job) {
                const count = job.video + job.capture;
                if (count) info.push(count === 1 ? '1 envío pendiente' : count+' envíos pendientes');
                else info.push('Confirmando envío');
            }
            if (Number.isInteger(slot.max)) {
                const elapsed = Math.max(0, Math.ceil((performance.now()-slot.start)/1000));
                const left = n=>Math.max(0, n-elapsed);
                if (left(slot.max)===0) info.push('Plazo agotado. Revisión por Administración');
                else {
                    running = true;
                    if (slot.waiting) info.push('Requiere autorización de Administración');
                    else if (Number.isInteger(slot.extension)) {
                        info.push(left(slot.extension) ? 'Prórroga restante '+timeLeft(left(slot.extension)) : 'Prórroga vencida');
                    } else if (left(slot.auto)) info.push('Reingreso automático disponible durante '+timeLeft(left(slot.auto)));
                    else info.push('Sesión reanudada. Si vuelves a salir, necesitarás autorización');
                    info.push('Límite total restante '+timeLeft(left(slot.max)));
                }
            } else info.push('Sesión activa. El plazo de recuperación comienza si se interrumpe');
            lines.push(info.join(' · '));
        }
        windowList.hidden = lines.length === 0;
        while (windowList.childElementCount>lines.length) windowList.lastElementChild.remove();
        lines.forEach((line,index)=>{
            const li = windowList.children[index] || windowList.appendChild(document.createElement('li'));
            if (li.textContent!==line) li.textContent=line;
        });
        if (running && !document.hidden) tick=setTimeout(renderWindows,1000);
    }
    if (windowList) document.addEventListener('visibilitychange',renderWindows);
    let retryTimer, retries=0;
    function render() {
        if (!config) return;
        if (!panel) {
            panel = document.createElement('aside');
            panel.id = 'av-delivery';
            panel.setAttribute('aria-label','Envío de evidencias');
            summary = document.createElement('strong');
            live = document.createElement('span');
            live.setAttribute('role','status');
            live.setAttribute('aria-live','polite');
            live.setAttribute('aria-atomic','true');
            message = document.createElement('div');
            panel.append(summary,message,live);
            const sheet = document.createElement('style');
            sheet.textContent = 'html:has(#av-delivery:not([hidden])){scroll-padding-block:10rem}#av-delivery{position:sticky;bottom:0;z-index:1031;flex-shrink:0;box-sizing:border-box;max-height:36vh;overflow:auto;padding:.65rem 1rem;border-top:2px solid #896516;background:#fff6d9;color:#30260d;font:normal .94rem/1.4 system-ui;text-align:left;overflow-wrap:anywhere}#av-delivery [role=status]{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}#av-delivery strong{display:block;font-weight:700}#av-delivery[data-state=done]{background:#e4f4ed;border-color:#156144;color:#153f30}#av-delivery.av-overview{margin-bottom:1rem;border-radius:.45rem;border-top:0;border-left:4px solid #896516;top:4rem;bottom:auto;z-index:1010}#av-delivery.av-overview[data-state=done]{border-color:#156144}@media(max-width:767.98px){#av-delivery.av-overview{font-size:.86rem;padding:.5rem;z-index:1031;top:4.25rem}}body:has(#av-delivery:not([hidden])) [data-assigned-activities-completed-message]{display:none!important}';
            // El desplazamiento horizontal corresponde a la tabla, no al aviso ni al documento.
            sheet.textContent += `
                #av-delivery.av-overview:not([hidden]) ~ [data-my-tests-panel] {
                    max-inline-size:100%;
                    overflow-x:auto;
                }
                #av-delivery.av-overview:not([hidden]) ~ .page-header {
                    flex-wrap:wrap;
                    overflow-wrap:anywhere;
                }
                #av-delivery.av-overview:not([hidden]) ~ .page-header > * {
                    min-inline-size:0;
                    max-inline-size:100%;
                }
                #av-delivery:focus-visible {outline:3px solid currentColor;outline-offset:-4px}
                @media(max-width:767.98px) {
                    #av-delivery.av-overview {padding-inline:.65rem;top:0}
                    body:has(#av-delivery.av-overview:not([hidden])) .app-footer,
                    body:has(#av-delivery.av-overview:not([hidden])) .wrapper > .header {position:relative}
                    body:has(#av-delivery.av-overview:not([hidden])) .wrapper > .header .container-fluid,
                    body:has(#av-delivery.av-overview:not([hidden])) #app-main {
                        padding-inline: min(1rem,4vw) !important;
                    }
                    body:has(#av-delivery.av-overview:not([hidden])) .header .ms-auto,
                    body:has(#av-delivery.av-overview:not([hidden])) .user-menu,
                    body:has(#av-delivery.av-overview:not([hidden])) .user-menu > button {
                        min-width:0;max-width:100%;
                    }
                    body:has(#av-delivery.av-overview:not([hidden])) .header .ms-auto {flex:1;justify-content:flex-end}
                    body:has(#av-delivery.av-overview:not([hidden])) .user-avatar {flex:none}
                    body:has(#av-delivery.av-overview:not([hidden])) .user-menu > button {padding-inline:.25rem}
                    html:has(#av-delivery.av-overview:not([hidden])) {
                        scroll-padding-block:38vh 1rem;
                    }
                }
            `;
            document.head.append(sheet);
            const attach = () => {
                const header=onPanel && document.querySelector('.page-header');
                panel.classList.toggle('av-overview',!!onPanel);
                if(onPanel && !document.fullscreenElement) {
                    if(header) header.before(panel);
                    else onPanel.before(panel);
                } else (document.fullscreenElement || document.querySelector(".wrapper") || document.body).append(panel);
            };
            document.addEventListener('fullscreenchange',attach);
            attach();
            if (window.ResizeObserver) {
                const scrollAccess = new ResizeObserver(() => {
                    if (!panel.hidden && panel.scrollHeight > panel.clientHeight + 1) panel.tabIndex = 0;
                    else panel.removeAttribute('tabindex');
                });
                for (const part of [panel,summary,message]) scrollAccess.observe(part);
            }
        }
        renderWindows();
        const pending = busy();
        panel.hidden = !pending && (!wasBusy || !onPanel);
        panel.dataset.state = pending ? 'busy' : 'done';
        panel.dataset.mode = mode();
        let count=0,trouble=unknown,delayed=false,recording=false;
        for (const job of transfers.values()) {
            count += job.video + job.capture;
            trouble ||= job.failed;
            delayed ||= job.delayed;
            recording ||= !job.closed;
        }
        const status = expired || needsReview ? 'Evidencia pendiente de revisión por Administración' : trouble ? 'Envío sin confirmar · Vuelve a Mis Evaluaciones para reintentar' : recovering ? 'Verificando envíos' :
            delayed ? 'Reintentando el envío' :
            mode()==='last' ? 'Envío prioritario' : recording ? 'Grabación en curso' : 'Envío en segundo plano';
        const text = pending ? status + (count ? ' · ' + (count===1 ? '1 envío pendiente' : count+' envíos pendientes') :
            !expired && !recording && !trouble && !recovering ? ' · Confirmando recepción' : '') : '100 % enviado · Evidencias recibidas';
        if (summary.textContent !== text) summary.textContent=text;
        const note = pending ? warning : mode()==='last' ? 'Ya puedes salir de la plataforma.' : 'Puedes continuar con tus evaluaciones.';
        if (message.textContent !== note) message.textContent=note;
        if (panel.hidden) reportState('', '');
        else if (!pending) reportState('done', 'Evidencias recibidas al 100 %. ' + note);
        else if (expired || needsReview) reportState('expired','Evidencia pendiente de revisión por Administración.');
        else if (trouble || delayed) reportState('interrupted',
            'Envío de evidencias interrumpido o sin confirmar. Mantén abierta la plataforma.');
        else if (!recovering) reportState('pending',
            'Hay evidencias pendientes de envío. Mantén abierta la plataforma.');
    }

    const maintained=sweep().catch(()=>{if(isolated){unknown=true;render();}});
    if(maintenance && !config) return;
    if(maintenance && isolated) {
        setInterval(async()=>{ await refresh(); await sweep().catch(()=>{unknown=true;render();}); },45000);
        window.addEventListener('online',refresh);
    }
    async function context(departure=false) {
        const started=performance.now();
        const since=clock();
        const body = new URLSearchParams({csrf_token:config.dataset.csrf});
        if (!departure && isolated) {
            for (const [scope,sealed] of await pendingEnvelopes()) body.set('recover['+scope+']',sealed);
        }
        if (departure) body.set('departure','confirmed');
        const res = await fetch(config.dataset.url,{method:'POST',body,credentials:'same-origin',
            redirect:'error',cache:'no-store',keepalive:departure,signal:AbortSignal.timeout(10000)});
        const data = await res.json();
        if (!res.ok || !data.ok || !Array.isArray(data.jobs)) throw new Error('status_unavailable');
        if (isolated && data.partition!==owner) throw new Error('account_changed');
        if (isolated && !departure) {
            if (windowList) {
                windows.clear();
                for (const [scope,info] of Object.entries(data.windows || {})) {
                    if (typeof info?.name==='string') windows.set(scope,{...info,start:started});
                }
            }
            needsReview=Object.keys(data.waiting || {}).length>0;
            for (const [scope,keep] of Object.entries(data.waiting || {}))
                await acceptProof(scope,{keep,send:0},since);
            for(const item of data.jobs) await acceptProof(item.scope,item,since);
            if(needsReview) await sweep();
        }
        for (const scope of data.finished || []) {
            if (/^[a-f0-9]{64}$/.test(scope)) await transaction((rows,store)=>{
                for (const row of rows) store.delete(row.id);
            },scope+'/');
        }
        return data;
    }

    async function locationCheck() {
        if (!config || loggedOut || recovering) return;
        recovering = true;
        render();
        try {
            const data = await context();
            unknown = !!data.unavailable;
            if(data.received===true) wasBusy=true;
            for (const item of data.jobs) {
                if (transfers.has(item.scope)) {
                    const known=transfers.get(item.scope);
                    if (known.failed && known.check) await known.check();
                    continue;
                }
                if (!item.closed) {
                    if (!activePage()) unknown=true;
                    continue;
                }
                wasBusy = true;
                if (!item.ready || !['recording','uploading'].includes(item.state)) { unknown = true; continue; }
                await start({dataset:item},config.dataset.csrf,{outbox:item,evidence_id:item.evidence_id},true);
            }
        } catch (e) { unknown = true; }
        finally {
            recovering = false;
            clearTimeout(retryTimer);
            // El navegador puede indicar desconexión aun con el servidor local disponible.
            if(unknown && !needsReview && retries<3) {
                retryTimer=setTimeout(locationCheck,[1000,3000,8000][retries++]);
            } else if(!unknown) retries=0;
            render();
        }
    }

    // Apartar los inicios de transferencia de cualquier guardado académico.
    async function scheduled(fn) {
        const run = async () => {
            while (priority && !loggedOut) await sleep(80);
            if (loggedOut) return;
            const start = performance.now();
            const sent = await fn();
            const elapsed = performance.now()-start;
            if (sent) {
                const ratio = mode()==='active' ? 1 : mode()==='between' ? 1/3 : 0;
                if (ratio) await sleep(Math.min(4000,Math.max(100,elapsed*ratio)));
            }
        };
        if (!navigator.locks) throw new Error('coordination_unavailable');
        return navigator.locks.request('etalent-av-send-v1',run);
    }

    if (config) {
        window.addEventListener('beforeunload',event=>{
            if (busy() && !going && !loggedOut) { event.preventDefault();event.returnValue=true; }
        });
        document.addEventListener('click',event=>{
            const anchor=event.target.closest && event.target.closest('a[href]');
            if (!anchor || anchor.target || event.ctrlKey || event.metaKey || event.shiftKey) return;
            if (anchor.matches('[data-media-logout]')) {
                if (busy() && !window.confirm(warning + '\n¿Deseas salir de todos modos?')) {
                    event.preventDefault();event.stopImmediatePropagation();return;
                }
                if (busy()) {
                    event.preventDefault();event.stopImmediatePropagation();
                    if(leaving) return;
                    leaving=true;
                    going=true;
                    Promise.race([context(true).catch(()=>null),sleep(1500)]).finally(()=>{
                        purge();
                        location.assign(anchor.href);
                    });
                    return;
                }
                going=true;
            } else if (!activePage() && new URL(anchor.href,location.href).origin===location.origin) {
                going=true;
                setTimeout(()=>{going=false;},1200);
            }
        },true);
        window.addEventListener('pageshow',event=>{ going=false; if(event.persisted) locationCheck(); });
        window.addEventListener('online',()=>{ render(); if(unknown) locationCheck(); });
        window.addEventListener('offline',render);
        if (config.dataset.resume==='1') queueMicrotask(locationCheck);
        else if (isolated && !activePage()) {
            pendingEnvelopes().then(items=>{
                if (items.length && !loggedOut) locationCheck();
                else if (expired) render();
            }).catch(()=>{unknown=true;render();});
        }
        const panelStatus=document.querySelector('[data-assigned-activities-completed]');
        if(panelStatus) new MutationObserver(updatePriority).observe(panelStatus,
            {attributes:true,attributeFilter:['data-assigned-activities-completed']});
    }

    function purge() {
        loggedOut = true;
        for (const queue of slots.values()) queue.stop();
        slots.clear();
        if (isolated) { try { sessionStorage.removeItem(reviewKey); } catch (_) {} }
        if (window.indexedDB && !config && !maintenance) transaction((rows,store)=>{
            for (const row of rows) store.delete(row.id);
        }).catch(()=>{});
    }
    document.addEventListener('click', event => {
        if (event.target.closest && event.target.closest('[data-media-logout]')) purge();
    }, true);

    const wait = ms => new Promise(resolve => {
        const resume = () => {
            clearTimeout(timer);
            window.removeEventListener('online', resume);
            resolve();
        };
        const timer = setTimeout(resume, ms);
        window.addEventListener('online', resume, {once: true});
    });
    function readBlob(blob) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result);
            reader.onerror = () => reject(reader.error);
            reader.readAsArrayBuffer(blob);
        });
    }
    const hex = buffer => Array.from(new Uint8Array(buffer), b => b.toString(16).padStart(2, '0')).join('');
    const encode = text => new TextEncoder().encode(text);
    const identity = row => encode(JSON.stringify([row.id,row.kind,row.number,row.type,row.source,row.event,row.time]));
    const move = (promise, fn) => promise.then(fn, fn);

    async function start(form, csrf, payload, resume=false) {
        const spec = payload.outbox;
        if (!spec) return null;
        if (!window.isSecureContext || !window.indexedDB || !window.crypto || !crypto.subtle) {
            announce('El navegador no permite guardar la evidencia de forma segura. Usa una conexión segura y habilita el almacenamiento.', true);
            throw new Error('secure_storage_unavailable');
        }
        const id = String(payload.evidence_id);
        if (config && !navigator.locks) {
            unknown=true;
            render();
            throw new Error('coordination_unavailable');
        }
        if (isolated && !/^[a-f0-9]{64}$/.test(spec.scope)) throw new Error('invalid_scope');
        const prefix = space + spec.scope + '/';
        if(isolated && !limits.has(spec.scope))
            limits.set(spec.scope,{until:clock()+maximum,send:Infinity,proof:spec.recovery});
        const remaining = row => isolated ? Math.min(limits.get(spec.scope).until,limits.get(spec.scope).send)-clock()
            : row.time+TTL-Date.now();
        const key = await crypto.subtle.importKey('raw', Uint8Array.from(atob(spec.key), c => c.charCodeAt(0)),
            {name:'AES-GCM'}, false, ['encrypt','decrypt']);
        let stopped = false, warned = false, error = null, writes = Promise.resolve(), sending = null;
        let offset = Number(spec.offset);
        const urls = {finish:form.dataset.mediaFinalizeUrl,video: form.dataset.mediaChunkUrl, capture: form.dataset.mediaScreenshotUrl};
        const job = {
            confirmed:0,video:0,capture:0,closed:resume,ready:resume,failed:false,delayed:false,total:null};
        if (config) { transfers.set(spec.scope, job); wasBusy=true; render(); }
        const list = () => transaction((rows, store) => {
            const own = [];
            for (const row of rows) {
                if (!row.id.startsWith(prefix)) continue;
                if (remaining(row)<=0) {
                    if (!isolated) store.delete(row.id);
                    else { needsReview=true; unknown=true; }
                    if (row.id.startsWith(prefix)) error = new Error('evidence_expired');
                } else if (row.id.startsWith(prefix)) own.push(row);
            }
            return own.sort((a,b) => a.kind === b.kind ? a.number-b.number :
                a.kind==='finish' ? 1 : b.kind==='finish' ? -1 : a.time-b.time || a.id.localeCompare(b.id));
        },spec.scope+'/');
        function fail(e) {
            error = e;
            if (config) { job.failed=true; render(); return; }
            announce('Hay evidencia sin confirmar. Conserva esta pestaña abierta y revisa la conexión y el espacio disponible.', true);
        }
        async function recount(rows) {
            job.video = rows.filter(r=>r.kind==='video').length;
            job.capture = rows.filter(r=>r.kind==='capture').length;
            const end=rows.find(r=>r.kind==='finish');
            if (end) {
                job.closed=true;
                job.total=end.number;
                job.confirmed=Math.max(0,job.total-job.video);
            }
            render();
        }
        async function send(row) {
            const bytes = await crypto.subtle.decrypt({name:'AES-GCM',iv:row.iv,additionalData:identity(row)}, key, row.data);
            const hash = hex(await crypto.subtle.digest('SHA-256', bytes));
            const data = new FormData();
            if (row.kind==='finish') {
                const final=JSON.parse(new TextDecoder().decode(bytes));
                if (row.number!==final.total || row.number<1 || !final.captures) throw new Error('bad_manifest');
                data.append('chunks_total',String(final.total));
                data.append('captures_total',String(final.captures));
                data.append('duration_seconds',String(final.seconds));
            }
            data.append('csrf_token',csrf);
            data.append('evidence_id',id);
            if (row.kind === 'video') {
                data.append('chunk_number',String(row.number));
                data.append('mime_type',row.type);
                data.append('offset',String(offset));
                data.append('chunk',new Blob([bytes],{type:row.type}),'chunk.bin');
            } else if (row.kind==='capture') {
                data.append('capture_number',String(row.number));
                data.append('capture_source',row.source);
                data.append('captured_at',String(Math.floor(row.time / 1000)));
                data.append('event_type',row.event);
                data.append('capture',new Blob([bytes],{type:row.type}),'capture.img');
            }
            let retries = 0;
            while (!stopped && !loggedOut && !error && remaining(row)>0) {
                const abort = new AbortController();
                const timer = setTimeout(() => abort.abort(), Math.max(1,Math.min(18000,remaining(row))));
                try {
                    const res = await fetch(urls[row.kind], {method:'POST',credentials:'same-origin',redirect:'error',
                        signal:abort.signal,headers:{Accept:'application/json'},body:data});
                    if (res.status >= 400 && res.status < 500 && ![408,429].includes(res.status)) throw new Error('rejected');
                    if (!res.ok) throw new Error('retry');
                    const ack = await res.json();
                    if (config && row.kind==='finish') {
                        if (ack.ok!==true || !['processing','saved'].includes(ack.status)) throw new Error('bad_ack');
                        await transaction((rows,store)=>store.delete(row.id),spec.scope+'/');
                        transfers.delete(spec.scope);
                        queue.stop();
                        render();
                        return;
                    }
                    const n = row.kind === 'video' ? ack.chunk_number : ack.capture_number;
                    if (ack.ok !== true || Number(n) !== row.number || ack.sha256 !== hash) throw new Error('bad_ack');
                    if (row.kind === 'video') {
                        if (!Number.isSafeInteger(ack.offset) || ack.offset < offset ||
                            (!ack.duplicate && ack.offset !== offset + bytes.byteLength)) throw new Error('bad_ack');
                        offset = ack.offset;
                    }
                    await transaction((rows,store) => store.delete(row.id));
                    if(config) {
                        if(row.kind==='video') job.confirmed++;
                        job.delayed=false;
                        await recount(await list());
                    }
                    return;
                } catch (e) {
                    if (['bad_ack','rejected'].includes(e.message)) throw e;
                    if(config) {
                        job.delayed=true;
                        render();
                        return 'retry';
                    }
                    warned = true;
                    announce('Se perdió la conexión. La evidencia cifrada está pendiente de envío. Mantén esta pestaña abierta.', false);
                    await wait(Math.min(8000, 700 * Math.pow(2, retries++)) + Math.floor(Math.random()*350));
                } finally { clearTimeout(timer); }
            }
            throw new Error('evidence_expired');
        }
        async function background() {
            let retries=0;
            while(!stopped && !loggedOut && !error) {
                let empty=false, retry=false;
                await scheduled(async ()=>{
                    if(stopped || loggedOut || error) return;
                    const rows=await list();
                    if(error) throw error;
                    await recount(rows);
                    if(!rows.length) { empty=true;return false; }
                    if(rows[0].kind==='finish' && !job.ready) { empty=true;return false; }
                    const result=await send(rows[0]);
                    retry=result==='retry';
                    return true;
                });
                if(empty && job.closed && job.ready && !stopped) {
                    // Otra pestaña pudo recibir el último acuse.
                    const state=await context();
                    if (state.received && !state.unavailable && !state.jobs.some(x=>x.scope===spec.scope)) {
                        queue.stop();transfers.delete(spec.scope);render();
                    }
                }
                if(empty || stopped || loggedOut) break;
                if(retry) {
                    retries++;
                    await awaitNetwork((retries>=3 ? 15000 : 900*Math.pow(2,retries-1))+Math.random()*350);
                    if(retries>=3) retries=0;
                } else retries=0;
            }
        }
        let requested=false;
        const awaitNetwork = ms => new Promise(resolve=>{
            const ready=()=>{
                clearTimeout(timer);
                window.removeEventListener('online',ready);
                resolve();
            };
            const timer=setTimeout(ready,ms);
            window.addEventListener('online',ready,{once:true});
        });
        function drain() {
            if(config) {
                if(sending) { requested=true;return sending; }
                sending=background().catch(fail).finally(()=>{
                    sending=null;
                    if(requested && !error && !stopped) {requested=false;drain();}
                });
                return sending;
            }
            if (!sending) {
                sending = (async () => {
                    while (!stopped && !loggedOut) {
                        const rows = await list();
                        if (error) throw error;
                        if (!rows.length) break;
                        await send(rows[0]);
                    }
                    if (warned && !stopped && !error) { warned = false; announce('',false); }
                })().catch(fail).finally(() => { sending = null; });
            }
            return sending;
        }
        let generated=0,captured=0,hasFinal=false;
        const queue = {
            stop() { stopped = true; clearInterval(expiry); },
            store(kind, number, blob, type, source, event) {
                const time = Date.now();
                writes = move(writes, async () => {
                    if (error || stopped || loggedOut) throw error || new Error('session_closed');
                    const row = {id:prefix+kind+'/'+number,kind,number,type,source:source||'',event:event||'',
                        time,iv:crypto.getRandomValues(new Uint8Array(12))};
                    if (kind==='finish' && isolated) row.recovery = limits.get(spec.scope).proof;
                    row.data = await crypto.subtle.encrypt({name:'AES-GCM',iv:row.iv,additionalData:identity(row)},key,await readBlob(blob));
                    await transaction((rows,store,tx) => {
                        if (loggedOut || stopped || (!isolated && rows.reduce((n,r)=>n+r.data.byteLength,row.data.byteLength)>MAX_BYTES)) {
                            tx.abort(); return;
                        }
                        store.add(row);
                    },spec.scope+'/');
                    if(config) {
                        if(kind==='video') {generated++;job.video++;}
                        if(kind==='capture') {captured++;job.capture++;if(event==='assessment_finished') hasFinal=true;}
                        render();
                    }
                    drain();
                    return {pending:true,size:blob.size};
                }).catch(e => { fail(e); throw e; });
                return writes;
            },
            async handoff(total,seconds) {
                await writes;
                if (error || stopped || !total || total!==generated || !hasFinal || !captured) {
                    job.failed=true;render();throw new Error('evidence_incomplete');
                }
                // El manifiesto debe sobrevivir incluso si se pierde la siguiente respuesta.
                const body=JSON.stringify({total,seconds,captures:captured});
                await queue.store('finish',total,new Blob([body]),'application/json');
                job.closed=true;
                job.total=total;
                // El panel reanuda la cola y verifica el cierre. No consultar el estado desde el formulario.
                render();
            },
            async flush() {
                await writes;
                do {
                    await drain();
                    if (error || stopped || loggedOut) throw error || new Error('session_closed');
                } while ((await list()).length);
                if (error) throw error;
            }
        };
        const expiry = setInterval(() => list().then(() => { if (error) fail(error); }).catch(fail), 15000);
        job.check=async()=>{
            if (error && !['evidence_expired','bad_ack','rejected','bad_manifest'].includes(error.message)) {
                const rows=await list();
                if(!rows.some(r=>r.kind==='finish') || error?.message==='evidence_expired') return;
                error=null;job.failed=false;drain();
            }
        };
        slots.set(form, queue);
        const pending = await list();
        if (error) { fail(error); throw error; }
        if(resume) {
            await recount(pending);
            if(!pending.some(row=>row.kind==='finish')) {
                fail(new Error('manifest_unconfirmed'));
            } else drain();
            return {queue};
        }
        if (pending.length) await queue.flush();
        return {queue:queue,previous:pending.length>0 || spec.started};
    }

    window.AssessmentOutbox = {
        get: form => slots.get(form),
        priorityRequest, continuous:!!config,
        navigate(){ going=true; },
        pending:busy,
        async init(form, csrf, payload, fields) {
            const state = await start(form,csrf,payload);
            if (!state || !state.previous) return payload;
            state.queue.stop();
            fields.set('restart_evidence',String(payload.evidence_id));
            const res = await fetch(form.dataset.mediaInitUrl, {method:'POST',credentials:'same-origin',
                headers:{Accept:'application/json'},body:fields});
            const next = await res.json();
            if (!res.ok || !next.ok || !next.outbox || next.evidence_id === payload.evidence_id) throw new Error('segment_restart_failed');
            await start(form,csrf,next);
            announce('Se recuperaron los envíos pendientes. La grabación anterior queda identificada como interrumpida.',false);
            return next;
        }
    };
})();
