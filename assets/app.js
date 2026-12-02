(() => {
    'use strict';
    const modal = document.getElementById('image-lightbox');
    const modalImage = document.getElementById('lightbox-image');
    const modalTitle = document.getElementById('lightbox-title');
    const closeButton = document.getElementById('lightbox-close');
    if (!modal || !modalImage || !closeButton) return;

    let lastFocusedElement = null;
    function closeModal() {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        modalImage.removeAttribute('src');
        document.body.classList.remove('modal-open');
        if (lastFocusedElement) lastFocusedElement.focus();
    }

    document.querySelectorAll('.js-open-image').forEach((button) => {
        button.addEventListener('click', () => {
            lastFocusedElement = button;
            modalTitle.textContent = button.dataset.title || 'تصویر کالا';
            modalImage.alt = modalTitle.textContent;
            modalImage.src = button.dataset.image || '';
            modal.classList.add('is-open');
            modal.setAttribute('aria-hidden', 'false');
            document.body.classList.add('modal-open');
            closeButton.focus();
        });
    });

    closeButton.addEventListener('click', closeModal);
    modal.addEventListener('click', (event) => {
        if (event.target === modal) closeModal();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && modal.classList.contains('is-open')) closeModal();
    });
    modalImage.addEventListener('error', () => {
        modalTitle.textContent = 'بارگذاری تصویر ناموفق بود';
    });
})();

 
(() => {
    'use strict';

    function updateControl(control, state) {
        if (!control || !state) return;

        const toggle = control.querySelector('.approval-switch');
        const label = control.querySelector('.approval-switch-label');
        if (!toggle) return;

        const isOn = Number(state.value) === 1;
        control.dataset.original = isOn ? '1' : '0';
        toggle.classList.toggle('is-approved', isOn);
        toggle.classList.toggle('is-pending', !isOn);
        toggle.setAttribute('aria-checked', isOn ? 'true' : 'false');
        if (label) label.textContent = state.label || '';
    }

    function updateRow(row, result) {
        updateControl(
            row.querySelector('.approval-control:not(.image-registration-control)'),
            result.approval
        );
        updateControl(
            row.querySelector('.image-registration-control'),
            result.image_registration
        );

        const approvalTime = row.querySelector('.approval-time');
        const imageTime = row.querySelector('.image-registration-time');
        if (approvalTime && result.approval) {
            approvalTime.textContent = result.approval.modified_at || 'ثبت نشده';
        }
        if (imageTime && result.image_registration) {
            imageTime.textContent = result.image_registration.modified_at || 'ثبت نشده';
        }
    }

    document.addEventListener('click', async (event) => {
        const imageToggle = event.target.closest('.image-registration-control .approval-switch');
        const approvalToggle = event.target.closest('.approval-control:not(.image-registration-control) .approval-switch');
        const toggle = imageToggle || approvalToggle;
        if (!toggle || toggle.disabled) return;

        const control = toggle.closest('.approval-control');
        const row = control?.closest('tr');
        if (!control || !row || control.classList.contains('is-saving')) return;

        const isImageRegistration = Boolean(imageToggle);
        const previousValue = control.dataset.original === '1' ? '1' : '0';
        const nextValue = previousValue === '1' ? '0' : '1';
        const controls = Array.from(row.querySelectorAll('.approval-control'));
        const previousDisabledStates = controls.map((item) => {
            const itemToggle = item.querySelector('.approval-switch');
            return itemToggle ? itemToggle.disabled : true;
        });

        controls.forEach((item) => {
            item.classList.add('is-saving');
            const itemToggle = item.querySelector('.approval-switch');
            if (itemToggle) itemToggle.disabled = true;
        });

        try {
            const response = await fetch(isImageRegistration ? 'image-registration.php' : 'approval.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
                body: new URLSearchParams({
                    code: control.dataset.code || '',
                    [isImageRegistration ? 'registered' : 'approved']: nextValue,
                    csrf: window.PICTURES_APPROVAL_CSRF || ''
                })
            });
            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.message || 'ذخیره وضعیت ناموفق بود.');
            }

            updateRow(row, result);
        } catch (error) {
            window.alert(error.message || 'خطا در ذخیره وضعیت.');
        } finally {
            controls.forEach((item, index) => {
                item.classList.remove('is-saving');
                const itemToggle = item.querySelector('.approval-switch');
                if (itemToggle) itemToggle.disabled = previousDisabledStates[index];
            });
        }
    });
})();


/* Keep each user's gallery column preferences in this browser only. */
(() => {
    'use strict';
    const storageKey = 'pictures.gallery.hiddenColumns.v1';
    const controls = Array.from(document.querySelectorAll('[data-column-toggle]'));
    const columns = Array.from(document.querySelectorAll('table thead [data-column], table tbody [data-column]'));
    if (!controls.length || !columns.length) return;

    let hiddenColumns = [];
    try {
        const saved = JSON.parse(window.localStorage.getItem(storageKey) || '[]');
        if (Array.isArray(saved)) hiddenColumns = saved.filter((value) => typeof value === 'string');
    } catch (_) {
        hiddenColumns = [];
    }

    function applyVisibility() {
        const hidden = new Set(hiddenColumns);
        columns.forEach((cell) => {
            cell.hidden = hidden.has(cell.dataset.column);
        });
        controls.forEach((control) => {
            control.checked = !hidden.has(control.dataset.columnToggle);
        });
    }

    controls.forEach((control) => {
        control.addEventListener('change', () => {
            const column = control.dataset.columnToggle;
            const hidden = new Set(hiddenColumns);
            if (control.checked) hidden.delete(column);
            else hidden.add(column);
            hiddenColumns = Array.from(hidden);
            try {
                window.localStorage.setItem(storageKey, JSON.stringify(hiddenColumns));
            } catch (_) {
                // The current page still reflects the choice when storage is unavailable.
            }
            applyVisibility();
        });
    });

    applyVisibility();
})();


/* Keep each user's gallery sort preference in this browser only. */
(() => {
    'use strict';
    const storageKey = 'pictures.gallery.sort.v1';
    const allowedSorts = new Set(['number', 'name']);

    function readPreference() {
        try {
            const saved = JSON.parse(window.localStorage.getItem(storageKey) || 'null');
            if (saved && allowedSorts.has(saved.sort) && (saved.direction === 'asc' || saved.direction === 'desc')) {
                return saved;
            }
        } catch (_) {
            // Sorting from the current URL remains available when storage is disabled.
        }
        return null;
    }

    function savePreference(sort, direction) {
        if (!allowedSorts.has(sort) || (direction !== 'asc' && direction !== 'desc')) return;
        try {
            window.localStorage.setItem(storageKey, JSON.stringify({sort, direction}));
        } catch (_) {
            // The clicked sort link still works for the current navigation.
        }
    }

    document.addEventListener('click', (event) => {
        const link = event.target.closest('a.sort-link');
        if (!link) return;
        const target = new URL(link.href, window.location.href);
        savePreference(target.searchParams.get('sort'), target.searchParams.get('dir'));
    });

    const preference = readPreference();
    if (!preference) return;

    const currentUrl = new URL(window.location.href);
    if (currentUrl.pathname === new URL('index.php', window.location.href).pathname &&
        (currentUrl.searchParams.get('sort') !== preference.sort ||
         currentUrl.searchParams.get('dir') !== preference.direction)) {
        currentUrl.searchParams.set('sort', preference.sort);
        currentUrl.searchParams.set('dir', preference.direction);
        window.location.replace(currentUrl.toString());
    }
})();
