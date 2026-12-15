/**
 * Ícone de ajuda "?" do plugin (templates/components/help.html.twig).
 *
 * O GLPI só liga os balões (tooltips) no carregamento da página e depois de
 * pedidos AJAX feitos com jQuery. Conteúdo trazido de outro jeito (fetch,
 * como os filtros das estatísticas) ficava com o "?" sem balão. Aqui o balão
 * é ligado na hora em que o mouse passa ou o ícone recebe foco (clique ou
 * Tab), em qualquer conteúdo da página.
 *
 * Depois de ligado, o ícone ganha data-bs-original-title, que faz o
 * initTooltips() do GLPI pular o ícone e não criar um segundo balão.
 */
(function () {
    const selector = '[data-extendedforms-help]';

    const init = (event) => {
        const icon = event.target instanceof Element ? event.target.closest(selector) : null;
        if (!icon || typeof bootstrap === 'undefined') {
            return;
        }

        let tooltip = bootstrap.Tooltip.getInstance(icon);
        if (!tooltip) {
            tooltip = new bootstrap.Tooltip(icon, {
                delay: {show: 50, hide: 50},
                html: icon.getAttribute('data-bs-html') === 'true',
                placement: icon.getAttribute('data-bs-placement') || 'auto',
                trigger: 'hover focus',
            });
            icon.setAttribute('data-bs-original-title', icon.getAttribute('data-bs-title') || '');
            // O evento que chegou aqui já passou: mostra o balão desta vez
            tooltip.show();
        }
    };

    document.addEventListener('mouseover', init);
    document.addEventListener('focusin', init);
})();
