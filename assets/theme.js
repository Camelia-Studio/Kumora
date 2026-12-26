/*
 * Bascule du thème clair/sombre, partagée par la vitrine et les pages internes.
 *
 * L'ordre de résolution au chargement (localStorage -> préférence navigateur ->
 * clair par défaut) est géré en amont par le script inline du <head>
 * (templates/partials/theme_init.html.twig), qui pose l'attribut data-theme
 * avant le premier rendu. Le choix est mémorisé pour tout le site.
 */
import './styles/theme.css';

const STORAGE_KEY = 'bo-theme';
const root = document.documentElement;
const toggles = document.querySelectorAll('[data-theme-toggle]');

function updateToggles(theme) {
    const isDark = theme === 'dark';

    toggles.forEach(function (toggle) {
        toggle.setAttribute('aria-pressed', isDark ? 'true' : 'false');
        toggle.setAttribute('aria-label', isDark ? toggle.dataset.labelDark : toggle.dataset.labelLight);
    });
}

function applyTheme(theme) {
    root.setAttribute('data-theme', theme);

    try {
        localStorage.setItem(STORAGE_KEY, theme);
    } catch (e) {}

    updateToggles(theme);
}

updateToggles(root.getAttribute('data-theme'));

toggles.forEach(function (toggle) {
    toggle.addEventListener('click', function () {
        const next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
        const reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        if (reduceMotion || !document.startViewTransition) {
            applyTheme(next);
            return;
        }

        // Révélation circulaire centrée sur le bouton, via la View Transitions API.
        const rect = toggle.getBoundingClientRect();
        const x = rect.left + rect.width / 2;
        const y = rect.top + rect.height / 2;
        const endRadius = Math.hypot(
            Math.max(x, window.innerWidth - x),
            Math.max(y, window.innerHeight - y)
        );

        const transition = document.startViewTransition(function () {
            applyTheme(next);
        });

        transition.ready.then(function () {
            root.animate(
                {
                    clipPath: [
                        'circle(0px at ' + x + 'px ' + y + 'px)',
                        'circle(' + endRadius + 'px at ' + x + 'px ' + y + 'px)',
                    ],
                },
                {
                    duration: 450,
                    easing: 'ease-in-out',
                    pseudoElement: '::view-transition-new(root)',
                }
            );
        });
    });
});
