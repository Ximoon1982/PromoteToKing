(() => {
    'use strict';
    const field = document.getElementById('praUnsubscribeCode');
    if (!field) return;
    const fragment = location.hash;
    if (fragment.startsWith('#unsubscribe=')) {
        const token = fragment.slice('#unsubscribe='.length);
        history.replaceState(null, '', location.pathname + location.search);
        if (/^[a-f0-9]{64}$/.test(token)) field.value = token;
    }
    // Never submit automatically: link scanners and GET requests must not unsubscribe.
})();
