/* ============================================================
   Documate — Global JavaScript
   ============================================================ */

// ── Sidebar toggle ──────────────────────────────────────────
function toggleSidebar() {
    const s = document.getElementById('sidebar');
    const o = document.getElementById('sidebar-overlay');
    if (!s) return;
    const open = !s.classList.contains('-translate-x-full') && !s.classList.contains('translate-x-0') ? false
                 : s.classList.contains('-translate-x-full');
    if (open) {
        s.classList.remove('-translate-x-full');
        s.classList.add('translate-x-0');
        o && o.classList.remove('hidden');
    } else {
        s.classList.add('-translate-x-full');
        s.classList.remove('translate-x-0');
        o && o.classList.add('hidden');
    }
}

// ── Modal helpers ───────────────────────────────────────────
function openModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.remove('hidden');
}
function closeModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.add('hidden');
}
// Close modal on overlay click
document.addEventListener('click', (e) => {
    if (e.target.classList.contains('modal-overlay')) {
        e.target.classList.add('hidden');
    }
});

// ── Live search filter ──────────────────────────────────────
function liveSearch(inputId, rowSelector, columns) {
    const input = document.getElementById(inputId);
    if (!input) return;
    input.addEventListener('input', () => {
        const q = input.value.toLowerCase();
        document.querySelectorAll(rowSelector).forEach(row => {
            const text = columns.map(c => {
                const el = row.querySelector(c);
                return el ? el.textContent.toLowerCase() : '';
            }).join(' ');
            row.style.display = text.includes(q) ? '' : 'none';
        });
    });
}

// ── Status filter pills ─────────────────────────────────────
function statusFilterPills(pillSelector, rowSelector, attr) {
    document.querySelectorAll(pillSelector).forEach(pill => {
        pill.addEventListener('click', () => {
            document.querySelectorAll(pillSelector).forEach(p => {
                p.style.background = '#FFFFFF';
                p.style.color = '#800020';
                p.style.borderColor = '#E8D5B7';
            });
            pill.style.background = '#800020';
            pill.style.color = '#FFF8F0';
            pill.style.borderColor = '#800020';
            const filter = pill.dataset.filter;
            document.querySelectorAll(rowSelector).forEach(row => {
                const val = row.getAttribute(attr) || '';
                row.style.display = (filter === 'All' || val === filter) ? '' : 'none';
            });
        });
    });
}

// ── Toggle password visibility ──────────────────────────────
function togglePassword(inputId, btnId) {
    const input = document.getElementById(inputId);
    const btn   = document.getElementById(btnId);
    if (!input || !btn) return;
    btn.addEventListener('click', () => {
        input.type = input.type === 'password' ? 'text' : 'password';
    });
}

// ── Toast notification ──────────────────────────────────────
function showToast(msg, type = 'success') {
    const colors = { success: '#D1FAE5', error: '#FEE2E2', info: '#DBEAFE' };
    const textColors = { success: '#065F46', error: '#7F1D1D', info: '#1E40AF' };
    const t = document.createElement('div');
    t.style.cssText = `position:fixed;bottom:1.5rem;right:1.5rem;z-index:99;padding:.75rem 1.25rem;border-radius:.75rem;font-size:.875rem;font-weight:500;background:${colors[type]};color:${textColors[type]};box-shadow:0 4px 16px rgba(0,0,0,.1);transition:opacity .3s`;
    t.textContent = msg;
    document.body.appendChild(t);
    setTimeout(() => { t.style.opacity = '0'; setTimeout(() => t.remove(), 300); }, 3000);
}

// ── Print slip ──────────────────────────────────────────────
function printSlip(id) {
    const el = document.getElementById(id);
    if (!el) return;
    
    // Create a temporary div to hold the content for printing
    const printArea = document.createElement('div');
    printArea.innerHTML = el.innerHTML;
    printArea.style.display = 'none';
    document.body.appendChild(printArea);
    
    // Get the print area
    const printContent = printArea.innerHTML;
    const printWindow = window.open('', '', 'width=800,height=600');
    
    printWindow.document.write(`
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="UTF-8">
            <title>Request Form</title>
            <style>
                * {
                    margin: 0;
                    padding: 0;
                    box-sizing: border-box;
                }
                
                body {
                    font-family: 'Times New Roman', Times, serif;
                    background: #fff;
                    color: #333;
                    line-height: 1.4;
                }
                
                @page {
                    size: A4;
                    margin: 0;
                    padding: 0;
                }
                
                @media print {
                    body {
                        margin: 0;
                        padding: 0;
                        background: white;
                    }
                    
                    #printable-form {
                        width: 210mm !important;
                        height: 297mm !important;
                        padding: 15mm !important;
                        page-break-after: always !important;
                        box-shadow: none !important;
                        border: none !important;
                        background: white !important;
                    }
                }
                
                .text-center {
                    text-align: center;
                }
                
                .text-base {
                    font-size: 16px;
                }
                
                .text-xs {
                    font-size: 12px;
                }
                
                .font-bold {
                    font-weight: bold;
                }
                
                .uppercase {
                    text-transform: uppercase;
                }
                
                .tracking-widest {
                    letter-spacing: 2px;
                }
                
                .mb-4 {
                    margin-bottom: 16px;
                }
                
                .mb-3 {
                    margin-bottom: 12px;
                }
                
                .mb-2 {
                    margin-bottom: 8px;
                }
                
                .mb-1 {
                    margin-bottom: 4px;
                }
                
                .mt-1 {
                    margin-top: 4px;
                }
                
                .mt-2 {
                    margin-top: 8px;
                }
                
                .leading-relaxed {
                    line-height: 1.625;
                }
                
                .text-justify {
                    text-align: justify;
                }
                
                .w-full {
                    width: 100%;
                }
                
                table.w-full {
                    width: 100%;
                    border-collapse: collapse;
                    margin-bottom: 16px;
                }
                
                table.w-full th,
                table.w-full td {
                    border: 1px solid #333;
                    padding: 6px;
                    text-align: center;
                    color: #333;
                }
                
                table.w-full th {
                    text-align: center;
                    background: #f9f9f9;
                    font-weight: bold;
                }
                
                table.w-full input {
                    width: 100%;
                    border: none;
                    padding: 2px 0;
                    font-size: 12px;
                    font-family: 'Times New Roman', Times, serif;
                    background: transparent;
                }
                
                hr {
                    border: none;
                    border-top: 1px solid #333;
                    margin: 12px 0;
                }
                
                p {
                    color: #333;
                    margin: 0;
                }
                
                input[type="text"] {
                    border-bottom: 1px solid #333;
                    font-size: 12px;
                    font-family: 'Times New Roman', Times, serif;
                    padding: 2px 0;
                }
            </style>
        </head>
        <body>
            ${printContent}
            <script>
                window.onload = function() {
                    window.print();
                };
            <\/script>
        </body>
        </html>
    `);
    printWindow.document.close();
    
    // Remove temporary div
    document.body.removeChild(printArea);
}

// ── Download as PDF ─────────────────────────────────────────
function downloadPDF(id, baseName = 'Request_Form') {
    const el = document.getElementById(id);
    if (!el) return;

    // Load html2pdf library
    const script = document.createElement('script');
    script.src = 'https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js';
    script.onload = function() {
        const element = document.getElementById(id);
        const opt = {
            margin: [0, 0, 0, 0],
            filename: baseName + '_' + new Date().getTime() + '.pdf',
            image: { type: 'jpeg', quality: 0.98 },
            html2canvas: { scale: 1.5, allowTaint: true, useCORS: true },
            jsPDF: { format: 'a4', orientation: 'portrait', compress: true },
            pagebreak: { avoid: ['tr', 'table', 'div'] }
        };
        html2pdf().set(opt).from(element).save();
        showToast('PDF downloaded successfully!', 'success');
    };
    document.head.appendChild(script);
}

// ── Download an element as a PNG ─────────────────────────────
function downloadImage(id, baseName = 'Download') {
    const el = document.getElementById(id);
    if (!el) return;

    const render = function() {
        html2canvas(el, { scale: 2, backgroundColor: '#FFFFFF', useCORS: true })
            .then(canvas => {
                canvas.toBlob(blob => {
                    if (!blob) { showToast('Could not create the image.', 'error'); return; }
                    const url = URL.createObjectURL(blob);
                    const a = document.createElement('a');
                    a.href = url;
                    a.download = baseName + '_' + new Date().getTime() + '.png';
                    document.body.appendChild(a);
                    a.click();
                    a.remove();
                    URL.revokeObjectURL(url);
                    showToast('Image downloaded successfully!', 'success');
                }, 'image/png');
            })
            .catch(() => showToast('Could not create the image.', 'error'));
    };

    if (window.html2canvas) { render(); return; }
    const script = document.createElement('script');
    script.src = 'https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js';
    script.onload = render;
    script.onerror = () => showToast('Could not load the image library.', 'error');
    document.head.appendChild(script);
}

// ── Screenshot slip ─────────────────────────────────────────
function screenshotSlip(id) {
    const el = document.getElementById(id);
    if (!el) return;
    
    // Create instruction modal
    const modal = document.createElement('div');
    modal.style.cssText = `position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.7);z-index:1000;display:flex;align-items:center;justify-content:center;padding:20px`;
    
    modal.innerHTML = `
        <div style="background:white;border-radius:12px;padding:30px;max-width:500px;text-align:center;box-shadow:0 20px 40px rgba(0,0,0,0.3)">
            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#800020" stroke-width="2" style="margin:0 auto 16px">
                <rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/>
            </svg>
            <h2 style="color:#3D0010;margin:0 0 10px 0;font-size:20px">Take a Screenshot</h2>
            <p style="color:#7A5C62;margin:0 0 20px 0;font-size:14px">Please take a screenshot of the confirmation slip below and provide it when claiming your document.</p>
            
            <p style="color:#5A5A5A;margin:0 0 15px 0;font-size:13px"><strong>How to take a screenshot:</strong></p>
            <ul style="text-align:left;color:#666;font-size:13px;margin:0 0 20px 0;padding:0 0 0 20px">
                <li><strong>Windows:</strong> Press <code style="background:#f0f0f0;padding:2px 6px;border-radius:3px">Print Screen</code> or <code style="background:#f0f0f0;padding:2px 6px;border-radius:3px">Win + Shift + S</code></li>
                <li><strong>Mac:</strong> Press <code style="background:#f0f0f0;padding:2px 6px;border-radius:3px">Cmd + Shift + 4</code></li>
            </ul>
            
            <button onclick="this.parentElement.parentElement.remove()" style="background:#800020;color:white;border:none;padding:10px 20px;border-radius:6px;cursor:pointer;font-size:14px;font-weight:600">Understood</button>
        </div>
    `;
    
    document.body.appendChild(modal);
    showToast('Please take a screenshot of the confirmation slip', 'info');
}


// ── Auto-dismiss flash messages ─────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-auto-dismiss]').forEach(el => {
        const ms = parseInt(el.dataset.autoDismiss) || 3000;
        setTimeout(() => { el.style.opacity = '0'; setTimeout(() => el.remove(), 300); }, ms);
    });
    
    // Display toast messages from SESSION
    const msgEl = document.getElementById('toast-message-data');
    if (msgEl) {
        const msg = msgEl.textContent.trim();
        const type = msgEl.dataset.type || 'success';
        if (msg) showToast(msg, type);
        msgEl.remove();
    }
});

// ── Search + category filtering ─────────────────────────────
// Drives any list marked up with data-filter-list / data-filter-item.
// Each item carries data-category and data-search; an optional
// [data-filter-empty] inside the list shows when nothing matches.
let filterCategory = 'All';
let filterQuery = '';

function setFilterCategory(category) {
    filterCategory = category;
    document.querySelectorAll('.filter-pill').forEach(p => {
        p.classList.toggle('is-active', p.dataset.filter === category);
    });
    applyFilters();
}

function onFilterSearch(input) {
    filterQuery = input.value.trim().toLowerCase();
    // keep duplicated search boxes (desktop + mobile) in step
    document.querySelectorAll('.filter-search').forEach(box => {
        if (box !== input) box.value = input.value;
    });
    applyFilters();
}

function applyFilters() {
    document.querySelectorAll('[data-filter-item]').forEach(el => {
        const matchesCategory = filterCategory === 'All' || el.dataset.category === filterCategory;
        const matchesQuery = !filterQuery || (el.dataset.search || '').includes(filterQuery);
        el.style.display = (matchesCategory && matchesQuery) ? '' : 'none';
    });

    document.querySelectorAll('[data-filter-list]').forEach(list => {
        const items = list.querySelectorAll('[data-filter-item]');
        const visible = Array.from(items).filter(i => i.style.display !== 'none').length;
        const empty = list.querySelector('[data-filter-empty]');
        if (empty) empty.classList.toggle('hidden', visible > 0 || items.length === 0);
    });
}

// The progress button puts the requests closest to done first (Ready for
// Release, then Processing, and so on down); switched off, lists go back to
// newest first. Items carry data-date ("YYYY-MM-DD|ref") and data-progress.
// Every copy of the button (desktop + mobile) follows.
let filterByProgress = false;

function toggleProgressSort() {
    filterByProgress = !filterByProgress;
    document.querySelectorAll('[data-sort-progress]').forEach(button => {
        button.classList.toggle('is-active', filterByProgress);
        button.setAttribute('aria-pressed', filterByProgress ? 'true' : 'false');
    });

    const date = el => el.dataset.date || '';
    const progress = el => parseFloat(el.dataset.progress) || 0;
    const newestFirst = (a, b) => date(b).localeCompare(date(a));
    const compare = filterByProgress
        ? (a, b) => (progress(b) - progress(a)) || newestFirst(a, b)
        : newestFirst;

    document.querySelectorAll('[data-filter-list]').forEach(list => {
        const items = Array.from(list.querySelectorAll('[data-filter-item]'));
        if (items.length < 2) return;
        const parent = items[0].parentNode;
        items.sort(compare).forEach(item => parent.appendChild(item));
    });
}

// ── Form text rule ────────────────────────────────────────────
// Mirrors the server (includes/input_rules.php): no emoji, invisible
// characters or angle brackets. The form stops and points at the field
// instead of quietly changing what someone typed.
const BLOCKED_TEXT_PATTERN = /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F​-‏‪-‮⁠-⁯﻿☀-➿⬀-⯿️<>]|[\uD83C-\uDBFF][\uDC00-\uDFFF]/;

function textHasBlockedCharacters(value) {
    return BLOCKED_TEXT_PATTERN.test(value || '');
}

function blockedFieldLabel(field) {
    const id = field.getAttribute('id');
    const label = id ? document.querySelector('label[for="' + id + '"]') : null;
    const text = (label && label.textContent) || field.getAttribute('placeholder') || field.getAttribute('aria-label') || field.name || 'This field';
    return text.replace(/\*|\(optional\)/g, '').trim();
}

document.addEventListener('submit', function (event) {
    const form = event.target;
    if (!form || form.tagName !== 'FORM') return;

    const fields = form.querySelectorAll('input[type="text"], input[type="search"], input[type="email"], input[type="tel"], input:not([type]), textarea');
    for (const field of fields) {
        if (field.disabled || !textHasBlockedCharacters(field.value)) continue;
        event.preventDefault();
        event.stopPropagation();
        field.style.borderColor = '#DC2626';
        field.addEventListener('input', () => { field.style.borderColor = ''; }, { once: true });
        field.focus();
        showToast('Emoji and symbols like < > are not allowed in ' + blockedFieldLabel(field) + '.', 'error');
        return;
    }
}, true);
