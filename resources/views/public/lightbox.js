// Лайтбокс портфоліо лендінгу (арх. 11.2, задача 1.3.1): єдиний JS на /{slug}. Вставляється inline (без зайвого
// запиту), а CSP дозволяє його хешем саме цього вмісту (ContentSecurityPolicy::inlineScript(), задача 1.3.4).
(() => {
    const dialog = document.getElementById('lightbox');
    if (!(dialog instanceof HTMLDialogElement) || typeof dialog.showModal !== 'function') return;
    const links = Array.from(document.querySelectorAll('a[data-lightbox]'));
    const image = dialog.querySelector('img');
    const caption = dialog.querySelector('figcaption');
    let current = 0;
    const show = (index) => {
        current = (index + links.length) % links.length;
        const link = links[current];
        image.src = link.href;
        image.alt = link.dataset.alt || '';
        caption.textContent = link.dataset.caption || '';
    };
    links.forEach((link, index) => link.addEventListener('click', (event) => {
        event.preventDefault();
        show(index);
        dialog.showModal();
    }));
    dialog.querySelector('[data-prev]')?.addEventListener('click', () => show(current - 1));
    dialog.querySelector('[data-next]')?.addEventListener('click', () => show(current + 1));
    dialog.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowLeft') show(current - 1);
        if (event.key === 'ArrowRight') show(current + 1);
    });
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });
})();
