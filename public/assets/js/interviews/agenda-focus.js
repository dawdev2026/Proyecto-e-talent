(() => {
    // El navegador puede dejar un botón enfocado parcialmente recortado al cambiar de ancho.
    document.querySelectorAll('[data-interview-agenda]').forEach((table) => {
        table.addEventListener('focusin', (event) => {
            const control = event.target;
            if (!control.closest('tbody')) return;

            requestAnimationFrame(() => {
                if (document.activeElement !== control) return;
                const panel = table.closest('.table-responsive');
                if (!panel || panel.scrollWidth <= panel.clientWidth) return;

                const box = control.getBoundingClientRect();
                const margin = 6;
                const left = panel.getBoundingClientRect().left + panel.clientLeft + margin;
                const right = left + panel.clientWidth - 2 * margin;
                if (box.left < left || box.width > right - left) {
                    panel.scrollLeft += box.left - left;
                } else if (box.right > right) {
                    panel.scrollLeft += box.right - right;
                }
            });
        });
    });
})();
