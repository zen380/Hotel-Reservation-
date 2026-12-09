// SVG backdrop refraction is a progressive enhancement; never filter the foreground content.
(() => {
    const definitions=document.getElementById('guestGlassFilters');
    if(!definitions||!document.body.classList.contains('guest-page'))return;
    // WebKit/Gecko do not reliably render SVG reference backdrop filters.
    // Keep their glossy blur fallback rather than selecting an ineffective URL filter.
    const ua=navigator.userAgent||'';
    const chromium=/\b(?:Chrome|Chromium|Edg|OPR)\/\d+/.test(ua)&&!/\b(?:CriOS|FxiOS|iPhone|iPad|iPod)\b/.test(ua);
    if(!chromium||!window.CSS?.supports?.('backdrop-filter','url("#reserva-glass-popup") saturate(1.2)'))return;
    const map=new Image();
    map.onload=()=>{
        const root=document.documentElement;
        // Define fragment references inline so their base is this document, not the CSS asset URL.
        root.style.setProperty('--guest-control-filter','url("#reserva-glass-controls")');
        root.style.setProperty('--guest-popup-filter','url("#reserva-glass-popup")');
        root.classList.add('guest-refraction-ready');
    };
    map.src=definitions.dataset.displacementMap;
})();
