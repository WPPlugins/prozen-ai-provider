(function () {
    var i18n = (typeof prozen_ai_settings !== 'undefined' && prozen_ai_settings.i18n) ? prozen_ai_settings.i18n : {};

    function t(key, fallback) {
        return i18n[key] || fallback;
    }

    function format(template, args) {
        var next = 0;
        return template.replace(/%(?:(\d+)\$)?s/g, function (match, position) {
            var index = position ? parseInt(position, 10) - 1 : next++;
            return args[index] !== undefined ? String(args[index]) : '';
        });
    }
    var searchInput = document.getElementById('prozen-ai-model-search');
    var countEl = document.getElementById('prozen-ai-model-count');
    var table = document.getElementById('prozen-ai-models-table');
    var showAllLink = document.getElementById('prozen-ai-show-all');
    var showLimitLink = document.getElementById('prozen-ai-show-limit');
    var selects = [
        document.getElementById('prozen_ai_default_text_model'),
        document.getElementById('prozen_ai_default_image_model'),
        document.getElementById('prozen_ai_default_embedding_model'),
    ].filter(Boolean);
    var refreshBtn = document.getElementById('prozen_ai_refresh_models_btn');
    var refreshSpinner = document.getElementById('prozen_ai_refresh_models_spinner');
    var refreshStatus = document.getElementById('prozen_ai_refresh_models_status');
    if (refreshBtn) {
        refreshBtn.addEventListener('click', function () {
            refreshBtn.disabled = true;
            if (refreshSpinner) {
                refreshSpinner.style.display = 'inline-block';
                refreshSpinner.classList.add('is-active');
            }
            if (refreshStatus) refreshStatus.textContent = '';

            var formData = new FormData();
            formData.append('action', 'prozen_ai_refresh_models');
            formData.append('nonce', prozen_ai_settings.refreshNonce);

            fetch(ajaxurl, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (refreshSpinner) {
                        refreshSpinner.classList.remove('is-active');
                        refreshSpinner.style.display = 'none';
                    }
                    refreshBtn.disabled = false;
                    if (data.success) {
                        if (refreshStatus) refreshStatus.textContent = data.data.message || '';
                        window.location.reload();
                    } else {
                        var errMsg = data.data && data.data.message ? data.data.message : t('refreshFailed', 'Failed to refresh models.');
                        if (refreshStatus) refreshStatus.textContent = errMsg;
                    }
                })
                .catch(function (err) {
                    if (refreshSpinner) {
                        refreshSpinner.classList.remove('is-active');
                        refreshSpinner.style.display = 'none';
                    }
                    refreshBtn.disabled = false;
                    if (refreshStatus) refreshStatus.textContent = format(t('networkError', 'Network error: %s'), [err.message]);
                });
        });
    }

    var settingsForm = document.querySelector('form[action="options.php"]');
    var modelsConfigJsonInput = document.getElementById('prozen_ai_models_config_json');
    if (settingsForm && modelsConfigJsonInput && table) {
        settingsForm.addEventListener('submit', function () {
            var packedConfig = {};
            var modelRows = table.querySelectorAll('tbody tr[data-model-key]');
            modelRows.forEach(function (row) {
                var modelKey = row.getAttribute('data-model-key');
                if (!modelKey) return;
                var caps = {};
                var boxes = row.querySelectorAll('input[type="checkbox"][data-cap]');
                boxes.forEach(function (box) {
                    caps[box.getAttribute('data-cap')] = !!box.checked;
                    box.disabled = true;
                });
                packedConfig[modelKey] = caps;
            });
            modelsConfigJsonInput.value = JSON.stringify(packedConfig);
        });
    }
    if (!searchInput || !table) return;

    var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr[data-model-id]'));
    var totalRows = rows.length;
    var limit = 50;
    var showAll = false;

    // Cache all option elements for each select
    var selectOptions = selects.map(function (sel) {
        return Array.prototype.slice.call(sel.querySelectorAll('option[value]'));
    });

    function updateCount() {
        var visible = rows.filter(function (r) { return r.style.display !== 'none'; }).length;
        if (countEl) {
            countEl.textContent = format(t('modelsCount', '%1$s / %2$s models'), [visible, totalRows]);
        }
    }

    function applyFilter() {
        var q = searchInput.value.toLowerCase().trim();
        var hasQuery = q !== '';
        rows.forEach(function (row) {
            var id = row.getAttribute('data-model-id') || '';
            var matches = hasQuery ? id.indexOf(q) !== -1 : true;
            // When a search query is active, ignore the "show first 50" limit
            var hiddenByLimit = !hasQuery && !showAll && row.classList.contains('prozen-ai-model-hidden');
            row.style.display = (matches && !hiddenByLimit) ? '' : 'none';
        });
        // Filter dropdown options
        selectOptions.forEach(function (options) {
            options.forEach(function (opt) {
                var val = opt.value.toLowerCase();
                var matches = !hasQuery || val.indexOf(q) !== -1 || val === '';
                opt.style.display = matches ? '' : 'none';
            });
        });
        updateCount();
    }

    // Debounced search
    var debounceTimer;
    searchInput.addEventListener('input', function () {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(applyFilter, 150);
    });

    // Show all / limit toggle
    if (showAllLink && showLimitLink) {
        showAllLink.addEventListener('click', function (e) {
            e.preventDefault();
            showAll = true;
            showAllLink.style.display = 'none';
            showLimitLink.style.display = 'inline';
            searchInput.value = '';
            applyFilter();
        });
        showLimitLink.addEventListener('click', function (e) {
            e.preventDefault();
            showAll = false;
            showAllLink.style.display = 'inline';
            showLimitLink.style.display = 'none';
            searchInput.value = '';
            applyFilter();
        });
    }

    // Initial count and apply limit
    updateCount();
    applyFilter();

    // Test Model functionality
    var testModelSelect = document.getElementById('prozen_ai_test_model_select');
    var testEndpointType = document.getElementById('prozen_ai_test_endpoint_type');
    var testPrompt = document.getElementById('prozen_ai_test_prompt');
    var testSendBtn = document.getElementById('prozen_ai_test_send');
    var testSpinner = document.getElementById('prozen_ai_test_spinner');
    var testError = document.getElementById('prozen_ai_test_error');
    var testResponse = document.getElementById('prozen_ai_test_response');
    var testResponseContent = testResponse ? testResponse.querySelector('div') : null;

    if (testModelSelect && testPrompt && testSendBtn) {
        function updateSendButtonState() {
            var hasModel = testModelSelect.value !== '';
            var hasPrompt = testPrompt.value.trim() !== '';
            testSendBtn.disabled = !(hasModel && hasPrompt);
        }

        testModelSelect.addEventListener('change', updateSendButtonState);
        testPrompt.addEventListener('input', updateSendButtonState);

        testSendBtn.addEventListener('click', function () {
            var modelId = testModelSelect.value;
            var endpointType = testEndpointType ? testEndpointType.value : 'chat_completions';
            var prompt = testPrompt.value.trim();

            if (!modelId || !prompt) return;

            testSendBtn.disabled = true;
            testSpinner.style.display = 'inline-block';
            testError.style.display = 'none';
            testResponse.style.display = 'none';

            var formData = new FormData();
            formData.append('action', 'prozen_ai_test_model');
            formData.append('nonce', prozen_ai_settings.testNonce);
            formData.append('model_id', modelId);
            formData.append('endpoint_type', endpointType);
            formData.append('prompt', prompt);

            fetch(ajaxurl, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    testSpinner.style.display = 'none';
                    testSendBtn.disabled = false;

                    if (data.success) {
                        testResponseContent.textContent = data.data.response;
                        testResponse.style.display = 'block';
                        testResponse.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    } else {
                        var msg = data.data && data.data.message ? data.data.message : t('unknownError', 'Unknown error');
                        testError.querySelector('p').textContent = msg;
                        testError.style.display = 'block';
                    }
                })
                .catch(function (err) {
                    testSpinner.style.display = 'none';
                    testSendBtn.disabled = false;
                    testError.querySelector('p').textContent = format(t('networkError', 'Network error: %s'), [err.message]);
                    testError.style.display = 'block';
                });
        });
    }
})();
