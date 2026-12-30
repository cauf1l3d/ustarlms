document.querySelector('[data-classic]')?.addEventListener('click', event => {
    document.cookie = 'ustarclassic=' + event.currentTarget.dataset.classic + '; Path=/; Max-Age=31536000; SameSite=Lax';
    location.reload();
});
