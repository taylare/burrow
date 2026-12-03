/**
 * Burrow: small progressive enhancements.
 *
 * Every page works without JavaScript. This file only adds niceties:
 * confirm prompts, the theme editor's live preview, the Goodreads import
 * progress bar and the "pick the right book" search.
 */

(function () {
    'use strict';

    // The CSRF token lives in a <meta> tag so fetch() calls can send it
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ?? '';

    /**
     * POST a form's fields and get JSON back.
     */
    async function postForm(url, formData) {
        const response = await fetch(url, {
            method: 'POST',
            body: formData,
            headers: {
                'Accept': 'application/json',
                'X-CSRF-Token': csrfToken,
            },
            credentials: 'same-origin',
        });

        const data = await response.json().catch(() => ({ ok: false, error: 'Something went wrong. Please try again.' }));

        return data;
    }

    // ------------------------------------------------------------------
    // "Are you sure?" prompts on forms or buttons with data-confirm
    // ------------------------------------------------------------------

    document.addEventListener('submit', (event) => {
        const submitter = event.submitter;
        const message = submitter?.dataset.confirm ?? event.target.dataset.confirm;

        if (message && !window.confirm(message)) {
            event.preventDefault();
        }
    });

    // ------------------------------------------------------------------
    // Broken cover images: remove them so the cloth-style cover shows
    // ------------------------------------------------------------------

    function removeIfBroken(image) {
        if (image.complete && image.naturalWidth === 0) {
            image.remove();
        }
    }

    // Errors don't bubble, so listen in the capture phase
    document.addEventListener('error', (event) => {
        if (event.target instanceof HTMLImageElement && event.target.closest('.cover')) {
            event.target.remove();
        }
    }, true);

    // Some images may have failed before this script ran
    document.querySelectorAll('.cover img').forEach(removeIfBroken);

    // ------------------------------------------------------------------
    // Scroll reveal: cards and books rise into place as they come into view
    // ------------------------------------------------------------------

    const prefersLessMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    if ('IntersectionObserver' in window && !prefersLessMotion) {
        const revealTargets = document.querySelectorAll('.card, .feature, .stat, .book-tile, .theme-card, .section-title, .book-community');

        const observer = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                if (!entry.isIntersecting) {
                    return;
                }

                // Siblings arriving together are staggered slightly
                const siblings = Array.from(entry.target.parentElement?.children ?? []);
                const position = Math.max(0, siblings.indexOf(entry.target));
                entry.target.style.transitionDelay = Math.min(position, 8) * 60 + 'ms';
                entry.target.classList.add('revealed');
                entry.target.classList.remove('reveal-pending');
                observer.unobserve(entry.target);
            });
        }, { rootMargin: '0px 0px -40px 0px' });

        revealTargets.forEach((element) => {
            element.classList.add('reveal-pending');
            observer.observe(element);
        });
    }

    // ------------------------------------------------------------------
    // Numbers in stat tiles count up from zero when they appear
    // ------------------------------------------------------------------

    document.querySelectorAll('.stat strong').forEach((number) => {
        const target = parseInt(number.textContent, 10);

        if (Number.isNaN(target) || target === 0 || prefersLessMotion) {
            return;
        }

        const duration = 900;
        const start = performance.now();
        number.textContent = '0';

        function tick(now) {
            const progress = Math.min(1, (now - start) / duration);

            // Ease out so the count slows as it lands
            const eased = 1 - Math.pow(1 - progress, 3);
            number.textContent = String(Math.round(target * eased));

            if (progress < 1) {
                requestAnimationFrame(tick);
            }
        }

        requestAnimationFrame(tick);
    });

    // ------------------------------------------------------------------
    // Modals: buttons with data-dialog-open="id" open that <dialog>
    // ------------------------------------------------------------------

    document.addEventListener('click', (event) => {
        const opener = event.target.closest('[data-dialog-open]');

        if (!opener) {
            return;
        }

        const dialog = document.getElementById(opener.dataset.dialogOpen);

        if (dialog && typeof dialog.showModal === 'function') {
            dialog.showModal();
            dialog.querySelector('textarea, input:not([type="hidden"])')?.focus();
        }
    });

    // Clicking the dimmed backdrop (outside the box) closes a modal too
    document.querySelectorAll('dialog').forEach((dialog) => {
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) {
                dialog.close();
            }
        });
    });

    // ------------------------------------------------------------------
    // Book page: take accent colours from the cover image
    // ------------------------------------------------------------------

    const bookPage = document.querySelector('.book-page[data-cover-src]');

    if (bookPage) {
        applyCoverColours(bookPage);
    }

    /**
     * Load a small copy of the cover, find its most colourful shade and
     * use it for the page's accents. If the image can't be read (no
     * network, or the server doesn't allow it), the colours chosen by the
     * server simply stay as they are.
     */
    function applyCoverColours(page) {
        const image = new Image();

        // Ask for permission to read the pixels; Open Library's covers allow it
        image.crossOrigin = 'anonymous';

        image.addEventListener('load', () => {
            try {
                const canvas = document.createElement('canvas');
                canvas.width = 24;
                canvas.height = 36;
                const context = canvas.getContext('2d', { willReadFrequently: true });
                context.drawImage(image, 0, 0, canvas.width, canvas.height);
                const pixels = context.getImageData(0, 0, canvas.width, canvas.height).data;
                const hsl = mostColourfulShade(pixels);

                if (hsl === null) {
                    return;
                }

                // Same hue for all three; only lightness and saturation change
                const saturation = Math.min(hsl.s, 55);
                page.style.setProperty('--book-accent', `hsl(${hsl.h} ${saturation}% 42%)`);
                page.style.setProperty('--book-accent-soft', `hsl(${hsl.h} ${Math.min(saturation, 45)}% 93%)`);
                page.style.setProperty('--book-accent-deep', `hsl(${hsl.h} ${saturation}% 26%)`);
            } catch (error) {
                // A "tainted" canvas means we weren't allowed to read the image; keep the defaults
            }
        });

        image.src = page.dataset.coverSrc;
    }

    /**
     * Find the cover's main colour. Pixels are sorted into 12 hue buckets
     * (weighted by how colourful they are), the fullest bucket wins, and
     * its pixels are averaged. Near-white, near-black and grey pixels
     * (page edges, text, shadows) are ignored. Picking one bucket matters:
     * averaging blue and yellow together would give a muddy green.
     */
    function mostColourfulShade(pixels) {
        const buckets = Array.from({ length: 12 }, () => ({ weight: 0, x: 0, y: 0, saturation: 0, count: 0 }));

        for (let index = 0; index < pixels.length; index += 4) {
            const { h, s, l } = rgbToHsl(pixels[index], pixels[index + 1], pixels[index + 2]);

            if (s < 18 || l < 15 || l > 88) {
                continue;
            }

            const bucket = buckets[Math.floor(h / 30) % 12];
            const radians = (h * Math.PI) / 180;

            // Hues wrap around (359 sits next to 0), so average them as angles
            bucket.x += Math.cos(radians);
            bucket.y += Math.sin(radians);
            bucket.weight += s;
            bucket.saturation += s;
            bucket.count++;
        }

        const best = buckets.reduce((winner, bucket) => (bucket.weight > winner.weight ? bucket : winner));

        if (best.count < 20) {
            return null;
        }

        const hue = Math.round(((Math.atan2(best.y, best.x) * 180) / Math.PI + 360) % 360);

        return { h: hue, s: Math.round(best.saturation / best.count) };
    }

    function rgbToHsl(red, green, blue) {
        const r = red / 255;
        const g = green / 255;
        const b = blue / 255;
        const max = Math.max(r, g, b);
        const min = Math.min(r, g, b);
        const lightness = (max + min) / 2;
        let hue = 0;
        let saturation = 0;

        if (max !== min) {
            const difference = max - min;
            saturation = lightness > 0.5 ? difference / (2 - max - min) : difference / (max + min);

            if (max === r) {
                hue = (g - b) / difference + (g < b ? 6 : 0);
            } else if (max === g) {
                hue = (b - r) / difference + 2;
            } else {
                hue = (r - g) / difference + 4;
            }

            hue *= 60;
        }

        return { h: hue, s: saturation * 100, l: lightness * 100 };
    }

    // ------------------------------------------------------------------
    // Theme editor
    // ------------------------------------------------------------------

    const themeForm = document.getElementById('theme-form');

    if (themeForm) {
        setUpThemeEditor(themeForm);
    }

    function setUpThemeEditor(form) {
        const tabs = form.querySelectorAll('[role="tab"]');
        const sourceField = form.querySelector('#theme-source');
        const previewFrame = form.querySelector('[data-preview-frame]');
        const statusDot = form.querySelector('.status-dot');
        const statusText = form.querySelector('[data-status-text]');
        const errorBox = form.querySelector('[data-editor-error]');
        const previewLabel = form.querySelector('[data-preview-label]');
        let saveTimer = null;
        let isSaving = false;

        // Tabs: show one panel at a time
        tabs.forEach((tab) => {
            tab.addEventListener('click', () => {
                tabs.forEach((otherTab) => {
                    const isActive = otherTab === tab;
                    otherTab.setAttribute('aria-selected', String(isActive));
                    document.getElementById(otherTab.getAttribute('aria-controls')).hidden = !isActive;
                });
            });
        });

        // Tab key indents in the code box instead of jumping to the next field
        sourceField.addEventListener('keydown', (event) => {
            if (event.key !== 'Tab' || event.shiftKey) {
                return;
            }

            event.preventDefault();
            const start = sourceField.selectionStart;
            const end = sourceField.selectionEnd;
            sourceField.setRangeText('    ', start, end, 'end');
            markUnsaved();
        });

        sourceField.addEventListener('input', markUnsaved);

        // Ctrl+S / Cmd+S saves and refreshes the preview
        document.addEventListener('keydown', (event) => {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
                event.preventDefault();
                saveDraft();
            }
        });

        // "Save & preview" button uses fetch instead of reloading the page
        form.querySelector('[data-save-draft]').addEventListener('click', (event) => {
            event.preventDefault();
            saveDraft();
        });

        // Settings changes preview automatically after a short pause
        form.querySelector('#panel-options').addEventListener('input', () => {
            setStatus('draft', 'Updating preview…');
            clearTimeout(saveTimer);
            saveTimer = setTimeout(saveDraft, 500);
        });

        function markUnsaved() {
            setStatus('draft', 'Unsaved changes · press Save & preview (or Ctrl+S)');
        }

        function setStatus(state, text) {
            statusDot.className = 'status-dot' + (state ? ' ' + state : '');
            statusText.textContent = text;
        }

        async function saveDraft() {
            if (isSaving) {
                return;
            }

            isSaving = true;
            setStatus('draft', 'Saving…');

            const data = await postForm('/theme/editor/draft', new FormData(form));
            isSaving = false;

            if (!data.ok) {
                errorBox.textContent = data.error;
                errorBox.hidden = false;
                setStatus('error', 'Your theme has a mistake; see the message above the editor');

                return;
            }

            errorBox.hidden = true;

            // New <meta> options mean the Settings panel needs rebuilding
            if (data.options_changed) {
                window.location.reload();

                return;
            }

            previewFrame.src = data.preview_url + '&t=' + Date.now();
            previewLabel.textContent = 'Preview · draft';
            setStatus('draft', 'Draft saved · not live until you publish');
        }
    }

    // ------------------------------------------------------------------
    // Goodreads import: drag-and-drop styling
    // ------------------------------------------------------------------

    document.querySelectorAll('.dropzone').forEach((zone) => {
        const input = zone.querySelector('input[type="file"]');
        const label = zone.querySelector('[data-file-name]');

        ['dragenter', 'dragover'].forEach((name) => zone.addEventListener(name, () => zone.classList.add('is-dragging')));
        ['dragleave', 'drop'].forEach((name) => zone.addEventListener(name, () => zone.classList.remove('is-dragging')));

        input?.addEventListener('change', () => {
            if (label && input.files.length > 0) {
                label.textContent = input.files[0].name;
            }
        });
    });

    // ------------------------------------------------------------------
    // Goodreads import: keep matching in small batches until done
    // ------------------------------------------------------------------

    const importStatus = document.querySelector('[data-import-process]');

    if (importStatus) {
        processImport(importStatus);
    }

    async function processImport(container) {
        const bar = container.querySelector('.progress span');
        const text = container.querySelector('[data-progress-text]');
        const processUrl = container.dataset.importProcess;
        const formData = new FormData();
        formData.append('_csrf', csrfToken);

        // Ask the server to match the next batch, over and over, until it says it's done
        while (true) {
            const data = await postForm(processUrl, formData);

            if (!data.ok) {
                text.textContent = data.error ?? 'Something went wrong. Refresh the page to try again.';

                return;
            }

            const percent = data.total === 0 ? 100 : Math.round((data.processed / data.total) * 100);
            bar.style.width = percent + '%';
            text.textContent = `Matched ${data.processed} of ${data.total} books…`;

            if (data.done) {
                window.location.href = data.next_url;

                return;
            }
        }
    }

    // ------------------------------------------------------------------
    // Goodreads import review: search for the right book, or skip
    // ------------------------------------------------------------------

    document.querySelectorAll('[data-match-row]').forEach(setUpMatchRow);

    function setUpMatchRow(row) {
        const searchInput = row.querySelector('[data-match-query]');
        const searchButton = row.querySelector('[data-match-search]');
        const results = row.querySelector('[data-match-results]');
        const resolveUrl = row.dataset.resolveUrl;

        searchButton?.addEventListener('click', runSearch);
        searchInput?.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                runSearch();
            }
        });

        row.addEventListener('click', async (event) => {
            const button = event.target.closest('[data-choose-work], [data-skip]');

            if (!button) {
                return;
            }

            const formData = new FormData();
            formData.append('_csrf', csrfToken);

            if (button.dataset.chooseWork) {
                formData.append('work_id', button.dataset.chooseWork);
            } else {
                formData.append('skip', '1');
            }

            button.disabled = true;
            const data = await postForm(resolveUrl, formData);

            if (data.ok) {
                row.classList.add('is-done');
                row.querySelector('[data-match-state]').textContent = data.label;
            } else {
                button.disabled = false;
                window.alert(data.error ?? 'That didn\'t work, please try again.');
            }
        });

        async function runSearch() {
            const query = searchInput.value.trim();

            if (query.length < 2) {
                return;
            }

            results.textContent = 'Searching…';
            const response = await fetch('/search.json?q=' + encodeURIComponent(query), { headers: { 'Accept': 'application/json' } });
            const data = await response.json();
            results.textContent = '';

            if (data.results.length === 0) {
                results.textContent = 'No matches. Try just the title, or the author\'s surname.';

                return;
            }

            // Build each result with textContent so book titles can never inject HTML
            data.results.forEach((book) => {
                const item = document.createElement('div');
                item.className = 'match-candidate';

                const info = document.createElement('div');
                info.className = 'info';
                const title = document.createElement('strong');
                title.textContent = book.title;
                const meta = document.createElement('div');
                meta.className = 'muted';
                meta.textContent = [book.author_names, book.year].filter(Boolean).join(' · ');
                info.append(title, meta);

                const choose = document.createElement('button');
                choose.type = 'button';
                choose.className = 'button soft small';
                choose.dataset.chooseWork = book.id;
                choose.textContent = 'This one';

                item.append(info, choose);
                results.append(item);
            });
        }
    }
})();
