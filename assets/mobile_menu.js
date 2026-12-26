/* Menu burger de la vitrine (templates/partials/header.html.twig). */
const toggle = document.getElementById('navToggle');
const closeBtn = document.getElementById('mobileClose');
const menu = document.getElementById('mobileMenu');
const backdrop = document.getElementById('mobileBackdrop');

function openMenu() {
    menu.classList.add('is-open');
    backdrop.classList.add('is-open');
    menu.setAttribute('aria-hidden', 'false');
    toggle.setAttribute('aria-expanded', 'true');
    document.body.style.overflow = 'hidden';
    closeBtn.focus();
}

function closeMenu() {
    if (!menu.classList.contains('is-open')) {
        return;
    }

    menu.classList.remove('is-open');
    backdrop.classList.remove('is-open');
    menu.setAttribute('aria-hidden', 'true');
    toggle.setAttribute('aria-expanded', 'false');
    document.body.style.overflow = '';
    toggle.focus();
}

if (menu) {
    toggle.addEventListener('click', openMenu);
    closeBtn.addEventListener('click', closeMenu);
    backdrop.addEventListener('click', closeMenu);
    menu.querySelectorAll('a').forEach(function (link) {
        link.addEventListener('click', closeMenu);
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeMenu();
        }
    });
}
