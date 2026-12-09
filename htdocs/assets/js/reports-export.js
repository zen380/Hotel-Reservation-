function executeExport() {
    if (!reportPreviewValid || document.getElementById('btnDownload').disabled) return;
    const form = document.getElementById('reportForm');
    const formData = new FormData(form);
    const format = document.getElementById('exportFormat').value;

    const params = new URLSearchParams();
    params.append('action', 'export');
    params.append('format', format);

    for (const [k, v] of formData.entries()) {
        params.append(k, v);
    }

    const downloadBtn = document.getElementById('btnDownload');
    const originalText = downloadBtn.innerHTML;
    downloadBtn.innerHTML = `
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="spin"><path d="M21 12a9 9 0 1 1-6.219-8.56"/></svg>
        Generating...
    `;
    downloadBtn.disabled = true;

    if (format === 'print' || format === 'pdf') {
        window.open('reports.php?' + params.toString(), '_blank');
        setTimeout(() => {
            downloadBtn.innerHTML = originalText;
            downloadBtn.disabled = !reportPreviewValid;
        }, 1000);
    } else {
        // Direct file download
        window.location.href = 'reports.php?' + params.toString();
        setTimeout(() => {
            downloadBtn.innerHTML = originalText;
            downloadBtn.disabled = !reportPreviewValid;
        }, 1500);
    }
}

