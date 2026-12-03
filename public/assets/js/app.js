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
