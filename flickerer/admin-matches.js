(function () {
    'use strict';

    function initialize() {
        const button = document.getElementById('flickrer-bulk-match');
        const selectAll = document.getElementById('flickrer-select-all');
        const summary = document.getElementById('flickrer-bulk-summary');
        if (!button || !selectAll || !summary) {
            return;
        }

        const checkboxes = Array.from(document.querySelectorAll('.flickrer-select-post'));
        let running = false;

        function updateSelection() {
            const available = checkboxes.filter(function (checkbox) { return !checkbox.disabled; });
            const selected = available.filter(function (checkbox) { return checkbox.checked; });
            button.disabled = running || selected.length === 0;
            selectAll.disabled = running || available.length === 0;
            selectAll.checked = available.length > 0 && selected.length === available.length;
            selectAll.indeterminate = selected.length > 0 && selected.length < available.length;
        }

        selectAll.addEventListener('change', function () {
            checkboxes.forEach(function (checkbox) {
                if (!checkbox.disabled) {
                    checkbox.checked = selectAll.checked;
                }
            });
            updateSelection();
        });
        checkboxes.forEach(function (checkbox) {
            checkbox.addEventListener('change', updateSelection);
        });

        button.addEventListener('click', async function () {
            const selected = checkboxes.filter(function (checkbox) { return checkbox.checked && !checkbox.disabled; });
            if (running || selected.length === 0) {
                return;
            }
            running = true;
            checkboxes.forEach(function (checkbox) { checkbox.disabled = true; });
            updateSelection();
            let matched = 0;
            let failed = 0;

            for (const checkbox of selected) {
                const row = checkbox.closest('tr');
                const result = row.querySelector('.flickrer-bulk-result');
                result.textContent = 'Matching...';
                summary.textContent = 'Matching ' + (matched + failed + 1) + ' of ' + selected.length + '. Keep this page open.';
                try {
                    const body = new URLSearchParams({
                        action: 'flickrer_bulk_match',
                        nonce: FlickrerBulk.nonce,
                        post_id: checkbox.value
                    });
                    const response = await fetch(FlickrerBulk.ajaxUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        body: body
                    });
                    const data = await response.json();
                    if (!response.ok || !data.success) {
                        throw new Error(data.data && data.data.message ? data.data.message : 'The matching request failed.');
                    }
                    if (!data.data || !/^\d+$/.test(String(data.data.photo_id))) {
                        throw new Error('Flickr returned an invalid photo ID.');
                    }
                    const association = row.querySelector('.flickrer-association');
                    const link = document.createElement('a');
                    link.href = 'https://www.flickr.com/photo.gne?id=' + encodeURIComponent(data.data.photo_id);
                    link.textContent = 'View photo on Flickr';
                    association.replaceChildren(link);
                    checkbox.checked = false;
                    checkbox.dataset.matched = '1';
                    result.textContent = 'Matched.';
                    matched++;
                } catch (error) {
                    result.textContent = 'Not matched: ' + (error instanceof Error ? error.message : 'The matching request failed.');
                    failed++;
                }
            }
            running = false;
            checkboxes.forEach(function (checkbox) { checkbox.disabled = checkbox.dataset.matched === '1'; });
            summary.textContent = 'Finished: ' + matched + ' matched, ' + failed + ' not matched. Reload to update the list.';
            updateSelection();
        });

        updateSelection();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize);
    } else {
        initialize();
    }
}());
