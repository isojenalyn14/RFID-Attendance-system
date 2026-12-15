

const menuButton = document.getElementById('menuButton');
const overlay = document.querySelector('.sidebar-overlay');

function closeMenu() {
    document.body.classList.remove('menu-open');
    menuButton.setAttribute('aria-expanded', 'false');
    menuButton.setAttribute('aria-label', 'Open menu');
    menuButton.textContent = '☰';
}

menuButton.addEventListener('click', () => {
    const open = document.body.classList.toggle('menu-open');

    menuButton.setAttribute('aria-expanded', String(open));
    menuButton.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
    menuButton.textContent = open ? '✕' : '☰';
});

overlay.addEventListener('click', closeMenu);

document.querySelectorAll('.navigation a,.logout').forEach(a =>
    a.addEventListener('click', closeMenu)
);

window.addEventListener('resize', () => {
    if (window.innerWidth > 1024) closeMenu();
});

document.querySelectorAll('[data-table-search]').forEach(input => {
    input.addEventListener('input', () => {
        const table = document.getElementById(input.dataset.tableSearch);
        const rows = [...table.querySelectorAll('tbody tr')];
        let shown = 0;

        rows.forEach(row => {
            const match = row.innerText.toLowerCase().includes(input.value.toLowerCase());
            row.hidden = !match;

            if (match) shown++;
        });

        const empty = document.querySelector(`[data-search-empty="${table.id}"]`);

        if (empty) empty.hidden = shown !== 0;
    });
});
